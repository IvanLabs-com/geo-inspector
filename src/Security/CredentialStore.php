<?php
/**
 * API key storage.
 *
 * Order of precedence per provider:
 *   1. PHP constant in wp-config.php, e.g. GEO_INSPECTOR_OPENROUTER_KEY
 *   2. Environment variable of the same name
 *   3. Database option, encrypted with libsodium using a key derived from
 *      wp-config secrets (GEO_INSPECTOR_ENCRYPTION_KEY, or AUTH_KEY+SECURE_AUTH_KEY),
 *      so a database dump alone does not reveal the API key.
 *
 * Keys are never returned to the browser; only a masked hint is.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Security;

defined( 'ABSPATH' ) || exit;

final class CredentialStore {

	public const OPTION    = 'geo_inspector_secrets';
	public const PROVIDERS = array( 'openrouter', 'openai', 'compatible' );

	private function constant_name( string $provider ): string {
		return 'GEO_INSPECTOR_' . strtoupper( $provider ) . '_KEY';
	}

	/** @return 'constant'|'env'|'database'|'none' */
	public function source( string $provider ): string {
		$name = $this->constant_name( $provider );
		if ( defined( $name ) && '' !== (string) constant( $name ) ) {
			return 'constant';
		}
		if ( '' !== (string) getenv( $name ) ) {
			return 'env';
		}
		$stored = get_option( self::OPTION, array() );
		return ( is_array( $stored ) && ! empty( $stored[ $provider ] ) ) ? 'database' : 'none';
	}

	public function get( string $provider ): ?string {
		$name = $this->constant_name( $provider );
		if ( defined( $name ) && '' !== (string) constant( $name ) ) {
			return (string) constant( $name );
		}
		$env = getenv( $name );
		if ( is_string( $env ) && '' !== $env ) {
			return $env;
		}
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) || empty( $stored[ $provider ] ) ) {
			return null;
		}
		return $this->decrypt( (string) $stored[ $provider ] );
	}

	/** True when a DB-stored key exists but can no longer be decrypted (salts rotated). */
	public function is_undecryptable( string $provider ): bool {
		return 'database' === $this->source( $provider ) && null === $this->get( $provider );
	}

	public function can_store_in_database(): bool {
		return null !== $this->encryption_key() && function_exists( 'sodium_crypto_secretbox' );
	}

	/**
	 * @return true|\WP_Error
	 */
	public function set( string $provider, string $secret ): bool|\WP_Error {
		if ( ! in_array( $provider, self::PROVIDERS, true ) ) {
			return new \WP_Error( 'geo_inspector_bad_provider', __( 'Unknown provider.', 'geo-inspector' ) );
		}
		$secret = self::clean( $secret );
		if ( ! self::plausible( $secret ) ) {
			return new \WP_Error( 'geo_inspector_bad_key', __( 'The API key format looks invalid.', 'geo-inspector' ) );
		}
		$key = $this->encryption_key();
		if ( null === $key || ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return new \WP_Error(
				'geo_inspector_no_encryption',
				__( 'Cannot store the key securely: wp-config.php has no unique AUTH_KEY/SECURE_AUTH_KEY and no GEO_INSPECTOR_ENCRYPTION_KEY. Define the key as a constant instead.', 'geo-inspector' )
			);
		}
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = 'v1:' . base64_encode( $nonce . sodium_crypto_secretbox( $secret, $nonce, $key ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		sodium_memzero( $key );

		$stored              = get_option( self::OPTION, array() );
		$stored              = is_array( $stored ) ? $stored : array();
		$stored[ $provider ] = $cipher;
		update_option( self::OPTION, $stored, false );
		return true;
	}

	/**
	 * Strip what copy-paste drags along: whitespace, NBSP, zero-width chars,
	 * BOM and surrounding quotes. A pasted key with an invisible trailing
	 * character is otherwise rejected by the provider for no visible reason.
	 */
	public static function clean( string $secret ): string {
		$secret = (string) preg_replace( '/^[\s\x{00A0}\x{200B}-\x{200D}\x{2060}\x{FEFF}"\']+|[\s\x{00A0}\x{200B}-\x{200D}\x{2060}\x{FEFF}"\']+$/u', '', $secret );
		return $secret;
	}

	public static function plausible( string $secret ): bool {
		return '' !== $secret && strlen( $secret ) <= 512 && (bool) preg_match( '/^[\x21-\x7e]+$/', $secret );
	}

	/** Non-blocking hint when a key doesn't look like the provider's format. */
	public static function shape_warning( string $provider, string $secret ): ?string {
		if ( 'openrouter' === $provider && ! str_starts_with( $secret, 'sk-or-' ) ) {
			return __( 'This does not look like an OpenRouter key (they start with "sk-or-"). It was saved anyway; use “Test connection” to check.', 'geo-inspector' );
		}
		if ( 'openai' === $provider && ! str_starts_with( $secret, 'sk-' ) ) {
			return __( 'This does not look like an OpenAI key (they start with "sk-"). It was saved anyway; use “Test connection” to check.', 'geo-inspector' );
		}
		return null;
	}

	public function delete( string $provider ): void {
		$stored = get_option( self::OPTION, array() );
		if ( is_array( $stored ) && isset( $stored[ $provider ] ) ) {
			unset( $stored[ $provider ] );
			update_option( self::OPTION, $stored, false );
		}
	}

	/** Masked hint for the UI, e.g. "sk-or-…a1b2". Never the full key. */
	public function hint( string $provider ): string {
		$key = $this->get( $provider );
		if ( null === $key ) {
			return '';
		}
		$len = strlen( $key );
		if ( $len < 12 ) {
			return str_repeat( '•', 6 );
		}
		$prefix = preg_match( '/^([a-z]{2,6}-(?:[a-z]{2,5}-)?)/i', $key, $m ) ? $m[1] : '';
		return $prefix . '…' . substr( $key, -4 );
	}

	private function encryption_key(): ?string {
		$material = null;
		if ( defined( 'GEO_INSPECTOR_ENCRYPTION_KEY' ) && strlen( (string) GEO_INSPECTOR_ENCRYPTION_KEY ) >= 32 ) {
			$material = (string) GEO_INSPECTOR_ENCRYPTION_KEY;
		} elseif ( defined( 'AUTH_KEY' ) && defined( 'SECURE_AUTH_KEY' ) ) {
			$placeholder = 'put your unique phrase here';
			if ( AUTH_KEY !== $placeholder && SECURE_AUTH_KEY !== $placeholder && strlen( AUTH_KEY . SECURE_AUTH_KEY ) >= 64 ) {
				$material = AUTH_KEY . SECURE_AUTH_KEY;
			}
		}
		if ( null === $material ) {
			return null;
		}
		return hash_hkdf( 'sha256', $material, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'geo-inspector-credentials-v1' );
	}

	private function decrypt( string $cipher ): ?string {
		if ( ! str_starts_with( $cipher, 'v1:' ) || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return null;
		}
		$key = $this->encryption_key();
		if ( null === $key ) {
			return null;
		}
		$raw = base64_decode( substr( $cipher, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$plain = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			$key
		);
		sodium_memzero( $key );
		return false === $plain ? null : $plain;
	}
}
