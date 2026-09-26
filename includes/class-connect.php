<?php
/**
 * Borrowing Dotance's Google app, for people who will never make their own.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Connecting Drive properly means creating a Google OAuth client — ten minutes of
 * console work that a lot of people will simply not do, and then their backups live
 * in one place only. This offers the other way: borrow the app dotance.com holds.
 *
 * What that costs, said plainly on the screen and in the readme: the authorisation
 * handshake goes through dotance.com, and so does one token refresh an hour. What it
 * never costs: the archives, which go from this site straight to Drive either way.
 */
final class Connect {

	/** Where the handshake starts. */
	const START_URL = 'https://dotance.com/wp-json/dotance/v1/google/start';

	/** Where this site collects its token, once, server to server. */
	const CLAIM_URL = 'https://dotance.com/wp-json/dotance/v1/google/claim';

	/** Where a refresh token becomes an access token. */
	const TOKEN_URL = 'https://dotance.com/wp-json/dotance/v1/google/token';

	/**
	 * The address the operator is sent to.
	 *
	 * @param string $return Where the broker sends them back to.
	 * @param string $state  Nonce, returned untouched.
	 * @return string
	 */
	public static function start_url( $return, $state ) {
		return self::START_URL . '?' . http_build_query(
			array(
				'return' => $return,
				'state'  => $state,
			)
		);
	}

	/**
	 * Trades the one-time claim code for the refresh token it stands for.
	 *
	 * @param string $claim Claim code from the redirect.
	 * @return string|\WP_Error Refresh token.
	 */
	public static function claim( $claim ) {
		$response = wp_remote_post(
			self::CLAIM_URL,
			array(
				'timeout' => 20,
				'body'    => array(
					'claim' => $claim,
					'site'  => home_url( '/' ),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'sitecarry_connect_unreachable', __( 'The connection service could not be reached. Try again, or connect with your own Google app.', 'sitecarry' ) );
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( empty( $body['refresh_token'] ) ) {
			return new \WP_Error(
				'sitecarry_connect_refused',
				isset( $body['message'] )
					? (string) $body['message']
					: __( 'That connection could not be completed. Start it again.', 'sitecarry' )
			);
		}

		return (string) $body['refresh_token'];
	}
}
