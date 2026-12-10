<?php
/**
 * Administrator-configured OpenAI-compatible endpoint (vLLM, LiteLLM, Ollama, etc.).
 * Every request is validated by EndpointPolicy and pinned to the validated IP.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Providers;

use GeoInspector\Security\EndpointPolicy;

defined( 'ABSPATH' ) || exit;

final class CompatibleProvider extends ChatCompletionsProvider {

	public function __construct( ?string $api_key, private string $url, private string $label_text, private EndpointPolicy $policy ) {
		parent::__construct( $api_key );
	}

	public function id(): string {
		return 'compatible';
	}

	public function label(): string {
		return '' !== $this->label_text ? $this->label_text : __( 'OpenAI-compatible endpoint', 'geo-inspector' );
	}

	protected function base_url(): string {
		return $this->url;
	}

	protected function send( callable $fn ): mixed {
		if ( '' === $this->url ) {
			throw new ProviderError( 'not_configured', esc_html__( 'No endpoint URL configured.', 'geo-inspector' ) );
		}
		if ( ! function_exists( 'curl_init' ) ) {
			throw new ProviderError( 'endpoint_blocked', esc_html__( 'Custom endpoints require the PHP cURL extension (needed to pin the validated IP address).', 'geo-inspector' ) );
		}
		$target = $this->policy->validate( $this->url );
		if ( is_wp_error( $target ) ) {
			throw new ProviderError( 'endpoint_blocked', esc_html( $target->get_error_message() ) );
		}
		return EndpointPolicy::with_pinned_ip( $target, $fn );
	}

	public function capabilities(): ProviderCapabilities {
		return new ProviderCapabilities( structured_output: true, reports_cost: false, lists_models: true );
	}
}
