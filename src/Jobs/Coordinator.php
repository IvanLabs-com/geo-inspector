<?php
/**
 * Starts, deduplicates, cancels and prunes audits.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Jobs;

use GeoInspector\Analysis\SemanticAnalyzer;
use GeoInspector\Plugin;
use GeoInspector\Providers\ModelCatalog;

defined( 'ABSPATH' ) || exit;

final class Coordinator {

	public function __construct( private Plugin $plugin ) {}

	public static function versions_string(): string {
		$parts = array();
		foreach ( Plugin::VERSIONS as $k => $v ) {
			$parts[] = "{$k}={$v}";
		}
		return implode( ';', $parts );
	}

	public function idempotency_key( int $post_id, string $content_hash, string $provider, string $model ): string {
		return hash(
			'sha256',
			implode( '|', array( home_url(), get_current_blog_id(), $post_id, $content_hash, $provider, $model, self::versions_string() ) )
		);
	}

	/** Free, synchronous structural checks. Nothing is sent anywhere. */
	public function local( \WP_Post $post ): array {
		$snapshot = $this->plugin->extractor->snapshot( $post );
		return array(
			'content_hash' => $snapshot['hash'],
			'local'        => $this->plugin->local->analyze( $snapshot ),
			'records'      => $this->public_records( $snapshot['records'] ),
		);
	}

	/**
	 * What a full audit would send and roughly cost. Shown before consent.
	 */
	public function preview( \WP_Post $post ): array {
		$settings = $this->plugin->settings;
		$provider = $this->plugin->providers->current();
		$snapshot = $this->plugin->extractor->snapshot( $post );
		$local    = $this->plugin->local->analyze( $snapshot );
		$model    = (string) $settings->get( 'model' );
		$in_tok   = SemanticAnalyzer::estimate_input_tokens( $snapshot, $local, $this->plugin->rubric );
		$out_max  = (int) $settings->get( 'max_output_tokens' );

		return array(
			'provider'          => $provider->id(),
			'provider_label'    => $provider->label(),
			'destination_host'  => $provider->destination_host(),
			'model'             => $model,
			'configured'        => $this->is_configured(),
			'post_status'       => $post->post_status,
			'is_public'         => 'publish' === $post->post_status && '' === $post->post_password,
			'characters'        => $snapshot['chars'],
			'max_input_chars'   => (int) $settings->get( 'max_input_chars' ),
			'too_large'         => $snapshot['chars'] > (int) $settings->get( 'max_input_chars' ),
			'estimated_input_tokens' => $in_tok,
			'max_output_tokens' => $out_max,
			'cost_estimate'     => $this->cost_estimate( $provider->id(), $model, $in_tok, $out_max ),
			'data_sent'         => array(
				__( 'Post title, excerpt and the text of every analyzed block', 'geo-inspector' ),
				__( 'Headings and the URLs/anchor text of links in the content', 'geo-inspector' ),
				__( 'Post type, site language, publish and modified dates', 'geo-inspector' ),
				__( 'Results of the local structural checks', 'geo-inspector' ),
			),
			'data_not_sent'     => array(
				__( 'Your API key (it only authenticates the request and is never part of the article data)', 'geo-inspector' ),
				__( 'No author names, emails, comments, visitor data or site URL', 'geo-inspector' ),
				__( 'Blocks listed as omitted (embeds, dynamic blocks, shortcodes)', 'geo-inspector' ),
			),
			'repair_enabled'    => (bool) $settings->get( 'allow_repair' ),
			'can_run'           => $this->user_can_run_llm(),
			'remaining_today'   => $this->remaining_today( get_current_user_id() ),
		);
	}

	public function is_configured(): bool {
		$s = $this->plugin->settings;
		$p = (string) $s->get( 'provider' );
		if ( '' === (string) $s->get( 'model' ) || null === $this->plugin->credentials->get( $p ) ) {
			return false;
		}
		return 'compatible' !== $p || '' !== (string) $s->get( 'compatible_base_url' );
	}

	public function user_can_run_llm(): bool {
		$cap = (string) $this->plugin->settings->get( 'llm_capability' );
		return current_user_can( 'manage_options' ) || current_user_can( $cap );
	}

	public function remaining_today( int $user_id ): ?int {
		$limit = (int) $this->plugin->settings->get( 'daily_user_limit' );
		if ( 0 === $limit ) {
			return null; // unlimited
		}
		$used = $this->plugin->audits->count_user_llm_since( $user_id, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) );
		return max( 0, $limit - $used );
	}

	/**
	 * Price estimate. Admin-entered prices win; otherwise OpenRouter's public
	 * list price for the model. Unknown price → null (never assumed zero).
	 */
	public function cost_estimate( string $provider, string $model, int $in_tok, int $out_max ): ?array {
		$s   = $this->plugin->settings;
		$in  = $s->get( 'price_input_per_mtok' );
		$out = $s->get( 'price_output_per_mtok' );
		if ( '' !== $in && '' !== $out ) {
			return array(
				'max_usd' => round( $in_tok / 1e6 * (float) $in + $out_max / 1e6 * (float) $out, 4 ),
				'source'  => 'admin_prices',
			);
		}
		$price = $this->plugin->catalog->price_for( $this->plugin->providers->make( $provider ), $model );
		if ( null === $price ) {
			return null;
		}
		// Upper bound: full output budget. Reasoning tokens are billed as output too.
		return array(
			'max_usd'     => round( ( $in_tok * $price['in'] + $out_max * $price['out'] ) / 1e6, 4 ),
			// This article's input, typical output (+ reasoning overhead).
			'typical_usd' => round(
				( $in_tok * $price['in'] + ( ModelCatalog::TYPICAL_OUTPUT_TOKENS + ( $price['reasoning'] ? ModelCatalog::REASONING_OVERHEAD : 0 ) ) * $price['out'] ) / 1e6,
				6
			),
			'source'      => $price['source'],
		);
	}

	/**
	 * Queue a full semantic audit.
	 *
	 * @return array{status:int,audit_id:int,state:string,deduplicated:bool}|\WP_Error
	 */
	public function start( \WP_Post $post, int $user_id, bool $force, bool $consent ): array|\WP_Error {
		if ( ! $this->user_can_run_llm() ) {
			return new \WP_Error( 'geo_inspector_forbidden', __( 'Your role is not allowed to run paid AI audits on this site. Local checks are still available.', 'geo-inspector' ), array( 'status' => 403 ) );
		}
		if ( ! $consent ) {
			return new \WP_Error( 'geo_inspector_consent_required', __( 'Confirm that the article may be sent to the AI provider.', 'geo-inspector' ), array( 'status' => 400 ) );
		}
		if ( ! $this->is_configured() ) {
			return new \WP_Error( 'geo_inspector_not_configured', __( 'No AI provider is configured. An administrator can set one up under Settings → GEO Inspector.', 'geo-inspector' ), array( 'status' => 409 ) );
		}

		$settings = $this->plugin->settings;
		$provider = (string) $settings->get( 'provider' );
		$model    = (string) $settings->get( 'model' );
		$snapshot = $this->plugin->extractor->snapshot( $post );

		if ( 0 === count( $snapshot['records'] ) ) {
			return new \WP_Error( 'geo_inspector_empty', __( 'The saved post has no analyzable text. Save your changes first.', 'geo-inspector' ), array( 'status' => 422 ) );
		}
		if ( $snapshot['chars'] > (int) $settings->get( 'max_input_chars' ) ) {
			return new \WP_Error(
				'geo_inspector_too_large',
				sprintf(
					/* translators: 1: article characters, 2: limit */
					__( 'The article has %1$s characters; the configured limit is %2$s. It is not truncated silently — raise the limit in settings if your model supports it.', 'geo-inspector' ),
					number_format_i18n( $snapshot['chars'] ),
					number_format_i18n( (int) $settings->get( 'max_input_chars' ) )
				),
				array( 'status' => 413 )
			);
		}

		$key = $this->idempotency_key( $post->ID, $snapshot['hash'], $provider, $model );

		$active = $this->plugin->audits->find_active_by_key( $key );
		if ( $active ) {
			return array( 'status' => 202, 'audit_id' => (int) $active['id'], 'state' => $active['state'], 'deduplicated' => true );
		}
		if ( ! $force ) {
			$done = $this->plugin->audits->find_completed_by_key( $key );
			if ( $done ) {
				return array( 'status' => 200, 'audit_id' => (int) $done['id'], 'state' => 'completed', 'deduplicated' => true );
			}
		}

		$remaining = $this->remaining_today( $user_id );
		if ( null !== $remaining && $remaining <= 0 ) {
			return new \WP_Error( 'geo_inspector_daily_limit', __( 'You reached the daily limit of AI audits set by the administrator.', 'geo-inspector' ), array( 'status' => 429 ) );
		}

		$local = $this->plugin->local->analyze( $snapshot );
		$id    = $this->plugin->audits->insert(
			array(
				'post_id'         => $post->ID,
				'user_id'         => $user_id,
				'mode'            => 'full',
				'state'           => 'queued',
				'idempotency_key' => $key,
				'active_key'      => $key,
				'content_hash'    => $snapshot['hash'],
				'provider'        => $provider,
				'model'           => $model,
				'versions'        => self::versions_string(),
				'snapshot'        => wp_json_encode( $snapshot, JSON_UNESCAPED_UNICODE ),
				'local_result'    => wp_json_encode( $local, JSON_UNESCAPED_UNICODE ),
			)
		);
		if ( 0 === $id ) {
			// Lost a race with an identical request: the unique index kept one.
			$active = $this->plugin->audits->find_active_by_key( $key );
			if ( $active ) {
				return array( 'status' => 202, 'audit_id' => (int) $active['id'], 'state' => $active['state'], 'deduplicated' => true );
			}
			return new \WP_Error( 'geo_inspector_db', __( 'Could not queue the audit.', 'geo-inspector' ), array( 'status' => 500 ) );
		}

		$this->dispatch( $id );
		return array( 'status' => 202, 'audit_id' => $id, 'state' => 'queued', 'deduplicated' => false );
	}

	public function dispatch( int $id ): void {
		wp_schedule_single_event( time(), Plugin::CRON_RUN, array( $id ) );
		if ( ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ) {
			spawn_cron();
		}
	}

	/**
	 * Re-dispatch queued jobs whose cron event was lost and fail jobs whose
	 * worker died. Expired running jobs are NOT retried (billing is ambiguous).
	 */
	public function recover(): void {
		foreach ( $this->plugin->audits->expired_running() as $id ) {
			$this->plugin->audits->finish(
				$id,
				'failed',
				array(
					'error_code'    => 'worker_lost',
					'error_message' => __( 'The background worker stopped before finishing. The provider request may have been billed; the audit was not retried automatically.', 'geo-inspector' ),
				)
			);
		}
		foreach ( $this->plugin->audits->stale_queued( 120 ) as $id ) {
			if ( ! wp_next_scheduled( Plugin::CRON_RUN, array( $id ) ) ) {
				wp_schedule_single_event( time(), Plugin::CRON_RUN, array( $id ) );
			}
		}
	}

	public function prune(): void {
		$this->recover();
		$this->plugin->audits->prune_older_than( (int) $this->plugin->settings->get( 'retention_days' ) );
	}

	/** Records with only what the browser needs for highlighting. */
	public function public_records( array $records ): array {
		return array_map(
			static fn( $r ) => array(
				'id'         => $r['id'],
				'type'       => $r['type'],
				'text'       => mb_substr( (string) $r['text'], 0, 300 ),
				'block_path' => $r['block_path'],
			),
			$records
		);
	}
}
