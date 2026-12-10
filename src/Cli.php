<?php
/**
 * WP-CLI commands. Useful where WP-Cron is unreliable (spec §10).
 *
 * @package GeoInspector
 */

namespace GeoInspector;

defined( 'ABSPATH' ) || exit;

final class Cli {

	public function __construct( private Plugin $plugin ) {}

	/**
	 * Run queued audits now (use from a real system cron).
	 *
	 * ## EXAMPLES
	 *     wp geo-inspector run-queue
	 *
	 * @subcommand run-queue
	 */
	public function run_queue(): void {
		$this->plugin->coordinator->recover();
		global $wpdb;
		$table = Storage\Migrations::table();
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE state = 'queued' ORDER BY id ASC LIMIT 10", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- queue scan must not be cached.
		foreach ( $ids as $id ) {
			$this->plugin->runner->run( (int) $id );
			$row = $this->plugin->audits->find( (int) $id );
			if ( ! $row ) {
				\WP_CLI::log( sprintf( 'Audit %d: deleted while processing', $id ) );
				continue;
			}
			\WP_CLI::log( sprintf( 'Audit %d: %s%s', $id, $row['state'], $row['error_code'] ? ' (' . $row['error_code'] . ')' : '' ) );
		}
		\WP_CLI::success( sprintf( '%d queued audit(s) processed.', count( $ids ) ) );
	}

	/**
	 * Show local structural checks for a post (sends nothing).
	 *
	 * ## OPTIONS
	 * <post_id>
	 * : Post ID.
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 */
	public function local( array $args, array $assoc ): void {
		$post = get_post( (int) $args[0] );
		if ( ! $post ) {
			\WP_CLI::error( 'Post not found.' );
		}
		$out = $this->plugin->coordinator->local( $post );
		if ( 'json' === ( $assoc['format'] ?? 'table' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
			return;
		}
		\WP_CLI::log( 'Content hash: ' . $out['content_hash'] );
		foreach ( $out['local']['metrics'] as $k => $v ) {
			\WP_CLI::log( sprintf( '%-20s %s', $k, is_array( $v ) ? implode( ', ', $v ) : (string) $v ) );
		}
		\WP_CLI\Utils\format_items( 'table', $out['local']['checks'], array( 'severity', 'code', 'block_id', 'message' ) );
	}

	/**
	 * Delete audits older than the retention period and recover stuck jobs.
	 */
	public function prune(): void {
		$this->plugin->coordinator->prune();
		\WP_CLI::success( 'Pruned.' );
	}
}
