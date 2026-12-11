<?php
/**
 * Builds the standalone restore installer for a package.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The installer has to run on a server where this plugin does not exist, so it is
 * assembled as one self-contained file: the template plus the shared classes
 * inlined verbatim.
 *
 * Inlining rather than duplicating matters — the serialization-safe replacer is
 * the most dangerous code in the plugin, and it must have exactly one source that
 * the test suite covers.
 */
final class Installer {

	/**
	 * Classes the installer needs, in load order.
	 */
	/**
	 * Inlined into every installer, in load order.
	 *
	 * The storage classes are here so a restore can fetch its own archives when they
	 * are not on this server any more — the situation a backup exists for. Google
	 * Drive is deliberately absent: it cannot be reached without a token, and a
	 * token has no business in a file that ends up at a public URL.
	 */
	const SHARED = array(
		'sitecarry-prefix.php',
		'sitecarry-replacer.php',
		'sitecarry-sql-reader.php',
		'sitecarry-collation.php',
		'sitecarry-storage.php',
		'sitecarry-http.php',
		'sitecarry-s3.php',
		'sitecarry-ftp.php',
	);

	/**
	 * Assembles the installer for a package.
	 *
	 * @param string $id Job id.
	 * @return string|\WP_Error Installer source.
	 */
	public static function build( $id ) {
		if ( ! Paths::is_valid_job_id( $id ) ) {
			return new \WP_Error( 'sitecarry_bad_id', __( 'Invalid backup id.', 'sitecarry' ) );
		}

		$manifest_path = Paths::job_file( $id, 'manifest.json' );

		if ( is_wp_error( $manifest_path ) || ! is_readable( $manifest_path ) ) {
			return new \WP_Error( 'sitecarry_no_manifest', __( 'That package has no manifest, so an installer cannot be built for it.', 'sitecarry' ) );
		}

		$manifest = json_decode( (string) file_get_contents( $manifest_path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$hash     = isset( $manifest['restore']['password_hash'] ) ? (string) $manifest['restore']['password_hash'] : '';

		if ( '' === $hash ) {
			return new \WP_Error(
				'sitecarry_no_secret',
				__( 'This package was built before restore support existed. Create a new backup to get an installer.', 'sitecarry' )
			);
		}

		$template = SITECARRY_PLUGIN_DIR . 'assets/installer-template.txt';

		if ( ! is_readable( $template ) ) {
			return new \WP_Error( 'sitecarry_no_template', __( 'The installer template is missing from the plugin.', 'sitecarry' ) );
		}

		$shared = self::shared();

		if ( is_wp_error( $shared ) ) {
			return $shared;
		}

		$created = isset( $manifest['created_at'] ) ? (string) $manifest['created_at'] : gmdate( 'c' );

		// The replay list: base first, this package last. An incremental package is
		// a diff, so a restore needs every archive in its chain, in order.
		$packages = isset( $manifest['chain']['packages'] ) && is_array( $manifest['chain']['packages'] )
			? $manifest['chain']['packages']
			: array( array( 'id' => $id, 'archive' => $id . '_archive.zip' ) );

		$chain = array();

		foreach ( $packages as $package ) {
			$package_id = isset( $package['id'] ) ? (string) $package['id'] : '';

			if ( ! Paths::is_valid_job_id( $package_id ) ) {
				continue;
			}

			$chain[] = array(
				'id'      => $package_id,
				'name'    => $package_id . '_archive.zip',
				// Where this archive lives in remote storage, so the installer can
				// fetch it when the copy on disk has gone.
				'remote'  => self::remote_key_for( $package_id ),
				'deleted' => self::deletions_for( $package_id ),
			);
		}

		// Addresses only — never a key, a password or a token. A file sitting at a
		// public URL is the last place to keep a secret, and the operator can type
		// what is needed when a download is actually required.
		$remote = \Dotance\Sitecarry\Storage\Storage::descriptor();

		return strtr(
			(string) file_get_contents( $template ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			array(
				'{{VERSION}}'       => SITECARRY_VERSION,
				'{{PACKAGE_ID}}'    => $id,
				'{{ARCHIVE_NAME}}'  => $id . '_archive.zip',
				'{{CHAIN}}'         => wp_json_encode( $chain ),
				'{{REMOTE}}'        => wp_json_encode( (object) $remote ),
				// Baked in rather than read from the archive, because the screen has
				// to offer it as a default before the archive is ever opened.
				'{{PREFIX}}'        => addcslashes(
					isset( $manifest['database']['prefix'] ) ? (string) $manifest['database']['prefix'] : '',
					"'\\"
				),
				'{{PASSWORD_HASH}}' => addcslashes( $hash, "'\\" ),
				'{{GENERATED}}'     => $created,
				// Names the installer's own working files, which briefly hold the
				// site's database on a public server. Unguessable by construction.
				'{{TOKEN}}'         => bin2hex( random_bytes( 8 ) ),
				'{{SHARED}}'        => $shared,
			)
		);
	}

	/**
	 * Where a package was uploaded, if it was.
	 *
	 * @param string $id Job id.
	 * @return string Object key, or an empty string.
	 */
	private static function remote_key_for( $id ) {
		$path = Paths::job_file( $id, 'manifest.json' );

		if ( is_wp_error( $path ) || ! is_readable( $path ) ) {
			return '';
		}

		$manifest = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return isset( $manifest['remote']['key'] ) ? (string) $manifest['remote']['key'] : '';
	}

	/**
	 * The files a package recorded as gone since its parent.
	 *
	 * @param string $id Job id.
	 * @return string[]
	 */
	private static function deletions_for( $id ) {
		$path = Paths::job_file( $id, 'manifest.json' );

		if ( is_wp_error( $path ) || ! is_readable( $path ) ) {
			return array();
		}

		$manifest = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return isset( $manifest['chain']['deleted'] ) && is_array( $manifest['chain']['deleted'] )
			? array_values( array_map( 'strval', $manifest['chain']['deleted'] ) )
			: array();
	}

	/**
	 * Reads the shared classes, stripping their opening PHP tag and their
	 * `ABSPATH` guard.
	 *
	 * The guard has to go: inside the plugin folder it is what stops these files
	 * being opened directly, but the installer runs with no WordPress at all, so
	 * ABSPATH is never defined there and every one of them would exit on load.
	 * Stripping here rather than writing a compound guard in the files themselves
	 * keeps them in the exact form WordPress.org's Plugin Check looks for.
	 *
	 * @return string|\WP_Error
	 */
	private static function shared() {
		$code = '';

		foreach ( self::SHARED as $file ) {
			$path = SITECARRY_PLUGIN_DIR . 'includes/shared/' . $file;

			if ( ! is_readable( $path ) ) {
				return new \WP_Error(
					'sitecarry_no_shared',
					sprintf( /* translators: %s: file name. */ __( 'A required file is missing from the plugin: %s', 'sitecarry' ), $file )
				);
			}

			$contents = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$contents = preg_replace( '/^<\?php\s*/', '', $contents );
			$stripped = preg_replace( "/if \( ! defined\( 'ABSPATH' \) \) \{\s*exit;\s*\}\s*/", '', $contents, 1, $removed );

			// A shared file that no longer carries the guard would be silently
			// inlined un-stripped and then exit the installer on load, so refuse
			// rather than build something that cannot run.
			if ( null === $stripped || 1 !== $removed ) {
				return new \WP_Error(
					'sitecarry_no_guard',
					sprintf( /* translators: %s: file name. */ __( 'The ABSPATH guard could not be found in %s, so the installer cannot be built.', 'sitecarry' ), $file )
				);
			}

			$code .= $stripped . "\n";
		}

		return $code;
	}
}
