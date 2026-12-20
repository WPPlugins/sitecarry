<?php
/**
 * Storage location, hardening, and job-id handling.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Everything Sitecarry writes lives in one directory. That directory holds a full
 * copy of the database, so treating it as public would be a site-wide data leak —
 * hence both the server-config denials and the unguessable filenames below.
 */
final class Paths {

	/** Job ids are timestamp + 16 hex chars of randomness. */
	const ID_PATTERN = '/^[0-9]{8}_[0-9]{6}_[a-f0-9]{16}$/';

	/** Every file a job can own. Also the allow-list for job_file(). */
	const SUFFIXES = array(
		'archive.zip',
		// An archive on its way back from storage, before all of it has arrived.
		'archive.part',
		'manifest.json',
		'state.json',
		'files.txt',
		'database.sql',
		'secret.json',
		'lock',
		// A stale lock is renamed onto this before it is cleared, so the takeover
		// is atomic; a crash in between leaves this behind to be cleaned up.
		'lock.stale',
		// The archive's central directory, accumulated while it is being built.
		'cd.bin',
		// Present only while a stop has been asked for and not yet acted on.
		'cancel',
		// A rehearsal's progress while it runs, and the report it leaves behind.
		'rehearsal_state.json',
		'rehearsal.json',
		// A restore's progress, so a closed browser does not lose it. Written
		// beside first and renamed into place, so a crash cannot truncate it.
		'restore_state.json',
		'restore_state.json.tmp',
	);

	/**
	 * @return string Absolute path to the storage directory, with a trailing slash.
	 */
	public static function storage_dir() {
		$uploads = wp_upload_dir( null, false );

		// Normalised exactly like site_root(). On Windows the uploads folder comes back
		// with backslashes while ABSPATH-based paths use forward ones; compared as they
		// arrive, the two never match — and the scan, which skips this folder by
		// comparing it with the site root, would archive every earlier package (and
		// its passphrase file) into the next one.
		return trailingslashit( wp_normalize_path( $uploads['basedir'] ) ) . 'sitecarry/';
	}

	/**
	 * The folder a backup archives and a restore rebuilds: the WordPress install.
	 *
	 * ABSPATH is used deliberately. A backup has to capture the WordPress core files
	 * and wp-config.php, and ABSPATH is by definition the folder that holds them.
	 * get_home_path() is not a substitute: it is derived from the request's
	 * SCRIPT_FILENAME, so under WP-CLI — or a site whose home and siteurl differ —
	 * it can point somewhere else entirely, and a backup would archive the wrong
	 * tree. Plugin, theme and upload folders are never derived from this.
	 *
	 * @return string ABSPATH normalised to forward slashes, with a trailing slash.
	 */
	public static function site_root() {
		return trailingslashit( wp_normalize_path( ABSPATH ) );
	}

	/**
	 * Creates the storage directory and makes it unreadable from the web.
	 *
	 * The .htaccess covers Apache and LiteSpeed, web.config covers IIS, and nginx
	 * gets nothing at all — which is precisely why filenames are also random.
	 *
	 * @return string|\WP_Error Storage directory on success.
	 */
	public static function ensure_storage() {
		$dir = self::storage_dir();

		if ( ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error( 'sitecarry_mkdir', __( 'Could not create the Sitecarry storage folder.', 'sitecarry' ) );
		}

		$guards = array(
			'.htaccess'  => "# Sitecarry — deny direct access to backup packages.\n"
				. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
				. "<configuration>\n\t<system.webServer>\n\t\t<authorization>\n"
				. "\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n\t</system.webServer>\n</configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);

		foreach ( $guards as $name => $contents ) {
			$file = $dir . $name;

			if ( ! file_exists( $file ) ) {
				file_put_contents( $file, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}

		return $dir;
	}

	/**
	 * @return string A fresh, unguessable job id.
	 */
	public static function new_job_id() {
		return gmdate( 'Ymd_His' ) . '_' . bin2hex( random_bytes( 8 ) );
	}

	/**
	 * @param mixed $id Untrusted job id.
	 * @return bool
	 */
	public static function is_valid_job_id( $id ) {
		return is_string( $id ) && 1 === preg_match( self::ID_PATTERN, $id );
	}

	/**
	 * Tests whether a path resolves inside a directory, defeating `../` traversal.
	 *
	 * Compares normalised strings rather than realpath() alone so it also works for
	 * a file that does not exist yet.
	 *
	 * @param string $dir  Containing directory.
	 * @param string $path Candidate path.
	 * @return bool
	 */
	public static function contains( $dir, $path ) {
		$normalise = static function ( $value ) {
			$value = str_replace( '\\', '/', $value );
			$parts = array();

			foreach ( explode( '/', $value ) as $part ) {
				if ( '..' === $part ) {
					array_pop( $parts );
				} elseif ( '.' !== $part && '' !== $part ) {
					$parts[] = $part;
				}
			}

			return implode( '/', $parts );
		};

		$dir  = $normalise( $dir );
		$path = $normalise( $path );

		return '' !== $dir && 0 === strpos( $path, $dir . '/' );
	}

	/**
	 * Builds the path of one of a job's files.
	 *
	 * @param string $id     Job id, validated here rather than trusted.
	 * @param string $suffix One of the known per-job suffixes.
	 * @return string|\WP_Error
	 */
	public static function job_file( $id, $suffix ) {
		if ( ! self::is_valid_job_id( $id ) ) {
			return new \WP_Error( 'sitecarry_bad_id', __( 'Invalid backup id.', 'sitecarry' ) );
		}

		if ( ! in_array( $suffix, self::SUFFIXES, true ) ) {
			return new \WP_Error( 'sitecarry_bad_suffix', __( 'Unknown backup file.', 'sitecarry' ) );
		}

		$dir  = self::storage_dir();
		$path = $dir . $id . '_' . $suffix;

		if ( ! self::contains( $dir, $path ) ) {
			return new \WP_Error( 'sitecarry_traversal', __( 'Refusing to access a path outside the storage folder.', 'sitecarry' ) );
		}

		return $path;
	}

	/**
	 * Deletes every file belonging to a job.
	 *
	 * The one place this happens, so a new per-job file can never be forgotten by
	 * one of the several callers that delete packages.
	 *
	 * @param string $id Job id.
	 * @return bool Whether the id was valid.
	 */
	public static function delete_job( $id ) {
		if ( ! self::is_valid_job_id( $id ) ) {
			return false;
		}

		/**
		 * Fires before a package's files are removed, while its manifest can still
		 * be read. Remote storage uses this to delete the copy it uploaded.
		 *
		 * @param string $id Job id.
		 */
		do_action( 'sitecarry_delete_package', $id );

		foreach ( self::SUFFIXES as $suffix ) {
			$path = self::job_file( $id, $suffix );

			if ( ! is_wp_error( $path ) && file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}

		return true;
	}

	/**
	 * @return string[] Completed package ids, newest first.
	 */
	public static function list_job_ids() {
		return self::ids_from( '*_manifest.json', '_manifest.json' );
	}

	/**
	 * Jobs that still have a state file. Finished ones keep theirs for inspection,
	 * so callers must check the status inside rather than trusting the filename.
	 *
	 * @return string[] Job ids, newest first.
	 */
	public static function list_running_job_ids() {
		return self::ids_from( '*_state.json', '_state.json' );
	}

	/**
	 * @param string $pattern Glob pattern inside the storage folder.
	 * @param string $suffix  Filename suffix to strip.
	 * @return string[] Valid job ids, newest first.
	 */
	private static function ids_from( $pattern, $suffix ) {
		$ids   = array();
		$files = glob( self::storage_dir() . $pattern );

		foreach ( (array) $files as $file ) {
			$id = substr( basename( $file ), 0, -strlen( $suffix ) );

			if ( self::is_valid_job_id( $id ) ) {
				$ids[] = $id;
			}
		}

		rsort( $ids );

		return $ids;
	}
}
