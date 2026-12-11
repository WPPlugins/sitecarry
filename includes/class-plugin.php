<?php
/**
 * Plugin wiring.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deliberately thin: it decides what loads, and nothing else.
 */
final class Plugin {

	/**
	 * Boots the pieces this request actually needs.
	 */
	public function __construct() {
		// No load_plugin_textdomain() call: since WordPress 4.6 translations for a
		// plugin hosted on WordPress.org are loaded automatically under its slug.

		// Rides the watchdog rather than running per request: a fatal error during a
		// rehearsal leaves scratch tables behind, and left alone they would end up
		// inside every later backup.
		add_action( Background::WATCHDOG, array( Rehearsal::class, 'sweep' ) );
		// The tables a finished restore replaced, once they are old enough.
		add_action( Background::WATCHDOG, array( Restore::class, 'sweep' ) );
		add_action( Background::WATCHDOG, array( Restore::class, 'sweep_parts' ) );
		// Once an hour: a late backup, and what stopped backups left on disk.
		Health::init();

		// Always loaded: cron and the loopback runner are not admin requests, and a
		// background backup has to keep going with nobody logged in.
		Settings::seed_excludes();

		// The LiteSpeed rule comes out of .htaccess once the last job has ended.
		add_action( 'sitecarry_job_done', array( Litespeed::class, 'clear' ), 20 );
		add_action( 'sitecarry_job_failed', array( Litespeed::class, 'clear' ), 20 );

		new Background();
		new Schedule();
		new Rehearsal_Schedule();
		new Storage\Storage();
		new Notifier();
		new History();

		// On the command line a backup is one blocking loop with no execution limit,
		// which is what makes the whole cycle scriptable.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'sitecarry', Cli::class );
		}

		Restore::init();

		// Answers a migration link before WordPress draws anything; a request without one costs a single isset().
		Pull::init();
		Import::init();

		if ( is_admin() ) {
			new Admin\Admin();
		}
	}

	/**
	 * Whether this site's database is one a Sitecarry package can be restored into.
	 *
	 * The export is MySQL: `SHOW CREATE TABLE` schemas, hex literals, MySQL quoting —
	 * and the standalone installer restores it through mysqli. On SQLite (WordPress
	 * Playground, and the SQLite integration plugin) a backup still appears to build,
	 * but what comes out cannot be restored. A backup that cannot be restored is
	 * worse than no backup, so the plugin says so instead.
	 *
	 * @return string The reason backups are unavailable, or an empty string.
	 */
	public static function database_problem() {
		global $wpdb;

		return self::database_problem_for(
			is_object( $wpdb ) ? get_class( $wpdb ) : '',
			defined( 'DB_ENGINE' ) ? (string) DB_ENGINE : '',
			is_object( $wpdb ) && method_exists( $wpdb, 'db_server_info' ) ? (string) @$wpdb->db_server_info() : '' // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A driver that cannot answer must not be a fatal error.
		);
	}

	/**
	 * The decision above, without touching the database. Pure, so it is testable.
	 *
	 * @param string $class  Class name of the $wpdb object.
	 * @param string $engine DB_ENGINE, where the host defines one.
	 * @param string $server Server version string the driver reports.
	 * @return string
	 */
	public static function database_problem_for( $class, $engine, $server ) {
		$sqlite = false !== stripos( $class, 'sqlite' )
			|| false !== stripos( $server, 'sqlite' )
			|| ( '' !== $engine && 'mysql' !== strtolower( $engine ) );

		if ( ! $sqlite ) {
			return '';
		}

		return __( 'Sitecarry needs MySQL or MariaDB. This site stores its content in a different database engine (SQLite), which this plugin cannot export in a form it could restore — so backups are switched off rather than producing a package that would not work.', 'sitecarry' );
	}
	/**
	 * Options a job runs with when nothing else is specified.
	 *
	 * @return array
	 */
	public static function default_options() {
		// Read from the saved settings so a scheduled backup and a manual one are
		// built exactly the same way.
		$choice = (string) Settings::get( 'compression' );

		$defaults = array(
			'all_tables'      => (bool) Settings::get( 'all_tables' ),
			'skip_transients' => (bool) Settings::get( 'skip_transients' ),
			'max_file_mb'     => (int) Settings::get( 'max_file_mb' ),
			'exclude'         => (array) Settings::get( 'exclude' ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Not a query argument: this is the list of file paths the backup skips. The plugin never calls get_posts().
			// Resolved to a deflate level here, so the job carries a number and the
			// archive writer never has to know about settings.
			'compression'     => isset( Settings::COMPRESSION[ $choice ] ) ? Settings::COMPRESSION[ $choice ] : 6,
		);

		/**
		 * Filters the default job options, used by scheduled and remote-triggered runs.
		 *
		 * @param array $defaults Default options.
		 */
		return (array) apply_filters( 'sitecarry_job_defaults', $defaults );
	}

	/**
	 * Formats a byte count for display.
	 *
	 * @param int $bytes Byte count.
	 * @return string
	 */
	public static function format_bytes( $bytes ) {
		$formatted = size_format( max( 0, (int) $bytes ), 1 );

		return $formatted ? $formatted : '0 B';
	}
}
