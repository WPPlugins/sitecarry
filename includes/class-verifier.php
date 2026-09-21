<?php
/**
 * Checks that a package is actually what it claims to be.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every package has recorded its own size and SHA-256 since 1.0.0, and nothing has
 * ever read them back. A checksum nobody checks is decoration.
 *
 * This is the cheapest honest answer to "is that backup any good": the bytes are
 * the ones that were written, the zip still opens, and the two things a restore
 * cannot proceed without are inside it. It is not a test restore — nothing short
 * of restoring proves a backup restores — but it catches the common failures:
 * truncated uploads, a disk that filled mid-write, and silent corruption.
 */
final class Verifier {

	/** Matches Step_Finalize: above this no hash was recorded to compare against. */
	const MAX_HASH_BYTES = 536870912;

	/**
	 * Inspects one archive against what its manifest claims.
	 *
	 * Free of WordPress so the tests can hand it real archives, including
	 * deliberately broken ones.
	 *
	 * @param string $path     Archive path.
	 * @param array  $expected bytes, sha256 — either may be absent.
	 * @return array{ok:bool,checks:array<int,array{label:string,ok:bool,detail:string}>}
	 */
	public static function inspect( $path, array $expected = array() ) {
		$checks = array();

		if ( ! is_readable( $path ) ) {
			return array(
				'ok'     => false,
				'checks' => array(
					array(
						'label'  => 'Archive present',
						'ok'     => false,
						'detail' => basename( $path ) . ' is missing or unreadable',
					),
				),
			);
		}

		$size = (int) filesize( $path );

		$checks[] = array(
			'label'  => 'Archive present',
			'ok'     => true,
			'detail' => number_format( $size ) . ' bytes',
		);

		if ( isset( $expected['bytes'] ) && (int) $expected['bytes'] > 0 ) {
			$matches = $size === (int) $expected['bytes'];

			$checks[] = array(
				'label'  => 'Size matches the manifest',
				'ok'     => $matches,
				'detail' => $matches ? '' : 'expected ' . number_format( (int) $expected['bytes'] ) . ', found ' . number_format( $size ),
			);
		}

		$hash = isset( $expected['sha256'] ) ? (string) $expected['sha256'] : '';

		if ( '' !== $hash && $size <= self::MAX_HASH_BYTES ) {
			$actual = hash_file( 'sha256', $path );

			$checks[] = array(
				'label'  => 'Contents match the checksum',
				'ok'     => $actual === $hash,
				// A mismatch is corruption; showing both hashes helps nobody.
				'detail' => $actual === $hash ? '' : 'the archive has changed since it was written',
			);
		} elseif ( '' === $hash ) {
			$checks[] = array(
				'label'  => 'Contents match the checksum',
				'ok'     => true,
				'detail' => 'no checksum was recorded for this package',
			);
		}

		$zip    = new \ZipArchive();
		$opened = $zip->open( $path );

		if ( true !== $opened ) {
			$checks[] = array(
				'label'  => 'Archive opens',
				'ok'     => false,
				'detail' => 'zip error ' . $opened,
			);

			return self::summarise( $checks );
		}

		$checks[] = array(
			'label'  => 'Archive opens',
			'ok'     => true,
			'detail' => number_format( $zip->numFiles ) . ' entries',
		);

		// A restore reads exactly these two before it touches anything.
		foreach ( array( 'manifest.json', 'database.sql' ) as $required ) {
			$checks[] = array(
				'label'  => 'Contains ' . $required,
				'ok'     => false !== $zip->locateName( $required ),
				'detail' => '',
			);
		}

		$zip->close();

		// Stricter than opening: this walks the central directory and compares it
		// against the local headers, which is what catches a truncated transfer.
		$strict = new \ZipArchive();
		$result = $strict->open( $path, \ZipArchive::CHECKCONS );

		if ( true === $result ) {
			$strict->close();
		}

		$checks[] = array(
			'label'  => 'Archive structure is consistent',
			'ok'     => true === $result,
			'detail' => true === $result ? '' : 'zip consistency check failed (code ' . $result . ')',
		);

		return self::summarise( $checks );
	}

	/**
	 * @param array $checks Individual results.
	 * @return array{ok:bool,checks:array}
	 */
	private static function summarise( array $checks ) {
		$ok = true;

		foreach ( $checks as $check ) {
			if ( ! $check['ok'] ) {
				$ok = false;
			}
		}

		return array(
			'ok'     => $ok,
			'checks' => $checks,
		);
	}

	/**
	 * Verifies a package, and for an increment every archive it depends on.
	 *
	 * Checking only the newest archive of a chain would pass while the base it
	 * needs is corrupt, which is the reassurance nobody wants.
	 *
	 * @param string $id Job id.
	 * @return array{ok:bool,packages:array,message:string}
	 */
	public static function verify( $id ) {
		if ( ! Paths::is_valid_job_id( $id ) ) {
			return array(
				'ok'       => false,
				'packages' => array(),
				'message'  => __( 'Invalid backup id.', 'sitecarry' ),
			);
		}

		$manifests = Chain::manifests();
		$members   = Chain::members( $id );
		$packages  = array();
		$ok        = true;

		foreach ( $members as $member ) {
			$archive = Paths::job_file( $member, 'archive.zip' );
			$claimed = isset( $manifests[ $member ]['archive'] ) ? (array) $manifests[ $member ]['archive'] : array();

			$result = is_wp_error( $archive )
				? array(
					'ok'     => false,
					'checks' => array(
						array(
							'label'  => 'Archive present',
							'ok'     => false,
							'detail' => $archive->get_error_message(),
						),
					),
				)
				: self::inspect( $archive, $claimed );

			$packages[ $member ] = $result;

			if ( ! $result['ok'] ) {
				$ok = false;
			}
		}

		$count = count( $members );

		if ( $ok ) {
			$message = 1 === $count
				? __( 'Verified. The archive is intact and contains what a restore needs.', 'sitecarry' )
				: sprintf(
					/* translators: %d: number of archives checked. */
					__( 'Verified. All %d archives in this set are intact.', 'sitecarry' ),
					$count
				);
		} else {
			$message = __( 'This backup did not verify. Do not rely on it — take a fresh one.', 'sitecarry' );
		}

		return array(
			'ok'       => $ok,
			'packages' => $packages,
			'message'  => $message,
		);
	}
}
