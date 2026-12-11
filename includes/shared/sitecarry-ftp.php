<?php
/**
 * FTP destination.
 *
 * Namespace-free and WordPress-free: the restore installer inlines this.
 *
 * @package Sitecarry
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Exception messages here are not output. One reaches a screen only after being
 * escaped at the point of display — `wp_die( esc_html( … ) )` in PHP, and
 * `element.textContent` in admin.js, which cannot render markup at all. Escaping
 * at the throw site as well would double-escape those, and would put HTML entities
 * into log files, WP-CLI output and failure emails.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Plain FTP, on PHP's own extension — no library, no bundled dependency.
 *
 * **Not SFTP.** SFTP needs either the `ssh2` extension, which almost no host has,
 * or a bundled crypto library the size of the AWS SDK this plugin deliberately
 * avoided. FTP over TLS is offered instead, and the settings screen says plainly
 * that plain FTP sends the password and the whole backup in clear.
 *
 * Resuming is a byte offset in both directions, which is exactly what a budgeted
 * transfer needs: uploads append at the offset, and downloads use PHP's
 * non-blocking transfer so the loop can stop on time and continue next request.
 */
class Sitecarry_Ftp implements Sitecarry_Storage {

	/** FTP has no minimum part size, so this is only about memory and round trips. */
	const CHUNK = 4194304;

	/**
	 * @var array
	 */
	private $config;

	/**
	 * @var resource|null
	 */
	private $connection = null;

	/**
	 * @param array $config host, port, user, password, path, ssl, passive.
	 */
	public function __construct( array $config ) {
		$this->config = array_merge(
			array(
				'host'     => '',
				'port'     => 21,
				'user'     => '',
				'password' => '',
				'path'     => '',
				'ssl'      => false,
				'passive'  => true,
			),
			$config
		);
	}

	/**
	 * Closes the connection when this object goes away.
	 */
	public function __destruct() {
		if ( $this->connection ) {
			@ftp_close( $this->connection ); // phpcs:ignore
		}
	}

	/**
	 * Connects and logs in, once per request.
	 *
	 * @return resource
	 * @throws RuntimeException When the server refuses.
	 */
	private function connect() {
		if ( $this->connection ) {
			return $this->connection;
		}

		if ( ! function_exists( 'ftp_connect' ) ) {
			throw new RuntimeException( 'This server has no FTP support in PHP.' );
		}

		$host = (string) $this->config['host'];
		$port = (int) $this->config['port'] > 0 ? (int) $this->config['port'] : 21;

		if ( '' === $host ) {
			throw new RuntimeException( 'No FTP host is configured.' );
		}

		$connection = $this->config['ssl'] && function_exists( 'ftp_ssl_connect' )
			? @ftp_ssl_connect( $host, $port, 20 ) // phpcs:ignore
			: @ftp_connect( $host, $port, 20 ); // phpcs:ignore

		if ( ! $connection ) {
			throw new RuntimeException( 'Could not reach the FTP server at ' . $host . ':' . $port . '.' );
		}

		if ( ! @ftp_login( $connection, (string) $this->config['user'], (string) $this->config['password'] ) ) { // phpcs:ignore
			@ftp_close( $connection ); // phpcs:ignore

			throw new Sitecarry_Auth_Exception( 'The FTP server rejected that username or password.' );
		}

		// Almost every server behind a firewall needs this, and the failure without
		// it is a connection that logs in fine and then hangs on the first transfer.
		if ( $this->config['passive'] ) {
			@ftp_pasv( $connection, true ); // phpcs:ignore
		}

		$this->connection = $connection;

		return $connection;
	}

	/**
	 * Creates the target directory, one level at a time.
	 *
	 * @param resource $connection Live connection.
	 */
	private function ensure_directory( $connection ) {
		$path = trim( str_replace( '\\', '/', (string) $this->config['path'] ), '/' );

		if ( '' === $path ) {
			return;
		}

		$here = '';

		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment ) {
				continue;
			}

			$here .= '/' . $segment;

			// mkdir fails when it already exists, which is the normal case and not
			// worth distinguishing — the chdir below is the real test.
			if ( ! @ftp_chdir( $connection, $here ) ) { // phpcs:ignore
				@ftp_mkdir( $connection, $here ); // phpcs:ignore
			}
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return 'FTP';
	}

	/**
	 * {@inheritDoc}
	 */
	public function key_for( $name ) {
		$path = trim( str_replace( '\\', '/', (string) $this->config['path'] ), '/' );

		return '' === $path ? $name : $path . '/' . $name;
	}

	/**
	 * {@inheritDoc}
	 */
	public function chunk_size() {
		return self::CHUNK;
	}

	/**
	 * {@inheritDoc}
	 */
	public function can_fetch() {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function begin( $key, $total ) {
		$connection = $this->connect();

		$this->ensure_directory( $connection );

		// Uploaded under a temporary name and renamed at the end, so an interrupted
		// transfer never looks like a finished archive.
		@ftp_delete( $connection, $key . '.part' ); // phpcs:ignore

		return 'part';
	}

	/**
	 * {@inheritDoc}
	 */
	public function send( $key, $session, $number, $offset, $chunk, $total ) {
		$connection = $this->connect();
		$stream     = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( ! $stream ) {
			throw new RuntimeException( 'Could not buffer a chunk for upload.' );
		}

		fwrite( $stream, $chunk ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		rewind( $stream );

		// The offset is a position in the *remote* file, which is what makes an
		// interrupted upload resumable rather than restartable.
		$sent = @ftp_fput( $connection, $key . '.part', $stream, FTP_BINARY, $offset ); // phpcs:ignore

		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( ! $sent ) {
			throw new RuntimeException( 'The FTP server refused part of the upload. Check the folder is writable.' );
		}

		return '';
	}

	/**
	 * {@inheritDoc}
	 */
	public function complete( $key, $session, array $receipts, $total ) {
		$connection = $this->connect();

		@ftp_delete( $connection, $key ); // phpcs:ignore

		if ( ! @ftp_rename( $connection, $key . '.part', $key ) ) { // phpcs:ignore
			throw new RuntimeException( 'Uploaded the archive but could not put it in place.' );
		}

		return $key;
	}

	/**
	 * {@inheritDoc}
	 */
	public function abort( $key, $session ) {
		try {
			@ftp_delete( $this->connect(), $key . '.part' ); // phpcs:ignore
		} catch ( RuntimeException $e ) {
			unset( $e );
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function delete( $key ) {
		if ( ! @ftp_delete( $this->connect(), $key ) ) { // phpcs:ignore
			throw new RuntimeException( 'Could not delete ' . $key . ' from the FTP server.' );
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function fetch_into( $key, $target, $deadline ) {
		$connection = $this->connect();
		$offset     = file_exists( $target ) ? (int) filesize( $target ) : 0;
		$size       = @ftp_size( $connection, $key ); // phpcs:ignore

		if ( $size < 0 ) {
			throw new RuntimeException( 'The FTP server does not have ' . $key . '.' );
		}

		if ( $offset >= $size ) {
			return true;
		}

		$handle = fopen( $target, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( ! $handle ) {
			throw new RuntimeException( 'Could not write the downloaded archive.' );
		}

		// Non-blocking so the loop can stop on time; the next request resumes from
		// however many bytes reached the file.
		$state = @ftp_nb_fget( $connection, $handle, $key, FTP_BINARY, $offset ); // phpcs:ignore

		while ( FTP_MOREDATA === $state && microtime( true ) < $deadline ) {
			$state = @ftp_nb_continue( $connection ); // phpcs:ignore
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( FTP_FAILED === $state ) {
			throw new RuntimeException( 'The FTP download of ' . $key . ' failed.' );
		}

		return FTP_FINISHED === $state;
	}

	/**
	 * What the server holds under a path, for checking a copy after upload.
	 *
	 * FTP can report a size and nothing else, so an FTP copy is checked by size.
	 * Some servers do not support even that and answer -1, which is passed on as
	 * "could not tell", not as an empty file.
	 *
	 * @param string $key Remote path.
	 * @return array{bytes:int,md5:string,etag:string}
	 * @throws RuntimeException On failure.
	 */
	public function inspect( $key ) {
		$size = @ftp_size( $this->connect(), $key ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- -1 means the server would not say, handled by the caller.

		return array(
			'bytes' => (int) $size,
			'md5'   => '',
			'etag'  => '',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function test() {
		$connection = $this->connect();

		$this->ensure_directory( $connection );

		$key    = $this->key_for( 'sitecarry-write-test-' . bin2hex( random_bytes( 6 ) ) . '.txt' );
		$stream = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		fwrite( $stream, 'sitecarry' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		rewind( $stream );

		$written = @ftp_fput( $connection, $key, $stream, FTP_BINARY ); // phpcs:ignore

		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( ! $written ) {
			throw new RuntimeException( 'Connected, but could not write to that folder.' );
		}

		if ( ! @ftp_delete( $connection, $key ) ) { // phpcs:ignore
			throw new RuntimeException( 'Uploading worked but deleting did not, so old backups could never be pruned.' );
		}
	}
}
