<?php
/**
 * Stored plugin settings.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One option holds everything. Sanitising happens here, once, so no caller has to
 * remember to do it.
 */
final class Settings {

	const OPTION = 'sitecarry_settings';

	/**
	 * Compression choices, and the deflate level each one means.
	 *
	 * Levels above 6 buy very little on the kind of data a site holds and cost a
	 * great deal of CPU, which on shared hosting is the scarcest thing there is.
	 */
	const COMPRESSION = array(
		'none'   => 0,
		'fast'   => 1,
		'normal' => 6,
		'best'   => 9,
	);

	/**
	 * Which settings each screen owns.
	 *
	 * Settings live on several screens now, and each screen posts only its own
	 * fields. Without this map a save would rebuild the whole option from one
	 * form's fields and quietly reset everything the other screens hold — and an
	 * unchecked box is indistinguishable from a field that was never on the page.
	 */
	const SECTIONS = array(
		'general' => array( 'frequency', 'hour', 'day', 'incremental', 'full_every', 'retain', 'all_tables', 'skip_transients', 'exclude', 'compression', 'rehearse' ),
		'storage' => array(
			'destination',
			's3_bucket',
			's3_region',
			's3_prefix',
			's3_endpoint',
			's3_key',
			's3_secret',
			'ftp_host',
			'ftp_port',
			'ftp_user',
			'ftp_password',
			'ftp_path',
			'ftp_ssl',
			'ftp_passive',
			'drive_client_id',
			'drive_mode',
			'drive_client_secret',
			'drive_refresh_token',
			'drive_folder',
		),
		'notify'  => array( 'notify', 'notify_email', 'notify_webhook', 'notify_passphrase' ),
	);

	/**
	 * Every setting this plugin has, with the value it holds until asked otherwise.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'frequency'       => 'off',
			'hour'            => 3,
			'day'             => 0,
			'retain'          => 5,
			'all_tables'      => false,
			'skip_transients' => true,
			'exclude'         => array(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Not a query argument: this is the list of file paths the backup skips. The plugin never calls get_posts().
			// Files that are already compressed are always stored regardless, so
			// "normal" costs far less on a real site than it sounds.
			'compression'     => 'normal',
			'incremental'     => false,
			// Caps how many archives a restore has to replay, and stops one damaged
			// increment from poisoning months of history.
			'full_every'      => 7,
			// Off by default. It is real work on a real database, and a plugin that
			// quietly started doing it every week would be taking a decision that is
			// the site owner's.
			'rehearse'        => 'off',
			'destination'     => 'none',
			's3_bucket'       => '',
			's3_region'       => 'us-east-1',
			's3_prefix'       => '',
			's3_endpoint'     => '',
			's3_key'          => '',
			's3_secret'       => '',
			'ftp_host'        => '',
			'ftp_port'        => 21,
			'ftp_user'        => '',
			'ftp_password'    => '',
			'ftp_path'        => '',
			'ftp_ssl'         => true,
			// Almost every server behind a firewall needs passive mode, and the
			// failure without it is a login that works and a transfer that hangs.
			'ftp_passive'     => true,
			// 'own' is an OAuth client the site owner created; 'quick' borrows the one
			// dotance.com lends, so connecting is a single click.
			'drive_mode'          => 'own',
			'drive_client_id'     => '',
			'drive_client_secret' => '',
			'drive_refresh_token' => '',
			'drive_folder'        => '',
			// Failures only: a nightly success email stops being read long before
			// the night it would have mattered.
			'notify'          => 'failures',
			'notify_email'    => '',
			'notify_webhook'  => '',
			// On: the email carries the restore passphrase. It lives only on this
			// server, so a server that is gone takes it along — and the email is the
			// one copy that is not on that server. Never sent to Slack or Discord.
			'notify_passphrase' => true,
		);
	}

	/**
	 * @return array Stored settings merged over the defaults.
	 */
	public static function all() {
		$stored = get_option( self::OPTION, array() );

		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();

		return array_key_exists( $key, $all ) ? $all[ $key ] : null;
	}

	/**
	 * Validates and stores a submitted settings array.
	 *
	 * @param array $raw Untrusted input.
	 * @return array The settings as stored.
	 */
	/**
	 * @param array  $raw     Untrusted input.
	 * @param string $section Limit the change to one screen's settings.
	 * @return array The settings as stored.
	 */
	public static function update( array $raw, $section = '' ) {
		$clean = self::sanitize( $raw, self::all(), $section );

		update_option( self::OPTION, $clean );

		return $clean;
	}

	/**
	 * Validates a custom S3 endpoint.
	 *
	 * Host only — no path, no query. An S3-compatible endpoint is an origin, and
	 * accepting a path here would produce URLs that sign correctly but address the
	 * wrong thing, which fails in a thoroughly confusing way.
	 *
	 * @param string $value Submitted endpoint.
	 * @return string The endpoint, or an empty string when unusable.
	 */
	public static function endpoint( $value ) {
		$value = rtrim( trim( $value ), '/' );

		if ( '' === $value ) {
			return '';
		}

		return preg_match( '#^https?://[A-Za-z0-9.\-]+(:[0-9]+)?$#', $value ) ? $value : '';
	}

	/**
	 * Allow-list validation of submitted settings. Pure, so it is unit-testable.
	 *
	 * @param array  $raw      Untrusted input.
	 * @param array  $existing Currently stored settings, used to keep a secret that
	 *                         the form deliberately did not send back.
	 * @param string $section  When given, only that screen's settings are taken from
	 *                         the input; everything else keeps its stored value.
	 * @return array
	 */
	public static function sanitize( array $raw, array $existing = array(), $section = '' ) {
		$defaults = self::defaults();
		$existing = array_merge( $defaults, $existing );

		if ( '' !== $section ) {
			if ( ! isset( self::SECTIONS[ $section ] ) ) {
				return $existing;
			}

			$clean = self::sanitize( $raw, $existing );
			$only  = $existing;

			foreach ( self::SECTIONS[ $section ] as $key ) {
				$only[ $key ] = $clean[ $key ];
			}

			return $only;
		}

		$frequency = isset( $raw['frequency'] ) ? (string) $raw['frequency'] : $defaults['frequency'];

		if ( ! in_array( $frequency, Schedule::FREQUENCIES, true ) ) {
			$frequency = $defaults['frequency'];
		}

		$exclude = array();

		if ( isset( $raw['exclude'] ) ) {
			$lines = is_array( $raw['exclude'] ) ? $raw['exclude'] : preg_split( '/[\r\n]+/', (string) $raw['exclude'] );

			foreach ( (array) $lines as $line ) {
				// Stored relative to the site root and forward-slashed, which is the
				// only form the scanner compares against.
				$line = trim( str_replace( '\\', '/', (string) $line ), " \t/" );

				if ( '' !== $line && false === strpos( $line, '..' ) ) {
					$exclude[] = $line;
				}
			}
		}

		$rehearse    = isset( $raw['rehearse'] ) ? (string) $raw['rehearse'] : $defaults['rehearse'];
		$notify      = isset( $raw['notify'] ) ? (string) $raw['notify'] : $defaults['notify'];
		$destination = isset( $raw['destination'] ) ? (string) $raw['destination'] : $defaults['destination'];

		if ( ! in_array( $destination, array( 'none', 's3', 'ftp', 'drive' ), true ) ) {
			$destination = $defaults['destination'];
		}

		// The form never renders a stored secret back, so an empty field means
		// "leave it alone" — not "clear it". Clearing happens by switching the
		// destination off.
		$keep = static function ( $field ) use ( $raw, $existing ) {
			$submitted = isset( $raw[ $field ] ) ? trim( (string) $raw[ $field ] ) : '';

			return '' !== $submitted ? $submitted : (string) $existing[ $field ];
		};

		return array(
			'frequency'       => $frequency,
			'hour'            => max( 0, min( 23, isset( $raw['hour'] ) ? (int) $raw['hour'] : $defaults['hour'] ) ),
			'day'             => max( 0, min( 6, isset( $raw['day'] ) ? (int) $raw['day'] : $defaults['day'] ) ),
			// 0 means keep every package. Negative would delete everything, so clamp.
			'retain'          => max( 0, min( 100, isset( $raw['retain'] ) ? (int) $raw['retain'] : $defaults['retain'] ) ),
			'all_tables'      => ! empty( $raw['all_tables'] ),
			'skip_transients' => ! empty( $raw['skip_transients'] ),
			'exclude'         => array_values( array_unique( $exclude ) ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Not a query argument: this is the list of file paths the backup skips. The plugin never calls get_posts().
			'compression'     => isset( $raw['compression'] ) && isset( self::COMPRESSION[ $raw['compression'] ] )
				? (string) $raw['compression']
				: $defaults['compression'],
			'incremental'     => ! empty( $raw['incremental'] ),
			'full_every'      => max( 2, min( 30, isset( $raw['full_every'] ) ? (int) $raw['full_every'] : $defaults['full_every'] ) ),
			'rehearse'        => in_array( $rehearse, Rehearsal_Schedule::FREQUENCIES, true ) ? $rehearse : $defaults['rehearse'],
			'destination'     => $destination,
			's3_bucket'       => isset( $raw['s3_bucket'] ) ? trim( (string) $raw['s3_bucket'] ) : '',
			's3_region'       => isset( $raw['s3_region'] ) && '' !== trim( (string) $raw['s3_region'] )
				? trim( (string) $raw['s3_region'] )
				: $defaults['s3_region'],
			// Stored without leading or trailing slashes; the client adds the one it needs.
			's3_prefix'       => isset( $raw['s3_prefix'] ) ? trim( str_replace( '\\', '/', (string) $raw['s3_prefix'] ), '/ ' ) : '',
			's3_endpoint'     => self::endpoint( isset( $raw['s3_endpoint'] ) ? (string) $raw['s3_endpoint'] : '' ),
			's3_key'          => isset( $raw['s3_key'] ) ? trim( (string) $raw['s3_key'] ) : '',
			's3_secret'       => $keep( 's3_secret' ),
			'ftp_host'        => isset( $raw['ftp_host'] ) ? trim( (string) $raw['ftp_host'] ) : '',
			'ftp_port'        => max( 1, min( 65535, isset( $raw['ftp_port'] ) ? (int) $raw['ftp_port'] : 21 ) ),
			'ftp_user'        => isset( $raw['ftp_user'] ) ? trim( (string) $raw['ftp_user'] ) : '',
			'ftp_password'    => $keep( 'ftp_password' ),
			'ftp_path'        => isset( $raw['ftp_path'] ) ? trim( str_replace( '\\', '/', (string) $raw['ftp_path'] ), '/ ' ) : '',
			'ftp_ssl'         => ! empty( $raw['ftp_ssl'] ),
			'ftp_passive'     => ! empty( $raw['ftp_passive'] ),
			'drive_mode'          => in_array( isset( $raw['drive_mode'] ) ? $raw['drive_mode'] : '', array( 'own', 'quick' ), true )
				? (string) $raw['drive_mode']
				: (string) $existing['drive_mode'],
			'drive_client_id'     => isset( $raw['drive_client_id'] ) ? trim( (string) $raw['drive_client_id'] ) : '',
			'drive_client_secret' => $keep( 'drive_client_secret' ),
			// Never rendered and never submitted: it arrives from the OAuth
			// redirect, so a settings save must always leave it exactly as it is.
			'drive_refresh_token' => (string) $existing['drive_refresh_token'],
			'drive_folder'        => isset( $raw['drive_folder'] ) ? trim( (string) $raw['drive_folder'] ) : '',
			'notify'          => in_array( $notify, Notifier::MODES, true ) ? $notify : $defaults['notify'],
			'notify_email'    => self::email( isset( $raw['notify_email'] ) ? (string) $raw['notify_email'] : '' ),
			'notify_webhook'  => self::webhook( isset( $raw['notify_webhook'] ) ? (string) $raw['notify_webhook'] : '' ),
			'notify_passphrase' => ! empty( $raw['notify_passphrase'] ),
		);
	}

	/**
	 * Validates a notification address.
	 *
	 * @param string $value Submitted address.
	 * @return string The address, or an empty string to fall back to the site admin.
	 */
	public static function email( $value ) {
		$value = trim( $value );

		return false !== filter_var( $value, FILTER_VALIDATE_EMAIL ) ? $value : '';
	}

	/**
	 * Validates a notification webhook.
	 *
	 * HTTPS only. The message names the site and can quote an error, and a plain
	 * HTTP webhook would put that on the wire in clear.
	 *
	 * @param string $value Submitted URL.
	 * @return string
	 */
	public static function webhook( $value ) {
		$value = trim( $value );

		if ( '' === $value || 0 !== strpos( $value, 'https://' ) ) {
			return '';
		}

		return false !== filter_var( $value, FILTER_VALIDATE_URL ) ? $value : '';
	}
}
