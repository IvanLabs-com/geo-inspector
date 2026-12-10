<?php
/**
 * /geo-inspector/v1 audit endpoints. Cookie auth + REST nonce (core handles
 * the nonce); every route checks edit_post on the audited post.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Rest;

use GeoInspector\Plugin;

defined( 'ABSPATH' ) || exit;

final class AuditController {

	public const NS = 'geo-inspector/v1';

	public function __construct( private Plugin $plugin ) {}

	public function register_routes(): void {
		$post_id = array(
			'id' => array(
				'type'              => 'integer',
				'required'          => true,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
			),
		);

		register_rest_route(
			self::NS,
			'/posts/(?P<id>\d+)/audits',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_edit_post' ),
					'args'                => $post_id + array(
						'mode'    => array( 'type' => 'string', 'enum' => array( 'local', 'full' ), 'default' => 'local' ),
						'force'   => array( 'type' => 'boolean', 'default' => false ),
						'consent' => array( 'type' => 'boolean', 'default' => false ),
					),
				),
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_edit_post' ),
					'args'                => $post_id,
				),
			)
		);

		register_rest_route(
			self::NS,
			'/posts/(?P<id>\d+)/preview',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => array( $this, 'can_edit_post' ),
				'args'                => $post_id,
			)
		);

		register_rest_route(
			self::NS,
			'/audits/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_access_audit' ),
					'args'                => $post_id,
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'destroy' ),
					'permission_callback' => array( $this, 'can_access_audit' ),
					'args'                => $post_id,
				),
			)
		);

		register_rest_route(
			self::NS,
			'/audits/(?P<id>\d+)/cancel',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'cancel' ),
				'permission_callback' => array( $this, 'can_access_audit' ),
				'args'                => $post_id,
			)
		);
	}

	public function can_edit_post( \WP_REST_Request $request ): bool|\WP_Error {
		$post = get_post( (int) $request['id'] );
		if ( ! $post || ! $this->supported_type( $post ) ) {
			return new \WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'geo-inspector' ), array( 'status' => 404 ) );
		}
		return current_user_can( 'edit_post', $post->ID );
	}

	public function can_access_audit( \WP_REST_Request $request ): bool|\WP_Error {
		$audit = $this->plugin->audits->find( (int) $request['id'] );
		if ( ! $audit ) {
			return new \WP_Error( 'geo_inspector_not_found', __( 'Audit not found.', 'geo-inspector' ), array( 'status' => 404 ) );
		}
		$post = get_post( (int) $audit['post_id'] );
		// Orphaned audits (post deleted) are only visible to administrators.
		return $post ? current_user_can( 'edit_post', $post->ID ) : current_user_can( 'manage_options' );
	}

	private function supported_type( \WP_Post $post ): bool {
		$types = (array) apply_filters( 'geo_inspector_post_types', array( 'post', 'page' ) );
		return in_array( $post->post_type, $types, true );
	}

	public function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = get_post( (int) $request['id'] );

		if ( 'local' === $request['mode'] ) {
			return new \WP_REST_Response( $this->plugin->coordinator->local( $post ), 200 );
		}

		$out = $this->plugin->coordinator->start( $post, get_current_user_id(), (bool) $request['force'], (bool) $request['consent'] );
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		$status = $out['status'];
		unset( $out['status'] );
		return new \WP_REST_Response( $out, $status );
	}

	public function preview( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->plugin->coordinator->preview( get_post( (int) $request['id'] ) ), 200 );
	}

	public function index( \WP_REST_Request $request ): \WP_REST_Response {
		$post    = get_post( (int) $request['id'] );
		$current = $this->plugin->extractor->snapshot( $post )['hash'];
		$audits  = array();
		foreach ( $this->plugin->audits->list_for_post( $post->ID ) as $row ) {
			$audits[] = $this->summary( $row, $current );
		}
		return new \WP_REST_Response(
			array(
				'current_hash' => $current,
				'audits'       => $audits,
			),
			200
		);
	}

	public function show( \WP_REST_Request $request ): \WP_REST_Response {
		$row = $this->plugin->audits->find( (int) $request['id'] );

		// Nudge the queue if a job has waited (low-traffic sites, delayed WP-Cron).
		if ( 'queued' === $row['state'] && strtotime( $row['created_at'] . ' UTC' ) < time() - 30 ) {
			$this->plugin->coordinator->recover();
			spawn_cron();
		}

		$post    = get_post( (int) $row['post_id'] );
		$current = $post ? $this->plugin->extractor->snapshot( $post )['hash'] : null;
		$data    = $this->summary( $row, $current );

		$data['result']       = $row['result'] ? json_decode( (string) $row['result'], true ) : null;
		$data['local']        = $row['local_result'] ? json_decode( (string) $row['local_result'], true ) : null;
		$data['error_message'] = $row['error_message'];
		$snapshot             = $row['snapshot'] ? json_decode( (string) $row['snapshot'], true ) : null;
		$data['records']      = $snapshot ? $this->plugin->coordinator->public_records( $snapshot['records'] ) : array();
		$data['rubric']       = array(
			'version'   => $this->plugin->rubric->version,
			'threshold' => $this->plugin->rubric->coverage_threshold,
		);
		return new \WP_REST_Response( $data, 200 );
	}

	public function cancel( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$state = $this->plugin->audits->request_cancel( (int) $request['id'] );
		if ( null === $state ) {
			return new \WP_Error( 'geo_inspector_conflict', __( 'This audit has already finished.', 'geo-inspector' ), array( 'status' => 409 ) );
		}
		return new \WP_REST_Response(
			array(
				'state'   => $state,
				'message' => 'running' === $state
					? __( 'Cancellation requested. A request already sent to the provider cannot be recalled and may still be billed.', 'geo-inspector' )
					: __( 'Cancelled before anything was sent.', 'geo-inspector' ),
			),
			'running' === $state ? 202 : 200
		);
	}

	public function destroy( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$row = $this->plugin->audits->find( (int) $request['id'] );
		if ( in_array( $row['state'], array( 'queued', 'running' ), true ) ) {
			return new \WP_Error( 'geo_inspector_conflict', __( 'Cancel the audit before deleting it.', 'geo-inspector' ), array( 'status' => 409 ) );
		}
		$this->plugin->audits->delete( (int) $row['id'] );
		return new \WP_REST_Response( array( 'deleted' => true, 'id' => (int) $row['id'] ), 200 );
	}

	/** @param array<string,mixed> $row */
	private function summary( array $row, ?string $current_hash ): array {
		return array(
			'id'            => (int) $row['id'],
			'post_id'       => (int) $row['post_id'],
			'mode'          => $row['mode'],
			'state'         => $row['state'],
			'provider'      => $row['provider'],
			'model'         => $row['model'],
			'versions'      => $row['versions'],
			'created_at'    => mysql_to_rfc3339( $row['created_at'] ),
			'finished_at'   => $row['finished_at'] ? mysql_to_rfc3339( $row['finished_at'] ) : null,
			'stale'         => null === $current_hash || $row['content_hash'] !== $current_hash,
			'error_code'    => $row['error_code'],
			'input_tokens'  => null === $row['input_tokens'] ? null : (int) $row['input_tokens'],
			'output_tokens' => null === $row['output_tokens'] ? null : (int) $row['output_tokens'],
			'cost'          => null === $row['cost'] ? null : (float) $row['cost'],
			'cost_currency' => $row['cost_currency'],
		);
	}
}
