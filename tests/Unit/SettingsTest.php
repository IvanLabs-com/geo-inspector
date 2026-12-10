<?php
namespace GeoInspector\Tests\Unit;

use GeoInspector\Storage\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase {
	private $saved;

	protected function setUp(): void {
		$this->saved = get_option( Settings::OPTION, null );
	}

	protected function tearDown(): void {
		null === $this->saved ? delete_option( Settings::OPTION ) : update_option( Settings::OPTION, $this->saved, false );
	}

	public function test_model_ids_kept_verbatim_or_rejected(): void {
		$s = new Settings();
		$this->assertSame( '~anthropic/claude-sonnet-latest', $s->save( array( 'model' => '~anthropic/claude-sonnet-latest' ) )['model'] );
		$this->assertSame( 'openai/gpt-x:free', $s->save( array( 'model' => 'openai/gpt-x:free' ) )['model'] );
		// Invalid input leaves the previous model untouched instead of a mangled ID.
		$this->assertSame( 'openai/gpt-x:free', $s->save( array( 'model' => 'evil"><script>' ) )['model'] );
	}

	public function test_numeric_bounds_and_allowlist(): void {
		$s   = new Settings();
		$out = $s->save( array( 'timeout' => 99999, 'daily_user_limit' => -5, 'local_endpoint_allowlist' => "localhost:11434\nbad entry\nhttp://x:1\n10.0.0.5:8080" ) );
		$this->assertSame( 300, $out['timeout'] );
		$this->assertSame( 0, $out['daily_user_limit'] );
		$this->assertSame( "localhost:11434\n10.0.0.5:8080", $out['local_endpoint_allowlist'] );
	}
}
