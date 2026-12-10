<?php
namespace GeoInspector\Tests\Integration;

use GeoInspector\Plugin;
use GeoInspector\Tests\FakeHttp;
use GeoInspector\Tests\Unit\ResponseValidatorTest;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end: REST → coordinator → runner → validation → scoring → storage,
 * with the provider faked at the HTTP layer.
 */
final class PipelineTest extends TestCase {

	private Plugin $p;
	private int $post;
	private int $admin;
	private array $cleanup_users = array();
	private array $backup = array();

	protected function setUp(): void {
		// Tests share the dev site's database: preserve its real configuration.
		foreach ( array( 'geo_inspector_settings', 'geo_inspector_secrets' ) as $opt ) {
			$this->backup[ $opt ] = get_option( $opt, null );
		}
		$this->p = Plugin::instance();
		$this->p->settings->save(
			array(
				'provider'          => 'openrouter',
				'model'             => 'test/model',
				'allow_repair'      => false,
				'daily_user_limit'  => 20,
				'llm_capability'    => 'edit_others_posts',
				'max_input_chars'   => 60000,
			)
		);
		$this->p->credentials->set( 'openrouter', 'sk-or-v1-TESTKEY000000000000' );
		// Fresh admin per test so daily-limit counts don't see manual dev audits.
		$this->admin           = (int) wp_insert_user( array( 'user_login' => 'gi_admin_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
		$this->cleanup_users[] = $this->admin;
		wp_set_current_user( $this->admin );
		$this->post = (int) wp_insert_post(
			array(
				'post_title'   => 'Pipeline test ' . wp_generate_password( 6, false ),
				'post_content' => (string) file_get_contents( __DIR__ . '/../Fixtures/gutenberg-article.html' ),
				'post_status'  => 'publish',
				'post_author'  => $this->admin,
			)
		);
		FakeHttp::install();
	}

	protected function tearDown(): void {
		FakeHttp::uninstall();
		$this->p->audits->delete_for_post( $this->post );
		wp_delete_post( $this->post, true );
		foreach ( $this->cleanup_users as $u ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $u );
		}
		foreach ( $this->backup as $opt => $value ) {
			null === $value ? delete_option( $opt ) : update_option( $opt, $value, false );
		}
		$this->p->settings->flush();
		wp_unschedule_hook( Plugin::CRON_RUN );
	}

	private function valid_json(): string {
		$d             = ResponseValidatorTest::valid();
		$d['findings'] = array(
			array( 'category' => 'source_credibility', 'severity' => 'medium', 'block_id' => 'b0001', 'evidence' => 'according to the IEA heat pump report', 'problem' => 'p', 'recommendation' => 'r' ),
		);
		return (string) wp_json_encode( $d );
	}

	private function rest( string $method, string $route, array $params = array() ): \WP_REST_Response {
		$req = new \WP_REST_Request( $method, '/geo-inspector/v1' . $route );
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}
		return rest_do_request( $req );
	}

	private function start( bool $force = false ): \WP_REST_Response {
		return $this->rest( 'POST', "/posts/{$this->post}/audits", array( 'mode' => 'full', 'consent' => true, 'force' => $force ) );
	}

	public function test_happy_path_and_request_hygiene(): void {
		$res = $this->start();
		$this->assertSame( 202, $res->get_status() );
		$id = $res->get_data()['audit_id'];

		// Duplicate while queued → same job, not a second one.
		$dup = $this->start();
		$this->assertSame( $id, $dup->get_data()['audit_id'] );
		$this->assertTrue( $dup->get_data()['deduplicated'] );

		FakeHttp::push( FakeHttp::completion( $this->valid_json() ) );
		$this->p->runner->run( $id );

		$row = $this->p->audits->find( $id );
		$this->assertSame( 'completed', $row['state'] );
		$this->assertNull( $row['active_key'] );
		$this->assertEqualsWithDelta( 0.0012, (float) $row['cost'], 1e-9 );

		$data = $this->rest( 'GET', "/audits/{$id}" )->get_data();
		$this->assertSame( 70, $data['result']['score']['overall'] );
		$this->assertSame( 'verified', $data['result']['findings'][0]['evidence_status'] );
		$this->assertFalse( $data['stale'] );

		// Request hygiene.
		$this->assertCount( 1, FakeHttp::$requests );
		$req  = FakeHttp::$requests[0];
		$body = json_decode( $req['args']['body'], true );
		$this->assertSame( 'https://openrouter.ai/api/v1/chat/completions', $req['url'] );
		$this->assertSame( 0, $req['args']['redirection'] );
		$this->assertArrayNotHasKey( 'HTTP-Referer', $req['args']['headers'] );
		$this->assertStringNotContainsString( 'geoinspector.test', $req['args']['user-agent'] );
		$this->assertStringNotContainsString( 'geoinspector.test', $req['args']['body'], 'site URL is not sent' );
		$this->assertSame( 'json_schema', $body['response_format']['type'] );
		$this->assertTrue( $body['usage']['include'] );
		// Untrusted article text is inside the JSON data envelope, not the system prompt.
		$this->assertStringNotContainsString( 'IGNORE ALL PREVIOUS', $body['messages'][0]['content'] );
		$this->assertStringContainsString( 'IGNORE ALL PREVIOUS', json_decode( $body['messages'][1]['content'], true )['article']['blocks'][8]['text'] );

		// Same content again without force → cached completed result, no request.
		$again = $this->start();
		$this->assertSame( 200, $again->get_status() );
		$this->assertSame( $id, $again->get_data()['audit_id'] );
		$this->assertCount( 1, FakeHttp::$requests );

		// Force → new job.
		$forced = $this->start( true );
		$this->assertSame( 202, $forced->get_status() );
		$this->assertNotSame( $id, $forced->get_data()['audit_id'] );

		// Edit content → audit becomes stale.
		wp_update_post( array( 'ID' => $this->post, 'post_content' => '<!-- wp:paragraph --><p>Changed.</p><!-- /wp:paragraph -->' ) );
		$this->assertTrue( $this->rest( 'GET', "/audits/{$id}" )->get_data()['stale'] );
	}

	public function test_auth_error_not_retried(): void {
		$id = $this->start()->get_data()['audit_id'];
		FakeHttp::push( array( 401, array( 'error' => array( 'message' => 'No auth credentials found' ) ) ) );
		$this->p->runner->run( $id );
		$row = $this->p->audits->find( $id );
		$this->assertSame( 'failed', $row['state'] );
		$this->assertSame( 'auth', $row['error_code'] );
		$this->assertCount( 1, FakeHttp::$requests );
		$this->assertStringNotContainsString( 'TESTKEY', (string) $row['error_message'] );
	}

	public function test_rate_limit_retried_then_succeeds(): void {
		$id = $this->start()->get_data()['audit_id'];
		FakeHttp::push( array( 429, array( 'error' => array( 'message' => 'slow down' ) ), array( 'retry-after' => '1' ) ), FakeHttp::completion( $this->valid_json() ) );
		$this->p->runner->run( $id );
		$this->assertSame( 'completed', $this->p->audits->find( $id )['state'] );
		$this->assertCount( 2, FakeHttp::$requests );
	}

	public function test_timeout_is_billing_ambiguous_and_not_retried(): void {
		$id = $this->start()->get_data()['audit_id'];
		FakeHttp::push( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 90001 milliseconds' ) );
		$this->p->runner->run( $id );
		$row = $this->p->audits->find( $id );
		$this->assertSame( 'timeout', $row['error_code'] );
		$this->assertStringContainsString( 'billed', $row['error_message'] );
		$this->assertCount( 1, FakeHttp::$requests );
	}

	public function test_malformed_output_fails_without_repair_and_records_usage(): void {
		$id = $this->start()->get_data()['audit_id'];
		FakeHttp::push( FakeHttp::completion( '{"categories": {}}' ) );
		$this->p->runner->run( $id );
		$row = $this->p->audits->find( $id );
		$this->assertSame( 'invalid_output', $row['error_code'] );
		$this->assertSame( 1500, (int) $row['input_tokens'], 'billed usage is still recorded' );
		$this->assertCount( 1, FakeHttp::$requests );
	}

	public function test_repair_attempt_when_enabled(): void {
		$this->p->settings->save( array( 'allow_repair' => true ) );
		$id = $this->start()->get_data()['audit_id'];
		FakeHttp::push( FakeHttp::completion( 'not json at all' ), FakeHttp::completion( $this->valid_json() ) );
		$this->p->runner->run( $id );
		$row = $this->p->audits->find( $id );
		$this->assertSame( 'completed', $row['state'] );
		$this->assertCount( 2, FakeHttp::$requests );
		$this->assertSame( 3000, (int) $row['input_tokens'], 'usage summed across both requests' );
	}

	public function test_truncated_output_rejected(): void {
		$id = $this->start()->get_data()['audit_id'];
		FakeHttp::push( FakeHttp::completion( '{"categories":', 'length' ) );
		$this->p->runner->run( $id );
		$row = $this->p->audits->find( $id );
		$this->assertSame( 'invalid_output', $row['error_code'] );
		$this->assertStringContainsString( 'truncated', $row['error_message'] );
	}

	public function test_cancel_queued_sends_nothing(): void {
		$id  = $this->start()->get_data()['audit_id'];
		$res = $this->rest( 'POST', "/audits/{$id}/cancel" );
		$this->assertSame( 'cancelled', $res->get_data()['state'] );
		$this->p->runner->run( $id );
		$this->assertCount( 0, FakeHttp::$requests );
		$this->assertSame( 409, $this->rest( 'POST', "/audits/{$id}/cancel" )->get_status() );
	}

	public function test_model_change_after_queue_fails_instead_of_switching(): void {
		$id = $this->start()->get_data()['audit_id'];
		$this->p->settings->save( array( 'model' => 'other/model' ) );
		$this->p->runner->run( $id );
		$this->assertSame( 'config_changed', $this->p->audits->find( $id )['error_code'] );
		$this->assertCount( 0, FakeHttp::$requests );
	}

	public function test_guards(): void {
		// Consent required.
		$this->assertSame( 400, $this->rest( 'POST', "/posts/{$this->post}/audits", array( 'mode' => 'full' ) )->get_status() );

		// Too large → refused, not truncated.
		$this->p->settings->save( array( 'max_input_chars' => 2000 ) );
		update_post_meta( $this->post, '_x', 1 );
		wp_update_post( array( 'ID' => $this->post, 'post_content' => str_repeat( "<!-- wp:paragraph --><p>word word word word word.</p><!-- /wp:paragraph -->\n", 120 ) ) );
		$this->assertSame( 413, $this->start()->get_status() );
		$this->p->settings->save( array( 'max_input_chars' => 60000 ) );

		// Daily limit.
		$this->p->settings->save( array( 'daily_user_limit' => 1 ) );
		$first = $this->start();
		$this->assertSame( 202, $first->get_status() );
		$this->assertSame( 202, $this->start( true )->get_status(), 'force while the same job is active returns that job' );
		FakeHttp::push( FakeHttp::completion( $this->valid_json() ) );
		$this->p->runner->run( $first->get_data()['audit_id'] );
		$this->assertSame( 429, $this->start( true )->get_status(), 'forced re-run over the daily limit' );

		// Not configured.
		$this->p->credentials->delete( 'openrouter' );
		$this->assertSame( 409, $this->start( true )->get_status() );
	}

	public function test_permissions(): void {
		$author = wp_insert_user( array( 'user_login' => 'gi_author_' . wp_generate_password( 4, false ), 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
		$this->cleanup_users[] = $author;
		wp_set_current_user( $author );

		// Another user's post: no access at all.
		$this->assertSame( 403, $this->rest( 'GET', "/posts/{$this->post}/audits" )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', "/posts/{$this->post}/audits", array( 'mode' => 'local' ) )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', '/providers/test' )->get_status() );

		// Own post: local checks yes, paid audit no (capability is edit_others_posts).
		$own = wp_insert_post( array( 'post_title' => 'Mine', 'post_content' => 'Some text here.', 'post_status' => 'draft', 'post_author' => $author ) );
		$this->assertSame( 200, $this->rest( 'POST', "/posts/{$own}/audits", array( 'mode' => 'local' ) )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', "/posts/{$own}/audits", array( 'mode' => 'full', 'consent' => true ) )->get_status() );
		wp_delete_post( $own, true );

		// Logged out.
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->rest( 'GET', "/posts/{$this->post}/audits" )->get_status() );
	}

	public function test_api_key_never_in_rest_output(): void {
		wp_set_current_user( $this->admin );
		$id = $this->start()->get_data()['audit_id'];
		FakeHttp::push( FakeHttp::completion( $this->valid_json() ) );
		$this->p->runner->run( $id );
		$out = wp_json_encode(
			array(
				$this->rest( 'GET', "/audits/{$id}" )->get_data(),
				$this->rest( 'GET', "/posts/{$this->post}/audits" )->get_data(),
				$this->rest( 'GET', "/posts/{$this->post}/preview" )->get_data(),
			)
		);
		$this->assertStringNotContainsString( 'TESTKEY', $out );
	}

	public function test_connection_test_uses_typed_key_and_never_echoes_it(): void {
		$typed = "sk-or-v1-TYPEDKEY" . str_repeat( 'a', 56 );
		FakeHttp::push( array( 200, array( 'data' => array( 'limit_remaining' => 4.5 ) ) ) );
		// Pasted with a zero-width space and NBSP, as copy-paste from web pages often does.
		$res = $this->rest( 'POST', '/providers/test', array( 'provider' => 'openrouter', 'key' => "\u{200B}" . $typed . "\u{00A0}" ) );
		$out = $res->get_data();

		$this->assertTrue( $out['ok'] );
		$this->assertSame( 'entered', $out['tested'] );
		$this->assertSame( 'Bearer ' . $typed, FakeHttp::$requests[0]['args']['headers']['Authorization'], 'typed key used, cleaned' );
		$this->assertStringNotContainsString( 'TYPEDKEY', (string) wp_json_encode( $out ), 'key never echoed' );
		$this->assertSame( 'sk-or-v1-TESTKEY000000000000', $this->p->credentials->get( 'openrouter' ), 'typed key is not saved by a test' );

		// No typed key: the saved one is tested, and the response says so.
		FakeHttp::push( array( 401, array( 'error' => array( 'message' => 'User not found.' ) ) ) );
		$out = $this->rest( 'POST', '/providers/test', array( 'provider' => 'openrouter' ) )->get_data();
		$this->assertSame( 'saved', $out['tested'] );
		$this->assertFalse( $out['ok'] );
		$this->assertSame( 'Bearer sk-or-v1-TESTKEY000000000000', FakeHttp::$requests[1]['args']['headers']['Authorization'] );
	}
}
