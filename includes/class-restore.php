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

	/**
	 * File holding the running restore, which also gates the front end.
	 *
	 * Not an option: an option lives in the table the restore replaces, and is read
	 * through an object cache that a visitor's request can refill with the old value
	 * after the restore has deleted it — which held a finished site closed for an
	 * hour. The storage folder is never overwritten by a restore and never cached.
	 */
	const LOCK = 'restore.lock';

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
	 * @return array The running restore — id, at, swapped — or an empty array.
	 */
	public static function running() {
		$path = Paths::storage_dir() . self::LOCK;

		// Asked on every front-end request, so the ordinary answer costs one stat.
		if ( ! is_file( $path ) ) {
			return array();
		}

		$running = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return is_array( $running ) ? $running : array();
	}

	/**
	 * @param string $id      Job id being restored.
	 * @param bool   $swapped Whether the live tables have been replaced yet.
	 * @return void
	 */
	private static function hold( $id, $swapped ) {
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			Paths::storage_dir() . self::LOCK,
			(string) wp_json_encode(
				array(
					'id'      => $id,
					'at'      => time(),
					'swapped' => (bool) $swapped,
				)
			),
			LOCK_EX
		);
	}

	/**
	 * @return void
	 */
	private static function release() {
		wp_delete_file( Paths::storage_dir() . self::LOCK );
	}

	/**
	 * Registers the guard that keeps the site still while a restore runs.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'guard' ), 0 );

		// Called now rather than hooked: this already runs on plugins_loaded, before
		// init, so the roles are right by the time anyone's capabilities are read.
		self::repair_lockout();
	}

	/**
	 * Gives a site locked out by a 1.34.0 restore its administrators back.
	 *
	 * That restore left the roles option and every capability key under the scratch
	 * prefix, so nobody on the site had a role and wp-admin refused everyone. Its
	 * owner cannot reach any screen to fix it from, so it is repaired on the first
	 * request after the update, whatever that request is.
	 *
	 * On a healthy site this costs one lookup in options WordPress has already
	 * loaded: the roles option is autoloaded, and only its absence goes further.
	 *
	 * @return bool Whether anything was repaired.
	 */
	public static function repair_lockout() {
		global $wpdb;

		if ( get_option( $wpdb->prefix . 'user_roles' ) ) {
			return false;
		}

		// Only the exact mark that restore left is repaired; a site missing its roles
		// for any other reason is none of this plugin's business.
		$stranded = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- runs only on a site with no roles option at all.
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name = %s', $wpdb->options, self::STAGE_PREFIX . 'user_roles' )
		);

		if ( ! $stranded ) {
			return false;
		}

		Sql_Import::move_prefix_in_data( self::STAGE_PREFIX, $wpdb->prefix );
		wp_cache_flush();

		return true;
	}

	/**
	 * Holds the site closed while its files and tables are being replaced.
	 *
	 * No `.maintenance` file is written: a plugin has no business writing into the
	 * site root, and this does the same job from inside.
	 */
	public static function guard() {
		$running = self::running();

		if ( empty( $running['id'] ) ) {
			return;
		}

		// A restore that died leaves this behind; it must not lock the site out. How
		// long it may stay depends on what it had already done: before the swap the
		// site is untouched and there is nothing to protect, so the wait is short.
		$stale = empty( $running['swapped'] ) ? 5 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS;

		if ( time() - (int) ( $running['at'] ?? 0 ) > $stale ) {
			self::release();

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
	 * @param string $id     Job id.
	 * @param bool   $import Whether this is a package from another site, which is allowed
	 *                       to differ in address: the restore then rewrites every address.
	 * @return string[] Reasons this cannot run. Empty means it can.
	 */
	public static function preflight( $id, $import = false ) {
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

		// A package from somewhere else is a migration: every address inside the
		// database has to be rewritten. The Restore tab does that, and says so first.
		if ( ! $import && '' !== $origin && $origin !== untrailingslashit( site_url() ) ) {
			$problems[] = sprintf(
				/* translators: %s: the address the package was taken from. */
				__( 'This package was taken on %s. Bring it in from the Restore tab instead: that changes every address inside the database to this site\'s.', 'sitecarry' ),
				$origin
			);
		}

		$problem = Plugin::database_problem();

		if ( '' !== $problem ) {
			$problems[] = $problem;
		}

		$archive = Paths::job_file( $id, 'archive.zip' );
		$fetch   = null;

		if ( is_wp_error( $archive ) || ! is_readable( $archive ) ) {
			// Retention prunes the local archive long before the copy in storage, so a
			// package that is only remote is the ordinary case, not an edge one.
			$fetch = self::remote_source( $manifest );

			if ( ! $fetch ) {
				$problems[] = self::no_archive_reason( $manifest );

				return $problems;
			}
		}

		if ( ! $fetch ) {
			$verified = Verifier::inspect( $archive, isset( $manifest['archive'] ) ? (array) $manifest['archive'] : array() );

			if ( empty( $verified['ok'] ) ) {
				$problems[] = __( 'This package does not verify, so it will not be restored. Take a fresh backup.', 'sitecarry' );
			}
		}

		// Extraction needs room for what comes out, plus the archive itself when that
		// has to be brought back from storage first.
		$free   = @disk_free_space( Paths::site_root() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- hosts that hide this answer false, which is handled below.
		$needed = (int) ( $manifest['files']['bytes'] ?? 0 ) + ( $fetch ? (int) $fetch['bytes'] : 0 );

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
	 * @param array  $options safety: whether to take a package first. import: the package is
	 *                        from another site, so addresses are rewritten and nobody is kept
	 *                        signed in. ticket_hash: sha256 of the secret that carries an
	 *                        import on once the swap has signed everyone out.
	 * @return array|\WP_Error Opening state.
	 */
	public static function start( $id, array $options = array() ) {
		if ( ! Paths::is_valid_job_id( $id ) ) {
			return new \WP_Error( 'sitecarry_bad_id', __( 'Invalid backup id.', 'sitecarry' ) );
		}

		if ( '' !== Background::running_job_id() ) {
			return new \WP_Error( 'sitecarry_busy', __( 'A backup is running. Restore once it has finished.', 'sitecarry' ) );
		}

		$running = self::running();

		if ( ! empty( $running['id'] ) && $running['id'] !== $id ) {
			return new \WP_Error(
				'sitecarry_restore_busy',
				__( 'Another restore is already running on this site. Let it finish before starting a different one.', 'sitecarry' )
			);
		}

		// The same restore, started again from a second tab, would reset its state
		// under the live one — and after the swap, a reset re-runs the swap and
		// drops the two-day copy of the site it replaced.
		if ( ! empty( $running['id'] ) && $running['id'] === $id ) {
			return new \WP_Error(
				'sitecarry_restore_busy',
				__( 'This restore is already running. Watch its progress on the Backups screen.', 'sitecarry' )
			);
		}

		$import   = ! empty( $options['import'] ) && ! empty( $options['ticket_hash'] );
		$problems = self::preflight( $id, $import );

		if ( $problems ) {
			return new \WP_Error( 'sitecarry_preflight', implode( ' ', $problems ) );
		}

		$manifest = self::manifest( $id );
		$archive  = Paths::job_file( $id, 'archive.zip' );
		$fetch    = array();

		if ( is_wp_error( $archive ) || ! is_readable( $archive ) ) {
			$fetch = (array) self::remote_source( is_wp_error( $manifest ) ? array() : $manifest );
		}

		// Where the restore proper begins, once the archive is on disk.
		$next = empty( $options['safety'] ) ? 'database' : 'safety';

		$state = array(
			'id'         => $id,
			'step'       => $fetch ? 'download' : $next,
			'next'       => $next,
			'fetch'      => $fetch,
			'started_at' => time(),
			'origin'     => (string) ( $manifest['database']['prefix'] ?? '' ),
			'safety'     => '',
			'fetched'    => 0,
			'sql_offset' => 0,
			'statements' => 0,
			'entry'      => 0,
			'files'      => 0,
			'skipped'    => 0,
			'swapped'    => false,
			// The person pressing the button. A restore replaces the users table with the
			// package's, and with it every login made since the package was taken. An
			// import from another site has no such person: its users are not this
			// site's, so nobody is kept signed in and a secret carries the rest.
			'user'        => $import ? 0 : get_current_user_id(),
			'import'      => $import,
			'ticket'      => $import ? (string) $options['ticket_hash'] : '',
			'home'        => untrailingslashit( home_url() ),
			'siteurl'     => untrailingslashit( site_url() ),
			'origin_home' => untrailingslashit( (string) ( $manifest['site']['home_url'] ?? '' ) ),
			'origin_site' => untrailingslashit( (string) ( $manifest['site']['site_url'] ?? '' ) ),
			'origin_path' => (string) ( $manifest['site']['abspath'] ?? '' ),
			'log'         => array(),
		);

		self::save( $id, $state );
		self::hold( $id, false );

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
			// A lock with no state behind it can never be carried on, and would hold
			// the screen on a restore that does not exist until it ran out.
			$running = self::running();

			if ( ( $running['id'] ?? '' ) === $id ) {
				self::release();
			}

			return new \WP_Error( 'sitecarry_restore_none', __( 'No restore is in progress.', 'sitecarry' ) );
		}

		// A restore that has ended is not carried on by asking again: that would mark a
		// stopped one finished. Carrying a stopped one on is resume()'s job.
		if ( in_array( $state['step'], array( 'done', 'failed' ), true ) ) {
			return self::progress( $state );
		}

		$budget = Budget::from_environment();

		// The option's timestamp is what stops a dead restore locking the site out, so
		// every tick says it is still alive — and whether the swap has happened, which
		// is what decides how long a silent one may hold the front end.
		self::hold( $id, ! empty( $state['swapped'] ) );

		try {
			switch ( $state['step'] ) {
				case 'download':
					$state = self::step_download( $state, $budget );
					break;
				case 'safety':
					$state = self::step_safety( $state, $budget );
					break;
				case 'database':
					$state = self::step_database( $state, $budget );
					break;
				case 'replace':
					$state = self::step_replace( $state, $budget );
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
			// Where it stopped, so that it can be carried on from there.
			$state['failed_at'] = $state['step'];
			$state['step']      = 'failed';
			$state['error']     = $e->getMessage();
		}

		if ( in_array( $state['step'], array( 'done', 'failed' ), true ) ) {
			self::release();
			self::finish( $state );
		}

		self::save( $id, $state );

		return self::progress( $state );
	}

	/**
	 * Brings the archive back from storage, a slice per request.
	 *
	 * Nothing else has happened yet when this runs: no safety backup, no tables, no
	 * files. A download that fails costs the site nothing, and the bytes already
	 * fetched are kept so the next attempt carries on rather than starting again.
	 *
	 * @param array  $state  Restore state.
	 * @param Budget $budget Time slice.
	 * @return array
	 * @throws \RuntimeException When the package cannot be fetched or does not verify.
	 */
	private static function step_download( array $state, Budget $budget ) {
		$fetch = (array) $state['fetch'];

		if ( empty( $fetch['key'] ) ) {
			throw new \RuntimeException( __( 'There is no copy of this package in storage to download.', 'sitecarry' ) );
		}

		$part    = Paths::job_file( $state['id'], 'archive.part' );
		$archive = Paths::job_file( $state['id'], 'archive.zip' );

		if ( is_wp_error( $part ) || is_wp_error( $archive ) ) {
			throw new \RuntimeException( __( 'Invalid backup id.', 'sitecarry' ) );
		}

		if ( empty( $state['log'] ) ) {
			$state['log'][] = sprintf(
				/* translators: 1: size of the package, 2: where it is stored. */
				__( 'Downloading the package (%1$s) from %2$s.', 'sitecarry' ),
				size_format( (int) $fetch['bytes'] ),
				self::provider_label( (string) $fetch['provider'] )
			);
		}

		$done = Storage\Storage::client()->fetch_into( (string) $fetch['key'], $part, microtime( true ) + $budget->remaining() );

		// The file grew inside this request, which is exactly what the stat cache
		// remembers wrongly.
		clearstatcache( true, $part );

		$state['fetched'] = file_exists( $part ) ? (int) filesize( $part ) : 0;

		if ( ! $done ) {
			return $state;
		}

		$filesystem = self::filesystem();

		// It becomes the package only once all of it is here, so an interrupted
		// download can never be mistaken for one that finished.
		if ( ! $filesystem || ! $filesystem->move( $part, $archive, true ) ) {
			throw new \RuntimeException( __( 'The package downloaded but could not be moved into place.', 'sitecarry' ) );
		}

		$manifest = self::manifest( $state['id'] );
		$expected = is_wp_error( $manifest ) ? array() : (array) ( $manifest['archive'] ?? array() );
		$verified = Verifier::inspect( $archive, $expected );

		if ( empty( $verified['ok'] ) ) {
			// This file is one this restore downloaded, and it is provably wrong: it
			// does not stay on disk looking like a package that could be restored.
			wp_delete_file( $archive );

			throw new \RuntimeException( __( 'The package that came back from storage does not verify, so nothing has been changed.', 'sitecarry' ) );
		}

		$state['log'][] = __( 'The package is here and verifies.', 'sitecarry' );
		$state['step']  = (string) $state['next'];

		return $state;
	}

	/**
	 * Where this package can be fetched from, when it is not on the server.
	 *
	 * @param array $manifest Package manifest.
	 * @return array|null key, bytes and provider, or null when it cannot be fetched.
	 */
	private static function remote_source( array $manifest ) {
		$remote   = isset( $manifest['remote'] ) ? (array) $manifest['remote'] : array();
		$key      = (string) ( $remote['key'] ?? '' );
		$provider = (string) ( $remote['provider'] ?? '' );

		if ( '' === $key || '' === $provider ) {
			return null;
		}

		// The credentials this site holds now are the only ones there are, so a site
		// pointed somewhere else since cannot reach the old copy.
		if ( $provider !== Storage\Storage::destination() ) {
			return null;
		}

		return array(
			'key'      => $key,
			'bytes'    => (int) ( $remote['bytes'] ?? 0 ),
			'provider' => $provider,
		);
	}

	/**
	 * Why a package with no local archive cannot be restored.
	 *
	 * @param array $manifest Package manifest.
	 * @return string
	 */
	private static function no_archive_reason( array $manifest ) {
		$remote   = isset( $manifest['remote'] ) ? (array) $manifest['remote'] : array();
		$provider = (string) ( $remote['provider'] ?? '' );

		if ( '' !== $provider && $provider !== Storage\Storage::destination() ) {
			return __( 'This package is only in storage that this site is no longer connected to. Point Sitecarry back at that destination, or download the archive and use the installer.', 'sitecarry' );
		}

		return __( 'The package archive is not on this server any more, and no copy in storage is recorded for it. Download it from wherever you keep it and use the installer.', 'sitecarry' );
	}

	/**
	 * What the screen should warn about before anyone agrees to a restore.
	 *
	 * @param string $id Job id.
	 * @return array Empty when the archive is already here.
	 */
	public static function download_note( $id ) {
		$archive = Paths::job_file( $id, 'archive.zip' );

		if ( ! is_wp_error( $archive ) && is_readable( $archive ) ) {
			return array();
		}

		$manifest = self::manifest( $id );

		if ( is_wp_error( $manifest ) ) {
			return array();
		}

		$fetch = self::remote_source( $manifest );

		if ( ! $fetch ) {
			return array();
		}

		return array(
			'size'  => size_format( (int) $fetch['bytes'] ),
			'where' => self::provider_label( (string) $fetch['provider'] ),
		);
	}

	/**
	 * @param string $provider Destination slug.
	 * @return string Name a person would recognise.
	 */
	private static function provider_label( $provider ) {
		switch ( $provider ) {
			case 'drive':
				return __( 'Google Drive', 'sitecarry' );
			case 'ftp':
				return __( 'your FTP server', 'sitecarry' );
			default:
				return __( 'your S3 storage', 'sitecarry' );
		}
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
			'foreign'    => (int) ( $state['foreign'] ?? 0 ),
		);

		$result = Sql_Import::tick( $archive, $cursor, $budget, (string) $state['origin'], self::STAGE_PREFIX );

		$state['sql_offset'] = $cursor['offset'];
		$state['statements'] = $cursor['statements'];
		$state['foreign']    = (int) ( $cursor['foreign'] ?? 0 );

		if ( '' !== $result['error'] ) {
			self::drop_prefix( self::STAGE_PREFIX );

			throw new \RuntimeException( $result['error'] );
		}

		if ( ! $result['done'] ) {
			return $state;
		}

		// Named for the prefix the tables will run under after the swap, updated in
		// the scratch tables where the rows are now. Naming them after the scratch
		// prefix is what locked every administrator out in 1.34.0.
		if ( ! Sql_Import::move_prefix_in_data( (string) $state['origin'], $wpdb->prefix, self::STAGE_PREFIX ) ) {
			self::drop_prefix( self::STAGE_PREFIX );

			throw new \RuntimeException( __( 'The imported tables could not be moved onto this site\'s prefix.', 'sitecarry' ) );
		}

		// An import that produced no options table is not a WordPress database, and
		// swapping it in would leave a site that cannot boot.
		if ( ! self::table_exists( self::STAGE_PREFIX . 'options' ) ) {
			self::drop_prefix( self::STAGE_PREFIX );

			throw new \RuntimeException( __( 'The package\'s database export is missing its options table, so it was not swapped in.', 'sitecarry' ) );
		}

		// "Every table" packages carry other prefixes too; those statements are not
		// run here (the staged set holds this site's own tables only) and belong to
		// the standalone installer. Said in the log, not silently dropped.
		if ( (int) ( $state['foreign'] ?? 0 ) > 0 ) {
			$state['log'][] = sprintf(
				/* translators: %s: number of statements. */
				__( '%s statements for tables outside this site\'s prefix were left out; the standalone installer restores those tables.', 'sitecarry' ),
				number_format_i18n( (int) $state['foreign'] )
			);
		}

		// A package from another site still points at that site everywhere. The
		// addresses are rewritten here, in the scratch tables, so a failure leaves
		// the live site untouched.
		$state['step']  = ! empty( $state['import'] ) && self::replace_map( $state ) ? 'replace' : 'swap';
		$state['log'][] = sprintf(
			/* translators: %s: number of SQL statements. */
			__( '%s statements imported into tables of their own.', 'sitecarry' ),
			number_format_i18n( $cursor['statements'] )
		);

		return $state;
	}

	/**
	 * What to search for and what to put there when a package comes from another site.
	 *
	 * @param array $state Restore state.
	 * @return array<string,string> Search => replace; empty when nothing changes.
	 */
	private static function replace_map( array $state ) {
		require_once SITECARRY_PLUGIN_DIR . 'includes/shared/sitecarry-replacer.php';

		$map = \Sitecarry_Replacer::map( (string) $state['origin_home'], (string) $state['home'], (string) $state['origin_path'], Paths::site_root() );

		// The site address and the home address can differ; whichever the package
		// used, content may point at it.
		if ( '' !== (string) $state['origin_site'] && $state['origin_site'] !== $state['origin_home'] ) {
			$map += \Sitecarry_Replacer::map( (string) $state['origin_site'], (string) $state['siteurl'], '', '' );
		}

		return $map;
	}

	/**
	 * Rewrites the old site's addresses and paths in the scratch tables.
	 *
	 * Serialized values are rewritten with their lengths corrected, which a plain
	 * search-and-replace would destroy. Only the tables this restore imported are
	 * touched, a slice at a time, so a database of any size gets through.
	 *
	 * @param array  $state  Restore state.
	 * @param Budget $budget Time slice.
	 * @return array
	 */
	private static function step_replace( array $state, Budget $budget ) {
		global $wpdb;

		$map = self::replace_map( $state );

		if ( ! $map ) {
			$state['step'] = 'swap';

			return $state;
		}

		if ( ! isset( $state['rep_tables'] ) ) {
			$state['rep_tables']  = self::tables( self::STAGE_PREFIX );
			$state['rep_index']   = 0;
			$state['rep_offset']  = 0;
			$state['rep_rows']    = 0;
			$state['rep_skipped'] = array();
		}

		$tables = (array) $state['rep_tables'];

		while ( ! $budget->expired() ) {
			$position = (int) $state['rep_index'];

			if ( $position >= count( $tables ) ) {
				$state['step']  = 'swap';
				$state['log'][] = sprintf(
					/* translators: %s: number of database rows. */
					__( 'Addresses changed in %s database rows.', 'sitecarry' ),
					number_format_i18n( (int) $state['rep_rows'] )
				);

				if ( $state['rep_skipped'] ) {
					$state['log'][] = sprintf(
						/* translators: %s: list of table names. */
						__( 'Left as they were, for having no primary key: %s.', 'sitecarry' ),
						implode( ', ', $state['rep_skipped'] )
					);
				}

				break;
			}

			$table   = (string) $tables[ $position ];
			$columns = self::replaceable_columns( $table );

			if ( ! $columns['keys'] || ! $columns['text'] ) {
				// Without a primary key there is no safe way to address one row.
				if ( ! $columns['keys'] ) {
					$state['rep_skipped'][] = $table;
				}

				$state['rep_index']  = $position + 1;
				$state['rep_offset'] = 0;
				continue;
			}

			$order  = implode( ', ', array_map( array( __CLASS__, 'quote_identifier' ), $columns['keys'] ) );
			$offset = (int) $state['rep_offset'];
			$rows   = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- a scratch table of this restore's own; the order list is quoted column names read from the table itself.
				$wpdb->prepare( 'SELECT * FROM %i ORDER BY ' . $order . ' LIMIT %d, 200', $table, $offset ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				ARRAY_A
			);

			foreach ( $rows as $row ) {
				$changes = array();

				foreach ( $columns['text'] as $column ) {
					if ( ! isset( $row[ $column ] ) ) {
						continue;
					}

					$replaced = \Sitecarry_Replacer::replace( $row[ $column ], $map );

					if ( $replaced !== $row[ $column ] ) {
						$changes[ $column ] = $replaced;
					}
				}

				if ( ! $changes ) {
					continue;
				}

				$where = array();

				foreach ( $columns['keys'] as $key ) {
					$where[ $key ] = $row[ $key ];
				}

				if ( false !== $wpdb->update( $table, $changes, $where ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one row of a scratch table.
					++$state['rep_rows'];
				}
			}

			$state['rep_offset'] = $offset + count( $rows );

			if ( count( $rows ) < 200 ) {
				$state['rep_index']  = $position + 1;
				$state['rep_offset'] = 0;
			}
		}

		return $state;
	}

	/**
	 * @param string $name Column name read from a table.
	 * @return string Quoted for use in a statement.
	 */
	private static function quote_identifier( $name ) {
		return '`' . str_replace( '`', '``', (string) $name ) . '`';
	}

	/**
	 * Which columns of a table can be rewritten, and how one row is addressed.
	 *
	 * @param string $table Table name.
	 * @return array{keys:string[],text:string[]}
	 */
	private static function replaceable_columns( $table ) {
		global $wpdb;

		$keys = array();
		$text = array();

		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A ) as $column ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a scratch table.
			if ( 'PRI' === $column['Key'] ) {
				$keys[] = $column['Field'];
			}

			// Only text. A real binary column may hold bytes that merely look like an
			// address, and rewriting those corrupts it.
			if ( preg_match( '/^(var)?char|text$|^(tiny|medium|long)text/', strtolower( (string) $column['Type'] ) ) ) {
				$text[] = $column['Field'];
			}
		}

		return array(
			'keys' => $keys,
			'text' => $text,
		);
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
			// A crash in the moments after the RENAME can leave the state saying
			// "swap" while the tables are already in place. Re-running the swap
			// then has nothing to rename; what it must not do is call that a
			// failure, which would strand a site that is actually fine.
			if ( ! empty( $state['swapped'] ) ) {
				$state['step'] = 'files';

				return $state;
			}

			throw new \RuntimeException( __( 'The imported tables went missing before they could be swapped in.', 'sitecarry' ) );
		}

		/*
		 * A second restore inside the two-day window would try to rename the live
		 * tables onto the set the previous one kept, and MySQL refuses to rename onto
		 * a name that exists — so the whole swap failed. Only one generation can live
		 * under one prefix, and the way back people actually want is the state they
		 * were in a minute ago, so the older set goes here.
		 */
		$dropped = self::drop_prefix( self::OLD_PREFIX );

		if ( self::tables( self::OLD_PREFIX ) ) {
			throw new \RuntimeException( __( 'The tables kept by an earlier restore could not be cleared, so this restore has not changed anything. Wait for them to expire, or ask your host to remove the scyold_ tables.', 'sitecarry' ) );
		}

		// A swap that signs the person doing it out for good is the lockout of 1.34.0
		// in another form. It is found now, while nothing has changed and the scratch
		// tables can simply be dropped, not after.
		$user     = (int) ( $state['user'] ?? 0 );
		$sessions = array();

		if ( $user > 0 ) {
			$problem = self::account_problem( $user );

			if ( '' !== $problem ) {
				self::drop_prefix( self::STAGE_PREFIX );

				throw new \RuntimeException( $problem );
			}

			$sessions = get_user_meta( $user, 'session_tokens', true );
		}

		// An import is about to put the other site's list of plugins and theme in place
		// while their files are still on their way. What this site runs now is kept, so
		// it can run on that in the meantime.
		if ( ! empty( $state['import'] ) ) {
			$state['pre_template']   = (string) get_option( 'template', '' );
			$state['pre_stylesheet'] = (string) get_option( 'stylesheet', '' );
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

		// Written to disk NOW, not when the tick ends: the swap is the one step
		// that must never look undone when it is done. A crash between here and
		// the tick's own save would otherwise leave a state that re-runs the
		// swap against tables that have already moved.
		$state['swapped'] = true;
		self::save( (string) $state['id'], $state );

		if ( ! self::roles_in_place() ) {
			Sql_Import::move_prefix_in_data( self::STAGE_PREFIX, $wpdb->prefix );

			if ( ! self::roles_in_place() ) {
				throw new \RuntimeException( __( 'The restored database has no user roles under this site\'s prefix, so nobody could administer it. Restore the safety backup, or use the installer.', 'sitecarry' ) );
			}

			$state['log'][] = __( 'User roles were under the wrong prefix and have been put back.', 'sitecarry' );
		}

		if ( $dropped > 0 ) {
			$state['log'][] = sprintf(
				/* translators: %s: number of tables. */
				__( 'Cleared %s tables an earlier restore had kept.', 'sitecarry' ),
				number_format_i18n( $dropped )
			);
		}

		$state['step']  = 'files';
		$state['log'][] = sprintf(
			/* translators: %s: number of tables. */
			__( '%s tables swapped in. The site you had is kept beside them for two days.', 'sitecarry' ),
			number_format_i18n( count( $staged ) )
		);

		wp_cache_flush();

		self::keep_session( $user, $sessions );

		if ( ! empty( $state['import'] ) ) {
			self::safe_mode( $state );
		}

		return $state;
	}

	/**
	 * Runs the site on Sitecarry alone and on the theme it had, until the files are here.
	 *
	 * The restored database names plugins and a theme whose files are only now being
	 * extracted. WordPress loads whatever those lists name on every request, including
	 * the ones that carry this restore on, so a half-extracted plugin was a fatal error
	 * in the middle of it. The package's own lists are kept in the state and put in
	 * place when everything is on disk. Sitecarry stays on the list: the rest of an
	 * import is carried on by its own endpoint.
	 *
	 * @param array $state Restore state, written back by reference.
	 * @return void
	 */
	private static function safe_mode( array &$state ) {
		$state['pkg_plugins']    = (array) get_option( 'active_plugins', array() );
		$state['pkg_template']   = (string) get_option( 'template', '' );
		$state['pkg_stylesheet'] = (string) get_option( 'stylesheet', '' );

		update_option( 'active_plugins', array( plugin_basename( SITECARRY_PLUGIN_FILE ) ) );

		if ( '' !== $state['pre_template'] ) {
			update_option( 'template', $state['pre_template'] );
			update_option( 'stylesheet', '' !== $state['pre_stylesheet'] ? $state['pre_stylesheet'] : $state['pre_template'] );
		}
	}

	/**
	 * Puts the package's own plugins and theme in place, now that their files are here.
	 *
	 * @param array $state Restore state.
	 * @return void
	 */
	private static function leave_safe_mode( array $state ) {
		$active = array_values( array_unique( array_merge( (array) ( $state['pkg_plugins'] ?? array() ), array( plugin_basename( SITECARRY_PLUGIN_FILE ) ) ) ) );

		update_option( 'active_plugins', $active );

		if ( ! empty( $state['pkg_template'] ) ) {
			update_option( 'template', (string) $state['pkg_template'] );
			update_option( 'stylesheet', '' !== (string) $state['pkg_stylesheet'] ? (string) $state['pkg_stylesheet'] : (string) $state['pkg_template'] );
		}
	}

	/**
	 * Whether the account doing the restore will still be able to administer the site
	 * afterwards — read from the scratch tables, before they are swapped in.
	 *
	 * The package carries the users table as it was. An account made since then does
	 * not exist in it, and one that was not an administrator then is not one now.
	 *
	 * @param int $user User id of the person restoring.
	 * @return string Why not, or an empty string.
	 */
	private static function account_problem( $user ) {
		global $wpdb;

		$current = wp_get_current_user();

		if ( ! $current->exists() || (int) $current->ID !== (int) $user ) {
			return '';
		}

		$login = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the scratch tables are this restore's own.
			$wpdb->prepare( 'SELECT user_login FROM %i WHERE ID = %d', self::STAGE_PREFIX . 'users', $user )
		);

		$caps = maybe_unserialize(
			$wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the scratch tables are this restore's own.
				$wpdb->prepare( 'SELECT meta_value FROM %i WHERE user_id = %d AND meta_key = %s', self::STAGE_PREFIX . 'usermeta', $user, $wpdb->prefix . 'capabilities' )
			)
		);

		if ( $login !== $current->user_login || ! is_array( $caps ) || empty( $caps['administrator'] ) ) {
			return __( 'Nothing has been changed. The account you are signed in with was not an administrator in this backup, or did not exist yet, so restoring it would sign you out of your own site. Sign in with an account that was an administrator when the backup was taken and try again.', 'sitecarry' );
		}

		return '';
	}

	/**
	 * Keeps the person who started the restore signed in.
	 *
	 * Their login lives in the users table, which has just been replaced by the
	 * package's, where a login made after the backup does not exist. Without this the
	 * very next request of the progress screen is refused and the files are never put
	 * back, on a site that is shut to everyone else until the hold expires.
	 *
	 * @param int   $user     User id.
	 * @param mixed $sessions What their session_tokens held before the swap.
	 * @return void
	 */
	private static function keep_session( $user, $sessions ) {
		if ( $user < 1 || ! is_array( $sessions ) || ! $sessions ) {
			return;
		}

		$restored = get_user_meta( $user, 'session_tokens', true );

		update_user_meta( $user, 'session_tokens', array_merge( is_array( $restored ) ? $restored : array(), $sessions ) );
		wp_cache_delete( $user, 'user_meta' );
	}

	/**
	 * Where an archive entry may be written, or null for one that must not be.
	 *
	 * A package is not always one this site built: it can be uploaded, pulled over
	 * a migration link, or dropped into the folder by hand. An entry named
	 * `www/../../x` would otherwise write outside the site. The standalone
	 * installer refuses these in scy_safe_target(); this is the same refusal for
	 * the in-WordPress restore. Pure, so it is testable.
	 *
	 * @param string $root Site root, with a trailing slash.
	 * @param string $name Entry name from the archive.
	 * @return string|null Absolute target path, or null to refuse the entry.
	 */
	public static function entry_target( $root, $name ) {
		if ( 0 !== strpos( $name, 'www/' ) || false !== strpos( $name, chr( 0 ) ) ) {
			return null;
		}

		// A `.`, `..` or empty segment resolves to a file under another spelling —
		// `www/./wp-config.php` and `www/a/../wp-config.php` are wp-config.php —
		// and the KEEP list compares spellings. No package this plugin builds
		// contains such a name, wherever the path would land. A plain trailing
		// slash stays allowed: that is how a zip marks a directory.
		$relative = substr( $name, 4 );

		if ( preg_match( '#(^|[/\\\\])\.\.?([/\\\\]|$)#', $relative ) || preg_match( '#^[/\\\\]|[/\\\\][/\\\\]#', $relative ) ) {
			return null;
		}

		$target = $root . substr( $name, 4 );

		return Paths::contains( untrailingslashit( $root ), untrailingslashit( $target ) ) ? $target : null;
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

		$state['entries'] = $total;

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

			// An entry whose path escapes the site root is refused, the way the
			// standalone installer refuses it. A package this plugin built never
			// holds one; an uploaded or pulled one is not this plugin's work.
			$target = self::entry_target( $root, $name );

			if ( null === $target ) {
				$state['refused'] = (int) ( $state['refused'] ?? 0 ) + 1;
				continue;
			}

			$relative = substr( $name, 4 );

			if ( '' === $relative || self::is_kept( $relative ) ) {
				++$state['skipped'];
				continue;
			}

			// wp_mkdir_p() makes every missing level. The filesystem's own mkdir() makes
			// one, which is enough on the site a package came from and fails on a fresh
			// one, where wp-content/uploads/elementor does not exist yet.
			if ( '/' === substr( $name, -1 ) ) {
				wp_mkdir_p( untrailingslashit( $target ) );
				continue;
			}

			wp_mkdir_p( dirname( $target ) );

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

			if ( ! empty( $state['refused'] ) ) {
				$state['log'][] = sprintf(
					/* translators: %s: number of archive entries. */
					__( '%s archive entries were refused because their paths pointed outside this site.', 'sitecarry' ),
					number_format_i18n( (int) $state['refused'] )
				);
			}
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
		// For a restore of this site the address cannot have changed. For an import it
		// was rewritten in the scratch tables, and is set again here from what it was
		// before anything started, so it can never be left as the old site's.
		$import = ! empty( $state['import'] );

		update_option( 'siteurl', $import ? (string) $state['siteurl'] : untrailingslashit( site_url() ) );
		update_option( 'home', $import ? (string) $state['home'] : untrailingslashit( home_url() ) );

		if ( $import ) {
			self::leave_safe_mode( $state );
		}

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
	 * Removes archives that were half downloaded and then abandoned.
	 *
	 * A part file is the resume point while a restore could still use it, so it is
	 * left alone for a day; after that it is occupied disk and nothing else.
	 *
	 * @return int How many were removed.
	 */
	public static function sweep_parts() {
		$running = self::running();

		if ( ! empty( $running['id'] ) ) {
			return 0;
		}

		// A live restore always holds the lock, so a staged set with no lock is what an
		// abandoned one left behind. It is scratch space by definition.
		self::drop_prefix( self::STAGE_PREFIX );

		$gone = 0;

		foreach ( (array) glob( Paths::storage_dir() . '*_archive.part' ) as $part ) {
			if ( is_file( $part ) && time() - (int) filemtime( $part ) > DAY_IN_SECONDS ) {
				wp_delete_file( $part );
				++$gone;
			}
		}

		return $gone;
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

		// These tables reference each other — Bookly and WooCommerce both ship InnoDB
		// foreign keys — and MySQL will not drop a parent while a child still points at
		// it. With the checks off the whole set goes in one pass, which is also the only
		// way the count below can be true.
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session setting, not a query against any table.

		foreach ( self::tables( $prefix ) as $table ) {
			// Counted only when it actually went, so a caller that depends on the set
			// being gone can tell.
			if ( false !== $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
				++$dropped;
			}
		}

		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session setting, not a query against any table.

		return $dropped;
	}

	/**
	 * Whether the live tables carry a roles option an administrator can use.
	 *
	 * Read from the table, not through get_option(): the options cache was built
	 * from the tables that have just been renamed out of the way.
	 *
	 * @return bool
	 */
	private static function roles_in_place() {
		global $wpdb;

		$roles = maybe_unserialize(
			$wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the cache is exactly what cannot be trusted here.
				$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->prefix . 'options', $wpdb->prefix . 'user_roles' )
			)
		);

		return is_array( $roles ) && ! empty( $roles['administrator']['capabilities']['manage_options'] );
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
	 * Whether a request may carry a running import on.
	 *
	 * An import replaces the users table with the other site's, so once the swap has
	 * happened nobody is signed in and no capability can be checked. What authorises
	 * the rest is the secret the person's browser was given when it started, of which
	 * only a hash is kept here, and which stops working the moment the restore ends.
	 *
	 * @param string $id     Job id.
	 * @param string $ticket What the browser sent.
	 * @return bool
	 */
	public static function ticket_ok( $id, $ticket ) {
		$state   = self::state( $id );
		$running = self::running();

		if ( ! $state || empty( $state['import'] ) || empty( $state['ticket'] ) || ( $running['id'] ?? '' ) !== $id ) {
			return false;
		}

		return is_string( $ticket ) && '' !== $ticket && hash_equals( (string) $state['ticket'], hash( 'sha256', $ticket ) );
	}

	/**
	 * The restore that stopped, if the newest one on this site is such a one.
	 *
	 * A restore that failed leaves its state beside the package, and the package stays.
	 * The newest state decides: a later restore that finished means the stopped one no
	 * longer matters. A week-old failure is not offered either.
	 *
	 * @return array id, error, swapped, import, safety and at; empty when there is none.
	 */
	public static function stopped() {
		if ( ! empty( self::running()['id'] ) ) {
			return array();
		}

		$best = array();
		$time = 0;

		foreach ( (array) glob( Paths::storage_dir() . '*_restore_state.json' ) as $file ) {
			$id    = substr( basename( $file ), 0, -strlen( '_restore_state.json' ) );
			$mtime = (int) filemtime( $file );

			if ( ! Paths::is_valid_job_id( $id ) || $mtime < $time || time() - $mtime > 7 * DAY_IN_SECONDS ) {
				continue;
			}

			$state = self::state( $id );

			if ( ! is_array( $state ) ) {
				continue;
			}

			$time = $mtime;
			$best = 'failed' === ( $state['step'] ?? '' ) && is_readable( (string) Paths::job_file( $id, 'archive.zip' ) )
				? array(
					'id'      => $id,
					'error'   => (string) ( $state['error'] ?? '' ),
					'swapped' => ! empty( $state['swapped'] ),
					'import'  => ! empty( $state['import'] ),
					'safety'  => ! empty( $state['safety'] ),
					'at'      => $mtime,
				)
				: array();
		}

		return $best;
	}

	/**
	 * Carries a stopped restore on from the step it stopped in.
	 *
	 * Nothing is done again that was done: the database import goes on from where it
	 * was, the files from the last one written. After a swap the site is already
	 * running on the package's database, and that is never redone.
	 *
	 * @param string $id          Job id.
	 * @param string $ticket_hash For an import, sha256 of a new secret to carry it on
	 *                            with, because the old one left with the person's tab.
	 * @return array|\WP_Error The state it carries on from.
	 */
	public static function resume( $id, $ticket_hash = '' ) {
		$state = Paths::is_valid_job_id( $id ) ? self::state( $id ) : null;

		if ( ! $state || 'failed' !== ( $state['step'] ?? '' ) ) {
			return new \WP_Error( 'sitecarry_resume_none', __( 'There is no stopped restore to carry on.', 'sitecarry' ) );
		}

		if ( ! empty( self::running()['id'] ) || '' !== Background::running_job_id() ) {
			return new \WP_Error( 'sitecarry_resume_busy', __( 'Something else is running on this site. Let it finish first.', 'sitecarry' ) );
		}

		$archive = Paths::job_file( $id, 'archive.zip' );

		if ( is_wp_error( $archive ) || ! is_readable( $archive ) ) {
			return new \WP_Error( 'sitecarry_resume_gone', __( 'The package is not on this server any more, so the restore cannot be carried on. Bring it in again from the Restore tab.', 'sitecarry' ) );
		}

		$steps   = array( 'download', 'safety', 'database', 'replace', 'swap', 'files', 'finish' );
		$swapped = ! empty( $state['swapped'] );
		$at      = (string) ( $state['failed_at'] ?? '' );

		// A state written before the step was recorded: after a swap it can only have
		// been the files, before it the database.
		if ( ! in_array( $at, $steps, true ) ) {
			$at = $swapped ? 'files' : 'database';
		}

		// Past the swap, the swap is never run again.
		if ( $swapped && in_array( $at, array( 'download', 'safety', 'database', 'replace', 'swap' ), true ) ) {
			$at = 'files';
		}

		if ( ! empty( $state['import'] ) ) {
			if ( '' === $ticket_hash ) {
				return new \WP_Error( 'sitecarry_resume_ticket', __( 'An import needs a new secret to be carried on with.', 'sitecarry' ) );
			}

			$state['ticket'] = $ticket_hash;

			// Stopped by an earlier version, after the swap: the package's plugins and
			// theme are still named in the database while their files are half here.
			if ( $swapped && ! isset( $state['pkg_plugins'] ) ) {
				$state['pre_template']   = (string) get_option( 'template', '' );
				$state['pre_stylesheet'] = (string) get_option( 'stylesheet', '' );

				self::safe_mode( $state );
			}
		}

		unset( $state['error'] );

		$state['step']  = $at;
		$state['log'][] = __( 'Carrying on from where it stopped.', 'sitecarry' );

		self::save( $id, $state );
		self::hold( $id, $swapped );

		return $state;
	}

	/**
	 * @return \WP_Filesystem_Base|false The filesystem, if WordPress has one that
	 *                                   works without asking for credentials.
	 */
	public static function filesystem() {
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
			'download' => __( 'Downloading the package from storage…', 'sitecarry' ),
			'safety'   => __( 'Backing up the site as it is now…', 'sitecarry' ),
			'database' => __( 'Importing the database…', 'sitecarry' ),
			'replace'  => __( 'Changing the old site\'s addresses…', 'sitecarry' ),
			'swap'     => __( 'Swapping the database in…', 'sitecarry' ),
			'files'    => __( 'Putting the files back…', 'sitecarry' ),
			'finish'   => __( 'Finishing up…', 'sitecarry' ),
			'done'     => __( 'Restored.', 'sitecarry' ),
			'failed'   => __( 'The restore stopped.', 'sitecarry' ),
		);

		$label = $steps[ $state['step'] ] ?? $state['step'];

		// A 70 MB download is the one step long enough that a static label looks stuck.
		if ( 'download' === $state['step'] && ! empty( $state['fetch']['bytes'] ) ) {
			$label = sprintf(
				/* translators: 1: bytes downloaded so far, 2: total size. */
				__( 'Downloading the package — %1$s of %2$s…', 'sitecarry' ),
				size_format( (int) $state['fetched'] ),
				size_format( (int) $state['fetch']['bytes'] )
			);
		}

		return array(
			'step'    => $state['step'],
			'label'   => $label,
			'log'     => array_slice( (array) $state['log'], -6 ),
			'error'   => (string) ( $state['error'] ?? '' ),
			'swapped' => ! empty( $state['swapped'] ),
			'safety'  => (string) $state['safety'],
			'fetched' => (int) ( $state['fetched'] ?? 0 ),
			'total'   => (int) ( $state['fetch']['bytes'] ?? 0 ),
			'import'  => ! empty( $state['import'] ),
			'files'   => (int) ( $state['files'] ?? 0 ),
			'entry'   => (int) ( $state['entry'] ?? 0 ),
			'entries' => (int) ( $state['entries'] ?? 0 ),
			'tables'  => count( (array) ( $state['rep_tables'] ?? array() ) ),
			'table'   => (int) ( $state['rep_index'] ?? 0 ),
			'rows'    => (int) ( $state['rep_rows'] ?? 0 ),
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

		if ( is_wp_error( $path ) ) {
			return;
		}

		// Written beside and renamed into place, so a crash mid-write can never
		// leave a truncated state — which tick() would read as "no restore is in
		// progress" and, after an import's swap, strand the site in safe mode.
		$temp = Paths::job_file( $id, 'restore_state.json.tmp' );

		if ( is_wp_error( $temp ) ) {
			return;
		}

		if ( false === file_put_contents( $temp, (string) wp_json_encode( $state ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return;
		}

		if ( ! @rename( $temp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- some Windows setups refuse to rename over an existing file; the fallback below covers them.
			file_put_contents( $path, (string) wp_json_encode( $state ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			wp_delete_file( $temp );
		}
	}
}
