<?php
/**
 * Checking the copy a destination holds against the package it came from.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Uploaded" only means the last request was answered. The commonest complaint
 * about backup plugins is a run that reported success with nothing usable at the
 * other end, so after every upload the destination is asked what it now holds,
 * and that is compared with the package here.
 *
 * Drive reports an MD5. S3 reports an ETag: the MD5 for a single-request upload,
 * and for a multipart upload the MD5 of its parts' MD5s with "-N" appended. FTP
 * reports only a size. Each is compared as strictly as it allows.
 */
final class Remote_Check {

	/** Part size of an S3 multipart upload. Matches Sitecarry_S3::CHUNK. */
	const PART = 8388608;

	/** Results. */
	const MATCH    = 'match';
	const SIZE     = 'size';
	const MISMATCH = 'mismatch';
	const UNKNOWN  = 'unknown';

	/**
	 * SHA-256, MD5 and the S3 multipart ETag of a file, in one read.
	 *
	 * @param string $file Path.
	 * @param int    $max  Above this many bytes nothing is hashed (it would not fit a request).
	 * @return array{sha256:?string,md5:?string,s3_etag:?string}
	 */
	public static function hashes( $file, $max ) {
		$none = array(
			'sha256'  => null,
			'md5'     => null,
			's3_etag' => null,
		);
		$size = (int) @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable is handled below.

		if ( $size < 1 || $size > (int) $max ) {
			return $none;
		}

		$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( ! $handle ) {
			return $none;
		}

		$sha   = hash_init( 'sha256' );
		$md5   = hash_init( 'md5' );
		$parts = '';

		while ( ! feof( $handle ) ) {
			$part = fread( $handle, self::PART ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

			if ( false === $part || '' === $part ) {
				break;
			}

			hash_update( $sha, $part );
			hash_update( $md5, $part );
			$parts .= md5( $part, true );
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$count = (int) ( strlen( $parts ) / 16 );

		return array(
			'sha256'  => hash_final( $sha ),
			'md5'     => hash_final( $md5 ),
			// Only a package bigger than one part goes up in parts.
			's3_etag' => $size > self::PART ? md5( $parts ) . '-' . $count : null,
		);
	}

	/**
	 * Compares what the destination reports with the package.
	 *
	 * @param array $package bytes, and md5 / s3_etag when they were worked out.
	 * @param array $remote  bytes (-1 when unknown), md5, etag — from inspect().
	 * @return string One of the class constants.
	 */
	public static function compare( array $package, array $remote ) {
		$bytes = isset( $remote['bytes'] ) ? (int) $remote['bytes'] : -1;

		if ( $bytes < 0 ) {
			return self::UNKNOWN;
		}

		if ( $bytes !== (int) ( $package['bytes'] ?? -2 ) ) {
			return self::MISMATCH;
		}

		$md5  = strtolower( (string) ( $package['md5'] ?? '' ) );
		$etag = strtolower( trim( (string) ( $remote['etag'] ?? '' ), '"' ) );

		if ( '' !== (string) ( $remote['md5'] ?? '' ) && '' !== $md5 ) {
			return hash_equals( $md5, strtolower( (string) $remote['md5'] ) ) ? self::MATCH : self::MISMATCH;
		}

		if ( '' !== $etag ) {
			if ( '' !== $md5 && preg_match( '/^[0-9a-f]{32}$/', $etag ) ) {
				return hash_equals( $md5, $etag ) ? self::MATCH : self::SIZE;
			}

			$multi = strtolower( (string) ( $package['s3_etag'] ?? '' ) );

			if ( '' !== $multi && preg_match( '/^[0-9a-f]{32}-\d+$/', $etag ) ) {
				return hash_equals( $multi, $etag ) ? self::MATCH : self::SIZE;
			}
		}

		// The size matches and nothing better was offered (FTP, an encrypted bucket).
		return self::SIZE;
	}

	/**
	 * Asks the destination about a copy just written and judges it.
	 *
	 * An S3 ETag that does not match is not called a mismatch: encrypted buckets
	 * (SSE-KMS) return ETags that are not MD5s at all, and calling a good copy bad
	 * would be worse than settling for its size.
	 *
	 * @param object $client   Storage client.
	 * @param string $key      Remote identifier.
	 * @param array  $manifest Package manifest (archive bytes, md5, s3_etag).
	 * @return array{state:string,at:string,remote_bytes:int}
	 */
	public static function check( $client, $key, array $manifest ) {
		$archive = isset( $manifest['archive'] ) ? (array) $manifest['archive'] : array();
		$remote  = array( 'bytes' => -1 );

		if ( is_object( $client ) && method_exists( $client, 'inspect' ) ) {
			try {
				$remote = (array) $client->inspect( $key );
			} catch ( \Sitecarry_Auth_Exception $e ) {
				throw $e;
			} catch ( \RuntimeException $e ) {
				$remote = array( 'bytes' => -1 );
			}
		}

		return array(
			'state'        => self::compare( $archive, $remote ),
			'at'           => gmdate( 'c' ),
			'remote_bytes' => isset( $remote['bytes'] ) ? (int) $remote['bytes'] : -1,
		);
	}
}
