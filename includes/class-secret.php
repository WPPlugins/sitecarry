<?php
/**
 * The passphrase that authorises a package's restore installer.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The installer can overwrite an entire site, and it runs before WordPress exists,
 * so WordPress cannot authenticate it. A per-package passphrase is what stands
 * between "a migration tool" and "a script anyone can point at the server" — the
 * exact gap that has produced real vulnerabilities in other migration plugins.
 *
 * Only the hash travels inside the package; the passphrase itself is kept beside
 * it, on the origin server, and shown once in the admin.
 */
final class Secret {

	/**
	 * No 0/o/1/l/i — the passphrase gets typed by hand on another server.
	 */
	const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

	/**
	 * @return string A passphrase such as "carry-4f9k-2mzq-7bth".
	 */
	public static function generate() {
		$groups = array();
		$length = strlen( self::ALPHABET );

		for ( $group = 0; $group < 3; $group++ ) {
			$chunk = '';

			for ( $i = 0; $i < 4; $i++ ) {
				$chunk .= self::ALPHABET[ random_int( 0, $length - 1 ) ];
			}

			$groups[] = $chunk;
		}

		return 'carry-' . implode( '-', $groups );
	}

	/**
	 * @param string $passphrase Plain passphrase.
	 * @return string Hash safe to ship inside the package.
	 */
	public static function hash( $passphrase ) {
		return password_hash( $passphrase, PASSWORD_DEFAULT );
	}

	/**
	 * @param string $id         Job id.
	 * @param string $passphrase Plain passphrase.
	 * @return bool
	 */
	public static function store( $id, $passphrase ) {
		$path = Paths::job_file( $id, 'secret.json' );

		if ( is_wp_error( $path ) ) {
			return false;
		}

		return false !== file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$path,
			wp_json_encode( array( 'passphrase' => $passphrase ) )
		);
	}

	/**
	 * @param string $id Job id.
	 * @return string Passphrase, or an empty string when unavailable.
	 */
	public static function read( $id ) {
		$path = Paths::job_file( $id, 'secret.json' );

		if ( is_wp_error( $path ) || ! is_readable( $path ) ) {
			return '';
		}

		$data = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return isset( $data['passphrase'] ) ? (string) $data['passphrase'] : '';
	}
}
