<?php
/**
 * Remote destinations for finished packages.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry\Storage;

use Dotance\Sitecarry\Paths;
use Dotance\Sitecarry\Settings;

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
 * Everything here goes through the public extension points — `sitecarry_steps` for
 * the upload itself and `sitecarry_delete_package` for pruning — rather than being
 * wired into the core classes. That keeps the seam honest: if remote storage ever
 * moves into a paid add-on, it moves as files, not as a rewrite.
 *
 * The providers themselves live in `includes/shared/`, namespace-free, so the
 * restore installer can inline them and reach storage without WordPress.
 */
final class Storage {

	/**
	 * Destination slug => the class that implements it.
	 */
	const PROVIDERS = array(
		's3'    => 'Sitecarry_S3',
		'ftp'   => 'Sitecarry_Ftp',
		'drive' => 'Sitecarry_Drive',
	);

	/**
	 * Registers hooks.
	 */
	public function __construct() {
		add_filter( 'sitecarry_steps', array( $this, 'add_upload_step' ) );
		add_action( 'sitecarry_delete_package', array( $this, 'delete_remote' ) );
		add_action( 'sitecarry_cancel_job', array( $this, 'abort_upload' ), 10, 2 );
	}

	/**
	 * Cancels an upload that was in progress when the backup was stopped.
	 *
	 * An abandoned multipart upload is charged for until it is aborted, and nothing
	 * ever completes it, so it would sit there for ever otherwise.
	 *
	 * @param string             $id  Job id.
	 * @param \Dotance\Sitecarry\Job|false $job The job, if its state is readable.
	 */
	public function abort_upload( $id, $job ) {
		if ( ! self::enabled() || ! $job ) {
			return;
		}

		$upload = (array) $job->get( 'upload', array() );

		if ( empty( $upload['key'] ) || empty( $upload['session'] ) ) {
			return;
		}

		try {
			self::client()->abort( (string) $upload['key'], (string) $upload['session'] );
		} catch ( \RuntimeException $e ) {
			// Best effort: this runs while already tidying up after a stop.
			unset( $e );
		}
	}

	/**
	 * Appends the upload step, so it runs after the package is sealed.
	 *
	 * Uploading is a step rather than something hung off `sitecarry_package_complete`
	 * because a multi-gigabyte transfer cannot happen inside one request. As a step
	 * it gets the same budget, the same resumability and the same progress bar as
	 * everything else.
	 *
	 * @param array $steps Step name => class.
	 * @return array
	 */
	public function add_upload_step( $steps ) {
		if ( self::enabled() ) {
			$steps['upload'] = \Dotance\Sitecarry\Steps\Step_Upload::class;
		}

		return $steps;
	}

	/**
	 * @return string Configured destination slug, or 'none'.
	 */
	public static function destination() {
		$destination = (string) Settings::get( 'destination' );

		return isset( self::PROVIDERS[ $destination ] ) ? $destination : 'none';
	}

	/**
	 * @return bool Whether a remote destination is configured.
	 */
	public static function enabled() {
		return 'none' !== self::destination();
	}

	/**
	 * The destination's name for people, without building a client (which can throw).
	 *
	 * @param string $provider drive, s3 or ftp; the configured one when empty.
	 * @param string $endpoint S3 endpoint, when it is not Amazon's.
	 * @return string
	 */
	public static function label_for( $provider = '', $endpoint = null ) {
		$provider = '' !== (string) $provider ? (string) $provider : self::destination();

		switch ( $provider ) {
			case 'drive':
				return 'Google Drive';
			case 'ftp':
				return 'FTP';
			case 's3':
				$endpoint = null === $endpoint ? (string) Settings::get( 's3_endpoint' ) : (string) $endpoint;

				return '' === trim( $endpoint ) ? 'Amazon S3' : __( 'S3-compatible storage', 'sitecarry' );
		}

		return __( 'storage', 'sitecarry' );
	}

	/**
	 * @return string The configured destination's name.
	 */
	public static function client_label() {
		return self::label_for();
	}

	/** Size of the connection test's file: more than one part, as a real backup is. */
	const TEST_BYTES = 12582912;

	/**
	 * Proves a destination the way a backup uses it: a file sent in pieces, read
	 * back and compared, then deleted.
	 *
	 * Writing a nine-byte file proved the keys, not the upload: multipart and
	 * resumable sessions are where real backups fail, and a test that never opens
	 * one passes on a destination that cannot take a backup.
	 *
	 * @param object $client Storage client.
	 * @return array{ok:bool,steps:array<int,array{label:string,ok:bool,ms:int}>,error:string,advice:string}
	 */
	public static function run_test( $client ) {
		$steps   = array();
		$error   = '';
		$session = null;
		$key     = $client->key_for( 'sitecarry-connection-test-' . bin2hex( random_bytes( 6 ) ) . '.bin' );
		$final   = '';
		$chunk   = max( 262144, (int) $client->chunk_size() );
		$total   = self::TEST_BYTES;
		$body    = random_bytes( $total );
		$pieces  = (int) ceil( $total / $chunk );
		$label   = '';

		$step = static function ( $name, callable $work ) use ( &$steps ) {
			$start = microtime( true );
			$work();
			$steps[] = array(
				'label' => $name,
				'ok'    => true,
				'ms'    => (int) round( ( microtime( true ) - $start ) * 1000 ),
			);
		};

		try {
			$label = __( 'Signed in and opened an upload', 'sitecarry' );
			$step(
				$label,
				static function () use ( $client, $key, $total, &$session ) {
					$session = (string) $client->begin( $key, $total );
				}
			);

			/* translators: 1: size, 2: number of pieces. */
			$label = sprintf( _n( 'Uploaded a %1$s test file in %2$d piece', 'Uploaded a %1$s test file in %2$d pieces', $pieces, 'sitecarry' ), size_format( $total ), $pieces );
			$step(
				$label,
				static function () use ( $client, $key, $total, $chunk, $body, &$session, &$final ) {
					$receipts = array();

					for ( $offset = 0, $number = 1; $offset < $total; $offset += $chunk, $number++ ) {
						$receipt = (string) $client->send( $key, $session, $number, $offset, substr( $body, $offset, $chunk ), $total );

						if ( '' !== $receipt ) {
							$receipts[] = $receipt;
						}
					}

					$final   = (string) $client->complete( $key, $session, $receipts, $total );
					$session = null;
				}
			);

			$label = __( 'Read it back: the size and checksum match', 'sitecarry' );
			$note  = '';
			$step(
				$label,
				static function () use ( $client, $body, $total, &$final, &$note ) {
					$parts = '';

					for ( $offset = 0; $offset < $total; $offset += \Dotance\Sitecarry\Remote_Check::PART ) {
						$parts .= md5( substr( $body, $offset, \Dotance\Sitecarry\Remote_Check::PART ), true );
					}

					$package = array(
						'bytes'   => $total,
						'md5'     => md5( $body ),
						's3_etag' => md5( $parts ) . '-' . (int) ( strlen( $parts ) / 16 ),
					);
					$remote  = method_exists( $client, 'inspect' ) ? (array) $client->inspect( $final ) : array( 'bytes' => -1 );
					$state   = \Dotance\Sitecarry\Remote_Check::compare( $package, $remote );

					if ( \Dotance\Sitecarry\Remote_Check::MISMATCH === $state ) {
						throw new \RuntimeException( __( 'What arrived is not what was sent: the size or checksum differs.', 'sitecarry' ) );
					}

					if ( \Dotance\Sitecarry\Remote_Check::SIZE === $state ) {
						$note = __( 'Read it back: the size matches (this destination reports no checksum)', 'sitecarry' );
					}

					if ( \Dotance\Sitecarry\Remote_Check::UNKNOWN === $state ) {
						$note = __( 'Read it back: this destination would not say what it holds', 'sitecarry' );
					}
				}
			);

			if ( '' !== $note ) {
				$steps[ count( $steps ) - 1 ]['label'] = $note;
			}

			$label = __( 'Deleted it again, so old backups can be pruned', 'sitecarry' );
			$step(
				$label,
				static function () use ( $client, &$final ) {
					$client->delete( $final );
					$final = '';
				}
			);
		} catch ( \RuntimeException $e ) {
			$error   = $e->getMessage();
			$steps[] = array(
				'label' => $label,
				'ok'    => false,
				'ms'    => 0,
			);

			// Leave nothing half-made behind.
			if ( null !== $session ) {
				$client->abort( $key, $session );
			}

			if ( '' !== $final ) {
				try {
					$client->delete( $final );
				} catch ( \RuntimeException $ignored ) {
					unset( $ignored );
				}
			}
		}

		return array(
			'ok'     => '' === $error,
			'steps'  => $steps,
			'error'  => $error,
			'advice' => '' === $error ? '' : self::advice( $error ),
		);
	}

	/**
	 * What to do about an error a destination gave, in plain words.
	 * Pure, so it is testable.
	 *
	 * @param string $error The error.
	 * @return string Advice, or an empty string when there is nothing better to say.
	 */
	public static function advice( $error ) {
		$rules = array(
			'SignatureDoesNotMatch'        => __( 'The secret key does not belong to this access key. Paste the secret again: a space at either end is enough to break it.', 'sitecarry' ),
			'InvalidAccessKeyId'           => __( 'The service does not know this access key. Check it, and for S3-compatible storage check the endpoint: a key from one service does not work at another.', 'sitecarry' ),
			'AccessDenied'                 => __( 'The key is valid but not allowed to do this. It needs to write, read and delete objects in this bucket (s3:PutObject, s3:GetObject, s3:DeleteObject).', 'sitecarry' ),
			'NoSuchBucket'                 => __( 'There is no bucket of that name here. Check the spelling, the region and, for S3-compatible storage, the endpoint.', 'sitecarry' ),
			'AuthorizationHeaderMalformed' => __( 'The region does not match the bucket. Use the bucket\'s own region (Cloudflare R2 uses auto).', 'sitecarry' ),
			'PermanentRedirect'            => __( 'The region does not match the bucket. Use the bucket\'s own region (Cloudflare R2 uses auto).', 'sitecarry' ),
			'RequestTimeTooSkewed'         => __( 'This server\'s clock is more than 15 minutes out, so the service refuses its signatures. Ask the host to correct the time.', 'sitecarry' ),
			'invalid_grant'                => __( 'Google no longer accepts this connection. Connect Google Drive again.', 'sitecarry' ),
			'refused the stored connection' => __( 'Google no longer accepts this connection. Connect Google Drive again.', 'sitecarry' ),
			'could not be refreshed'       => __( 'Google no longer accepts this connection. Connect Google Drive again.', 'sitecarry' ),
			'storageQuotaExceeded'         => __( 'Google Drive is full. Free some space in the Google account, or choose another destination.', 'sitecarry' ),
			'rateLimitExceeded'            => __( 'Google is limiting requests for a moment. Try again in a minute.', 'sitecarry' ),
			'rejected that username or password' => __( 'Check the FTP username and password. Some hosts want the full address as the username (name@example.com).', 'sitecarry' ),
			'Could not reach the FTP server' => __( 'Nothing answered at this address and port. Check the host and port; some hosts only allow FTP from addresses you list with them.', 'sitecarry' ),
			'could not write to that folder' => __( 'Signed in, but the folder cannot be written to. Check the path and its permissions.', 'sitecarry' ),
		);

		foreach ( $rules as $needle => $advice ) {
			if ( false !== stripos( (string) $error, $needle ) ) {
				return $advice;
			}
		}

		return '';
	}

	/**
	 * Assembles the configuration for the chosen destination.
	 *
	 * Secrets may come from wp-config.php constants instead of the database. That
	 * matters more here than usual: options live in the database, and the database
	 * is dumped into every package — so storing a key there puts the key to your
	 * backup storage inside your backups.
	 *
	 * @return array
	 */
	public static function config() {
		$settings = Settings::all();

		switch ( self::destination() ) {
			case 'ftp':
				return array(
					'host'     => (string) $settings['ftp_host'],
					'port'     => (int) $settings['ftp_port'],
					'user'     => (string) $settings['ftp_user'],
					'password' => defined( 'SITECARRY_FTP_PASSWORD' ) ? SITECARRY_FTP_PASSWORD : (string) $settings['ftp_password'],
					'path'     => (string) $settings['ftp_path'],
					'ssl'      => (bool) $settings['ftp_ssl'],
					'passive'  => (bool) $settings['ftp_passive'],
				);

			case 'drive':
				return array(
					// In quick mode the client id and secret stay on the broker, which is the
					// only thing that can turn a refresh token into an access token.
					'token_endpoint' => 'quick' === (string) $settings['drive_mode'] ? \Dotance\Sitecarry\Connect::TOKEN_URL : '',
					'site_url'      => home_url( '/' ),
					'client_id'     => (string) $settings['drive_client_id'],
					'client_secret' => defined( 'SITECARRY_DRIVE_SECRET' ) ? SITECARRY_DRIVE_SECRET : (string) $settings['drive_client_secret'],
					'refresh_token' => (string) $settings['drive_refresh_token'],
					'folder'        => (string) Settings::drive_folder( (string) $settings['drive_folder'] ),
				);

			default:
				return array(
					'key'      => defined( 'SITECARRY_S3_KEY' ) ? SITECARRY_S3_KEY : (string) $settings['s3_key'],
					'secret'   => defined( 'SITECARRY_S3_SECRET' ) ? SITECARRY_S3_SECRET : (string) $settings['s3_secret'],
					'region'   => (string) $settings['s3_region'],
					'bucket'   => (string) $settings['s3_bucket'],
					'endpoint' => (string) $settings['s3_endpoint'],
					'prefix'   => (string) $settings['s3_prefix'],
				);
		}
	}

	/**
	 * Loads the namespace-free provider classes.
	 */
	public static function load() {
		// Not autoloaded: these are deliberately namespace-free so the restore
		// installer can inline them. Order matters — the interface first.
		foreach ( array( 'sitecarry-storage.php', 'sitecarry-http.php', 'sitecarry-s3.php', 'sitecarry-ftp.php', 'sitecarry-drive.php' ) as $file ) {
			require_once SITECARRY_PLUGIN_DIR . 'includes/shared/' . $file;
		}
	}

	/**
	 * @return \Sitecarry_Storage
	 * @throws \RuntimeException When no destination is configured.
	 */
	public static function client() {
		$destination = self::destination();

		if ( 'none' === $destination ) {
			throw new \RuntimeException( __( 'No storage destination is configured.', 'sitecarry' ) );
		}

		self::load();

		$class  = self::PROVIDERS[ $destination ];
		$client = new $class( self::config() );

		/**
		 * Filters the client a backup or a restore talks to storage through.
		 *
		 * @param \Sitecarry_Storage $client      Client for the configured destination.
		 * @param string             $destination Destination slug.
		 */
		$client = apply_filters( 'sitecarry_storage_client', $client, $destination );

		if ( ! $client instanceof \Sitecarry_Storage ) {
			throw new \RuntimeException( __( 'A filter replaced the storage client with something that cannot speak to storage.', 'sitecarry' ) );
		}

		return $client;
	}

	/**
	 * @return bool Whether secrets come from wp-config.php rather than the database.
	 */
	public static function uses_constants() {
		switch ( self::destination() ) {
			case 'ftp':
				return defined( 'SITECARRY_FTP_PASSWORD' );
			case 'drive':
				return defined( 'SITECARRY_DRIVE_SECRET' );
			default:
				return defined( 'SITECARRY_S3_KEY' ) || defined( 'SITECARRY_S3_SECRET' );
		}
	}

	/**
	 * What a restore installer is told about storage.
	 *
	 * Addresses only — never a key, a password or a token. The installer can end up
	 * sitting at a public URL on a half-rebuilt server, which is the last place to
	 * keep a secret; whatever is needed gets typed in at the time.
	 *
	 * @return array
	 */
	public static function descriptor() {
		if ( ! self::enabled() ) {
			return array();
		}

		$destination = self::destination();
		$config      = self::config();

		if ( 'ftp' === $destination ) {
			return array(
				'provider' => 'ftp',
				'host'     => $config['host'],
				'port'     => $config['port'],
				'ssl'      => $config['ssl'],
				'passive'  => $config['passive'],
			);
		}

		if ( 'drive' === $destination ) {
			// Deliberately unfetchable; recorded so the installer can say why.
			return array( 'provider' => 'drive' );
		}

		return array(
			'provider' => 's3',
			'bucket'   => $config['bucket'],
			'region'   => $config['region'],
			'endpoint' => $config['endpoint'],
		);
	}

	/**
	 * Removes the remote copy when a package is deleted locally.
	 *
	 * Retention would otherwise prune the local package and leave its remote twin
	 * behind for ever, quietly costing money.
	 *
	 * @param string $id Job id.
	 */
	public function delete_remote( $id ) {
		if ( ! self::enabled() ) {
			return;
		}

		$manifest_path = Paths::job_file( $id, 'manifest.json' );

		if ( is_wp_error( $manifest_path ) || ! is_readable( $manifest_path ) ) {
			return;
		}

		$manifest = json_decode( (string) file_get_contents( $manifest_path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$key      = isset( $manifest['remote']['key'] ) ? (string) $manifest['remote']['key'] : '';
		$provider = isset( $manifest['remote']['provider'] ) ? (string) $manifest['remote']['provider'] : '';

		// A package uploaded to a destination the site no longer uses cannot be
		// reached with today's credentials, and guessing would delete the wrong file.
		if ( '' === $key || $provider !== self::destination() ) {
			return;
		}

		try {
			self::client()->delete( $key );
		} catch ( \RuntimeException $e ) {
			// Not worth blocking the local delete over; the object simply stays
			// until someone tidies the destination.
			unset( $e );
		}
	}

	/**
	 * Records where a package ended up, so it can be found and pruned later.
	 *
	 * @param string $id    Job id.
	 * @param array  $where Destination details.
	 */
	public static function record( $id, array $where ) {
		$path = Paths::job_file( $id, 'manifest.json' );

		if ( is_wp_error( $path ) || ! is_readable( $path ) ) {
			return;
		}

		$manifest = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( ! is_array( $manifest ) ) {
			return;
		}

		$manifest['remote'] = $where;

		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$path,
			wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )
		);
	}
}
