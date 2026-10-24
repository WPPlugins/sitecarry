<?php
/**
 * Keeps LiteSpeed from killing a backup that runs in the background.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A background tick is started by a request the site sends itself and lets go of
 * at once. LiteSpeed's default is to stop the PHP process when the client that
 * made the request goes away, so on a LiteSpeed server every background tick was
 * killed about a second in, and a backup only moved while a browser tab drove it
 * (atthetablewithhim.com, 2026-10-24: three backups abandoned; with the rule below
 * in .htaccess the same backup finished in three minutes with no restarts).
 * `ignore_user_abort()` does not reach that far; LiteSpeed's own `noabort`
 * environment variable does.
 *
 * The rule is written only on LiteSpeed, only while a job is running, inside an
 * `<IfModule LiteSpeed>` block that any other server ignores, and through
 * WordPress's own insert_with_markers(), as the permalink rules are.
 */
final class Litespeed {

	/** The name of the block in .htaccess. */
	const MARKER = 'Sitecarry LiteSpeed';

	/** Set while the rule is in .htaccess, so it is not written again on every tick. */
	const OPTION = 'sitecarry_litespeed_rule';

	/** Set when this is LiteSpeed and .htaccess could not be written. */
	const PROBLEM = 'sitecarry_litespeed_problem';

	/**
	 * Whether a request came through LiteSpeed. Pure, so it is unit-testable.
	 *
	 * @param array $server The request's server variables.
	 * @return bool
	 */
	public static function detect( array $server ) {
		if ( ! empty( $server['HTTP_X_LSCACHE'] ) ) {
			return true;
		}

		if ( isset( $server['LSWS_EDITION'] ) && 0 === stripos( (string) $server['LSWS_EDITION'], 'openlitespeed' ) ) {
			return true;
		}

		return isset( $server['SERVER_SOFTWARE'] ) && 0 === stripos( (string) $server['SERVER_SOFTWARE'], 'litespeed' );
	}

	/**
	 * The lines inside the block.
	 *
	 * `noabort` keeps a request running after its caller has gone; `noconntimeout`
	 * keeps a long tick from being cut off by the connection timeout.
	 *
	 * @return string[]
	 */
	public static function lines() {
		return array(
			'<IfModule LiteSpeed>',
			'RewriteEngine On',
			'RewriteRule .* - [E=noabort:1,E=noconntimeout:1]',
			'</IfModule>',
		);
	}

	/**
	 * Puts the rule in place before a background tick is started, if it is needed
	 * and not there already.
	 */
	public static function ensure() {
		if ( get_option( self::OPTION ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared with known server names, never output or stored.
		if ( ! self::detect( isset( $_SERVER ) ? (array) $_SERVER : array() ) ) {
			return;
		}

		if ( self::write( self::lines() ) ) {
			update_option( self::OPTION, time(), false );
			delete_option( self::PROBLEM );
		} else {
			update_option( self::PROBLEM, time(), false );
		}
	}

	/**
	 * Takes the rule out again once nothing is running.
	 *
	 * @param Job|null $finished The job that has just ended. It is still saved as
	 *                           running when the end is announced, so it is not
	 *                           counted.
	 */
	public static function clear( $finished = null ) {
		if ( ! get_option( self::OPTION ) ) {
			return;
		}

		$ended = $finished instanceof Job ? $finished->id() : '';

		foreach ( Paths::list_running_job_ids() as $id ) {
			if ( $id === $ended ) {
				continue;
			}

			$job = Job::load( $id );

			if ( ! is_wp_error( $job ) && 'running' === $job->get( 'status' ) ) {
				return;
			}
		}

		self::write( array() );
		delete_option( self::OPTION );
	}

	/**
	 * Whether this is LiteSpeed and the rule could not be written, so background
	 * backups may stop until a tab is left open.
	 *
	 * @return bool
	 */
	public static function has_problem() {
		return (bool) get_option( self::PROBLEM );
	}

	/**
	 * Writes the block (or empties it) in the site's .htaccess.
	 *
	 * @param string[] $lines What goes between the markers.
	 * @return bool Whether it was written.
	 */
	private static function write( array $lines ) {
		if ( ! function_exists( 'insert_with_markers' ) || ! function_exists( 'got_mod_rewrite' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$home = get_home_path();
		$file = $home . '.htaccess';

		// An empty block on a site that never had one is nothing to clear.
		if ( ! $lines && ! file_exists( $file ) ) {
			return true;
		}

		if ( file_exists( $file ) ? ! wp_is_writable( $file ) : ! wp_is_writable( $home ) ) {
			return false;
		}

		return (bool) insert_with_markers( $file, self::MARKER, $lines );
	}
}
