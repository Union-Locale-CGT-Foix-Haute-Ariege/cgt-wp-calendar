<?php
/**
 * Désinstallation propre de l'extension cgt-wp-calendar.
 *
 * Par défaut, toutes les données syndicales (évènements, inscriptions, terminaux Push)
 * sont strictement conservées en base. La suppression complète n'intervient que si
 * l'option explicite « delete_data_on_uninstall » est activée dans les réglages.
 *
 * @package CGT_WP_Calendar
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$cgt_cal_settings = get_option( 'cgt_cal_settings', array() );
$cgt_cal_purge    = is_array( $cgt_cal_settings ) && ! empty( $cgt_cal_settings['delete_data_on_uninstall'] );

wp_clear_scheduled_hook( 'cgt_cal_dispatch_push_job' );

delete_transient( 'cgt_cal_gitea_remote_version' );
delete_transient( 'cgt_cal_gitea_remote_error' );
delete_site_transient( 'cgt_cal_gitea_remote_version' );
delete_site_transient( 'cgt_cal_gitea_remote_error' );
delete_option( 'cgt_cal_gitea_last_check' );

delete_transient( 'cgt_cal_github_release' );
delete_transient( 'cgt_cal_github_release_error' );
delete_option( 'cgt_cal_github_last_check' );
delete_transient( 'cgt_cal_fcm_oauth_token' );

if ( ! $cgt_cal_purge ) {
	return;
}

global $wpdb;

// 1. Suppression des tables personnalisées.
$cgt_cal_tables = array(
	$wpdb->prefix . 'cgt_cal_index',
	$wpdb->prefix . 'cgt_cal_registrations',
	$wpdb->prefix . 'cgt_cal_push_devices',
	$wpdb->prefix . 'cgt_cal_push_logs',
);

foreach ( $cgt_cal_tables as $cgt_cal_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS `{$cgt_cal_table}`" );
}

// 2. Suppression des évènements (CPT cgt_event).
$cgt_cal_event_ids = get_posts(
	array(
		'post_type'      => 'cgt_event',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'no_found_rows'  => true,
	)
);

foreach ( $cgt_cal_event_ids as $cgt_cal_event_id ) {
	wp_delete_post( (int) $cgt_cal_event_id, true );
}

// 3. Suppression des termes de taxonomie cgt_event_type.
$cgt_cal_term_ids = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s",
		'cgt_event_type'
	)
);
if ( is_array( $cgt_cal_term_ids ) ) {
	foreach ( $cgt_cal_term_ids as $cgt_cal_term_id ) {
		wp_delete_term( (int) $cgt_cal_term_id, 'cgt_event_type' );
	}
}

// 4. Suppression des options de l'extension.
$cgt_cal_options = array(
	'cgt_cal_settings',
	'cgt_cal_push_secrets',
	'cgt_cal_db_version',
	'cgt_cal_last_changed',
	'cgt_cal_deleted_events',
);

foreach ( $cgt_cal_options as $cgt_cal_option ) {
	delete_option( $cgt_cal_option );
}
