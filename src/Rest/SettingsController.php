<?php
/**
 * Administrator-only provider endpoints. API keys are never returned.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Rest;

use GeoInspector\Plugin;
use GeoInspector\Providers\ModelCatalog;
use GeoInspector\Security\CredentialStore;

defined( 'ABSPATH' ) || exit;

final class SettingsController {

	public function __construct( private Plugin $plugin ) {}

	public function register_routes(): void {
		$admin = static fn() => current_user_can( 'manage_options' );

		register_rest_route(
			AuditController::NS,
			'/providers/test',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'test' ),
				'permission_callback' => $admin,
				'args'                => array(
					'provider' => array( 'type' => 'string', 'enum' => array( 'openrouter', 'openai', 'compatible' ) ),
					// Unsaved key typed in the form: used for this one test only,
					// never stored, logged or returned.
					'key'      => array( 'type' => 'string', 'maxLength' => 600 ),
				),
			)
		);

		register_rest_route(
			AuditController::NS,
			'/providers/models',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'models' ),
				'permission_callback' => $admin,
				'args'                => array(
					'provider' => array( 'type' => 'string', 'enum' => array( 'openrouter', 'openai', 'compatible' ), 'required' => true ),
					'refresh'  => array( 'type' => 'boolean', 'default' => false ),
				),
			)
		);
	}

	public function test( \WP_REST_Request $request ): \WP_REST_Response {
		$id    = (string) ( $request['provider'] ?? $this->plugin->settings->get( 'provider' ) );
		$typed = isset( $request['key'] ) ? CredentialStore::clean( (string) $request['key'] ) : '';

		if ( '' !== $typed ) {
			if ( ! CredentialStore::plausible( $typed ) ) {
				return new \WP_REST_Response( array( 'ok' => false, 'tested' => 'entered', 'message' => __( 'The key you entered contains invalid characters.', 'geo-inspector' ) ), 200 );
			}
			$result           = $this->plugin->providers->make( $id, $typed )->test_connection();
			$result['tested'] = 'entered';
			$result['hint']   = self::mask( $typed );
			$warn             = CredentialStore::shape_warning( $id, $typed );
			if ( $warn && ! $result['ok'] ) {
				$result['message'] .= ' ' . $warn;
			}
			return new \WP_REST_Response( $result, 200 );
		}

		$result           = $this->plugin->providers->make( $id )->test_connection();
		$result['tested'] = 'saved';
		$result['hint']   = $this->plugin->credentials->hint( $id );
		return new \WP_REST_Response( $result, 200 );
	}

	private static function mask( string $key ): string {
		return strlen( $key ) < 12 ? '••••••' : substr( $key, 0, 6 ) . '…' . substr( $key, -4 );
	}

	public function models( \WP_REST_Request $request ): \WP_REST_Response {
		$id       = (string) $request['provider'];
		$provider = $this->plugin->providers->make( $id );
		$models   = $this->plugin->catalog->models( $provider, (bool) $request['refresh'] );
		return new \WP_REST_Response(
			array(
				'provider' => $id,
				'typical'  => array(
					'input_tokens'  => ModelCatalog::TYPICAL_INPUT_TOKENS,
					'output_tokens' => ModelCatalog::TYPICAL_OUTPUT_TOKENS,
				),
				'tiers'    => 'compatible' === $id ? array() : $this->plugin->catalog->tiers( $models, $id ),
				'models'   => $models,
			),
			200
		);
	}
}
