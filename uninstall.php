<?php
/**
 * Removes what Sitecarry put in the database when the plugin is deleted.
 *
 * Deliberately does NOT delete the packages in uploads/sitecarry/. Those are the
 * user's backups, and a plugin that throws away someone's only copy of their site
 * because they clicked Delete is worse than one that leaves a folder behind. The
 * readme says where they are so they can be removed by hand. The activity log
 * lives in that same folder and is left with them: it describes the packages that
 * are still there, and would be the one thing able to explain them afterwards.
 *
 * @package Sitecarry
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Clears this site's settings, transient and scheduled events.
 *
 * @return void
 */
function sitecarry_uninstall_site() {
	global $wpdb;

	delete_option( 'sitecarry_settings' );
	delete_transient( 'sitecarry_loopback' );

	// Every hook the plugin schedules. A missed one leaves a cron event pointing
	// at a class that no longer exists, which WordPress then fires for ever.
	$hooks = array(
		'sitecarry_scheduled_backup',
		'sitecarry_watchdog',
		'sitecarry_scheduled_rehearsal',
		'sitecarry_rehearsal_continue',
	);

	foreach ( $hooks as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}

	// Scratch tables from a rehearsal that was interrupted. They belong to nothing
	// once the plugin is gone, and leaving them would put them in every future
	// backup taken by whatever replaces it.
	$tables = (array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( 'scyreh_' ) . '%' )
	);

	foreach ( $tables as $table ) {
		if ( 0 !== strpos( $table, 'scyreh_' ) ) {
			continue;
		}

		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- drops only rehearsal scratch tables, proven by the prefix check above.
	}
}

if ( is_multisite() ) {
	// Settings are per site, so every site in the network has its own to clear.
	$sitecarry_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $sitecarry_sites as $sitecarry_site_id ) {
		switch_to_blog( (int) $sitecarry_site_id );
		sitecarry_uninstall_site();
		restore_current_blog();
	}
} else {
	sitecarry_uninstall_site();
}
