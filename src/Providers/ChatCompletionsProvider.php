<?php
/**
 * Shared implementation for OpenAI-style /chat/completions APIs.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Providers;

defined( 'ABSPATH' ) || exit;

abstract class ChatCompletionsProvider implements ProviderInterface {

	public const MAX_RESPONSE_BYTES = 2 * 1024 * 1024;

	public function __construct( protected ?string $api_key ) {}

	abstract protected function base_url(): string;

	/** Extra request body fields (provider-specific). */
	protected function extra_body( AuditRequest $request ): array {
		return array();
	}

	/** Name of the max-output-tokens field this API expects. */
	protected function max_tokens_field(): string {
		return 'max_tokens';
	}

	protected function extra_headers(): array {
		return array();
	}

	/** Wrap the HTTP call (e.g. to pin DNS). */
	protected function send( callable $fn ): mixed {
		return $fn();
	}

	public function destination_host(): string {
		return (string) wp_parse_url( $this->base_url(), PHP_URL_HOST );
	}

	/** Structured-output mode for a model: json_schema | json_object | none. */
	protected function output_mode( string $model ): string {
		return 'json_schema';
	}

	public function analyze( AuditRequest $request ): AuditResponse {
		if ( null === $this->api_key || '' === $this->api_key ) {
			throw new ProviderError( 'not_configured', esc_html__( 'No API key configured for this provider.', 'geo-inspector' ) );
		}
		if ( '' === $request->model ) {
			throw new ProviderError( 'not_configured', esc_html__( 'No model selected. Choose a model in Settings → GEO Inspector.', 'geo-inspector' ) );
		}

		$mode = $this->output_mode( $request->model );
		$body = array(
			'model'                    => $request->model,
			'messages'                 => $request->messages,
			$this->max_tokens_field()  => $request->max_output_tokens,
		);
		if ( 'json_schema' === $mode ) {
			$body['response_format'] = array(
				'type'        => 'json_schema',
				'json_schema' => array(
					'name'   => 'geo_inspector_audit',
					'strict' => true,
					'schema' => self::provider_schema( $request->schema ),
				),
			);
		} elseif ( 'json_object' === $mode ) {
			$body['response_format'] = array( 'type' => 'json_object' );
		}
		$body = array_merge( $body, $this->extra_body( $request ) );

		$data = $this->request( 'POST', '/chat/completions', $body, $request->timeout );

		$choice  = $data['choices'][0] ?? null;
		$content = $choice['message']['content'] ?? null;
		$finish  = isset( $choice['finish_reason'] ) ? (string) $choice['finish_reason'] : null;
		$usage   = is_array( $data['usage'] ?? null ) ? $data['usage'] : array();

		$response = new AuditResponse(
			content: is_string( $content ) ? $content : '',
			model: (string) ( $data['model'] ?? $request->model ),
			finish_reason: $finish,
			request_id: isset( $data['id'] ) ? substr( (string) $data['id'], 0, 191 ) : null,
			input_tokens: isset( $usage['prompt_tokens'] ) ? (int) $usage['prompt_tokens'] : null,
			output_tokens: isset( $usage['completion_tokens'] ) ? (int) $usage['completion_tokens'] : null,
			cost: $this->reported_cost( $usage ),
			cost_currency: null === $this->reported_cost( $usage ) ? null : 'USD',
			structured: 'json_schema' === $mode,
		);

		if ( 'length' === $finish ) {
			throw new AuditResponseError( 'invalid_output', esc_html__( 'The model hit the output token limit and the response was truncated. Increase “Max output tokens” or use a model with a larger output limit.', 'geo-inspector' ), $response ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is data for REST/CLI, never echoed as HTML; the UI renders it with textContent.
		}
		if ( 'content_filter' === $finish || '' === $response->content ) {
			throw new AuditResponseError( 'invalid_output', esc_html__( 'The model returned no usable content.', 'geo-inspector' ), $response ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is data for REST/CLI, never echoed as HTML; the UI renders it with textContent.
		}
		return $response;
	}

	/** Cost only when the provider actually reported it. Never assume zero. */
	protected function reported_cost( array $usage ): ?float {
		return null;
	}

	/**
	 * Translate our 2020-12 schema into the subset strict structured-output APIs
	 * accept: drop $schema and validation keywords some providers reject. The
	 * full schema is still enforced server-side by SchemaValidator.
	 */
	public static function provider_schema( array $schema ): array {
		unset( $schema['$schema'] );
		$strip = array( 'maxLength', 'maxItems', 'minimum', 'maximum' );
		$walk  = static function ( $node ) use ( &$walk, $strip ) {
			if ( ! is_array( $node ) ) {
				return $node;
			}
			foreach ( $strip as $k ) {
				unset( $node[ $k ] );
			}
			foreach ( $node as $k => $v ) {
				$node[ $k ] = $walk( $v );
			}
			return $node;
		};
		return $walk( $schema );
	}

	/**
	 * @return array<string,mixed> Decoded JSON body.
	 * @throws ProviderError
	 */
	protected function request( string $method, string $path, ?array $body, int $timeout ): array {
		$args = array(
			'method'              => $method,
			'timeout'             => $timeout,
			'redirection'         => 0, // never forward credentials to another host
			'limit_response_size' => self::MAX_RESPONSE_BYTES,
			'user-agent'          => 'GEO-Inspector/' . GEO_INSPECTOR_VERSION, // default WP UA would disclose the site URL
			'headers'             => array_merge(
				array(
					'Authorization' => 'Bearer ' . $this->api_key,
					'Accept'        => 'application/json',
				),
				null === $body ? array() : array( 'Content-Type' => 'application/json' ),
				$this->extra_headers()
			),
			'sslverify'           => true,
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}

		$url = $this->base_url() . $path;
		$res = $this->send( static fn() => wp_remote_request( $url, $args ) );

		if ( is_wp_error( $res ) ) {
			$msg = $res->get_error_message();
			// cURL 6/7: DNS / connect failure → request never left, safe to retry.
			if ( preg_match( '/cURL error (6|7)\b|resolve host|Failed to connect/i', $msg ) ) {
				throw new ProviderError( 'network', esc_html__( 'Could not connect to the provider.', 'geo-inspector' ), retryable: true );
			}
			if ( preg_match( '/cURL error 28\b|timed out/i', $msg ) ) {
				throw new ProviderError( 'timeout', esc_html__( 'The provider did not respond in time. The request may still have been processed and billed.', 'geo-inspector' ), billing_ambiguous: true );
			}
			throw new ProviderError( 'network', esc_html__( 'Network error while contacting the provider.', 'geo-inspector' ), billing_ambiguous: true );
		}

		$status = (int) wp_remote_retrieve_response_code( $res );
		$raw    = (string) wp_remote_retrieve_body( $res );
		$data   = json_decode( $raw, true );

		if ( $status >= 300 && $status < 400 ) {
			throw new ProviderError( 'invalid_request', esc_html__( 'The endpoint answered with a redirect, which is not followed for security reasons. Use the final URL.', 'geo-inspector' ), http_status: $status ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is data for REST/CLI, never echoed as HTML; the UI renders it with textContent.
		}
		if ( $status >= 400 || ! is_array( $data ) ) {
			throw $this->map_error( $status, is_array( $data ) ? $data : array(), $res ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is data for REST/CLI, never echoed as HTML; the UI renders it with textContent.
		}
		if ( isset( $data['error'] ) && empty( $data['choices'] ) && 'POST' === $method ) {
			// Some gateways return 200 with an error body.
			throw $this->map_error( (int) ( $data['error']['code'] ?? 502 ), $data, $res ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is data for REST/CLI, never echoed as HTML; the UI renders it with textContent.
		}
		return $data;
	}

	protected function map_error( int $status, array $data, $res ): ProviderError {
		$detail = '';
		if ( isset( $data['error']['message'] ) && is_string( $data['error']['message'] ) ) {
			$detail = ' ' . wp_strip_all_tags( mb_substr( $data['error']['message'], 0, 300 ) );
		}
		$retry_after = (int) wp_remote_retrieve_header( $res, 'retry-after' );

		return match ( true ) {
			401 === $status, 403 === $status => new ProviderError( 'auth', __( 'The provider rejected the API key (unauthorized or forbidden).', 'geo-inspector' ) . $detail, http_status: $status ),
			402 === $status => new ProviderError( 'insufficient_credits', __( 'The provider account has insufficient credits or quota.', 'geo-inspector' ) . $detail, http_status: $status ),
			429 === $status => new ProviderError( 'rate_limited', __( 'Rate limited by the provider.', 'geo-inspector' ) . $detail, retryable: true, retry_after: $retry_after ?: null, http_status: $status ),
			413 === $status, ( 400 === $status && (bool) preg_match( '/context|too long|maximum.*tokens|token limit/i', $detail ) ) => new ProviderError( 'context_limit', __( 'The article is too long for this model\'s context window.', 'geo-inspector' ) . $detail, http_status: $status ),
			$status >= 400 && $status < 500 => new ProviderError( 'invalid_request', __( 'The provider rejected the request.', 'geo-inspector' ) . $detail, http_status: $status ),
			502 === $status, 503 === $status => new ProviderError( 'provider_unavailable', __( 'The provider is temporarily unavailable.', 'geo-inspector' ) . $detail, retryable: true, retry_after: $retry_after ?: null, http_status: $status ),
			default => new ProviderError( 'provider_unavailable', __( 'Unexpected response from the provider.', 'geo-inspector' ) . $detail, billing_ambiguous: true, http_status: $status ),
		};
	}

	/** @return string[] Model IDs reported by GET /models (authenticated). */
	public function list_models(): array {
		if ( ! $this->api_key ) {
			return array();
		}
		try {
			$data = $this->request( 'GET', '/models', null, 20 );
		} catch ( ProviderError $e ) {
			return array();
		}
		$ids = array();
		foreach ( (array) ( $data['data'] ?? array() ) as $m ) {
			if ( isset( $m['id'] ) && is_string( $m['id'] ) ) {
				$ids[] = $m['id'];
			}
		}
		sort( $ids );
		return $ids;
	}

	public function test_connection(): array {
		if ( ! $this->api_key ) {
			return array( 'ok' => false, 'message' => __( 'No API key configured.', 'geo-inspector' ) );
		}
		try {
			$data = $this->request( 'GET', '/models', null, 20 );
			return array(
				'ok'      => true,
				'message' => __( 'Connected. The key was accepted.', 'geo-inspector' ),
				'details' => array( 'models_listed' => isset( $data['data'] ) && is_array( $data['data'] ) ? count( $data['data'] ) : null ),
			);
		} catch ( ProviderError $e ) {
			return array( 'ok' => false, 'message' => wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
		}
	}
}
