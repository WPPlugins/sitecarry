<?php
/**
 * Minimal S3 client: Signature Version 4 plus the calls an upload and a download
 * need.
 *
 * Namespace-free and WordPress-free, because the standalone restore installer
 * inlines this file: a restore may have to fetch its archives from storage on a
 * server where WordPress no longer exists.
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
 * Why not the AWS SDK: it is tens of megabytes with its dependencies, and WordPress
 * has a long history of two plugins bundling different versions of the same library
 * and breaking each other. Everything needed here is a handful of REST calls and a
 * signing routine, so this has no dependency surface at all.
 *
 * Works against anything S3-compatible — Backblaze B2, Wasabi, DigitalOcean Spaces,
 * MinIO — by setting a custom endpoint, which switches the URL to path style.
 *
 * Failures throw. WP_Error does not exist inside the installer, and a transfer that
 * quietly returns false is how a restore ends up with half a file.
 */
class Sitecarry_S3 implements Sitecarry_Storage {

	const SERVICE   = 's3';
	const ALGORITHM = 'AWS4-HMAC-SHA256';

	/**
	 * S3 requires at least 5MB for every part but the last; larger parts mean fewer
	 * round trips, bounded by having to hold one in memory.
	 */
	const CHUNK = 8388608;

	/** SHA-256 of the empty string; the payload hash for every bodyless request. */
	const EMPTY_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

	/**
	 * @var array
	 */
	private $config;

	/**
	 * @param array $config key, secret, region, bucket, endpoint, prefix.
	 */
	public function __construct( array $config ) {
		$this->config = array_merge(
			array(
				'key'      => '',
				'secret'   => '',
				'region'   => 'us-east-1',
				'bucket'   => '',
				'endpoint' => '',
				'prefix'   => '',
			),
			$config
		);
	}

	/* ===============================================================
	 * Signing — pure, so the awkward parts are unit-testable.
	 * ============================================================ */

	/**
	 * Percent-encodes a path while leaving the separators alone.
	 *
	 * A key containing a space or a plus sign signs wrong under the usual
	 * urlencode(), and S3 answers with SignatureDoesNotMatch and no explanation.
	 *
	 * @param string $path Object path, already starting with a slash.
	 * @return string
	 */
	public static function encode_path( $path ) {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}

	/**
	 * @param array $query Query parameters.
	 * @return string Canonical query string: sorted, encoded, `key=` for empty values.
	 */
	public static function canonical_query( array $query ) {
		ksort( $query );

		$pairs = array();

		foreach ( $query as $name => $value ) {
			$pairs[] = rawurlencode( (string) $name ) . '=' . rawurlencode( (string) $value );
		}

		return implode( '&', $pairs );
	}

	/**
	 * Builds the canonical request that the signature is computed over.
	 *
	 * @param string $method       HTTP verb.
	 * @param string $path         Object path.
	 * @param array  $query        Query parameters.
	 * @param array  $headers      Headers to sign, any case.
	 * @param string $payload_hash Hex SHA-256 of the body.
	 * @return array{0:string,1:string} Canonical request and its signed-header list.
	 */
	public static function canonical_request( $method, $path, array $query, array $headers, $payload_hash ) {
		$normalised = array();

		foreach ( $headers as $name => $value ) {
			// Header names lowercase, values whitespace-collapsed: both are required,
			// and getting either wrong fails with the same opaque error.
			$normalised[ strtolower( trim( (string) $name ) ) ] = preg_replace( '/\s+/', ' ', trim( (string) $value ) );
		}

		ksort( $normalised );

		$canonical_headers = '';

		foreach ( $normalised as $name => $value ) {
			$canonical_headers .= $name . ':' . $value . "\n";
		}

		$signed = implode( ';', array_keys( $normalised ) );

		$request = strtoupper( $method ) . "\n"
			. self::encode_path( $path ) . "\n"
			. self::canonical_query( $query ) . "\n"
			. $canonical_headers . "\n"
			. $signed . "\n"
			. $payload_hash;

		return array( $request, $signed );
	}

	/**
	 * Derives the request-specific signing key.
	 *
	 * Scoped to one day, one region and one service, so a leaked signature cannot
	 * be replayed elsewhere.
	 *
	 * @param string $secret  Secret access key.
	 * @param string $date    YYYYMMDD.
	 * @param string $region  Region name.
	 * @param string $service Service name.
	 * @return string Raw binary key.
	 */
	public static function signing_key( $secret, $date, $region, $service ) {
		$key = hash_hmac( 'sha256', $date, 'AWS4' . $secret, true );
		$key = hash_hmac( 'sha256', $region, $key, true );
		$key = hash_hmac( 'sha256', $service, $key, true );

		return hash_hmac( 'sha256', 'aws4_request', $key, true );
	}

	/**
	 * @param string $timestamp Full ISO8601 basic timestamp, e.g. 20260811T103000Z.
	 * @param string $scope     Credential scope, e.g. 20260811/eu-west-1/s3/aws4_request.
	 * @param string $request   Canonical request.
	 * @return string
	 */
	public static function string_to_sign( $timestamp, $scope, $request ) {
		return self::ALGORITHM . "\n" . $timestamp . "\n" . $scope . "\n" . hash( 'sha256', $request );
	}

	/**
	 * Pulls the human-readable part out of an S3 XML error.
	 *
	 * @param string $body Response body.
	 * @return string
	 */
	public static function error_message( $body ) {
		if ( preg_match( '#<Message>(.*?)</Message>#s', $body, $matches ) ) {
			return trim( $matches[1] );
		}

		return '' === trim( $body ) ? 'no details returned.' : trim( substr( $body, 0, 200 ) );
	}

	/**
	 * The machine-readable code of an S3 XML error, e.g. SignatureDoesNotMatch.
	 *
	 * @param string $body Response body.
	 * @return string Empty when there is none.
	 */
	public static function error_code( $body ) {
		return preg_match( '#<Code>(.*?)</Code>#s', (string) $body, $matches ) ? trim( $matches[1] ) : '';
	}

	/**
	 * Error codes that mean the keys themselves are refused, not a passing fault.
	 */
	const AUTH_CODES = array( 'InvalidAccessKeyId', 'SignatureDoesNotMatch', 'AccessDenied', 'InvalidToken', 'ExpiredToken', 'AccountProblem' );

	/* ===============================================================
	 * Requests
	 * ============================================================ */

	/**
	 * @return string Host the request goes to.
	 */
	private function host() {
		$endpoint = trim( (string) $this->config['endpoint'] );

		if ( '' !== $endpoint ) {
			$parsed = parse_url( $endpoint ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url

			return isset( $parsed['host'] ) ? $parsed['host'] : $endpoint;
		}

		return $this->config['bucket'] . '.s3.' . $this->config['region'] . '.amazonaws.com'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- This is the destination the user chose for their own backup archives, not an asset the site loads.
	}

	/**
	 * @param string $key Object key.
	 * @return string Path portion of the URL.
	 */
	private function path( $key ) {
		$key = ltrim( (string) $key, '/' );

		// Virtual-hosted style on AWS; path style everywhere else, because that is
		// what every S3-compatible provider accepts.
		return '' === trim( (string) $this->config['endpoint'] )
			? '/' . $key
			: '/' . $this->config['bucket'] . '/' . $key;
	}

	/**
	 * Signs and sends one request.
	 *
	 * @param string $method  HTTP verb.
	 * @param string $key     Object key.
	 * @param array  $query   Query parameters.
	 * @param string $body    Request body.
	 * @param array  $headers Extra headers.
	 * @return array{code:int,body:string,headers:array}
	 * @throws RuntimeException When the request cannot be made or is refused.
	 */
	private function request( $method, $key, array $query = array(), $body = '', array $headers = array() ) {
		if ( '' === $this->config['key'] || '' === $this->config['secret'] || '' === $this->config['bucket'] ) {
			throw new RuntimeException( 'The storage destination is not fully configured.' );
		}

		$path      = $this->path( $key );
		$host      = $this->host();
		$timestamp = gmdate( 'Ymd\THis\Z' );
		$date      = substr( $timestamp, 0, 8 );
		$hash      = '' === $body ? self::EMPTY_HASH : hash( 'sha256', $body );

		$signed_headers = array_merge(
			$headers,
			array(
				'host'                 => $host,
				'x-amz-date'           => $timestamp,
				'x-amz-content-sha256' => $hash,
			)
		);

		list( $canonical, $signed_list ) = self::canonical_request( $method, $path, $query, $signed_headers, $hash );

		$scope     = $date . '/' . $this->config['region'] . '/' . self::SERVICE . '/aws4_request';
		$signature = hash_hmac(
			'sha256',
			self::string_to_sign( $timestamp, $scope, $canonical ),
			self::signing_key( $this->config['secret'], $date, $this->config['region'], self::SERVICE )
		);

		$signed_headers['Authorization'] = self::ALGORITHM
			. ' Credential=' . $this->config['key'] . '/' . $scope
			. ', SignedHeaders=' . $signed_list
			. ', Signature=' . $signature;

		unset( $signed_headers['host'] );

		$query_string = self::canonical_query( $query );
		$url          = 'https://' . $host . self::encode_path( $path ) . ( '' !== $query_string ? '?' . $query_string : '' );

		$response = Sitecarry_Http::request( strtoupper( $method ), $url, $signed_headers, $body );

		if ( $response['code'] < 200 || $response['code'] > 299 ) {
			$code    = self::error_code( $response['body'] );
			$message = sprintf(
				'Storage rejected the request (HTTP %d%s): %s',
				$response['code'],
				'' !== $code ? ', ' . $code : '',
				self::error_message( $response['body'] )
			);

			// A HEAD has no body to read a code from, so a bare 403 counts too.
			if ( in_array( $code, self::AUTH_CODES, true ) || ( 403 === (int) $response['code'] && '' === $code ) ) {
				throw new Sitecarry_Auth_Exception( $message );
			}

			throw new RuntimeException( $message );
		}

		return $response;
	}

	/* ===============================================================
	 * Operations
	 * ============================================================ */

	/**
	 * @param string $name Package file name.
	 * @return string Full object key, including any configured prefix.
	 */
	public function key_for( $name ) {
		$prefix = trim( (string) $this->config['prefix'], '/' );

		return '' === $prefix ? $name : $prefix . '/' . $name;
	}

	/**
	 * @param string $key  Object key.
	 * @param string $body Object contents.
	 * @throws RuntimeException On failure.
	 */
	public function put( $key, $body ) {
		$this->request( 'PUT', $key, array(), $body, array( 'content-type' => 'application/octet-stream' ) );
	}

	/**
	 * @param string $key Object key.
	 * @throws RuntimeException On failure.
	 */
	public function delete( $key ) {
		$this->request( 'DELETE', $key );
	}

	/**
	 * @param string $key Object key.
	 * @return int Object size in bytes.
	 * @throws RuntimeException On failure.
	 */
	public function size( $key ) {
		$response = $this->request( 'HEAD', $key );
		$headers  = $response['headers'];

		return isset( $headers['content-length'] ) ? (int) $headers['content-length'] : 0;
	}

	/**
	 * What the destination holds under a key, for checking a copy after upload.
	 *
	 * The ETag of a single-request upload is the object's MD5; a multipart upload's
	 * is the MD5 of its parts' MD5s with "-N" on the end. Encrypted buckets (SSE-KMS)
	 * use neither, and the caller then falls back to the size.
	 *
	 * @param string $key Object key.
	 * @return array{bytes:int,md5:string,etag:string}
	 * @throws RuntimeException On failure.
	 */
	public function inspect( $key ) {
		$response = $this->request( 'HEAD', $key );
		$headers  = $response['headers'];
		$etag     = isset( $headers['etag'] ) ? ( is_array( $headers['etag'] ) ? (string) reset( $headers['etag'] ) : (string) $headers['etag'] ) : '';

		return array(
			'bytes' => isset( $headers['content-length'] ) ? (int) $headers['content-length'] : 0,
			'md5'   => '',
			'etag'  => strtolower( trim( $etag, "\" \t" ) ),
		);
	}

	/**
	 * Fetches part of an object.
	 *
	 * Range requests are what make a restore's download resumable: a two-gigabyte
	 * archive cannot arrive inside one PHP request, and starting over each time
	 * would mean it never arrives at all.
	 *
	 * @param string $key    Object key.
	 * @param int    $offset First byte wanted.
	 * @param int    $length How many bytes.
	 * @return string
	 * @throws RuntimeException On failure.
	 */
	public function get_range( $key, $offset, $length ) {
		$offset = max( 0, (int) $offset );
		$last   = $offset + max( 1, (int) $length ) - 1;

		$response = $this->request( 'GET', $key, array(), '', array( 'range' => 'bytes=' . $offset . '-' . $last ) );

		return $response['body'];
	}

	/**
	 * @param string $key Object key.
	 * @return string
	 * @throws RuntimeException On failure.
	 */
	public function get( $key ) {
		$response = $this->request( 'GET', $key );

		return $response['body'];
	}

	/**
	 * @param string $key Object key.
	 * @return string Upload id.
	 * @throws RuntimeException On failure.
	 */
	public function create_multipart( $key ) {
		$response = $this->request( 'POST', $key, array( 'uploads' => '' ), '', array( 'content-type' => 'application/octet-stream' ) );

		if ( ! preg_match( '#<UploadId>(.*?)</UploadId>#s', $response['body'], $matches ) ) {
			throw new RuntimeException( 'Storage did not return an upload id.' );
		}

		return trim( $matches[1] );
	}

	/**
	 * @param string $key       Object key.
	 * @param string $upload_id Upload id.
	 * @param int    $number    Part number, starting at 1.
	 * @param string $body      Part contents.
	 * @return string The part's ETag, needed to complete the upload.
	 * @throws RuntimeException On failure.
	 */
	public function upload_part( $key, $upload_id, $number, $body ) {
		$response = $this->request(
			'PUT',
			$key,
			array(
				'partNumber' => (string) (int) $number,
				'uploadId'   => $upload_id,
			),
			$body
		);

		$etag = isset( $response['headers']['etag'] ) ? $response['headers']['etag'] : '';

		// Same reasoning as the Drive session: without the ETag the part is lost, and
		// a message that does not say what arrived sends you looking at the wrong end.
		if ( '' === $etag ) {
			throw new RuntimeException(
				'The storage service returned no ETag for part ' . (int) $number . '. It answered HTTP ' . $response['code']
					. ' with headers: ' . ( $response['headers'] ? implode( ', ', array_keys( $response['headers'] ) ) : 'none' )
			);
		}


		return is_array( $etag ) ? (string) reset( $etag ) : (string) $etag;
	}

	/**
	 * Builds the XML that completes a multipart upload. Pure, so it is testable.
	 *
	 * @param array $parts List of ['number' => int, 'etag' => string].
	 * @return string
	 */
	public static function complete_body( array $parts ) {
		$xml = '<CompleteMultipartUpload>';

		foreach ( $parts as $part ) {
			// The ETag comes back quoted and must be sent back exactly as received.
			$xml .= '<Part><PartNumber>' . (int) $part['number'] . '</PartNumber>'
				. '<ETag>' . htmlspecialchars( (string) $part['etag'], ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '</ETag></Part>';
		}

		return $xml . '</CompleteMultipartUpload>';
	}

	/**
	 * @param string $key       Object key.
	 * @param string $upload_id Upload id.
	 * @param array  $parts     List of ['number' => int, 'etag' => string].
	 * @throws RuntimeException On failure.
	 */
	public function complete_multipart( $key, $upload_id, array $parts ) {
		$response = $this->request(
			'POST',
			$key,
			array( 'uploadId' => $upload_id ),
			self::complete_body( $parts ),
			array( 'content-type' => 'application/xml' )
		);

		// S3 can return 200 with an error inside the body for this call specifically,
		// because the response starts streaming before the merge finishes.
		if ( false !== strpos( $response['body'], '<Error>' ) ) {
			throw new RuntimeException( self::error_message( $response['body'] ) );
		}
	}

	/**
	 * @param string $key       Object key.
	 * @param string $upload_id Upload id.
	 */
	public function abort_multipart( $key, $upload_id ) {
		try {
			$this->request( 'DELETE', $key, array( 'uploadId' => $upload_id ) );
		} catch ( RuntimeException $e ) {
			// Best effort: this runs while already handling a failure.
			unset( $e );
		}
	}

	/* ===============================================================
	 * The Sitecarry_Storage contract
	 * ============================================================ */

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return '' === trim( (string) $this->config['endpoint'] ) ? 'Amazon S3' : 'S3-compatible storage';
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
		// One request is enough for a small package, and a single-part multipart
		// upload would just be three round trips instead of one.
		return $total <= self::CHUNK ? '' : $this->create_multipart( $key );
	}

	/**
	 * {@inheritDoc}
	 */
	public function send( $key, $session, $number, $offset, $chunk, $total ) {
		if ( '' === $session ) {
			$this->put( $key, $chunk );

			return '';
		}

		return $this->upload_part( $key, $session, $number, $chunk );
	}

	/**
	 * {@inheritDoc}
	 */
	public function complete( $key, $session, array $receipts, $total ) {
		if ( '' === $session ) {
			return $key;
		}

		$parts = array();

		foreach ( array_values( $receipts ) as $index => $etag ) {
			$parts[] = array(
				'number' => $index + 1,
				'etag'   => $etag,
			);
		}

		try {
			$this->complete_multipart( $key, $session, $parts );
		} catch ( RuntimeException $e ) {
			// An abandoned multipart upload is billed until it is aborted.
			$this->abort_multipart( $key, $session );

			throw $e;
		}

		return $key;
	}

	/**
	 * {@inheritDoc}
	 */
	public function abort( $key, $session ) {
		if ( '' !== $session ) {
			$this->abort_multipart( $key, $session );
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function fetch_into( $key, $target, $deadline ) {
		$total = $this->size( $key );

		if ( $total < 1 ) {
			throw new RuntimeException( 'Storage reports that object as empty.' );
		}

		$offset = file_exists( $target ) ? (int) filesize( $target ) : 0;

		while ( $offset < $total && microtime( true ) < $deadline ) {
			$chunk  = $this->get_range( $key, $offset, self::CHUNK );
			$length = strlen( $chunk );

			if ( $length < 1 ) {
				throw new RuntimeException( 'Storage stopped sending partway through.' );
			}

			$handle = fopen( $target, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

			if ( ! $handle ) {
				throw new RuntimeException( 'Could not write the downloaded archive.' );
			}

			fwrite( $handle, $chunk ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			$offset += $length;
		}

		return $offset >= $total;
	}

	/**
	 * Proves the credentials can actually write and delete, which listing does not.
	 *
	 * @throws RuntimeException When storage is unusable for backups.
	 */
	public function test() {
		$key = $this->key_for( 'sitecarry-write-test-' . bin2hex( random_bytes( 6 ) ) . '.txt' );

		$this->put( $key, 'sitecarry' );

		try {
			$this->delete( $key );
		} catch ( RuntimeException $e ) {
			throw new RuntimeException(
				'Uploading worked but deleting did not, so old backups could never be pruned. Add s3:DeleteObject to this key.'
			);
		}
	}
}
