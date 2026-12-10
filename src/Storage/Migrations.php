<?php
/**
 * Per-site schema install/upgrade.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Storage;

defined( 'ABSPATH' ) || exit;

final class Migrations {

	public const DB_VERSION = '1';
	public const OPTION     = 'geo_inspector_db_version';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'geo_inspector_audits';
	}

	public static function maybe_upgrade(): void {
		if ( get_option( self::OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		// active_key holds the idempotency key only while queued/running; the UNIQUE
		// index then makes duplicate active work impossible at the database level.
		$sql = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  mode varchar(20) NOT NULL DEFAULT 'full',
  state varchar(20) NOT NULL DEFAULT 'queued',
  idempotency_key char(64) NOT NULL DEFAULT '',
  active_key char(64) DEFAULT NULL,
  content_hash char(64) NOT NULL DEFAULT '',
  provider varchar(40) NOT NULL DEFAULT '',
  model varchar(191) NOT NULL DEFAULT '',
  versions varchar(191) NOT NULL DEFAULT '',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  cancel_requested tinyint(1) unsigned NOT NULL DEFAULT 0,
  lock_expires datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  started_at datetime DEFAULT NULL,
  finished_at datetime DEFAULT NULL,
  snapshot longtext,
  local_result longtext,
  result longtext,
  error_code varchar(64) DEFAULT NULL,
  error_message text,
  input_tokens int(10) unsigned DEFAULT NULL,
  output_tokens int(10) unsigned DEFAULT NULL,
  cost decimal(14,8) DEFAULT NULL,
  cost_currency varchar(8) DEFAULT NULL,
  request_id varchar(191) DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY active_key (active_key),
  KEY post_created (post_id,created_at),
  KEY state_lock (state,lock_expires),
  KEY user_created (user_id,created_at)
) {$charset};";

		dbDelta( $sql );
		update_option( self::OPTION, self::DB_VERSION, false );
	}

	public static function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- dropping the plugin's own table on uninstall.
		delete_option( self::OPTION );
	}
}
