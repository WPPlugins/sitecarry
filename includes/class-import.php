<?php
/**
 * Bringing a package in from somewhere else, from inside WordPress.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Restore tab's back end.
 *
 * Someone holding a package (an archive and its key) on a site that already has
 * WordPress and Sitecarry does not need the installer: the archive carries its own
 * manifest, and the manifest carries the hash of its key. This gets the archive onto
 * the server three ways, in pieces small enough for any host, checks it is whole and
 * that the key is right, and hands it to the same Restore engine the Backups screen
 * uses. A package from another address is an import: its addresses are rewritten,
 * and the person doing it is signed out at the swap, because the users are the other
 * site's.
 */
final class Import {

	/** What a browser calls an upload it may resume: 32 hex characters. */
	const UPLOAD_PATTERN = '/^[a-f0-9]{32}$/';

	/** More than any archive should be; a sanity ceiling, not a limit anyone meets. */
	const MAX_BYTES = 53687091200;

	/** Wrong keys allowed per person in the window below. */
	const MAX_WRONG_KEYS = 8;

	/** The window for those, in seconds. */
	const WINDOW = 900;

	/** The archive is hashed to be checked against only up to this size. */
	const MAX_HASH_BYTES = 536870912;

	/** A piece asked of another site, in bytes. */
	const PIECE = 8388608;

	/**
	 * Registers the endpoints.
	 */
	public static function init() {
		foreach ( array( 'chunk', 'finish', 'scan', 'link_check', 'link_fetch', 'inspect', 'start', 'resume' ) as $action ) {
			add_action( 'wp_ajax_sitecarry_import_' . $action, array( __CLASS__, 'ajax_' . $action ) );
		}

		// Both: after an import's swap there is nobody signed in, and the ticket is
		// what is checked instead.
		add_action( 'wp_ajax_sitecarry_import_tick', array( __CLASS__, 'ajax_tick' ) );
		add_action( 'wp_ajax_nopriv_sitecarry_import_tick', array( __CLASS__, 'ajax_tick' ) );

		add_action( Background::WATCHDOG, array( __CLASS__, 'sweep' ) );
	}

	/* ------------------------------------------------------------------
	 * Pure helpers
	 * --------------------------------------------------------------- */

	/**
	 * Splits a migration link into the address to ask and the token in it.
	 *
	 * @param string $url What was pasted.
	 * @return array{url:string,token:string}|null Null when it is not a migration link.
	 */
	public static function pull_parts( $url ) {
		$url = trim( (string) $url );

		if ( ! preg_match( '#^https?://[^\s?\#]+\?' . preg_quote( Pull::QUERY, '#' ) . '=([a-f0-9]{40})$#i', $url, $m ) ) {
			return null;
		}

		return array(
			'url'   => $url,
			'token' => strtolower( $m[1] ),
		);
	}

	/**
	 * The id a package should be kept under.
	 *
	 * The archive's own manifest names it (the last package of its chain), which keeps
	 * a package the same package wherever it travels. The file's name is the second
	 * choice, and a fresh id the last.
	 *
	 * @param array  $manifest The manifest read from inside the archive.
	 * @param string $filename What the file was called when it was handed over.
	 * @return string A valid id, or an empty string.
	 */
	public static function package_id( array $manifest, $filename ) {
		$packages = isset( $manifest['chain']['packages'] ) ? (array) $manifest['chain']['packages'] : array();
		$last     = $packages ? end( $packages ) : array();

		if ( is_array( $last ) && isset( $last['id'] ) && Paths::is_valid_job_id( $last['id'] ) ) {
			return (string) $last['id'];
		}

		if ( preg_match( '/^([0-9]{8}_[0-9]{6}_[a-f0-9]{16})_archive\.zip$/', basename( (string) $filename ), $m ) ) {
			return $m[1];
		}

		return '';
	}

	/**
	 * Whether a manifest is one a restore can use at all.
	 *
	 * @param mixed $manifest Decoded manifest.
	 * @return string Why not, or an empty string.
	 */
	public static function manifest_problem( $manifest ) {
		if ( ! is_array( $manifest ) || empty( $manifest['restore']['password_hash'] ) || ! isset( $manifest['database']['prefix'] ) || empty( $manifest['site']['home_url'] ) ) {
			return __( 'This is a zip file, but not a Sitecarry package: it has no readable manifest.', 'sitecarry' );
		}

		if ( 'incremental' === ( $manifest['chain']['type'] ?? '' ) ) {
			return __( 'This is only part of a backup (an incremental package), so it cannot be restored on its own. Use a full backup.', 'sitecarry' );
		}

		return '';
	}

	/**
	 * Whether a package was taken somewhere else than this site.
	 *
	 * @param array $manifest Package manifest.
	 * @return bool
	 */
	public static function from_elsewhere( array $manifest ) {
		$origin = untrailingslashit( (string) ( $manifest['site']['home_url'] ?? '' ) );

		return '' !== $origin && $origin !== untrailingslashit( home_url() );
	}

	/* ------------------------------------------------------------------
	 * Requests
	 * --------------------------------------------------------------- */

	/**
	 * Rejects anything that is not an intentional action by an administrator.
	 *
	 * @return void
	 */
	private static function guard() {
		if ( ! current_user_can( Admin\Admin::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to restore this site.', 'sitecarry' ) ), 403 );
		}

		check_ajax_referer( Admin\Admin::NONCE, 'nonce' );
	}

	/**
	 * @param string $name Field name.
	 * @return string The posted value, as text.
	 */
	private static function field( $name ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- every caller ran guard() or checks the ticket first.
		return isset( $_POST[ $name ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) ) : '';
	}

	/**
	 * @param string $message What to say.
	 * @param array  $extra   More for the page.
	 * @return void
	 */
	private static function fail( $message, array $extra = array() ) {
		wp_send_json_error( array_merge( array( 'message' => $message ), $extra ) );
	}

	/**
	 * One piece of an upload, appended to the file it is building.
	 *
	 * The browser cuts the archive into pieces smaller than the host's upload limit
	 * and sends them in order. The offset is checked against what is already here, so
	 * a piece sent twice, or after a dropped connection, can never corrupt the file:
	 * the answer says how much there is, and the browser carries on from there.
	 */
	public static function ajax_chunk() {
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
		$upload = self::field( 'upload' );
		$offset = (int) self::field( 'offset' );
		$total  = (int) self::field( 'total' );
		$probe  = ! empty( $_POST['probe'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! preg_match( self::UPLOAD_PATTERN, $upload ) ) {
			self::fail( __( 'That upload has no valid name.', 'sitecarry' ) );
		}

		$dir = Paths::ensure_storage();

		if ( is_wp_error( $dir ) ) {
			self::fail( $dir->get_error_message() );
		}

		$part = $dir . 'import_' . $upload . '.part';

		clearstatcache( true, $part );

		$have = is_file( $part ) ? (int) filesize( $part ) : 0;

		if ( $probe ) {
			wp_send_json_success( array( 'have' => $have ) );
		}

		if ( $total < 1 || $total > self::MAX_BYTES ) {
			self::fail( __( 'That file is empty, or larger than a package can be.', 'sitecarry' ) );
		}

		if ( 0 === $have ) {
			$free = @disk_free_space( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- hosts that hide this answer false, which is handled below.

			if ( false !== $free && $free < $total * 1.1 ) {
				self::fail(
					sprintf(
						/* translators: 1: size of the file, 2: space free. */
						__( 'Not enough disk space: this file is %1$s and %2$s is free.', 'sitecarry' ),
						size_format( $total ),
						size_format( $free )
					)
				);
			}
		}

		if ( $offset !== $have ) {
			self::fail( __( 'The upload got out of step, so it will carry on from what is here.', 'sitecarry' ), array( 'have' => $have ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() ran; the temporary file is read, never its name.
		$tmp = isset( $_FILES['chunk']['tmp_name'] ) && ! empty( $_FILES['chunk']['size'] ) && UPLOAD_ERR_OK === (int) ( $_FILES['chunk']['error'] ?? UPLOAD_ERR_NO_FILE ) ? $_FILES['chunk']['tmp_name'] : '';

		if ( '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			self::fail( __( 'The server did not receive that piece. The host may allow smaller uploads than expected.', 'sitecarry' ), array( 'have' => $have ) );
		}

		$size = (int) filesize( $tmp );

		if ( $have + $size > $total ) {
			self::fail( __( 'That piece is more than the file should hold.', 'sitecarry' ), array( 'have' => $have ) );
		}

		$in  = fopen( $tmp, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- appending one piece of a file of any size.
		$out = fopen( $part, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- as above.

		if ( ! $in || ! $out ) {
			self::fail( __( 'Could not write the upload here. Check that the storage folder is writable and has room.', 'sitecarry' ), array( 'have' => $have ) );
		}

		$copied = stream_copy_to_stream( $in, $out );

		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- as above.
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- as above.

		clearstatcache( true, $part );

		if ( $copied !== $size ) {
			self::fail( __( 'The piece was only partly written. Check that the disk is not full.', 'sitecarry' ), array( 'have' => (int) filesize( $part ) ) );
		}

		wp_send_json_success( array( 'have' => (int) filesize( $part ) ) );
	}

	/**
	 * The last piece has arrived: is it a package?
	 */
	public static function ajax_finish() {
		self::guard();

		$upload = self::field( 'upload' );
		$total  = (int) self::field( 'total' );
		$name   = self::field( 'name' );

		if ( ! preg_match( self::UPLOAD_PATTERN, $upload ) ) {
			self::fail( __( 'That upload has no valid name.', 'sitecarry' ) );
		}

		$part = Paths::storage_dir() . 'import_' . $upload . '.part';

		clearstatcache( true, $part );

		if ( ! is_file( $part ) || (int) filesize( $part ) !== $total ) {
			self::fail( __( 'The upload is not complete yet.', 'sitecarry' ), array( 'have' => is_file( $part ) ? (int) filesize( $part ) : 0 ) );
		}

		$result = self::register( $part, $name, 'upload' );

		if ( is_wp_error( $result ) ) {
			// Useless as it stands, and holding disk: not kept.
			wp_delete_file( $part );

			self::fail( $result->get_error_message() );
		}

		wp_send_json_success( self::describe( $result['id'] ) );
	}

	/**
	 * Packages already on this server, and any archive put there by hand.
	 */
	public static function ajax_scan() {
		self::guard();

		$dir = Paths::ensure_storage();

		if ( is_wp_error( $dir ) ) {
			self::fail( $dir->get_error_message() );
		}

		$notes = array();

		// A zip dropped into the folder by FTP has no manifest beside it yet.
		foreach ( (array) glob( $dir . '*.zip' ) as $file ) {
			$id = preg_match( '/^([0-9]{8}_[0-9]{6}_[a-f0-9]{16})_archive\.zip$/', basename( $file ), $m ) ? $m[1] : '';

			if ( '' !== $id && is_readable( (string) Paths::job_file( $id, 'manifest.json' ) ) ) {
				continue;
			}

			$result = self::register( $file, basename( $file ), 'folder' );

			if ( is_wp_error( $result ) ) {
				$notes[] = basename( $file ) . ': ' . $result->get_error_message();
			}
		}

		$packages = array();

		foreach ( Chain::manifests() as $id => $manifest ) {
			if ( '' !== self::manifest_problem( $manifest ) || ! is_readable( (string) Paths::job_file( $id, 'archive.zip' ) ) ) {
				continue;
			}

			$packages[] = self::describe( $id );
		}

		wp_send_json_success(
			array(
				'packages' => $packages,
				'notes'    => $notes,
			)
		);
	}

	/**
	 * Asks another site about a migration link, without using it up.
	 */
	public static function ajax_link_check() {
		self::guard();

		$info = self::pull_info( self::field( 'url' ), self::field( 'key' ) );

		if ( is_wp_error( $info ) ) {
			self::fail( $info->get_error_message() );
		}

		$free = @disk_free_space( Paths::storage_dir() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- hosts that hide this answer false, which is handled below.

		if ( false !== $free && $free < $info['bytes'] * 1.1 ) {
			self::fail(
				sprintf(
					/* translators: 1: size of the package, 2: space free. */
					__( 'Not enough disk space: the package is %1$s and %2$s is free.', 'sitecarry' ),
					size_format( $info['bytes'] ),
					size_format( $free )
				)
			);
		}

		wp_send_json_success(
			array(
				'id'      => $info['id'],
				'bytes'   => $info['bytes'],
				'size'    => size_format( $info['bytes'] ),
				'files'   => $info['files'],
				'site'    => (string) wp_parse_url( $info['site'], PHP_URL_HOST ),
				'created' => $info['created'] ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $info['created'] ) ) : '',
			)
		);
	}

	/**
	 * Carries a download from another site on, a slice per request.
	 *
	 * Into a .part file that the next request carries on from, so a dropped
	 * connection or a short time limit costs nothing already fetched. It becomes a
	 * package only when all of it is here and matches the checksum.
	 */
	public static function ajax_link_fetch() {
		self::guard();

		$url  = self::field( 'url' );
		$key  = self::field( 'key' );
		$info = self::pull_info( $url, $key );

		if ( is_wp_error( $info ) ) {
			self::fail( $info->get_error_message() );
		}

		$part = Paths::job_file( $info['id'], 'archive.part' );

		if ( is_wp_error( $part ) ) {
			self::fail( $part->get_error_message() );
		}

		Paths::ensure_storage();
		clearstatcache( true, $part );

		$have     = is_file( $part ) ? (int) filesize( $part ) : 0;
		$total    = $info['bytes'];
		$deadline = microtime( true ) + max( 5, Budget::from_environment()->remaining() );

		while ( $have < $total && microtime( true ) < $deadline ) {
			$end      = min( $have + self::PIECE, $total ) - 1;
			$response = self::pull_request( $url, $key, array( 'X-Sitecarry-Range' => 'bytes=' . $have . '-' . $end ) );

			if ( is_wp_error( $response ) ) {
				self::fail( $response->get_error_message(), array( 'have' => $have ) );
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = (string) wp_remote_retrieve_body( $response );

			if ( 206 !== $code && ! ( 200 === $code && 0 === $have && strlen( $body ) === $total ) ) {
				self::fail( self::pull_message( $code, $body ), array( 'have' => $have ) );
			}

			if ( '' === $body ) {
				self::fail( __( 'The other site sent nothing, so the download cannot go on.', 'sitecarry' ), array( 'have' => $have ) );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- appending one piece of a file of any size.
			if ( false === file_put_contents( $part, $body, FILE_APPEND ) ) {
				self::fail( __( 'Could not write the download here. Check that the storage folder is writable and has room.', 'sitecarry' ), array( 'have' => $have ) );
			}

			$have += strlen( $body );
		}

		if ( $have < $total ) {
			wp_send_json_success(
				array(
					'done'  => false,
					'have'  => $have,
					'total' => $total,
				)
			);
		}

		if ( '' !== $info['sha256'] && ! hash_equals( $info['sha256'], hash_file( 'sha256', $part ) ) ) {
			wp_delete_file( $part );

			self::fail( __( 'What arrived does not match the package\'s checksum, so it was thrown away. Ask for a new link.', 'sitecarry' ) );
		}

		$result = self::register( $part, $info['id'] . '_archive.zip', 'link' );

		if ( is_wp_error( $result ) ) {
			wp_delete_file( $part );

			self::fail( $result->get_error_message() );
		}

		wp_send_json_success(
			array(
				'done'    => true,
				'package' => self::describe( $result['id'] ),
			)
		);
	}

	/**
	 * What a package is, whether its key is right, and whether this site can take it.
	 */
	public static function ajax_inspect() {
		self::guard();

		$id       = self::field( 'id' );
		$manifest = self::manifest( $id );

		if ( is_wp_error( $manifest ) ) {
			self::fail( $manifest->get_error_message() );
		}

		$key   = self::field( 'key' );
		$state = 'none';

		if ( '' !== $key ) {
			$state = self::key_state( $id, $manifest, $key );

			if ( 'throttled' === $state ) {
				self::fail( __( 'Too many wrong keys. Wait a few minutes and try again.', 'sitecarry' ) );
			}
		} elseif ( '' !== Secret::read( $id ) ) {
			$state = 'on_file';
		}

		$elsewhere = self::from_elsewhere( $manifest );
		$problems  = Restore::preflight( $id, true );
		$free      = @disk_free_space( Paths::site_root() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- hosts that hide this answer false, which is handled below.

		global $wp_version, $wpdb;

		// A MySQL 8 package on MariaDB, or the other way round: named here, before the
		// import, with what each collation will become. Packages from before 1.42.0
		// do not list their collations; those are still mapped while importing.
		$collations = \Sitecarry_Collation::plan(
			isset( $manifest['database']['collations'] ) ? (array) $manifest['database']['collations'] : array(),
			Sql_Import::supported_collations()
		);

		wp_send_json_success(
			array_merge(
				self::describe( $id ),
				array(
					'key'        => $state,
					'problems'   => array_values( $problems ),
					'collations' => $collations,
					'db_from'    => (string) ( $manifest['database']['server'] ?? '' ),
					'db_here'    => (string) $wpdb->db_server_info(),
					'elsewhere'  => $elsewhere,
					'free'      => false === $free ? '' : size_format( $free ),
					'needed'    => size_format( (int) ( $manifest['files']['bytes'] ?? 0 ) * 1.2 ),
					'here'      => array(
						'host' => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
						'wp'   => (string) $wp_version,
						'php'  => PHP_VERSION,
					),
				)
			)
		);
	}

	/**
	 * Begins the restore, once the key has been proven.
	 */
	public static function ajax_start() {
		self::guard();

		$id       = self::field( 'id' );
		$manifest = self::manifest( $id );

		if ( is_wp_error( $manifest ) ) {
			self::fail( $manifest->get_error_message() );
		}

		$key   = self::field( 'key' );
		$state = '' === $key && '' !== Secret::read( $id ) ? 'on_file' : self::key_state( $id, $manifest, $key );

		if ( 'throttled' === $state ) {
			self::fail( __( 'Too many wrong keys. Wait a few minutes and try again.', 'sitecarry' ) );
		}

		if ( ! in_array( $state, array( 'ok', 'on_file' ), true ) ) {
			self::fail( __( 'That key is not the one for this package.', 'sitecarry' ) );
		}

		$elsewhere = self::from_elsewhere( $manifest );
		$ticket    = $elsewhere ? bin2hex( random_bytes( 20 ) ) : '';

		$started = Restore::start(
			$id,
			array(
				'safety'      => ! empty( $_POST['safety'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
				'import'      => $elsewhere,
				'ticket_hash' => $elsewhere ? hash( 'sha256', $ticket ) : '',
			)
		);

		if ( is_wp_error( $started ) ) {
			self::fail( $started->get_error_message() );
		}

		wp_send_json_success(
			array(
				'import'   => $elsewhere,
				'ticket'   => $ticket,
				'loginUrl' => wp_login_url(),
			)
		);
	}

	/**
	 * What the Restore tab shows when the last restore stopped.
	 *
	 * @return array Empty when nothing stopped.
	 */
	public static function stopped_card() {
		$stopped = Restore::stopped();

		if ( ! $stopped ) {
			return array();
		}

		$package = self::describe( $stopped['id'] );

		return array(
			'id'      => $stopped['id'],
			'when'    => $package['when'],
			'error'   => $stopped['error'],
			'swapped' => $stopped['swapped'],
			'import'  => $stopped['import'],
		);
	}

	/**
	 * Carries a restore that stopped on from where it stopped.
	 *
	 * Asked by an administrator, which after an import's swap means one who has signed
	 * in again with the other site's account.
	 */
	public static function ajax_resume() {
		self::guard();

		$id      = self::field( 'id' );
		$stopped = Restore::stopped();

		if ( empty( $stopped['id'] ) || $stopped['id'] !== $id ) {
			self::fail( __( 'There is no stopped restore to carry on.', 'sitecarry' ) );
		}

		$ticket = $stopped['import'] ? bin2hex( random_bytes( 20 ) ) : '';
		$state  = Restore::resume( $id, $stopped['import'] ? hash( 'sha256', $ticket ) : '' );

		if ( is_wp_error( $state ) ) {
			self::fail( $state->get_error_message() );
		}

		wp_send_json_success(
			array(
				'import'   => $stopped['import'],
				'ticket'   => $ticket,
				'safety'   => $stopped['safety'],
				'loginUrl' => wp_login_url(),
			)
		);
	}

	/**
	 * One slice of an import, authorised by its ticket.
	 */
	public static function ajax_tick() {
		$id     = self::field( 'id' );
		$ticket = self::field( 'ticket' );

		if ( ! Paths::is_valid_job_id( $id ) || ! Restore::ticket_ok( $id, $ticket ) ) {
			self::fail( __( 'This restore cannot be carried on from here. Reload the Restore tab; if it will not open, the site comes back by itself after a while.', 'sitecarry' ), array( 'ticket' => false ) );
		}

		$progress = Restore::tick( $id );

		if ( is_wp_error( $progress ) ) {
			self::fail( $progress->get_error_message() );
		}

		if ( 'failed' === $progress['step'] ) {
			self::fail(
				$progress['error'],
				array(
					'swapped' => $progress['swapped'],
					'safety'  => $progress['safety'],
				)
			);
		}

		wp_send_json_success( $progress );
	}

	/* ------------------------------------------------------------------
	 * Packages
	 * --------------------------------------------------------------- */

	/**
	 * Makes an archive on disk into a package this site knows about.
	 *
	 * @param string $path   Where the archive is now.
	 * @param string $name   What it was called when it was handed over.
	 * @param string $source upload, link or folder.
	 * @return array|\WP_Error id and whether the package was here already.
	 */
	private static function register( $path, $name, $source ) {
		$zip    = new \ZipArchive();
		$opened = $zip->open( $path, \ZipArchive::CHECKCONS );

		if ( true !== $opened ) {
			return new \WP_Error( 'sitecarry_import_zip', __( 'This is not a whole zip file. It may have been cut short; fetch it again.', 'sitecarry' ) );
		}

		$raw = $zip->getFromName( 'manifest.json' );
		$sql = false !== $zip->locateName( 'database.sql' );

		$zip->close();

		$manifest = $raw ? json_decode( (string) $raw, true ) : null;
		$problem  = self::manifest_problem( $manifest );

		if ( '' !== $problem ) {
			return new \WP_Error( 'sitecarry_import_manifest', $problem );
		}

		if ( ! $sql ) {
			return new \WP_Error( 'sitecarry_import_sql', __( 'This package holds no database export, so it cannot be restored.', 'sitecarry' ) );
		}

		$id = self::package_id( $manifest, $name );

		if ( '' === $id ) {
			$id = Paths::new_job_id();
		}

		$archive = Paths::job_file( $id, 'archive.zip' );
		$sidecar = Paths::job_file( $id, 'manifest.json' );

		if ( is_wp_error( $archive ) || is_wp_error( $sidecar ) ) {
			return new \WP_Error( 'sitecarry_import_path', __( 'Invalid backup id.', 'sitecarry' ) );
		}

		if ( is_readable( $archive ) && is_readable( $sidecar ) ) {
			// The same package is here already; the copy just handed over is a spare.
			if ( wp_normalize_path( $path ) !== wp_normalize_path( $archive ) ) {
				wp_delete_file( $path );
			}

			return array(
				'id'       => $id,
				'existing' => true,
			);
		}

		if ( wp_normalize_path( $path ) !== wp_normalize_path( $archive ) ) {
			$filesystem = Restore::filesystem();

			if ( ! $filesystem || ! $filesystem->move( $path, $archive, true ) ) {
				return new \WP_Error( 'sitecarry_import_move', __( 'The package arrived but could not be moved into place.', 'sitecarry' ) );
			}
		}

		$size = (int) filesize( $archive );

		$manifest['archive']  = array(
			'bytes'  => $size,
			'sha256' => $size > 0 && $size <= self::MAX_HASH_BYTES ? hash_file( 'sha256', $archive ) : null,
		);
		$manifest['imported'] = array(
			'at'   => gmdate( 'c' ),
			'from' => $source,
		);

		file_put_contents( $sidecar, wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		return array(
			'id'       => $id,
			'existing' => false,
		);
	}

	/**
	 * @param string $id Package id.
	 * @return array|\WP_Error Its manifest.
	 */
	private static function manifest( $id ) {
		$path = Paths::job_file( $id, 'manifest.json' );

		if ( is_wp_error( $path ) || ! is_readable( $path ) ) {
			return new \WP_Error( 'sitecarry_import_none', __( 'That package is not on this server.', 'sitecarry' ) );
		}

		$manifest = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return is_array( $manifest ) ? $manifest : new \WP_Error( 'sitecarry_import_bad', __( 'That package has an unreadable manifest.', 'sitecarry' ) );
	}

	/**
	 * What the screen shows about a package.
	 *
	 * @param string $id Package id.
	 * @return array
	 */
	public static function describe( $id ) {
		$manifest = self::manifest( $id );
		$manifest = is_wp_error( $manifest ) ? array() : $manifest;
		$created  = isset( $manifest['created_at'] ) ? strtotime( (string) $manifest['created_at'] ) : 0;
		$bytes    = (int) ( $manifest['archive']['bytes'] ?? 0 );

		return array(
			'id'        => $id,
			'when'      => $created ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $created ) : '',
			'files'     => (int) ( $manifest['files']['count'] ?? 0 ),
			'size'      => size_format( $bytes ),
			'bytes'     => $bytes,
			'from'      => (string) wp_parse_url( (string) ( $manifest['site']['home_url'] ?? '' ), PHP_URL_HOST ),
			'wp'        => (string) ( $manifest['site']['wp_version'] ?? '' ),
			'php'       => (string) ( $manifest['site']['php_version'] ?? '' ),
			'name'      => $id . '_archive.zip',
			'key_known' => '' !== Secret::read( $id ),
			'elsewhere' => self::from_elsewhere( $manifest ),
		);
	}

	/**
	 * Whether a key opens a package, throttled so it cannot be guessed at.
	 *
	 * @param string $id       Package id.
	 * @param array  $manifest Package manifest.
	 * @param string $key      What was typed.
	 * @return string ok, wrong or throttled.
	 */
	private static function key_state( $id, array $manifest, $key ) {
		$bucket = 'sitecarry_import_keys_' . get_current_user_id();

		if ( (int) get_transient( $bucket ) >= self::MAX_WRONG_KEYS ) {
			return 'throttled';
		}

		$hash = (string) ( $manifest['restore']['password_hash'] ?? '' );

		if ( '' !== $key && '' !== $hash && password_verify( $key, $hash ) ) {
			// Kept beside the package, as for one this site made: it shows in the list
			// and a later restore does not ask again.
			if ( '' === Secret::read( $id ) ) {
				Secret::store( $id, $key );
			}

			return 'ok';
		}

		set_transient( $bucket, (int) get_transient( $bucket ) + 1, self::WINDOW );

		return 'wrong';
	}

	/* ------------------------------------------------------------------
	 * Another site
	 * --------------------------------------------------------------- */

	/**
	 * Asks another site for something, signed with the package's key.
	 *
	 * The key is never sent: each request carries a proof that it is known, made the
	 * way the installer makes it, and the other site checks the proof against its own
	 * copy. wp_safe_remote_get() refuses addresses inside a private network.
	 *
	 * @param string $url     The migration link, with or without an extra argument.
	 * @param string $key     The package's restore passphrase.
	 * @param array  $headers More headers.
	 * @return array|\WP_Error
	 */
	private static function pull_request( $url, $key, array $headers = array() ) {
		$parts = self::pull_parts( preg_replace( '/&info=1$/', '', $url ) );

		if ( ! $parts ) {
			return new \WP_Error( 'sitecarry_import_link', __( 'That is not a migration link. It looks like https://the-other-site.com/?sitecarry-pull= followed by a long code.', 'sitecarry' ) );
		}

		$headers['X-Sitecarry-Auth'] = Pull::sign( $parts['token'], time(), $key );

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout' => 120,
				'headers' => $headers,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'sitecarry_import_reach',
				sprintf(
					/* translators: %s: reason. */
					__( 'Could not reach the other site: %s', 'sitecarry' ),
					$response->get_error_message()
				)
			);
		}

		return $response;
	}

	/**
	 * What the other site says about the package a link names.
	 *
	 * @param string $url Migration link.
	 * @param string $key Restore passphrase.
	 * @return array|\WP_Error id, bytes, sha256, files, site, created.
	 */
	private static function pull_info( $url, $key ) {
		if ( '' === $key ) {
			return new \WP_Error( 'sitecarry_import_nokey', __( 'Enter the key that came with the link: it is what proves you are allowed to take this package.', 'sitecarry' ) );
		}

		$parts = self::pull_parts( $url );

		if ( ! $parts ) {
			return new \WP_Error( 'sitecarry_import_link', __( 'That is not a migration link. It looks like https://the-other-site.com/?sitecarry-pull= followed by a long code.', 'sitecarry' ) );
		}

		$response = self::pull_request( $parts['url'] . '&info=1', $key );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$info = json_decode( $body, true );

		if ( 200 !== $code || ! is_array( $info ) || empty( $info['ok'] ) || ! Paths::is_valid_job_id( $info['id'] ?? '' ) || (int) ( $info['bytes'] ?? 0 ) < 1 ) {
			return new \WP_Error( 'sitecarry_import_refused', self::pull_message( $code, $body ) );
		}

		return array(
			'id'      => (string) $info['id'],
			'bytes'   => (int) $info['bytes'],
			'sha256'  => preg_match( '/^[a-f0-9]{64}$/', (string) ( $info['sha256'] ?? '' ) ) ? (string) $info['sha256'] : '',
			'files'   => (int) ( $info['files'] ?? 0 ),
			'site'    => (string) ( $info['site'] ?? '' ),
			'created' => (string) ( $info['created'] ?? '' ),
		);
	}

	/**
	 * @param int    $code HTTP status.
	 * @param string $body What the other site said.
	 * @return string Something a person can act on.
	 */
	private static function pull_message( $code, $body ) {
		$said = json_decode( $body, true );

		if ( is_array( $said ) && ! empty( $said['message'] ) && in_array( $code, array( 410, 429 ), true ) ) {
			return sanitize_text_field( (string) $said['message'] );
		}

		if ( 403 === $code ) {
			return __( 'The other site did not accept this link and key. Make sure the link is whole and the key is the one shown in the same "Create migration link" box, and that the link has not been used or run out: it works once. If in doubt, make a new link.', 'sitecarry' );
		}

		return sprintf(
			/* translators: %d: HTTP status. */
			__( 'The other site did not answer with a package (HTTP %d). Check the link, and that the key is the one for this package.', 'sitecarry' ),
			$code
		);
	}

	/**
	 * Removes uploads that were started and never finished.
	 *
	 * @return int How many were removed.
	 */
	public static function sweep() {
		$gone = 0;

		foreach ( (array) glob( Paths::storage_dir() . 'import_*.part' ) as $part ) {
			if ( is_file( $part ) && time() - (int) filemtime( $part ) > DAY_IN_SECONDS ) {
				wp_delete_file( $part );
				++$gone;
			}
		}

		return $gone;
	}
}
