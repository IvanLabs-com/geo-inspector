<?php
namespace GeoInspector\Tests\Unit;

use GeoInspector\Analysis\SchemaValidator;
use GeoInspector\Providers\ChatCompletionsProvider;
use GeoInspector\Security\CredentialStore;
use PHPUnit\Framework\TestCase;

final class ProviderSchemaTest extends TestCase {

	public function test_provider_schema_strips_unsupported_keywords_but_keeps_structure(): void {
		$full = SchemaValidator::from_file( GEO_INSPECTOR_DIR . 'resources/schemas/audit-v1.json' )->schema_array();
		$p    = ChatCompletionsProvider::provider_schema( $full );
		$json = (string) wp_json_encode( $p );
		$this->assertArrayNotHasKey( '$schema', $p );
		$this->assertStringNotContainsString( 'maxLength', $json );
		$this->assertStringNotContainsString( 'maximum', $json );
		$this->assertSame( false, $p['additionalProperties'] );
		$this->assertSame( array( 'integer', 'null' ), $p['$defs']['category']['properties']['score']['type'] );
	}

	public function test_credentials_encrypt_roundtrip_and_never_plaintext_in_db(): void {
		$saved = get_option( CredentialStore::OPTION, null );
		$store = new CredentialStore();
		$store->delete( 'openai' );
		$this->assertTrue( $store->set( 'openai', 'sk-test-ROUNDTRIP-1234567890' ) );
		$raw = get_option( CredentialStore::OPTION );
		$this->assertStringNotContainsString( 'ROUNDTRIP', (string) wp_json_encode( $raw ) );
		$this->assertSame( 'sk-test-ROUNDTRIP-1234567890', $store->get( 'openai' ) );
		$this->assertSame( 'sk-test-…7890', $store->hint( 'openai' ) );
		$this->assertInstanceOf( \WP_Error::class, $store->set( 'openai', "has space" ) );
		$store->delete( 'openai' );
		$this->assertNull( $store->get( 'openai' ) );
		null === $saved ? delete_option( CredentialStore::OPTION ) : update_option( CredentialStore::OPTION, $saved, false );
	}

	public function test_pasted_key_cleanup(): void {
		$k = 'sk-or-v1-' . str_repeat( 'f', 64 );
		$this->assertSame( $k, CredentialStore::clean( "  \u{FEFF}\"{$k}\"\u{200B}\n" ) );
		$this->assertFalse( CredentialStore::plausible( "sk-or-v1-abc def" ) );
		$this->assertFalse( CredentialStore::plausible( "sk-or-v1-\u{00E9}" ) );
		$this->assertNull( CredentialStore::shape_warning( 'openrouter', $k ) );
		$this->assertNotNull( CredentialStore::shape_warning( 'openrouter', 'sk-proj-abc' ) );
	}
}
