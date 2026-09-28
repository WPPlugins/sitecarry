<?php
/**
 * Putting a package back, from inside WordPress.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Exception messages here are not output. One reaches a screen only after being
 * escaped at the point of display — esc_html() at the wp_die in PHP, and
 * `element.textContent` in admin.js, which cannot render markup at all. Escaping
 * at the throw site as well would double-escape those, and would put HTML entities
 * into log files, WP-CLI output and failure emails.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * A restore onto a different server cannot happen inside WordPress — there is no
 * WordPress there yet — and that is what the downloadable installer is for. This is
 * the other case, and the common one: putting *this* site back to what a package
 * holds, from the screen, without anyone touching FTP.
 *
 * The order is chosen so that the site is never half-restored:
 *
 *   safety    a fresh package first, so there is always a way back
 *   database  imported into scratch tables — if it fails, nothing live was touched
 *   swap      one RENAME TABLE moves the whole set into place, atomically
 *   files     extracted over the site through WP_Filesystem, resumable
 *   finish    URLs, rewrite rules, caches, and the old tables left for a few days
 *
 * Nothing here writes PHP to disk: the archive's own files go back where they came
 * from, and that is all.
 */
final class Restore {

	/** Tables are imported under this before being swapped into place. */
	const STAGE_PREFIX = 'scyres_';

	/** The site's own tables are kept under this after a swap. */
	const OLD_PREFIX = 'scyold_';

	/** How long the replaced tables are kept, in seconds. */
	const KEEP_OLD = 172800;

	/** Option holding the running restore, which also gates the front end. */
	const RUNNING = 'sitecarry_restoring';

	/** Paths never written by a restore, relative to the site root. */
	const KEEP = array(
		// Never in a package, and the live one is what this site connects with.
		'wp-config.php',
		// The packages themselves, including the safety one taken minutes ago.
		'wp-content/uploads/sitecarry',
		// This code is running; it is left exactly as it is.
		'wp-content/plugins/sitecarry',
	);

	/**
	 * Registers the guard that keeps the site still while a restore runs.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'guard' ), 0 );
	}

	/**
	 * Holds the site closed while its files and tables are being replaced.
	 *
	 * No `.maintenance` file is written: a plugin has no business writing into the
	 * site root, and this does the same job from inside.
	 */
	public static function guard() {
		$running = (array) get_option( self::RUNNING, array() );

		if ( empty( $running['id'] ) ) {
			return;
		}

		// A restore that died leaves this behind; it must not lock the site out.
		if ( time() - (int) ( $running['at'] ?? 0 ) > HOUR_IN_SECONDS ) {
			delete_option( self::RUNNING );

			return;
		}

		// Cron would write into tables that are about to be renamed.
		if ( wp_doing_cron() ) {
			exit;
		}

		if ( is_admin() || wp_doing_ajax() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}

		wp_die(
			esc_html__( 'This site is being restored from a backup. It will be back in a few minutes.', 'sitecarry' ),
			esc_html__( 'Restoring', 'sitecarry' ),
			array(
				'response'  => 503,
				'back_link' => false,
			)
		);
	}

	/**
	 * Everything that must be true before a single byte is touched.
	 *
	 * @param string $id Job id.
	 * @return string[] Reasons this cannot run. Empty means it can.
	 */
	public static function preflight( $id ) {
		global $wpdb;

		$problems = array();
		$manifest = self::manifest( $id );

		if ( is_wp_error( $manifest ) ) {
			return array( $manifest->get_error_message() );
		}

		if ( 'incremental' === ( $manifest['chain']['type'] ?? '' ) ) {
			$problems[] = __( 'Restoring a chain from here is not supported yet. Pick the most recent full backup, or use the installer.', 'sitecarry' );
		}

		if ( is_multisite() ) {
			$problems[] = __( 'This is a multisite network. Restore it with the installer instead.', 'sitecarry' );
		}

		$origin = untrailingslashit( (string) ( $manifest['site']['site_url'] ?? '' ) );

		// A package from somewhere else is a migration: every URL inside the database
		// has to be rewritten, and the installer is what does that properly.
		if ( '' !== $origin && $origin !== untrailingslashit( site_url() ) ) {
			$problems[] = sprintf(
				/* translators: %s: the address the package was taken from. */
				__( 'This package was taken on %s. Restoring it here would be a migration, which the downloadable installer does — it rewrites every address inside the database.', 'sitecarry' ),
				$origin
			);
		}

		$problem = Plugin::database_problem();

		if ( '' !== $problem ) {
			$problems[] = $problem;
		}

		$archive = Paths::job_file( $id, 'archive.zip' );

		if ( is_wp_error( $archive ) || ! is_readable( $archive ) ) {
			$problems[] = __( 'The package archive is not on this server any more. Download it from your storage and use the installer.', 'sitecarry' );

			return $problems;
		}

		$verified = Verifier::inspect( $archive, isset( $manifest['archive'] ) ? (array) $manifest['archive'] : array() );

		if ( empty( $verified['ok'] ) ) {
			$problems[] = __( 'This package does not verify, so it will not be restored. Take a fresh backup.', 'sitecarry' );
		}

		// Extraction needs room for what comes out, not for the archive again.
		$free   = @disk_free_space( Paths::site_root() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- hosts that hide this answer false, which is handled below.
		$needed = (int) ( $manifest['files']['bytes'] ?? 0 );

		if ( false !== $free && $needed > 0 && $free < $needed * 1.2 ) {
			$problems[] = sprintf(
				/* translators: 1: space needed, 2: space free. */
				__( 'Not enough disk space: this needs about %1$s and %2$s is free.', 'sitecarry' ),
				size_format( $needed * 1.2 ),
				size_format( $free )
			);
		}

		if ( ! self::filesystem() ) {
			$problems[] = __( 'WordPress cannot write to this site\'s files on its own here. Use the installer instead.', 'sitecarry' );
		}

		// The swap needs more than the export does: the site's own tables are renamed
		// out of the way, so the account has to be allowed to rename.
		$probe = 'scyres_probe_' . wp_generate_password( 6, false );
		$made  = $wpdb->query( $wpdb->prepare( 'CREATE TABLE %i ( id INT )', $probe ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

		if ( false === $made ) {
			$problems[] = __( 'This site\'s database account cannot create tables, which a restore needs.', 'sitecarry' );
		} else {
			$renamed = $wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $probe, $probe . '_x' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

			if ( false === $renamed ) {
				$problems[] = __( 'This site\'s database account cannot rename tables, which the swap needs.', 'sitecarry' );
			}

			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', false === $renamed ? $probe : $probe . '_x' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}

		return $problems;
	}

	/**
	 * Begins a restore, after the preflight agrees.
	 *
	 * @param string $id      Job id.
	 * @param array  $options safety: whether to take a package first.
	 * @return array|\WP_Error Opening state.
	 */
	public static function start( $id, array $options = array() ) {
		if ( ! Paths::is_valid_job_id( $id ) ) {
			return new \WP_Error( 'sitecarry_bad_id', __( 'Invalid backup id.', 'sitecarry' ) );
		}

		if ( '' !== Background::running_job_id() ) {
			return new \WP_Error( 'sitecarry_busy', __( 'A backup is running. Restore once it has finished.', 'sitecarry' ) );
		}

		$problems = self::preflight( $id );

		if ( $problems ) {
			return new \WP_Error( 'sitecarry_preflight', implode( ' ', $problems ) );
		}

		$manifest = self::manifest( $id );

		$state = array(
			'id'         => $id,
			'step'       => empty( $options['safety'] ) ? 'database' : 'safety',
			'started_at' => time(),
			'origin'     => (string) ( $manifest['database']['prefix'] ?? '' ),
			'safety'     => '',
			'sql_offset' => 0,
			'statements' => 0,
			'entry'      => 0,
			'files'      => 0,
			'skipped'    => 0,
			'swapped'    => false,
			'log'        => array(),
		);

		self::save( $id, $state );
		update_option( self::RUNNING, array( 'id' => $id, 'at' => time() ), false );

		return $state;
	}

	/**
	 * Advances the restore by one budgeted slice.
	 *
	 * @param string $id Job id.
	 * @return array|\WP_Error Progress, carrying `done` once finished.
	 */
	public static function tick( $id ) {
		$state = self::state( $id );

		if ( ! $state ) {
			return new \WP_Error( 'sitecarry_restore_none', __( 'No restore is in progress.', 'sitecarry' ) );
		}

		$budget = Budget::from_environment();

		// The option's timestamp is what stops a dead restore locking the site out,
		// so every tick says it is still alive.
		update_option( self::RUNNING, array( 'id' => $id, 'at' => time() ), false );

		try {
			switch ( $state['step'] ) {
				case 'safety':
					$state = self::step_safety( $state, $budget );
					break;
				case 'database':
					$state = self::step_database( $state, $budget );
					break;
				case 'swap':
					$state = self::step_swap( $state );
					break;
				case 'files':
					$state = self::step_files( $state, $budget );
					break;
				case 'finish':
					$state = self::step_finish( $state );
					break;
				default:
					$state['step'] = 'done';
			}
		} catch ( \Throwable $e ) {
			$state['step']  = 'failed';
			$state['error'] = $e->getMessage();
		}

		if ( in_array( $state['step'], array( 'done', 'failed' ), true ) ) {
			delete_option( self::RUNNING );
			self::finish( $state );
		}

		self::save( $id, $state );

		return self::progress( $state );
	}

	/**
	 * A package of the site as it is now, so there is always a way back.
	 *
	 * @param array  $state  Restore state.
	 * @param Budget $budget Time slice.
	 * @return array
	 */
	private static function step_safety( array $state, Budget $budget ) {
		if ( '' === $state['safety'] ) {
			$job = Job::create( Plugin::default_options(), false );

			if ( is_wp_error( $job ) ) {
				throw new \RuntimeException( $job->get_error_message() );
			}

			$state['safety'] = $job->id();
			$state['log'][]  = __( 'Taking a backup of the site as it is now.', 'sitecarry' );

			return $state;
		}

		$job = Job::load( $state['safety'] );

		if ( is_wp_error( $job ) ) {
			throw new \RuntimeException( $job->get_error_message() );
		}

		$runner   = new Runner();
		$progress = $runner->tick( $job, $budget );

		if ( 'error' === $progress['status'] ) {
			throw new \RuntimeException( $progress['message'] );
		}

		if ( 'running' !== $progress['status'] ) {
			$state['step']  = 'database';
			$state['log'][] = __( 'The safety backup is complete.', 'sitecarry' );
		}

		return $state;
	}

	/**
	 * The package's database, into tables of its own.
	 *
	 * @param array  $state  Restore state.
	 * @param Budget $budget Time slice.
	 * @return array
	 */
	private static function step_database( array $state, Budget $budget ) {
		global $wpdb;

		$archive = Paths::job_file( $state['id'], 'archive.zip' );

		if ( is_wp_error( $archive ) ) {
			throw new \RuntimeException( $archive->get_error_message() );
		}

		if ( 0 === (int) $state['sql_offset'] && 0 === (int) $state['statements'] ) {
			// A previous attempt may have left its own half-built set behind.
			self::drop_prefix( self::STAGE_PREFIX );
		}

		$cursor = array(
			'offset'     => (int) $state['sql_offset'],
			'statements' => (int) $state['statements'],
		);

		$result = Sql_Import::tick( $archive, $cursor, $budget, (string) $state['origin'], self::STAGE_PREFIX );

		$state['sql_offset'] = $cursor['offset'];
		$state['statements'] = $cursor['statements'];

		if ( '' !== $result['error'] ) {
			self::drop_prefix( self::STAGE_PREFIX );

			throw new \RuntimeException( $result['error'] );
		}

		if ( ! $result['done'] ) {
			return $state;
		}

		if ( ! Sql_Import::move_prefix_in_data( (string) $state['origin'], self::STAGE_PREFIX ) ) {
			self::drop_prefix( self::STAGE_PREFIX );

			throw new \RuntimeException( __( 'The imported tables could not be moved onto this site\'s prefix.', 'sitecarry' ) );
		}

		// An import that produced no options table is not a WordPress database, and
		// swapping it in would leave a site that cannot boot.
		if ( ! self::table_exists( self::STAGE_PREFIX . 'options' ) ) {
			self::drop_prefix( self::STAGE_PREFIX );

			throw new \RuntimeException( __( 'The package\'s database export is missing its options table, so it was not swapped in.', 'sitecarry' ) );
		}

		$state['step']  = 'swap';
		$state['log'][] = sprintf(
			/* translators: %s: number of SQL statements. */
			__( '%s statements imported into tables of their own.', 'sitecarry' ),
			number_format_i18n( $cursor['statements'] )
		);

		return $state;
	}

	/**
	 * One statement, and the site is running on the package's data.
	 *
	 * @param array $state Restore state.
	 * @return array
	 */
	private static function step_swap( array $state ) {
		global $wpdb;

		$staged = self::tables( self::STAGE_PREFIX );

		if ( ! $staged ) {
			throw new \RuntimeException( __( 'The imported tables went missing before they could be swapped in.', 'sitecarry' ) );
		}

		$live  = $wpdb->prefix;
		$moves = array();
		$args  = array();

		foreach ( $staged as $table ) {
			$bare = substr( $table, strlen( self::STAGE_PREFIX ) );

			// The site's own table steps aside only if it is there to step aside.
			if ( self::table_exists( $live . $bare ) ) {
				$moves[] = '%i TO %i';
				$args[]  = $live . $bare;
				$args[]  = self::OLD_PREFIX . $bare;
			}

			$moves[] = '%i TO %i';
			$args[]  = $table;
			$args[]  = $live . $bare;
		}

		// MySQL renames the whole list atomically, so there is no moment where the
		// site is looking at half of each set.
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session setting.
		$renamed = $wpdb->query( $wpdb->prepare( 'RENAME TABLE ' . implode( ', ', $moves ), $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- only placeholders; the table count decides how many.
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session setting.

		if ( false === $renamed ) {
			self::drop_prefix( self::STAGE_PREFIX );

			throw new \RuntimeException( __( 'The database could not be swapped in, so nothing was changed.', 'sitecarry' ) );
		}

		$state['swapped'] = true;
		$state['step']    = 'files';
		$state['log'][]   = sprintf(
			/* translators: %s: number of tables. */
			__( '%s tables swapped in. The site you had is kept beside them for two days.', 'sitecarry' ),
			number_format_i18n( count( $staged ) )
		);

		wp_cache_flush();

		return $state;
	}

	/**
	 * The package's files, back over the site.
	 *
	 * @param array  $state  Restore state.
	 * @param Budget $budget Time slice.
	 * @return array
	 */
	private static function step_files( array $state, Budget $budget ) {
		$archive = Paths::job_file( $state['id'], 'archive.zip' );
		$zip     = new \ZipArchive();

		if ( is_wp_error( $archive ) || true !== $zip->open( $archive ) ) {
			throw new \RuntimeException( __( 'The archive could not be opened.', 'sitecarry' ) );
		}

		$filesystem = self::filesystem();

		if ( ! $filesystem ) {
			$zip->close();

			throw new \RuntimeException( __( 'WordPress cannot write to this site\'s files.', 'sitecarry' ) );
		}

		$root  = Paths::site_root();
		$total = $zip->numFiles;
		$index = (int) $state['entry'];

		while ( $index < $total && ! $budget->expired() ) {
			$name = $zip->getNameIndex( $index );
			++$index;

			if ( false === $name || '' === $name ) {
				continue;
			}

			// Everything the site is made of sits under www/ in a package; the
			// database export and the manifest sit beside it and are not files of
			// the site.
			if ( 0 !== strpos( $name, 'www/' ) ) {
				continue;
			}

			$relative = substr( $name, 4 );

			if ( '' === $relative || self::is_kept( $relative ) ) {
				++$state['skipped'];
				continue;
			}

			$target = $root . $relative;

			if ( '/' === substr( $name, -1 ) ) {
				$filesystem->mkdir( untrailingslashit( $target ), FS_CHMOD_DIR );
				continue;
			}

			$filesystem->mkdir( dirname( $target ), FS_CHMOD_DIR );

			$contents = $zip->getFromIndex( $index - 1 );

			if ( false === $contents ) {
				++$state['skipped'];
				continue;
			}

			if ( ! $filesystem->put_contents( $target, $contents, FS_CHMOD_FILE ) ) {
				$zip->close();

				throw new \RuntimeException(
					sprintf(
						/* translators: %s: file path. */
						__( 'Could not write %s. The restore stopped there and can be resumed.', 'sitecarry' ),
						$relative
					)
				);
			}

			++$state['files'];
		}

		$zip->close();

		$state['entry'] = $index;

		if ( $index >= $total ) {
			$state['step']  = 'finish';
			$state['log'][] = sprintf(
				/* translators: 1: files written, 2: files left alone. */
				__( '%1$s files restored, %2$s left alone.', 'sitecarry' ),
				number_format_i18n( $state['files'] ),
				number_format_i18n( $state['skipped'] )
			);
		}

		return $state;
	}

	/**
	 * Addresses, rewrite rules, caches.
	 *
	 * @param array $state Restore state.
	 * @return array
	 */
	private static function step_finish( array $state ) {
		// The address cannot have changed: preflight refuses a package from anywhere
		// else, so there is nothing in the database to rewrite.
		update_option( 'siteurl', untrailingslashit( site_url() ) );
		update_option( 'home', untrailingslashit( home_url() ) );

		flush_rewrite_rules( false );
		wp_cache_flush();

		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed's own hook.

		$state['step']  = 'done';
		$state['log'][] = __( 'Finished. The site is running on this package.', 'sitecarry' );

		return $state;
	}

	/**
	 * @param string $id Job id.
	 * @return array|\WP_Error The package's manifest.
	 */
	private static function manifest( $id ) {
		$path = Paths::job_file( $id, 'manifest.json' );

		if ( is_wp_error( $path ) || ! is_readable( $path ) ) {
			return new \WP_Error( 'sitecarry_no_manifest', __( 'That package has no manifest, so it cannot be restored.', 'sitecarry' ) );
		}

		$manifest = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return is_array( $manifest )
			? $manifest
			: new \WP_Error( 'sitecarry_bad_manifest', __( 'That package has an unreadable manifest.', 'sitecarry' ) );
	}
	/**
	 * Drops the tables a previous attempt left behind, and the ones replaced two
	 * days ago.
	 *
	 * @return int Tables dropped.
	 */
	public static function sweep() {
		$state = get_option( 'sitecarry_restore_swept', 0 );

		if ( time() - (int) $state < HOUR_IN_SECONDS ) {
			return 0;
		}

		update_option( 'sitecarry_restore_swept', time(), false );

		$last = (int) get_option( 'sitecarry_restore_finished', 0 );

		if ( 0 === $last || time() - $last < self::KEEP_OLD ) {
			return 0;
		}

		return self::drop_prefix( self::OLD_PREFIX );
	}

	/**
	 * @param string $prefix Prefix to drop entirely.
	 * @return int Tables dropped.
	 */
	private static function drop_prefix( $prefix ) {
		global $wpdb;

		$dropped = 0;

		// Nothing outside the two prefixes this class owns may ever be dropped.
		if ( self::STAGE_PREFIX !== $prefix && self::OLD_PREFIX !== $prefix ) {
			return 0;
		}

		foreach ( self::tables( $prefix ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			++$dropped;
		}

		return $dropped;
	}

	/**
	 * @param string $prefix Prefix to list.
	 * @return string[]
	 */
	private static function tables( $prefix ) {
		global $wpdb;

		$tables = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_values(
			array_filter(
				$tables,
				static function ( $table ) use ( $prefix ) {
					return 0 === strpos( (string) $table, $prefix );
				}
			)
		);
	}

	/**
	 * @param string $table Table name.
	 * @return bool
	 */
	private static function table_exists( $table ) {
		global $wpdb;

		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * @param string $relative Path inside the site.
	 * @return bool Whether the restore must leave it alone.
	 */
	public static function is_kept( $relative ) {
		foreach ( self::KEEP as $kept ) {
			if ( $relative === $kept || 0 === strpos( $relative, $kept . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return \WP_Filesystem_Base|false The filesystem, if WordPress has one that
	 *                                   works without asking for credentials.
	 */
	private static function filesystem() {
		global $wp_filesystem;

		if ( $wp_filesystem instanceof \WP_Filesystem_Base ) {
			return $wp_filesystem;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';

		if ( 'direct' !== get_filesystem_method() ) {
			return false;
		}

		return WP_Filesystem() ? $wp_filesystem : false;
	}

	/**
	 * @param array $state Restore state.
	 * @return array What the screen shows.
	 */
	private static function progress( array $state ) {
		$steps = array(
			'safety'   => __( 'Backing up the site as it is now…', 'sitecarry' ),
			'database' => __( 'Importing the database…', 'sitecarry' ),
			'swap'     => __( 'Swapping the database in…', 'sitecarry' ),
			'files'    => __( 'Putting the files back…', 'sitecarry' ),
			'finish'   => __( 'Finishing up…', 'sitecarry' ),
			'done'     => __( 'Restored.', 'sitecarry' ),
			'failed'   => __( 'The restore stopped.', 'sitecarry' ),
		);

		return array(
			'step'    => $state['step'],
			'label'   => $steps[ $state['step'] ] ?? $state['step'],
			'log'     => array_slice( (array) $state['log'], -6 ),
			'error'   => (string) ( $state['error'] ?? '' ),
			'swapped' => ! empty( $state['swapped'] ),
			'safety'  => (string) $state['safety'],
			'done'    => in_array( $state['step'], array( 'done', 'failed' ), true ),
		);
	}

	/**
	 * Writes the outcome where it will outlive the packages.
	 *
	 * @param array $state Restore state.
	 * @return void
	 */
	private static function finish( array $state ) {
		$ok = 'done' === $state['step'];

		if ( $ok ) {
			update_option( 'sitecarry_restore_finished', time(), false );
		}

		History::record(
			'restore',
			(string) $state['id'],
			$ok,
			$ok
				? sprintf(
					/* translators: 1: files restored, 2: statements imported. */
					__( '%1$s files and %2$s database statements.', 'sitecarry' ),
					number_format_i18n( (int) $state['files'] ),
					number_format_i18n( (int) $state['statements'] )
				)
				: (string) ( $state['error'] ?? '' )
		);
	}

	/**
	 * @param string $id Job id.
	 * @return array|null
	 */
	public static function state( $id ) {
		$path = Paths::job_file( $id, 'restore_state.json' );

		if ( is_wp_error( $path ) || ! is_readable( $path ) ) {
			return null;
		}

		$state = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return is_array( $state ) ? $state : null;
	}

	/**
	 * @param string $id    Job id.
	 * @param array  $state Restore state.
	 * @return void
	 */
	private static function save( $id, array $state ) {
		$path = Paths::job_file( $id, 'restore_state.json' );

		if ( ! is_wp_error( $path ) ) {
			file_put_contents( $path, (string) wp_json_encode( $state ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}
}
