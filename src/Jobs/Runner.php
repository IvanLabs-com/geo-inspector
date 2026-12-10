<?php
/**
 * Executes one queued audit (WP-Cron, real cron or WP-CLI).
 *
 * Retry policy: only failures where the request certainly did not reach the
 * model (connect errors, 429, 502/503) are retried, at most twice, with
 * bounded backoff. Timeouts and unknown 5xx are never retried, because the
 * provider may already have billed the request.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Jobs;

use GeoInspector\Plugin;
use GeoInspector\Providers\AuditRequest;
use GeoInspector\Providers\AuditResponse;
use GeoInspector\Providers\AuditResponseError;
use GeoInspector\Providers\ProviderError;

defined( 'ABSPATH' ) || exit;

final class Runner {

	private const MAX_TRANSPORT_RETRIES = 2;

	public function __construct( private Plugin $plugin ) {}

	public function run( int $id ): void {
		$settings = $this->plugin->settings;
		$timeout  = (int) $settings->get( 'timeout' );
		$repair   = (bool) $settings->get( 'allow_repair' );
		// Lock must outlive the worst case: (1 + retries + repair) requests + backoff.
		$lock = ( $timeout + 15 ) * ( 2 + self::MAX_TRANSPORT_RETRIES + ( $repair ? 1 : 0 ) );

		if ( ! $this->plugin->audits->claim( $id, $lock ) ) {
			return; // already taken, cancelled, or finished
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( $lock ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- background job may outlive max_execution_time; lock duration bounds it.
		}
		ignore_user_abort( true );

		$row = $this->plugin->audits->find( $id );
		if ( ! $row ) {
			return; // deleted after being claimed
		}
		$snapshot = json_decode( (string) $row['snapshot'], true );
		$local    = json_decode( (string) $row['local_result'], true );
		if ( ! is_array( $snapshot ) || ! is_array( $local ) ) {
			$this->fail( $id, 'internal', __( 'Stored snapshot is unreadable.', 'geo-inspector' ) );
			return;
		}

		// The provider is the one recorded at queue time; if settings changed
		// since, fail instead of silently using a different provider/model.
		if ( $row['provider'] !== $settings->get( 'provider' ) || $row['model'] !== $settings->get( 'model' ) ) {
			$this->fail( $id, 'config_changed', __( 'The provider or model changed after this audit was queued. Start a new audit.', 'geo-inspector' ) );
			return;
		}

		$provider = $this->plugin->providers->current();
		$request  = $this->plugin->semantic->build_request( $snapshot, $local, (string) $row['model'], (int) $settings->get( 'max_output_tokens' ), $timeout );
		$usage    = array();

		try {
			$response = $this->call( $id, $provider, $request );
			$this->add_usage( $usage, $response );

			$validator = $this->plugin->semantic->validator();
			$parsed    = $validator->parse( $response->content );
			$checked   = is_string( $parsed ) ? array( 'ok' => false, 'errors' => array( $parsed ) ) : $validator->validate( $parsed, $snapshot['records'] );

			if ( ! $checked['ok'] && $repair && ! $this->cancel_requested( $id ) ) {
				$response = $this->call( $id, $provider, $this->plugin->semantic->repair_request( $request, $response->content, $checked['errors'] ) );
				$this->add_usage( $usage, $response );
				$usage['repair_attempted'] = true;
				$parsed  = $validator->parse( $response->content );
				$checked = is_string( $parsed ) ? array( 'ok' => false, 'errors' => array( $parsed ) ) : $validator->validate( $parsed, $snapshot['records'] );
			}

			if ( ! $checked['ok'] ) {
				$this->fail(
					$id,
					'invalid_output',
					__( 'The model\'s answer did not match the required format, so no score is shown.', 'geo-inspector' ) . ' ' . implode( '; ', array_slice( $checked['errors'], 0, 3 ) ),
					$usage
				);
				return;
			}

			$result          = $checked['result'];
			$result['score'] = $this->plugin->scorer->score( $result['categories'] );
			$result['usage'] = $usage;

			$state = $this->cancel_requested( $id ) ? 'cancelled' : 'completed';
			$this->plugin->audits->finish( $id, $state, array_merge( $this->usage_columns( $usage ), array( 'result' => wp_json_encode( $result, JSON_UNESCAPED_UNICODE ) ) ) );
		} catch ( AuditResponseError $e ) {
			$this->add_usage( $usage, $e->response );
			$this->fail( $id, $e->error_class, wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ), $usage );
		} catch ( ProviderError $e ) {
			$this->fail( $id, $e->error_class, wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ), $usage );
		} catch ( \Throwable $e ) {
			// Never log prompts, article text or secrets – only the class and location.
			error_log( 'GEO Inspector audit ' . $id . ' failed: ' . get_class( $e ) . ' at ' . basename( $e->getFile() ) . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			$this->fail( $id, 'internal', __( 'Unexpected error while running the audit.', 'geo-inspector' ), $usage );
		}
	}

	private function call( int $id, $provider, AuditRequest $request ): AuditResponse {
		$attempt = 0;
		while ( true ) {
			if ( $this->cancel_requested( $id ) ) {
				throw new ProviderError( 'cancelled', esc_html__( 'Cancelled before the request was sent.', 'geo-inspector' ) );
			}
			try {
				return $provider->analyze( $request );
			} catch ( ProviderError $e ) {
				if ( ! $e->retryable || $e->billing_ambiguous || $attempt >= self::MAX_TRANSPORT_RETRIES ) {
					throw $e;
				}
				++$attempt;
				sleep( (int) min( 20, max( 2 * $attempt, (int) $e->retry_after ) ) );
			}
		}
	}

	private function cancel_requested( int $id ): bool {
		$row = $this->plugin->audits->find( $id );
		return ! $row || (int) $row['cancel_requested'] === 1;
	}

	private function add_usage( array &$usage, AuditResponse $r ): void {
		$u                      = $r->usage();
		$usage['model']         = $u['model'];
		$usage['finish_reason'] = $u['finish_reason'];
		$usage['request_id']    = $u['request_id'];
		$usage['structured']    = $u['structured'];
		$usage['requests']      = ( $usage['requests'] ?? 0 ) + 1;
		foreach ( array( 'input_tokens', 'output_tokens', 'cost' ) as $k ) {
			if ( null !== $u[ $k ] ) {
				$usage[ $k ] = ( $usage[ $k ] ?? 0 ) + $u[ $k ];
			} elseif ( ! array_key_exists( $k, $usage ) ) {
				$usage[ $k ] = null;
			}
		}
		$usage['cost_currency'] = $u['cost_currency'] ?? ( $usage['cost_currency'] ?? null );
	}

	private function usage_columns( array $usage ): array {
		return array(
			'input_tokens'  => $usage['input_tokens'] ?? null,
			'output_tokens' => $usage['output_tokens'] ?? null,
			'cost'          => $usage['cost'] ?? null,
			'cost_currency' => $usage['cost_currency'] ?? null,
			'request_id'    => $usage['request_id'] ?? null,
		);
	}

	private function fail( int $id, string $code, string $message, array $usage = array() ): void {
		$state = 'cancelled' === $code ? 'cancelled' : 'failed';
		$this->plugin->audits->finish(
			$id,
			$state,
			array_merge(
				$this->usage_columns( $usage ),
				array(
					'error_code'    => substr( $code, 0, 64 ),
					'error_message' => mb_substr( $message, 0, 1000 ),
					'result'        => $usage ? wp_json_encode( array( 'usage' => $usage ) ) : null,
				)
			)
		);
	}
}
