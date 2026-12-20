<?php
/**
 * Seals the package: adds the SQL dump and manifest, then cleans up.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry\Steps;

use Dotance\Sitecarry\Background;
use Dotance\Sitecarry\Budget;
use Dotance\Sitecarry\Job;
use Dotance\Sitecarry\Paths;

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
 * The manifest is what a restore reads before touching anything, so it records the
 * full origin environment — URLs, prefix, versions — not just a file count.
 */
final class Step_Finalize implements Step_Interface {

	/**
	 * Hashing is linear in archive size; past this it would blow the budget on its
	 * own, so it is skipped and reported as absent rather than silently wrong.
	 */
	const MAX_HASH_BYTES = 536870912;

	/**
	 * {@inheritDoc}
	 */
	public function run( Job $job, Budget $budget ) {
		$archive = Paths::job_file( $job->id(), 'archive.zip' );
		$sql     = Paths::job_file( $job->id(), 'database.sql' );
		$target  = Paths::job_file( $job->id(), 'manifest.json' );

		foreach ( array( $archive, $sql, $target ) as $path ) {
			if ( is_wp_error( $path ) ) {
				throw new \RuntimeException( $path->get_error_message() );
			}
		}

		// The manifest is the last thing this step writes, so its presence means an
		// earlier run sealed the package and was killed before the tick's state
		// reached disk. Re-sealing a sealed archive would corrupt it; what is left
		// to do is only to report the result it already recorded.
		if ( is_readable( $target ) && ! is_readable( $sql ) ) {
			$sealed = json_decode( (string) file_get_contents( $target ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.

			if ( is_array( $sealed ) && isset( $sealed['archive']['bytes'] ) ) {
				$job->set(
					'result',
					array(
						'bytes'  => (int) $sealed['archive']['bytes'],
						'files'  => isset( $sealed['files']['count'] ) ? (int) $sealed['files']['count'] : 0,
						'sha256' => $sealed['archive']['sha256'] ?? null,
					)
				);

				/** This hook is documented below; retention listening to it is idempotent. */
				do_action( 'sitecarry_package_complete', $job->id(), $archive, $sealed );

				return true;
			}
		}

		// The passphrase authorises this package's restore installer. Only its hash
		// goes into the package; the passphrase stays here, on the origin server.
		$passphrase = \Dotance\Sitecarry\Secret::generate();
		\Dotance\Sitecarry\Secret::store( $job->id(), $passphrase );

		$manifest = $this->manifest( $job, \Dotance\Sitecarry\Secret::hash( $passphrase ), $this->chain( $job ) );
		$json     = wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		$directory = Paths::job_file( $job->id(), 'cd.bin' );

		if ( is_wp_error( $directory ) ) {
			throw new \RuntimeException( $directory->get_error_message() );
		}

		// Appended with the same writer the file step used — reopening a multi-
		// gigabyte archive with ZipArchive to add two entries would rewrite all of it.
		$files = (array) $job->get( 'files', array() );
		$zip   = new \Dotance\Sitecarry\Zip( $archive, $directory, isset( $files['zip'] ) ? (array) $files['zip'] : array() );

		if ( is_readable( $sql ) ) {
			// Always deflated: a SQL dump is highly compressible, and it is usually
			// the one part of a package where compression clearly pays.
			// A big dump can take longer to deflate than a dead tick is given, so the
			// run lock is kept fresh while it is written.
			$id   = $job->id();
			$last = microtime( true );
			$zip->add_file(
				'database.sql',
				$sql,
				6,
				static function () use ( $id, &$last ) {
					if ( microtime( true ) - $last >= 5.0 ) {
						$last = microtime( true );
						Background::touch_lock( $id );
					}
				}
			);
		}

		$zip->add_string( 'manifest.json', $json );
		$zip->close();

		$files['zip'] = $zip->state();

		$job->set( 'files', $files );

		$size = (int) @filesize( $archive ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		// One read for all three: SHA-256 proves the package, MD5 and the multipart
		// ETag let the copy at the destination be checked against it after upload.
		$hashes = \Dotance\Sitecarry\Remote_Check::hashes( $archive, self::MAX_HASH_BYTES );

		$manifest['archive'] = array(
			'bytes'   => $size,
			'sha256'  => $hashes['sha256'],
			'md5'     => $hashes['md5'],
			's3_etag' => $hashes['s3_etag'],
		);

		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$target,
			wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )
		);

		$job->set(
			'result',
			array(
				'bytes'  => $size,
				'files'  => isset( $manifest['files']['count'] ) ? $manifest['files']['count'] : 0,
				'sha256' => $manifest['archive']['sha256'],
			)
		);

		// Saved before anything below is destroyed. The runner saves only when the
		// whole tick ends; a kill between the deletions and that save would leave a
		// state that re-runs this step against inputs that no longer exist.
		$job->save();

		// The SQL dump now lives inside the archive; a second plain copy would double
		// the disk cost and expose the database twice.
		//
		// files.txt is deliberately kept: it is this package's file index, and the
		// next incremental backup measures the site against it.
		// cd.bin has just been appended into the archive as its central directory.
		foreach ( array( 'database.sql', 'cd.bin' ) as $suffix ) {
			$temp = Paths::job_file( $job->id(), $suffix );

			if ( ! is_wp_error( $temp ) && file_exists( $temp ) ) {
				wp_delete_file( $temp );
			}
		}

		/**
		 * Fires once a package is complete. Add-ons use this to upload it to remote
		 * storage, send notifications, and apply retention rules.
		 *
		 * @param string $id       Job id.
		 * @param string $archive  Absolute path to the finished archive.
		 * @param array  $manifest Package manifest.
		 */
		do_action( 'sitecarry_package_complete', $job->id(), $archive, $manifest );

		return true;
	}

	/**
	 * Describes the origin site in enough detail for a restore to adapt to a new one.
	 *
	 * Describes this package's place in its chain.
	 *
	 * `packages` is the ordered replay list a restore needs — base first, this
	 * package last. It is written here rather than worked out at restore time
	 * because the installer runs without WordPress and cannot go looking.
	 *
	 * @param Job $job Job being run.
	 * @return array
	 */
	private function chain( Job $job ) {
		$plan   = (array) $job->get( 'chain', array() );
		$type   = isset( $plan['type'] ) ? (string) $plan['type'] : 'full';
		$parent = isset( $plan['parent'] ) ? (string) $plan['parent'] : '';
		$id     = $job->id();

		$incremental = 'incremental' === $type && '' !== $parent;

		$members   = $incremental ? \Dotance\Sitecarry\Chain::members( $parent ) : array();
		$members[] = $id;

		$deleted = array();

		if ( $incremental ) {
			$before = Paths::job_file( $parent, 'files.txt' );
			$now    = Paths::job_file( $id, 'files.txt' );

			// Files the parent had and this package does not. Without recording
			// them, anything deleted from the site would come back on restore —
			// the base archive still holds it and nothing says otherwise.
			if ( ! is_wp_error( $before ) && ! is_wp_error( $now ) ) {
				$deleted = \Dotance\Sitecarry\Chain::deletions( $before, $now );

				// Minus everything that is absent without being deleted — a folder
				// that stopped being readable, a file past the size limit, a path
				// excluded since the base — or a chain restore would delete files
				// that are alive on the site.
				$scan    = (array) $job->get( 'scan', array() );
				list( $exclude_paths, $exclude_names ) = Step_Scan::exclusions( $job );
				$deleted = \Dotance\Sitecarry\Chain::filter_deletions(
					$deleted,
					isset( $scan['skipped'] ) ? (array) $scan['skipped'] : array(),
					Job::SKIP_CAP,
					$exclude_paths,
					$exclude_names
				);
			}
		}

		$packages = array();

		foreach ( $members as $member ) {
			$packages[] = array(
				'id'      => $member,
				'archive' => $member . '_archive.zip',
			);
		}

		return array(
			'id'       => $incremental && ! empty( $plan['chain'] ) ? (string) $plan['chain'] : $id,
			'type'     => $incremental ? 'incremental' : 'full',
			'parent'   => $parent,
			'position' => count( $members ),
			'packages' => $packages,
			'deleted'  => $deleted,
		);
	}

	/**
	 * @param Job    $job   Job being run.
	 * @param string $hash  Hash of the restore passphrase.
	 * @param array  $chain This package's chain description.
	 * @return array
	 */
	private function manifest( Job $job, $hash, array $chain ) {
		global $wpdb, $wp_version;

		$scan = (array) $job->get( 'scan', array() );
		$db   = (array) $job->get( 'db', array() );

		return array(
			'generator'   => 'Sitecarry ' . SITECARRY_VERSION,
			'format'      => 1,
			'created_at'  => gmdate( 'c' ),
			'site'        => array(
				'site_url'     => get_site_url(),
				'home_url'     => get_home_url(),
				'abspath'      => Paths::site_root(),
				'multisite'    => is_multisite(),
				'wp_version'   => isset( $wp_version ) ? $wp_version : '',
				'php_version'  => PHP_VERSION,
				'active_theme' => (string) get_stylesheet(),
			),
			'database'    => array(
				'name'       => defined( 'DB_NAME' ) ? DB_NAME : '',
				'prefix'     => $wpdb->prefix,
				'charset'    => (string) $wpdb->charset,
				'collate'    => (string) $wpdb->collate,
				'server'     => (string) $wpdb->db_version(),
				'tables'     => isset( $db['tables'] ) ? array_values( (array) $db['tables'] ) : array(),
				'rows'       => isset( $db['rows'] ) ? (int) $db['rows'] : 0,
				// Size of the export before compression, for the package report.
				'bytes'      => $this->export_bytes( $job ),
				// Read by a restore on another server before it starts, so a MySQL /
				// MariaDB difference is named up front rather than met halfway.
				'collations' => $this->collations( isset( $db['tables'] ) ? (array) $db['tables'] : array() ),
			),
			'files'       => array(
				// `count` is every file on the site; `archived` is what this package
				// actually carries. They differ for an increment.
				'count'         => isset( $scan['files'] ) ? (int) $scan['files'] : 0,
				'bytes'         => isset( $scan['bytes'] ) ? (int) $scan['bytes'] : 0,
				'archived'      => isset( $scan['changed'] ) ? (int) $scan['changed'] : 0,
				'archived_bytes' => isset( $scan['changed_bytes'] ) ? (int) $scan['changed_bytes'] : 0,
				'prefix'        => Step_Files::PREFIX,
				'skipped'       => isset( $scan['skipped'] ) ? array_values( (array) $scan['skipped'] ) : array(),
			),
			'chain'       => $chain,
			'plugins'     => $this->active_plugins(),
			'options'     => (array) $job->get( 'options', array() ),
			'restore'     => array(
				'password_hash' => $hash,
			),
		);
	}

	/**
	 * @param Job $job Job being run.
	 * @return int Bytes of the SQL export, still on disk at this point.
	 */
	private function export_bytes( Job $job ) {
		$sql = Paths::job_file( $job->id(), 'database.sql' );

		return is_wp_error( $sql ) ? 0 : (int) @filesize( $sql ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing export is reported as 0.
	}

	/**
	 * Every collation the exported tables and their columns use.
	 *
	 * @param string[] $tables Exported tables.
	 * @return string[]
	 */
	private function collations( array $tables ) {
		global $wpdb;

		$tables = array_values( array_filter( array_map( 'strval', $tables ) ) );

		if ( ! $tables ) {
			return array();
		}

		$in = implode( ',', array_fill( 0, count( $tables ), '%s' ) );

		$wpdb->suppress_errors( true );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $in is only %s placeholders, one per table; server metadata.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($in) AND TABLE_COLLATION IS NOT NULL
				UNION SELECT DISTINCT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($in) AND COLLATION_NAME IS NOT NULL",
				array_merge( $tables, $tables )
			)
		);
		// phpcs:enable
		$wpdb->suppress_errors( false );

		$names = array_values( array_unique( array_map( 'strtolower', array_map( 'strval', (array) $names ) ) ) );
		sort( $names );

		return $names;
	}

	/**
	 * @return string[] Active plugin files, recorded so a restore can report drift.
	 */
	private function active_plugins() {
		$active = get_option( 'active_plugins', array() );

		return is_array( $active ) ? array_values( array_map( 'strval', $active ) ) : array();
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Finishing package', 'sitecarry' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function percent( Job $job ) {
		return 50;
	}
}
