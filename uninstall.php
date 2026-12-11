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
	delete_option( 'sitecarry_excludes_seeded' );
	delete_option( 'sitecarry_litespeed_rule' );
	delete_option( 'sitecarry_litespeed_problem' );

	// The LiteSpeed rule Sitecarry puts in .htaccess while a backup runs. Emptied
	// the same way it was written; a site that never had it is left alone.
	if ( ! function_exists( 'insert_with_markers' ) ) {
		require_once ABSPATH . 'wp-admin/includes/misc.php';
	}

	if ( ! function_exists( 'get_home_path' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}

	$htaccess = get_home_path() . '.htaccess';

	if ( file_exists( $htaccess ) && wp_is_writable( $htaccess ) && false !== strpos( (string) file_get_contents( $htaccess ), '# BEGIN Sitecarry LiteSpeed' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		insert_with_markers( $htaccess, 'Sitecarry LiteSpeed', array() );
	}
	delete_transient( 'sitecarry_loopback' );

	// The restore's bookkeeping, and the lock 1.34.0 kept as an option.
	delete_option( 'sitecarry_restore_finished' );
	delete_option( 'sitecarry_restore_swept' );
	delete_option( 'sitecarry_restoring' );
	delete_option( 'sitecarry_review' );
	delete_option( 'sitecarry_pull_links' );

	// The standing checks: storage problem, late alert, last clean-up.
	delete_option( 'sitecarry_storage_problem' );
	delete_option( 'sitecarry_late_alerted' );
	delete_option( 'sitecarry_last_cleanup' );
	delete_transient( 'sitecarry_health_ran' );
	delete_transient( 'sitecarry_space_alerted' );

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

	// Scratch tables from an interrupted rehearsal or restore, and the tables a
	// restore kept as its way back. They belong to nothing once the plugin is gone,
	// and leaving them would put them in every future backup taken by whatever
	// replaces it. Foreign keys between them are why the checks go off first.
	$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session setting, not a query against any table.

	foreach ( array( 'scyreh_', 'scyres_', 'scyold_' ) as $prefix ) {
		$tables = (array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' )
		);

		foreach ( $tables as $table ) {
			if ( 0 !== strpos( $table, $prefix ) ) {
				continue;
			}

			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- drops only Sitecarry's own scratch tables, proven by the prefix check above.
		}
	}

	$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session setting, not a query against any table.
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
