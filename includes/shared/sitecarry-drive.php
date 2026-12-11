<?php
/**
 * Google Drive destination.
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
 * Drive has no static keys — it is OAuth or nothing — which shapes two things.
 *
 * **You supply the OAuth client.** Plugins that avoid this relay authorisation
 * through the vendor's own servers, which means the vendor's infrastructure sits in
 * the path of your backups forever. Creating a Google Cloud project and pasting a
 * client id is more work once, and nothing of yours passes through anyone else.
 *
 * **A restore cannot fetch from here.** S3 and FTP take credentials an operator can
 * type into an installer; Drive would need a refresh token baked into a file that
 * ends up at a public URL on a half-rebuilt server. So `can_fetch()` is false, and
 * the answer for Drive is to download the archives from Drive in a browser and put
 * them beside the installer — which is also less work than any OAuth dance would be.
 *
 * Scope is `drive.file`: Sitecarry can only ever see the files it created itself,
 * not the rest of the Drive.
 */
class Sitecarry_Drive implements Sitecarry_Storage {

	const AUTH_URL  = 'https://accounts.google.com/o/oauth2/v2/auth';
	const TOKEN_URL = 'https://oauth2.googleapis.com/token';
	const API_URL   = 'https://www.googleapis.com/drive/v3';
	const UPLOAD_URL = 'https://www.googleapis.com/upload/drive/v3/files';
	const SCOPE     = 'https://www.googleapis.com/auth/drive.file';

	/**
	 * Google requires every chunk but the last to be a multiple of 256 KiB.
	 * 8 MiB is 32 of them.
	 */
	const CHUNK = 8388608;

	/**
	 * @var array
	 */
	private $config;

	/**
	 * @var string
	 */
	private $access_token = '';

	/**
	 * @param array $config client_id, client_secret, refresh_token, folder.
	 */
	public function __construct( array $config ) {
		$this->config = array_merge(
			array(
				'client_id'      => '',
				'client_secret'  => '',
				'refresh_token'  => '',
				'folder'         => '',
				// Set when this site borrowed someone else's Google app: the secret it
				// would need is not here, so access tokens are fetched from there.
				'token_endpoint' => '',
				'site_url'       => '',
			),
			$config
		);
	}

	/**
	 * Builds the address the operator visits to grant access.
	 *
	 * @param string $client_id OAuth client id.
	 * @param string $redirect  Where Google sends them back to.
	 * @param string $state     Value returned untouched, used as a nonce.
	 * @return string
	 */
	public static function consent_url( $client_id, $redirect, $state ) {
		return self::AUTH_URL . '?' . http_build_query(
			array(
				'client_id'     => $client_id,
				'redirect_uri'  => $redirect,
				'response_type' => 'code',
				'scope'         => self::SCOPE,
				// Without offline access there is no refresh token, and the
				// connection would stop working an hour later.
				'access_type'   => 'offline',
				// Google only issues a refresh token the first time unless asked
				// again, which makes reconnecting silently useless without this.
				'prompt'        => 'consent',
				'state'         => $state,
			)
		);
	}

	/**
	 * Trades the one-time code for a refresh token.
	 *
	 * @param string $client_id     OAuth client id.
	 * @param string $client_secret OAuth client secret.
	 * @param string $code          Code from the redirect.
	 * @param string $redirect      The same redirect used to get the code.
	 * @return string Refresh token.
	 * @throws RuntimeException When Google refuses.
	 */
	public static function exchange_code( $client_id, $client_secret, $code, $redirect ) {
		$response = Sitecarry_Http::request(
			'POST',
			self::TOKEN_URL,
			array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			http_build_query(
				array(
					'code'          => $code,
					'client_id'     => $client_id,
					'client_secret' => $client_secret,
					'redirect_uri'  => $redirect,
					'grant_type'    => 'authorization_code',
				)
			)
		);

		$data = json_decode( $response['body'], true );

		if ( empty( $data['refresh_token'] ) ) {
			throw new RuntimeException( 'Google did not return a refresh token: ' . self::error_message( $response['body'] ) );
		}

		return (string) $data['refresh_token'];
	}

	/**
	 * @param string $body Response body.
	 * @return string
	 */
	public static function error_message( $body ) {
		$data = json_decode( $body, true );

		if ( isset( $data['error']['message'] ) ) {
			return (string) $data['error']['message'];
		}

		if ( isset( $data['error_description'] ) ) {
			return (string) $data['error_description'];
		}

		if ( isset( $data['error'] ) && is_string( $data['error'] ) ) {
			return $data['error'];
		}

		return '' === trim( $body ) ? 'no details returned.' : trim( substr( $body, 0, 200 ) );
	}

	/**
	 * Gets a usable access token, refreshing once per request.
	 *
	 * @return string
	 * @throws RuntimeException When the connection is no longer valid.
	 */
	private function token() {
		if ( '' !== $this->access_token ) {
			return $this->access_token;
		}

		if ( '' === $this->config['refresh_token'] ) {
			throw new RuntimeException( 'Google Drive is not connected.' );
		}

		if ( '' !== $this->config['token_endpoint'] ) {
			return $this->borrowed_token();
		}

		$response = Sitecarry_Http::request(
			'POST',
			self::TOKEN_URL,
			array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			http_build_query(
				array(
					'client_id'     => $this->config['client_id'],
					'client_secret' => $this->config['client_secret'],
					'refresh_token' => $this->config['refresh_token'],
					'grant_type'    => 'refresh_token',
				)
			)
		);

		$data = json_decode( $response['body'], true );

		if ( empty( $data['access_token'] ) ) {
			$message = 'Google refused the stored connection (' . self::error_message( $response['body'] ) . '). Reconnect Drive.';

			// 400/401 from the token endpoint is Google saying the grant itself is
			// gone (invalid_grant: access removed, password changed, token expired),
			// not a passing fault; a 5xx is worth retrying later.
			if ( self::refused( $response['code'] ) ) {
				throw new Sitecarry_Auth_Exception( $message );
			}

			throw new RuntimeException( $message );
		}

		$this->access_token = (string) $data['access_token'];

		return $this->access_token;
	}

	/**
	 * Whether a token answer means the sign-in is no longer accepted.
	 *
	 * @param int $code HTTP status.
	 * @return bool
	 */
	public static function refused( $code ) {
		return in_array( (int) $code, array( 400, 401, 403 ), true );
	}

	/**
	 * Whether a Drive API answer is worth asking again after a short wait.
	 *
	 * Google answers "slow down" with 429, or with 403 and a rateLimitExceeded or
	 * userRateLimitExceeded reason; 5xx is its own side failing for a moment.
	 *
	 * @param int    $code HTTP status.
	 * @param string $body Response body.
	 * @return bool
	 */
	public static function retryable( $code, $body ) {
		$code = (int) $code;

		if ( 429 === $code || ( $code >= 500 && $code <= 504 ) ) {
			return true;
		}

		return 403 === $code && (bool) preg_match( '/"reason"\s*:\s*"(?:rateLimitExceeded|userRateLimitExceeded)"/', (string) $body );
	}

	/**
	 * Asks the broker for an access token.
	 *
	 * Only a Google client secret can turn a refresh token into an access token, and
	 * a plugin is the last place to keep one — so a site that connected the quick way
	 * asks the server that holds it. The archives never go that way: they are uploaded
	 * straight from this site to Drive.
	 *
	 * @return string
	 * @throws RuntimeException When the broker or Google refuses.
	 */
	private function borrowed_token() {
		$response = Sitecarry_Http::request(
			'POST',
			$this->config['token_endpoint'],
			array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			http_build_query(
				array(
					'refresh_token' => $this->config['refresh_token'],
					'site'          => $this->config['site_url'],
				)
			)
		);

		$data = json_decode( $response['body'], true );

		if ( empty( $data['access_token'] ) ) {
			$message = 'The Google connection could not be refreshed (' . self::error_message( $response['body'] ) . '). Reconnect Drive, or connect with your own Google app.';

			if ( self::refused( $response['code'] ) ) {
				throw new Sitecarry_Auth_Exception( $message );
			}

			throw new RuntimeException( $message );
		}

		$this->access_token = (string) $data['access_token'];

		return $this->access_token;
	}

	/**
	 * @param string $method  HTTP verb.
	 * @param string $url     Absolute URL.
	 * @param array  $headers Extra headers.
	 * @param string $body    Request body.
	 * @return array{code:int,body:string,headers:array}
	 * @throws RuntimeException When Drive refuses.
	 */
	private function call( $method, $url, array $headers = array(), $body = '' ) {
		$headers['Authorization'] = 'Bearer ' . $this->token();

		// Waits of 1, 2 and 4 seconds: long enough for Google's per-second limits to
		// pass, short enough to stay inside one request's time.
		foreach ( array( 1, 2, 4, 0 ) as $wait ) {
			$response = Sitecarry_Http::request( $method, $url, $headers, $body );

			if ( 0 === $wait || ! self::retryable( $response['code'], $response['body'] ) ) {
				break;
			}

			sleep( $wait );
		}

		if ( $response['code'] < 200 || $response['code'] > 299 ) {
			$message = sprintf( 'Google Drive rejected the request (HTTP %d): %s', $response['code'], self::error_message( $response['body'] ) );

			// 401 with a fresh token means Google no longer accepts it at all.
			if ( 401 === (int) $response['code'] ) {
				throw new Sitecarry_Auth_Exception( $message );
			}

			throw new RuntimeException( $message );
		}

		return $response;
	}

	/* ===============================================================
	 * The Sitecarry_Storage contract
	 * ============================================================ */

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return 'Google Drive';
	}

	/**
	 * Drive addresses files by an id it assigns, so the name is only a name until
	 * the upload finishes and complete() reports the real identifier.
	 *
	 * {@inheritDoc}
	 */
	public function key_for( $name ) {
		return $name;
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
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function begin( $key, $total ) {
		$metadata = array( 'name' => basename( $key ) );

		if ( '' !== trim( (string) $this->config['folder'] ) ) {
			$metadata['parents'] = array( trim( (string) $this->config['folder'] ) );
		}

		$response = $this->call(
			'POST',
			self::UPLOAD_URL . '?uploadType=resumable&supportsAllDrives=true',
			array(
				'Content-Type'            => 'application/json; charset=UTF-8',
				'X-Upload-Content-Type'   => 'application/zip',
				'X-Upload-Content-Length' => (string) $total,
			),
			(string) json_encode( $metadata ) // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- This file is inlined into the standalone installer, where WordPress is not loaded.
		);

		$session = isset( $response['headers']['location'] ) ? $response['headers']['location'] : '';

		if ( '' === $session ) {
			// Naming what did come back, because the first time this fired the cause
			// was on our side and the message pointed at Google.
			throw new RuntimeException(
				'Google Drive did not open an upload session. It answered HTTP ' . $response['code']
					. ' with headers: ' . ( $response['headers'] ? implode( ', ', array_keys( $response['headers'] ) ) : 'none' )
			);
		}

		return $session;
	}

	/**
	 * {@inheritDoc}
	 */
	public function send( $key, $session, $number, $offset, $chunk, $total ) {
		$length = strlen( $chunk );
		$last   = $offset + $length - 1;

		// The session URI already carries its own authorisation, and adding a bearer
		// token to it is what makes Google answer 401 for a perfectly good upload.
		$response = Sitecarry_Http::request(
			'PUT',
			$session,
			array(
				'Content-Length' => (string) $length,
				'Content-Range'  => 'bytes ' . $offset . '-' . $last . '/' . $total,
			),
			$chunk
		);

		// 308 means "keep going" and is the normal answer to every chunk but the
		// last, so it must not be treated as an error.
		if ( 308 === $response['code'] || ( $response['code'] >= 200 && $response['code'] <= 299 ) ) {
			if ( $response['code'] >= 200 && $response['code'] <= 299 ) {
				$data = json_decode( $response['body'], true );

				// The final chunk's response carries the file id, and it is the only
				// place it is ever offered.
				return isset( $data['id'] ) ? 'id:' . $data['id'] : '';
			}

			return '';
		}

		throw new RuntimeException(
			sprintf( 'Google Drive rejected a chunk (HTTP %d): %s', $response['code'], self::error_message( $response['body'] ) )
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function complete( $key, $session, array $receipts, $total ) {
		foreach ( array_reverse( $receipts ) as $receipt ) {
			if ( 0 === strpos( (string) $receipt, 'id:' ) ) {
				return substr( $receipt, 3 );
			}
		}

		throw new RuntimeException( 'Google Drive accepted the upload but never returned a file id.' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function abort( $key, $session ) {
		if ( '' === $session ) {
			return;
		}

		try {
			// Cancelling the session stops Drive holding a half-written file.
			Sitecarry_Http::request( 'DELETE', $session );
		} catch ( RuntimeException $e ) {
			unset( $e );
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function delete( $key ) {
		$this->call( 'DELETE', self::API_URL . '/files/' . rawurlencode( $key ) . '?supportsAllDrives=true' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function fetch_into( $key, $target, $deadline ) {
		// Inside WordPress the refresh token is already here, and for a lot of people
		// Drive holds the only copy of their backup. In the standalone installer it is
		// not here, and putting it there would mean writing a Google token into a file
		// in somebody's web root — so that case still refuses.
		if ( ! defined( 'ABSPATH' ) ) {
			throw new RuntimeException(
				'Sitecarry will not put Google credentials into an installer. Download the archives from Drive and upload them next to this file.'
			);
		}

		$total = $this->size( $key );

		if ( $total < 1 ) {
			throw new RuntimeException( 'Google Drive reports that file as empty.' );
		}

		// The bytes already on disk are the resume point, so nothing has to be kept in
		// step with the file across requests.
		$offset = file_exists( $target ) ? (int) filesize( $target ) : 0;

		while ( $offset < $total && microtime( true ) < $deadline ) {
			$end = min( $offset + self::CHUNK, $total ) - 1;

			$response = $this->call(
				'GET',
				self::API_URL . '/files/' . rawurlencode( $key ) . '?alt=media&supportsAllDrives=true',
				array( 'Range' => sprintf( 'bytes=%d-%d', $offset, $end ) )
			);

			$length = strlen( $response['body'] );

			if ( $length < 1 ) {
				throw new RuntimeException( 'Google Drive stopped sending partway through.' );
			}

			$handle = fopen( $target, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

			if ( ! $handle ) {
				throw new RuntimeException( 'Could not write the downloaded archive.' );
			}

			fwrite( $handle, $response['body'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			$offset += $length;
		}

		return $offset >= $total;
	}

	/**
	 * What Drive holds under a file id, for checking a copy after upload.
	 *
	 * @param string $key File id.
	 * @return array{bytes:int,md5:string,etag:string}
	 * @throws RuntimeException When Drive refuses the request.
	 */
	public function inspect( $key ) {
		$response = $this->call( 'GET', self::API_URL . '/files/' . rawurlencode( $key ) . '?fields=size,md5Checksum&supportsAllDrives=true' );
		$data     = json_decode( $response['body'], true );

		return array(
			'bytes' => isset( $data['size'] ) ? (int) $data['size'] : 0,
			'md5'   => isset( $data['md5Checksum'] ) ? strtolower( (string) $data['md5Checksum'] ) : '',
			'etag'  => '',
		);
	}

	/**
	 * @param string $key File id.
	 * @return int Size in bytes, or 0 when Drive does not say.
	 * @throws RuntimeException When Drive refuses the request.
	 */
	private function size( $key ) {
		$response = $this->call( 'GET', self::API_URL . '/files/' . rawurlencode( $key ) . '?fields=size&supportsAllDrives=true' );
		$data     = json_decode( $response['body'], true );

		return isset( $data['size'] ) ? (int) $data['size'] : 0;
	}

	/**
	 * {@inheritDoc}
	 */
	public function test() {
		$response = $this->call(
			'POST',
			self::UPLOAD_URL . '?uploadType=media&supportsAllDrives=true',
			array( 'Content-Type' => 'text/plain' ),
			'sitecarry'
		);

		$data = json_decode( $response['body'], true );

		if ( empty( $data['id'] ) ) {
			throw new RuntimeException( 'Connected, but Drive did not accept a test file.' );
		}

		$this->delete( (string) $data['id'] );
	}
}
