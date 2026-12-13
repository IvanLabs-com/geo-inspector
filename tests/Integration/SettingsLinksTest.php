<?php
namespace GeoInspector\Tests\Integration;

use GeoInspector\Admin\SettingsPage;
use GeoInspector\Plugin;
use GeoInspector\Storage\Settings;
use PHPUnit\Framework\TestCase;

/**
 * WordPress.org Guidelines 11 and 12: no referral or promotional links in wp-admin.
 * The settings page may link only to the AI providers (keys, privacy) and to the
 * plugin's own documentation. IvanLabs links may carry Role-Coster-style utm_* tags;
 * no other host may carry a query string.
 */
final class SettingsLinksTest extends TestCase {

	private const ALLOWED_HOSTS = array( 'ivanlabs.com', 'openrouter.ai', 'platform.openai.com', 'openai.com' );

	private int $admin;

	protected function setUp(): void {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		$this->admin = (int) wp_insert_user( array( 'user_login' => 'gi_links_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	protected function tearDown(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_set_current_user( 0 );
		wp_delete_user( $this->admin );
	}

	private function render(): string {
		ob_start();
		( new SettingsPage( Plugin::instance() ) )->render();
		return (string) ob_get_clean();
	}

	public function test_settings_page_links_only_to_providers_and_docs(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'geo-sec-advanced', $html, 'page did not render' );
		preg_match_all( '/href="([^"]+)"/', $html, $m );
		$site = wp_parse_url( home_url(), PHP_URL_HOST );
		foreach ( $m[1] as $href ) {
			$href = html_entity_decode( $href );
			$host = wp_parse_url( $href, PHP_URL_HOST );
			if ( null === $host || $host === $site ) {
				continue; // Anchors and this site's own admin URLs.
			}
			$this->assertContains( $host, self::ALLOWED_HOSTS, "Unexpected external link: $href" );
			$this->assertOnlyIvanLabsCampaignTags( $href );
		}
		$this->assertStringNotContainsString( 'sponsored', $html );
		$this->assertStringNotContainsString( 'geo-sec-tools', $html );
		$this->assertStringContainsString( 'href="https://ivanlabs.com/wordpress/geo-inspector/?utm_source=geo-inspector&#038;utm_medium=plugin&#038;utm_campaign=settings-header"', $html );
		$this->assertStringContainsString( 'utm_campaign=settings-footer', $html );
	}

	/**
	 * Query strings are allowed only on ivanlabs.com and only as Role-Coster-style
	 * campaign tags: no referral codes, and no tags on any other host.
	 */
	private function assertOnlyIvanLabsCampaignTags( string $href ): void {
		$query = (string) wp_parse_url( $href, PHP_URL_QUERY );
		if ( '' === $query ) {
			return;
		}
		$this->assertSame( 'ivanlabs.com', wp_parse_url( $href, PHP_URL_HOST ), "Query string on a non-IvanLabs link: $href" );
		parse_str( $query, $args );
		$keys = array_keys( $args );
		sort( $keys );
		$this->assertSame( array( 'utm_campaign', 'utm_medium', 'utm_source' ), $keys, "Unexpected parameters: $href" );
		$this->assertSame( 'geo-inspector', $args['utm_source'] );
		$this->assertSame( 'plugin', $args['utm_medium'] );
	}

	public function test_plugins_screen_row_links_to_ivanlabs_like_role_coster(): void {
		$page = new SettingsPage( Plugin::instance() );
		$own  = $page->row_meta( array(), plugin_basename( GEO_INSPECTOR_FILE ) );
		$this->assertCount( 1, $own );
		$this->assertStringContainsString( 'href="https://ivanlabs.com/wordpress/?utm_source=geo-inspector&#038;utm_medium=plugin&#038;utm_campaign=plugins-screen"', $own[0] );
		$this->assertStringContainsString( 'More from IvanLabs', $own[0] );
		preg_match( '/href="([^"]+)"/', $own[0], $m );
		$this->assertOnlyIvanLabsCampaignTags( html_entity_decode( $m[1] ) );
		$this->assertSame( array( 'x' ), $page->row_meta( array( 'x' ), 'other-plugin/other-plugin.php' ), 'Other plugins\' rows are untouched.' );
	}

	public function test_plugin_header_matches_role_coster(): void {
		$data = get_file_data( GEO_INSPECTOR_FILE, array( 'author' => 'Author', 'author_uri' => 'Author URI', 'plugin_uri' => 'Plugin URI' ) );
		$this->assertSame( 'Ivan Popov', $data['author'] );
		$this->assertSame( 'https://ivanlabs.com/', $data['author_uri'] );
		$this->assertSame( 'https://ivanlabs.com/wordpress/geo-inspector/', $data['plugin_uri'] );
	}

	public function test_no_referral_machinery_remains(): void {
		$this->assertFalse( has_filter( 'geo_inspector_related_tool_links' ) );
		$this->assertArrayNotHasKey( 'show_referral_links', Settings::defaults() );
		$this->assertFalse( class_exists( 'GeoInspector\\Security\\ReferralUrl' ) );
		$this->assertFalse( class_exists( 'GeoInspector\\Admin\\RelatedTools' ) );
	}

	public function test_retired_setting_is_dropped_from_stored_options(): void {
		$saved = get_option( Settings::OPTION, null );
		update_option( Settings::OPTION, array_merge( Settings::defaults(), array( 'show_referral_links' => true ) ), false );
		$this->assertArrayNotHasKey( 'show_referral_links', ( new Settings() )->all() );
		null === $saved ? delete_option( Settings::OPTION ) : update_option( Settings::OPTION, $saved, false );
	}
}
