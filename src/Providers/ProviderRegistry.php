<?php
/**
 * Builds the configured provider. Never switches provider or model silently.
 * Provider links are plain links to each provider's own website.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Providers;

use GeoInspector\Security\CredentialStore;
use GeoInspector\Security\EndpointPolicy;
use GeoInspector\Storage\Settings;

defined( 'ABSPATH' ) || exit;

final class ProviderRegistry {

	public function __construct(
		private Settings $settings,
		private CredentialStore $credentials,
		private EndpointPolicy $endpoints,
	) {}

	public function current(): ProviderInterface {
		return $this->make( (string) $this->settings->get( 'provider' ) );
	}

	/**
	 * @param string|null $key_override Use this key instead of the stored one
	 *                                  (connection test of an unsaved key).
	 */
	public function make( string $id, ?string $key_override = null ): ProviderInterface {
		$key = fn( string $p ) => $key_override ?? $this->credentials->get( $p );
		return match ( $id ) {
			'openai'     => new OpenAI( $key( 'openai' ) ),
			'compatible' => new CompatibleProvider(
				$key( 'compatible' ),
				(string) $this->settings->get( 'compatible_base_url' ),
				(string) $this->settings->get( 'compatible_label' ),
				$this->endpoints
			),
			default      => new OpenRouter( $key( 'openrouter' ) ),
		};
	}

	/**
	 * Static provider directory for the settings screen.
	 *
	 * @return array<string,array{label:string,signup_url:string,keys_url:string,privacy_url:string}>
	 */
	public function directory(): array {
		return array(
			'openrouter' => array(
				'label'       => 'OpenRouter',
				'signup_url'  => 'https://openrouter.ai/',
				'keys_url'    => 'https://openrouter.ai/settings/keys',
				'privacy_url' => 'https://openrouter.ai/privacy',
			),
			'openai'     => array(
				'label'       => 'OpenAI',
				'signup_url'  => 'https://platform.openai.com/',
				'keys_url'    => 'https://platform.openai.com/api-keys',
				'privacy_url' => 'https://openai.com/policies/privacy-policy/',
			),
			'compatible' => array(
				'label'       => __( 'OpenAI-compatible endpoint', 'geo-inspector' ),
				'signup_url'  => '',
				'keys_url'    => '',
				'privacy_url' => '',
			),
		);
	}
}
