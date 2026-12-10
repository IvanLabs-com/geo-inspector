<?php
/**
 * Uninstall. Data is deleted only if the administrator opted in
 * (Settings → GEO Inspector → "On uninstall").
 *
 * @package GeoInspector
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove this site's data if opted in.
 */
function geo_inspector_uninstall_site(): void {
	global $wpdb;
	$settings = get_option( 'geo_inspector_settings', array() );
	wp_clear_scheduled_hook( 'geo_inspector_prune' );
	wp_unschedule_hook( 'geo_inspector_run_audit' );
	if ( empty( $settings['delete_data_on_uninstall'] ) ) {
		return;
	}
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'geo_inspector_audits' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( array( 'geo_inspector_settings', 'geo_inspector_secrets', 'geo_inspector_db_version' ) as $opt ) {
		delete_option( $opt );
	}
	delete_transient( 'geo_inspector_openrouter_models' );
	delete_transient( 'geo_inspector_openrouter_models_v2' );
	delete_transient( 'geo_inspector_openai_models_openai' );
	delete_transient( 'geo_inspector_openai_models_compatible' );
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $geo_inspector_site_id ) {
		switch_to_blog( (int) $geo_inspector_site_id );
		geo_inspector_uninstall_site();
		restore_current_blog();
	}
} else {
	geo_inspector_uninstall_site();
}
