<?php
/**
 * Non-secret plugin settings (non-autoloaded option).
 *
 * @package GeoInspector
 */

namespace GeoInspector\Storage;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const OPTION = 'geo_inspector_settings';

	/** @var array<string,mixed>|null */
	private ?array $cache = null;

	/** @return array<string,mixed> */
	public static function defaults(): array {
		return array(
			'provider'               => 'openrouter',
			'model'                  => '',
			'model_tier'             => '',
			'compatible_base_url'    => '',
			'compatible_label'       => '',
			'max_output_tokens'      => 4000,
			'max_input_chars'        => 60000,
			'timeout'                => 90,
			'retention_days'         => 90,
			'daily_user_limit'       => 20,
			'llm_capability'         => 'edit_others_posts',
			'allow_repair'           => false,
			'price_input_per_mtok'   => '',
			'price_output_per_mtok'  => '',
			'allow_local_endpoints'  => false,
			'local_endpoint_allowlist' => '',
			'delete_data_on_uninstall' => false,
		);
	}

	/** @return array<string,mixed> */
	public function all(): array {
		if ( null === $this->cache ) {
			$stored      = get_option( self::OPTION, array() );
			// Known keys only, so retired settings (e.g. show_referral_links) drop out on the next save.
			$this->cache = array_intersect_key( array_merge( self::defaults(), is_array( $stored ) ? $stored : array() ), self::defaults() );
		}
		return $this->cache;
	}

	/** Forget cached values (e.g. after the option was changed elsewhere). */
	public function flush(): void {
		$this->cache = null;
	}

	public function get( string $key ): mixed {
		return $this->all()[ $key ] ?? null;
	}

	/**
	 * Sanitize and persist. Unknown keys are dropped.
	 *
	 * @param array<string,mixed> $input Raw input.
	 * @return array<string,mixed> Saved settings.
	 */
	public function save( array $input ): array {
		$d   = self::defaults();
		$out = $this->all();

		if ( isset( $input['provider'] ) && in_array( $input['provider'], array( 'openrouter', 'openai', 'compatible' ), true ) ) {
			$out['provider'] = $input['provider'];
		}
		if ( isset( $input['model'] ) ) {
			// Model IDs look like "vendor/model-name:variant" or OpenRouter aliases
			// "~vendor/model-latest". Reject (don't silently rewrite) anything else:
			// a stripped character would mean a different model.
			$model = trim( (string) $input['model'] );
			if ( '' === $model || ( strlen( $model ) <= 191 && preg_match( '/^[A-Za-z0-9._:\/@+~-]+$/', $model ) ) ) {
				$out['model'] = $model;
			}
		}
		if ( isset( $input['model_tier'] ) && in_array( $input['model_tier'], array( '', 'lite', 'balanced', 'pro', 'custom' ), true ) ) {
			$out['model_tier'] = $input['model_tier'];
		}
		if ( isset( $input['compatible_base_url'] ) ) {
			$url                        = trim( (string) $input['compatible_base_url'] );
			$out['compatible_base_url'] = '' === $url ? '' : esc_url_raw( untrailingslashit( $url ), array( 'https', 'http' ) );
		}
		if ( isset( $input['compatible_label'] ) ) {
			$out['compatible_label'] = sanitize_text_field( (string) $input['compatible_label'] );
		}
		$ints = array(
			'max_output_tokens' => array( 500, 32000 ),
			'max_input_chars'   => array( 2000, 400000 ),
			'timeout'           => array( 10, 300 ),
			'retention_days'    => array( 1, 3650 ),
			'daily_user_limit'  => array( 0, 1000 ),
		);
		foreach ( $ints as $key => [ $min, $max ] ) {
			if ( isset( $input[ $key ] ) ) {
				$out[ $key ] = max( $min, min( $max, (int) $input[ $key ] ) );
			}
		}
		if ( isset( $input['llm_capability'] ) && in_array( $input['llm_capability'], array( 'manage_options', 'edit_others_posts', 'publish_posts', 'edit_posts' ), true ) ) {
			$out['llm_capability'] = $input['llm_capability'];
		}
		foreach ( array( 'price_input_per_mtok', 'price_output_per_mtok' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$v           = trim( (string) $input[ $key ] );
				$out[ $key ] = ( '' === $v || ! is_numeric( $v ) || (float) $v < 0 ) ? '' : (string) (float) $v;
			}
		}
		foreach ( array( 'allow_repair', 'allow_local_endpoints', 'delete_data_on_uninstall' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$out[ $key ] = (bool) $input[ $key ];
			}
		}
		if ( isset( $input['local_endpoint_allowlist'] ) ) {
			$lines = preg_split( '/\R/', (string) $input['local_endpoint_allowlist'] );
			$clean = array();
			foreach ( $lines as $line ) {
				$line = strtolower( trim( $line ) );
				// host:port only, e.g. "localhost:11434" or "10.0.0.5:8080".
				if ( preg_match( '/^[a-z0-9.\-]+:\d{1,5}$/', $line ) || preg_match( '/^\[[0-9a-f:]+\]:\d{1,5}$/', $line ) ) {
					$clean[] = $line;
				}
			}
			$out['local_endpoint_allowlist'] = implode( "\n", array_unique( $clean ) );
		}

		$out = array_intersect_key( $out, $d );
		update_option( self::OPTION, $out, false );
		$this->cache = null;
		return $this->all();
	}

	/** @return string[] host:port entries */
	public function local_allowlist(): array {
		if ( ! $this->get( 'allow_local_endpoints' ) ) {
			return array();
		}
		return array_values( array_filter( explode( "\n", (string) $this->get( 'local_endpoint_allowlist' ) ) ) );
	}
}
