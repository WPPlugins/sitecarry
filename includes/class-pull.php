<?php
/**
 * Migration links: letting another site pull a package straight from this one.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Moving a site used to mean downloading a package, an installer and a key onto one
 * computer and uploading all three to another. A migration link replaces the middle
 * of that: the installer on the new server asks this one for the archive, a piece at a
 * time, and nothing passes through anybody's computer.
 *
 * Two things are needed to get a byte out, and neither is enough alone:
 *
 *  - the token in the link, which names one package and runs out; and
 *  - a signature made with the package's restore passphrase, which is never sent: the
 *    installer proves it knows the key by signing each request with it.
 *
 * A package holds the whole database, so everything here errs towards refusing, and
 * towards saying nothing useful to someone who is guessing.
 */
final class Pull {

	/** Where the links are kept. */
	const OPTION = 'sitecarry_pull_links';

	/** The query argument the link carries. */
	const QUERY = 'sitecarry-pull';

	/** How long a request's timestamp may be out, in seconds. */
	const SKEW = 600;

	/** Failed attempts allowed per address in the window below. */
	const MAX_FAILURES = 10;

	/** The window for those, in seconds. */
	const WINDOW = 600;

	/** A link that ended this long ago is forgotten. */
	const KEEP = 30 * DAY_IN_SECONDS;

	/**
	 * How long a link may live, by name.
	 *
	 * @return array<string,int>
	 */
	public static function lifetimes() {
		return array(
			'1h'  => HOUR_IN_SECONDS,
			'24h' => DAY_IN_SECONDS,
			'7d'  => 7 * DAY_IN_SECONDS,
		);
	}

	/**
	 * Registers the endpoint. It answers before WordPress draws anything.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'serve' ), 1 );
	}

	/**
	 * What a link is doing, from what is stored about it. Pure.
	 *
	 * @param array $link Stored link.
	 * @param int   $now  Current time.
	 * @return string revoked, used, expired, progress or waiting.
	 */
	public static function link_state( array $link, $now ) {
		if ( ! empty( $link['revoked'] ) ) {
			return 'revoked';
		}

		if ( ! empty( $link['used_at'] ) ) {
			return 'used';
		}

		if ( $now >= (int) $link['expires'] ) {
			return 'expired';
		}

		return ! empty( $link['started_at'] ) ? 'progress' : 'waiting';
	}

	/**
	 * The proof an installer sends with every request. Pure.
	 *
	 * @param string $token      The token from the link.
	 * @param int    $time       Seconds since the epoch.
	 * @param string $passphrase The package's restore passphrase.
	 * @return string timestamp.signature
	 */
	public static function sign( $token, $time, $passphrase ) {
		return $time . '.' . hash_hmac( 'sha256', 'sitecarry-pull|' . $token . '|' . $time, $passphrase );
	}

	/**
	 * Whether a request's proof is good. Pure.
	 *
	 * @param string $token      Token from the link.
	 * @param string $header     What the request carried.
	 * @param string $passphrase The package's restore passphrase.
	 * @param int    $now        Current time.
	 * @return bool
	 */
	public static function verify( $token, $header, $passphrase, $now ) {
		if ( '' === $passphrase || ! preg_match( '/^(\d{9,12})\.([a-f0-9]{64})$/', (string) $header, $m ) ) {
			return false;
		}

		if ( abs( $now - (int) $m[1] ) > self::SKEW ) {
			return false;
		}

		return hash_equals( self::sign( $token, (int) $m[1], $passphrase ), (string) $header );
	}

	/**
	 * Reads a Range header. Pure.
	 *
	 * @param string $header Value of the Range header, or an empty string.
	 * @param int    $size   Size of the file.
	 * @return array|null start and end (inclusive), or null when it cannot be satisfied.
	 */
	public static function range( $header, $size ) {
		if ( '' === $header ) {
			return array( 0, $size - 1 );
		}

		if ( ! preg_match( '/^bytes=(\d*)-(\d*)$/', trim( $header ), $m ) || ( '' === $m[1] && '' === $m[2] ) ) {
			return null;
		}

		if ( '' === $m[1] ) {
			// The last N bytes.
			$length = (int) $m[2];

			return $length < 1 ? null : array( max( 0, $size - $length ), $size - 1 );
		}

		$start = (int) $m[1];
		$end   = '' === $m[2] ? $size - 1 : min( (int) $m[2], $size - 1 );

		return $start > $end || $start >= $size ? null : array( $start, $end );
	}

	/**
	 * Whether a package can be offered this way.
	 *
	 * @param string $id Package id.
	 * @return string Why not, or an empty string.
	 */
	public static function problem( $id ) {
		if ( ! Paths::is_valid_job_id( $id ) ) {
			return __( 'Invalid backup id.', 'sitecarry' );
		}

		$manifest = Chain::manifests();

		if ( empty( $manifest[ $id ] ) ) {
			return __( 'That package has no manifest.', 'sitecarry' );
		}

		if ( 'incremental' === ( $manifest[ $id ]['chain']['type'] ?? '' ) ) {
			return __( 'An incremental package is only part of a backup, so it cannot be moved on its own. Use a full backup.', 'sitecarry' );
		}

		$archive = Paths::job_file( $id, 'archive.zip' );

		if ( is_wp_error( $archive ) || ! is_readable( $archive ) ) {
			return __( 'The archive is no longer on this server. Download it from storage first.', 'sitecarry' );
		}

		return '';
	}

	/**
	 * Makes a link.
	 *
	 * @param string $id       Package id.
	 * @param string $lifetime One of the keys of lifetimes().
	 * @return array|\WP_Error url, key, expires and hash.
	 */
	public static function create( $id, $lifetime ) {
		$problem = self::problem( $id );

		if ( '' !== $problem ) {
			return new \WP_Error( 'sitecarry_pull_problem', $problem );
		}

		$lifetimes = self::lifetimes();

		if ( ! isset( $lifetimes[ $lifetime ] ) ) {
			return new \WP_Error( 'sitecarry_pull_lifetime', __( 'Choose how long the link should last.', 'sitecarry' ) );
		}

		$key = Secret::read( $id );

		if ( '' === $key ) {
			return new \WP_Error( 'sitecarry_pull_key', __( 'This package has no restore passphrase on this server, so a link to it could not be used.', 'sitecarry' ) );
		}

		$token = bin2hex( random_bytes( 20 ) );
		$hash  = hash( 'sha256', $token );
		$now   = time();
		$links = self::all();

		$links[ $hash ] = array(
			'id'      => $id,
			'created' => $now,
			'expires' => $now + $lifetimes[ $lifetime ],
		);

		self::save( $links );

		return array(
			'url'     => add_query_arg( self::QUERY, $token, home_url( '/' ) ),
			'key'     => $key,
			'expires' => $now + $lifetimes[ $lifetime ],
			'hash'    => $hash,
		);
	}

	/**
	 * Ends a link.
	 *
	 * @param string $hash Its hash.
	 * @return bool Whether there was such a link.
	 */
	public static function revoke( $hash ) {
		$links = self::all();

		if ( ! isset( $links[ $hash ] ) ) {
			return false;
		}

		$links[ $hash ]['revoked'] = time();

		self::save( $links );

		return true;
	}

	/**
	 * The links, newest first, each with what it is doing now.
	 *
	 * @return array[]
	 */
	public static function listing() {
		$now = time();
		$out = array();

		foreach ( self::all() as $hash => $link ) {
			$link['hash']  = $hash;
			$link['state'] = self::link_state( $link, $now );
			$out[]         = $link;
		}

		usort(
			$out,
			static function ( $a, $b ) {
				return $b['created'] <=> $a['created'];
			}
		);

		return $out;
	}

	/**
	 * @return array Stored links, with the long finished ones dropped.
	 */
	private static function all() {
		$links = get_option( self::OPTION, array() );
		$links = is_array( $links ) ? $links : array();
		$now   = time();

		foreach ( $links as $hash => $link ) {
			$ended = max( (int) ( $link['revoked'] ?? 0 ), (int) ( $link['used_at'] ?? 0 ), (int) $link['expires'] );

			if ( $now - $ended > self::KEEP ) {
				unset( $links[ $hash ] );
			}
		}

		return $links;
	}

	/**
	 * @param array $links Links to store.
	 * @return void
	 */
	private static function save( array $links ) {
		update_option( self::OPTION, $links, false );
	}

	/**
	 * Answers a request carrying a link, and ends it. Does nothing for any other.
	 *
	 * @return void
	 */
	public static function serve() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token is the credential; there is no logged-in user to hold a nonce.
		if ( ! isset( $_GET[ self::QUERY ] ) ) {
			return;
		}

		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-LiteSpeed-Cache-Control: no-cache' );

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant every caching plugin looks for.
		}

		$bucket = 'sitecarry_pull_fail_' . md5( self::address() );

		if ( (int) get_transient( $bucket ) >= self::MAX_FAILURES ) {
			self::refuse( 429, __( 'Too many attempts. Try again later.', 'sitecarry' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by the strict pattern on the next line.
		$token = isset( $_GET[ self::QUERY ] ) ? (string) wp_unslash( $_GET[ self::QUERY ] ) : '';
		$links = self::all();
		$hash  = preg_match( '/^[a-f0-9]{40}$/', $token ) ? hash( 'sha256', $token ) : '';
		$link  = '' !== $hash && isset( $links[ $hash ] ) ? $links[ $hash ] : null;

		// Everything that is wrong with a request looks the same from outside, so a
		// guess learns nothing about what exists.
		$proof = isset( $_SERVER['HTTP_X_SITECARRY_AUTH'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SITECARRY_AUTH'] ) ) : '';
		$key   = $link ? Secret::read( (string) $link['id'] ) : '';

		if ( ! $link || ! self::verify( $token, $proof, $key, time() ) ) {
			set_transient( $bucket, (int) get_transient( $bucket ) + 1, self::WINDOW );
			self::refuse( 403, __( 'This link is not valid.', 'sitecarry' ) );
		}

		$state = self::link_state( $link, time() );

		if ( in_array( $state, array( 'revoked', 'used', 'expired' ), true ) ) {
			self::refuse( 410, __( 'This link has ended. Ask for a new one.', 'sitecarry' ) );
		}

		$id       = (string) $link['id'];
		$archive  = Paths::job_file( $id, 'archive.zip' );
		$manifest = Chain::manifests();

		if ( is_wp_error( $archive ) || ! is_readable( $archive ) || empty( $manifest[ $id ] ) ) {
			self::refuse( 410, __( 'The archive is no longer on this server.', 'sitecarry' ) );
		}

		clearstatcache( true, $archive );

		$size   = (int) filesize( $archive );
		$sha256 = (string) ( $manifest[ $id ]['archive']['sha256'] ?? '' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
		if ( isset( $_GET['info'] ) ) {
			nocache_headers();
			header( 'Content-Type: application/json; charset=utf-8' );

			echo wp_json_encode(
				array(
					'ok'      => true,
					'id'      => $id,
					'name'    => $id . '_archive.zip',
					'bytes'   => $size,
					'sha256'  => $sha256,
					'created' => (string) ( $manifest[ $id ]['created_at'] ?? '' ),
					'files'   => (int) ( $manifest[ $id ]['files']['count'] ?? 0 ),
					'site'    => (string) ( $manifest[ $id ]['site']['home_url'] ?? '' ),
				)
			);

			exit;
		}

		// The installer asks for a piece in its own header: web servers such as LiteSpeed
		// take a standard Range header for themselves and never show it to PHP, which
		// would then send the whole archive for every piece and spend the link.
		$wanted = '';

		if ( isset( $_SERVER['HTTP_X_SITECARRY_RANGE'] ) ) {
			$wanted = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SITECARRY_RANGE'] ) );
		} elseif ( isset( $_SERVER['HTTP_RANGE'] ) ) {
			$wanted = sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) );
		}

		$range = self::range( $wanted, $size );

		if ( null === $range ) {
			header( 'Content-Range: bytes */' . $size );
			self::refuse( 416, __( 'That part of the archive does not exist.', 'sitecarry' ) );
		}

		list( $start, $end ) = $range;

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';

		if ( 'HEAD' !== $method ) {
			self::mark( $hash, 'started_at' );
		}

		$partial = '' !== $wanted;

		status_header( $partial ? 206 : 200 );
		header( 'Content-Type: application/zip' );
		header( 'Accept-Ranges: bytes' );
		header( 'Content-Length: ' . ( $end - $start + 1 ) );
		header( 'X-Sitecarry-Sha256: ' . $sha256 );

		if ( $partial ) {
			header( sprintf( 'Content-Range: bytes %d-%d/%d', $start, $end, $size ) );
		}

		if ( 'HEAD' === $method ) {
			exit;
		}

		while ( ob_get_level() ) {
			ob_end_clean();
		}

		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- hosts that forbid it are handled by the short pieces the installer asks for.

		$handle = fopen( $archive, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a file of any size; WP_Filesystem would read it whole.

		if ( ! $handle ) {
			exit;
		}

		fseek( $handle, $start );

		$left = $end - $start + 1;

		while ( $left > 0 && ! feof( $handle ) && ! connection_aborted() ) {
			$chunk = fread( $handle, min( 1048576, $left ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- as above.

			if ( false === $chunk || '' === $chunk ) {
				break;
			}

			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the bytes of a zip file, sent as application/zip.
			$left -= strlen( $chunk );
			flush();
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- as above.

		// The whole file has now been handed over, so the link is spent. A piece in
		// the middle, or a transfer cut short, leaves it open to be carried on.
		if ( 0 === $left && $end >= $size - 1 ) {
			self::mark( $hash, 'used_at' );
		}

		exit;
	}

	/**
	 * @param string $hash  Link hash.
	 * @param string $field started_at or used_at.
	 * @return void
	 */
	private static function mark( $hash, $field ) {
		$links = self::all();

		if ( isset( $links[ $hash ] ) && empty( $links[ $hash ][ $field ] ) ) {
			$links[ $hash ][ $field ] = time();

			self::save( $links );
		}
	}

	/**
	 * Ends the request with a short plain answer.
	 *
	 * @param int    $code    HTTP status.
	 * @param string $message What to say.
	 * @return void
	 */
	private static function refuse( $code, $message ) {
		status_header( $code );
		header( 'Content-Type: application/json; charset=utf-8' );

		echo wp_json_encode(
			array(
				'ok'      => false,
				'message' => $message,
			)
		);

		exit;
	}

	/**
	 * @return string Who is asking, as far as this server can tell.
	 */
	private static function address() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}
}
