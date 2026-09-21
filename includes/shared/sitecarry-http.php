<?php
/**
 * One HTTP call, however this environment can make it.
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
 * Inside WordPress every request goes through the HTTP API. The restore installer
 * runs with no WordPress at all, so it defines its own transport before inlining
 * this file, and that is used only when the HTTP API does not exist.
 */
final class Sitecarry_Http {

	/**
	 * @param string $method  HTTP verb.
	 * @param string $url     Absolute URL.
	 * @param array  $headers Request headers.
	 * @param string $body    Request body.
	 * @param int    $timeout Seconds.
	 * @return array{code:int,body:string,headers:array}
	 * @throws RuntimeException When the request cannot be made at all.
	 */
	public static function request( $method, $url, array $headers = array(), $body = '', $timeout = 120 ) {
		if ( function_exists( 'wp_remote_request' ) ) {
			return self::via_wordpress( $method, $url, $headers, $body, $timeout );
		}

		if ( function_exists( 'sitecarry_installer_http' ) ) {
			return sitecarry_installer_http( $method, $url, $headers, $body, $timeout );
		}

		throw new RuntimeException( 'No HTTP transport is available.' );
	}

	/**
	 * @param string $method  HTTP verb.
	 * @param string $url     Absolute URL.
	 * @param array  $headers Request headers.
	 * @param string $body    Request body.
	 * @param int    $timeout Seconds.
	 * @return array{code:int,body:string,headers:array}
	 * @throws RuntimeException On transport failure.
	 */
	private static function via_wordpress( $method, $url, array $headers, $body, $timeout ) {
		$response = wp_remote_request(
			$url,
			array(
				'method'  => $method,
				'timeout' => $timeout,
				'headers' => $headers,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( $response->get_error_message() );
		}

		$received = array();

		// wp_remote_retrieve_headers() hands back a case-insensitive dictionary object,
		// not an array. Casting that object to an array does NOT give you the headers:
		// it gives you its protected $data property under a mangled key, so every
		// lookup silently misses. That cost S3 its multipart ETags and Google Drive
		// its upload session, both failing as if the service had refused.
		$raw = wp_remote_retrieve_headers( $response );

		if ( is_object( $raw ) && method_exists( $raw, 'getAll' ) ) {
			$raw = $raw->getAll();
		}

		foreach ( (array) $raw as $name => $value ) {
			$received[ strtolower( $name ) ] = is_array( $value ) ? (string) reset( $value ) : (string) $value;
		}

		return array(
			'code'    => (int) wp_remote_retrieve_response_code( $response ),
			'body'    => (string) wp_remote_retrieve_body( $response ),
			'headers' => $received,
		);
	}

	/**
	 * @param string $url Absolute URL.
	 * @return string Host, for an error message that says where it failed.
	 */
	public static function host_of( $url ) {
		$parsed = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url

		return isset( $parsed['host'] ) ? $parsed['host'] : $url;
	}
}
