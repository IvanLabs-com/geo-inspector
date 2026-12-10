<?php
/**
 * OpenRouter: OpenAI-compatible API with per-request cost reporting.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Providers;

defined( 'ABSPATH' ) || exit;

final class OpenRouter extends ChatCompletionsProvider {

	public const MODELS_TRANSIENT = 'geo_inspector_openrouter_models_v2';

	public function id(): string {
		return 'openrouter';
	}

	public function label(): string {
		return 'OpenRouter';
	}

	protected function base_url(): string {
		return 'https://openrouter.ai/api/v1';
	}

	protected function extra_headers(): array {
		// App attribution header. HTTP-Referer is deliberately NOT sent: it
		// would disclose the site URL to the provider.
		return array( 'X-Title' => 'GEO Inspector' );
	}

	protected function extra_body( AuditRequest $request ): array {
		$extra = array( 'usage' => array( 'include' => true ) );
		$info  = self::model_info( $request->model );
		if ( $info && ! empty( $info['reasoning'] ) ) {
			// Reasoning tokens are billed as output and count against the output
			// limit. Low effort keeps cost down and avoids truncated audits;
			// exclude=true drops the reasoning text from the response.
			$extra['reasoning'] = array( 'effort' => 'low', 'exclude' => true ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- OpenRouter API field, not a WP_Query argument.
		}
		if ( 'json_schema' === $this->output_mode( $request->model ) ) {
			// Only route to upstream providers that honour response_format,
			// instead of silently receiving free-form text.
			$extra['provider'] = array( 'require_parameters' => true );
		}
		return $extra;
	}

	protected function reported_cost( array $usage ): ?float {
		return isset( $usage['cost'] ) && is_numeric( $usage['cost'] ) ? (float) $usage['cost'] : null;
	}

	protected function output_mode( string $model ): string {
		$info = self::model_info( $model );
		if ( null === $info ) {
			return 'json_schema'; // unknown: ask for it; require_parameters makes failure explicit
		}
		$params = $info['supported_parameters'] ?? array();
		if ( in_array( 'structured_outputs', $params, true ) ) {
			return 'json_schema';
		}
		return in_array( 'response_format', $params, true ) ? 'json_object' : 'none';
	}

	public function capabilities(): ProviderCapabilities {
		return new ProviderCapabilities( structured_output: true, reports_cost: true, lists_models: true );
	}

	public function test_connection(): array {
		if ( ! $this->api_key ) {
			return array( 'ok' => false, 'message' => __( 'No API key configured.', 'geo-inspector' ) );
		}
		try {
			$data = $this->request( 'GET', '/key', null, 20 );
			$d    = $data['data'] ?? array();
			return array(
				'ok'      => true,
				'message' => __( 'Connected. The key was accepted.', 'geo-inspector' ),
				'details' => array(
					'limit'           => $d['limit'] ?? null,
					'limit_remaining' => $d['limit_remaining'] ?? null,
					'usage'           => $d['usage'] ?? null,
					'is_free_tier'    => $d['is_free_tier'] ?? null,
				),
			);
		} catch ( ProviderError $e ) {
			return array( 'ok' => false, 'message' => wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
		}
	}

	/**
	 * Public model catalogue (no auth, no article data). Cached for 12h.
	 *
	 * @return array<string,array<string,mixed>> id => {name, context_length, pricing, supported_parameters}
	 */
	public static function models( bool $refresh = false ): array {
		$cached = get_transient( self::MODELS_TRANSIENT );
		if ( ! $refresh && is_array( $cached ) ) {
			return $cached;
		}
		$res = wp_remote_get(
			'https://openrouter.ai/api/v1/models',
			array( 'timeout' => 20, 'redirection' => 0, 'user-agent' => 'GEO-Inspector/' . GEO_INSPECTOR_VERSION, 'limit_response_size' => 8 * 1024 * 1024 )
		);
		if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return is_array( $cached ) ? $cached : array();
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		$out  = array();
		foreach ( (array) ( $data['data'] ?? array() ) as $m ) {
			if ( empty( $m['id'] ) ) {
				continue;
			}
			$params                  = array_values( (array) ( $m['supported_parameters'] ?? array() ) );
			$out[ (string) $m['id'] ] = array(
				'name'                 => (string) ( $m['name'] ?? $m['id'] ),
				'context_length'       => (int) ( $m['context_length'] ?? 0 ),
				'created'              => (int) ( $m['created'] ?? 0 ),
				'open_weight'          => ! empty( $m['is_open_weight'] ),
				'reasoning'            => in_array( 'reasoning', $params, true ) || ! empty( $m['reasoning'] ),
				'reasoning_mandatory'  => ! empty( $m['reasoning']['mandatory'] ),
				'text_only_output'     => array( 'text' ) === array_values( (array) ( $m['architecture']['output_modalities'] ?? array( 'text' ) ) ),
				'expires'              => isset( $m['expiration_date'] ) && $m['expiration_date'] ? (string) $m['expiration_date'] : null,
				'pricing'              => array(
					'prompt'     => $m['pricing']['prompt'] ?? null,
					'completion' => $m['pricing']['completion'] ?? null,
				),
				'supported_parameters' => $params,
			);
		}
		if ( $out ) {
			set_transient( self::MODELS_TRANSIENT, $out, 12 * HOUR_IN_SECONDS );
		}
		return $out;
	}

	/** @return array<string,mixed>|null */
	public static function model_info( string $model ): ?array {
		$cached = get_transient( self::MODELS_TRANSIENT );
		return is_array( $cached ) ? ( $cached[ $model ] ?? null ) : null;
	}
}
