<?php
/**
 * Audit table access. All SQL is prepared.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Storage;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table, name from $wpdb->prefix.

final class AuditRepository {

	public const ACTIVE_STATES = array( 'queued', 'running' );

	private function table(): string {
		return Migrations::table();
	}

	private function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Insert an audit row. Returns the new ID, or 0 when the active_key unique
	 * index rejected a duplicate.
	 *
	 * @param array<string,mixed> $row Column values.
	 */
	public function insert( array $row ): int {
		global $wpdb;
		$row['created_at'] = $this->now();
		$suppress          = $wpdb->suppress_errors( true );
		$ok                = $wpdb->insert( $this->table(), $row );
		$wpdb->suppress_errors( $suppress );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/** @return array<string,mixed>|null */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d", $id ), ARRAY_A );
		return $row ?: null;
	}

	/** @return array<string,mixed>|null */
	public function find_active_by_key( string $key ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE active_key = %s", $key ), ARRAY_A );
		return $row ?: null;
	}

	/** @return array<string,mixed>|null Latest completed audit with this idempotency key. */
	public function find_completed_by_key( string $key ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$this->table()} WHERE idempotency_key = %s AND state = 'completed' ORDER BY id DESC LIMIT 1", $key ),
			ARRAY_A
		);
		return $row ?: null;
	}

	/** @return array<int,array<string,mixed>> Summaries, newest first (no large columns). */
	public function list_for_post( int $post_id, int $limit = 20 ): array {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, post_id, user_id, mode, state, content_hash, provider, model, versions, created_at, finished_at, error_code, input_tokens, output_tokens, cost, cost_currency
				 FROM {$this->table()} WHERE post_id = %d ORDER BY id DESC LIMIT %d",
				$post_id,
				$limit
			),
			ARRAY_A
		) ?: array();
	}

	public function count_user_llm_since( int $user_id, string $since_gmt ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table()} WHERE user_id = %d AND mode = 'full' AND created_at >= %s AND state <> 'cancelled'",
				$user_id,
				$since_gmt
			)
		);
	}

	/**
	 * Atomically claim a queued job. Only one worker can win this UPDATE.
	 */
	public function claim( int $id, int $lock_seconds ): bool {
		global $wpdb;
		$now     = $this->now();
		$expires = gmdate( 'Y-m-d H:i:s', time() + $lock_seconds );
		$rows    = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table()} SET state = 'running', attempts = attempts + 1, started_at = %s, lock_expires = %s
				 WHERE id = %d AND state = 'queued' AND cancel_requested = 0",
				$now,
				$expires,
				$id
			)
		);
		return 1 === (int) $rows;
	}

	/**
	 * Move a job to a terminal state, releasing the active-work slot.
	 *
	 * @param array<string,mixed> $fields Extra columns.
	 */
	public function finish( int $id, string $state, array $fields = array() ): void {
		global $wpdb;
		$fields['state']        = $state;
		$fields['active_key']   = null;
		$fields['lock_expires'] = null;
		$fields['finished_at']  = $this->now();
		$wpdb->update( $this->table(), $fields, array( 'id' => $id ) );
	}

	/** @param array<string,mixed> $fields */
	public function update( int $id, array $fields ): void {
		global $wpdb;
		$wpdb->update( $this->table(), $fields, array( 'id' => $id ) );
	}

	/** Cancel a queued job immediately; flag a running one. Returns resulting state. */
	public function request_cancel( int $id ): ?string {
		global $wpdb;
		$now  = $this->now();
		$rows = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table()} SET state = 'cancelled', cancel_requested = 1, active_key = NULL, lock_expires = NULL, finished_at = %s
				 WHERE id = %d AND state = 'queued'",
				$now,
				$id
			)
		);
		if ( 1 === (int) $rows ) {
			return 'cancelled';
		}
		$rows = $wpdb->query(
			$wpdb->prepare( "UPDATE {$this->table()} SET cancel_requested = 1 WHERE id = %d AND state = 'running'", $id )
		);
		return 1 === (int) $rows ? 'running' : null;
	}

	/** @return int[] IDs of running jobs whose lock expired (worker died). */
	public function expired_running(): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare( "SELECT id FROM {$this->table()} WHERE state = 'running' AND lock_expires < %s", $this->now() )
			)
		);
	}

	/** @return int[] queued IDs older than $seconds (cron may have been lost). */
	public function stale_queued( int $seconds ): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM {$this->table()} WHERE state = 'queued' AND created_at < %s ORDER BY id ASC LIMIT 20",
					gmdate( 'Y-m-d H:i:s', time() - $seconds )
				)
			)
		);
	}

	public function delete( int $id ): bool {
		global $wpdb;
		return (bool) $wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );
	}

	public function delete_for_post( int $post_id ): int {
		global $wpdb;
		return (int) $wpdb->delete( $this->table(), array( 'post_id' => $post_id ), array( '%d' ) );
	}

	public function prune_older_than( int $days ): int {
		global $wpdb;
		return (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$this->table()} WHERE created_at < %s AND state NOT IN ('queued','running')",
				gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS )
			)
		);
	}
}
