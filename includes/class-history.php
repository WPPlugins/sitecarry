<?php
/**
 * What has actually happened, kept long enough to be worth reading.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Backups screen answers "is this site protected right now?". This answers the
 * harder version of the same question: has it been, and for how long.
 *
 * Everything else the plugin keeps is per package, and disappears when the package
 * is pruned — so a run that failed last Tuesday, or a rehearsal that passed on an
 * archive since deleted, left no trace at all. This is the one record that outlives
 * what it describes.
 *
 * Deliberately not a database table. It would go into every backup, and a plugin
 * that grows its own history inside the packages it protects is a plugin that makes
 * every restore heavier than the last.
 */
final class History {

	/** File the log lives in, beside the packages it describes. */
	const FILE = 'history.json';

	/**
	 * Entries kept. Old enough to show a month of daily backups and every rehearsal
	 * beside them; small enough that the file stays a few tens of kilobytes.
	 */
	const KEEP = 200;

	/**
	 * Registers the listeners. Loaded on every request, because most of what is
	 * worth recording happens in cron or a loopback tick, not in the admin.
	 */
	public function __construct() {
		add_action( 'sitecarry_job_done', array( __CLASS__, 'on_job_done' ) );
		add_action( 'sitecarry_job_failed', array( __CLASS__, 'on_job_failed' ) );
		add_action( 'sitecarry_rehearsal_complete', array( __CLASS__, 'on_rehearsal' ) );
		add_action( 'sitecarry_delete_package', array( __CLASS__, 'on_delete' ) );
	}

	/**
	 * Where the log lives.
	 *
	 * @return string Absolute path to the log.
	 */
	public static function path() {
		return Paths::storage_dir() . self::FILE;
	}

	/**
	 * Forgets everything recorded so far.
	 *
	 * The log outlives the packages it describes, which is the point of it — but a
	 * site handed to someone else, or one whose failures were all a test, should be
	 * able to start its record clean. Packages are not touched.
	 *
	 * @return bool Whether the log is gone.
	 */
	public static function clear() {
		$path = self::path();

		if ( ! file_exists( $path ) ) {
			return true;
		}

		wp_delete_file( $path );

		clearstatcache( true, $path );

		return ! file_exists( $path );
	}

	/**
	 * A backup that finished.
	 *
	 * @param Job $job Finished job.
	 * @return void
	 */
	public static function on_job_done( Job $job ) {
		$id       = $job->id();
		$manifest = self::manifest( $id );

		$detail = array();

		if ( isset( $manifest['files']['count'] ) ) {
			/* translators: %s: number of files. */
			$detail[] = sprintf( __( '%s files', 'sitecarry' ), number_format_i18n( (int) $manifest['files']['count'] ) );
		}

		if ( isset( $manifest['archive']['bytes'] ) ) {
			$detail[] = Plugin::format_bytes( $manifest['archive']['bytes'] );
		}

		if ( ! empty( $manifest['remote']['key'] ) ) {
			$checked  = (string) ( $manifest['remote']['checked']['state'] ?? '' );
			$detail[] = 'match' === $checked
				? __( 'uploaded, checksum checked', 'sitecarry' )
				: ( 'size' === $checked ? __( 'uploaded, size checked', 'sitecarry' ) : __( 'uploaded', 'sitecarry' ) );
		}

		$skipped = isset( $manifest['files']['skipped'] ) ? count( (array) $manifest['files']['skipped'] ) : 0;

		if ( $skipped > 0 ) {
			/* translators: %d: number of warnings. */
			$detail[] = sprintf( _n( '%d warning', '%d warnings', $skipped, 'sitecarry' ), $skipped );
		}

		self::record( 'backup', $id, true, implode( ' · ', $detail ) );
	}

	/**
	 * A backup that did not.
	 *
	 * @param Job $job Failed job.
	 * @return void
	 */
	public static function on_job_failed( Job $job ) {
		$message = (string) $job->get( 'message' );
		$step    = (string) $job->get( 'step' );

		self::record(
			'backup',
			$job->id(),
			false,
			'' !== $message
				? $message
				/* translators: %s: step name. */
				: sprintf( __( 'Failed during %s.', 'sitecarry' ), $step )
		);
	}

	/**
	 * A rehearsal, whichever way it went.
	 *
	 * @param array $report Rehearsal report.
	 * @return void
	 */
	public static function on_rehearsal( array $report ) {
		$passed = ! empty( $report['passed'] );
		$detail = '';

		// On a pass, the last level's own words. On a failure, the level that failed,
		// which is the only line anybody reads.
		foreach ( (array) ( $report['levels'] ?? array() ) as $level ) {
			if ( $passed || empty( $level['ok'] ) ) {
				$detail = $level['level'] . ' — ' . $level['detail'];
			}

			if ( empty( $level['ok'] ) ) {
				break;
			}
		}

		if ( '' === $detail && ! empty( $report['fatal'] ) ) {
			$detail = (string) $report['fatal'];
		}

		self::record( 'rehearsal', (string) ( $report['id'] ?? '' ), $passed, $detail );
	}

	/**
	 * A package that is no longer there.
	 *
	 * Recorded because the alternative is a history that quietly loses its subject:
	 * "rehearsed and passed" is confusing next to a package nobody can find.
	 *
	 * @param string $id Job id.
	 * @return void
	 */
	public static function on_delete( $id ) {
		self::record( 'deleted', (string) $id, true, '' );
	}

	/**
	 * Adds one entry, newest first, and drops anything past the limit.
	 *
	 * @param string $kind   backup, rehearsal or deleted.
	 * @param string $id     Job id the entry is about.
	 * @param bool   $ok     Whether it went well.
	 * @param string $detail One line, already translated.
	 * @return void
	 */
	public static function record( $kind, $id, $ok, $detail = '' ) {
		$path = self::path();

		if ( ! is_dir( dirname( $path ) ) ) {
			return;
		}

		$handle = fopen( $path, 'c+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( ! $handle ) {
			return;
		}

		// A rehearsal and a scheduled backup can finish in different processes at the
		// same moment. Without the lock the second one reads the file the first has
		// not written yet, and the first entry disappears.
		if ( ! flock( $handle, LOCK_EX ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			return;
		}

		$existing = stream_get_contents( $handle );
		$entries  = json_decode( (string) $existing, true );
		$entries  = is_array( $entries ) ? $entries : array();

		array_unshift(
			$entries,
			array(
				'at'     => time(),
				'kind'   => (string) $kind,
				'id'     => (string) $id,
				'ok'     => (bool) $ok,
				'detail' => (string) $detail,
			)
		);

		$entries = array_slice( $entries, 0, self::KEEP );

		ftruncate( $handle, 0 );
		rewind( $handle );
		fwrite( $handle, (string) wp_json_encode( $entries ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fflush( $handle );
		flock( $handle, LOCK_UN );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/**
	 * The log, newest first.
	 *
	 * @param int $limit Most recent entries to return.
	 * @return array Newest first.
	 */
	public static function all( $limit = 0 ) {
		$path = self::path();

		if ( ! is_readable( $path ) ) {
			return array();
		}

		$entries = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$entries = is_array( $entries ) ? $entries : array();

		return $limit > 0 ? array_slice( $entries, 0, (int) $limit ) : $entries;
	}

	/**
	 * How the recent past went, for a screen that has to say it in one line.
	 *
	 * @param int $days How far back to look.
	 * @return array{backups:int,failures:int,rehearsals:int,rehearsal_failures:int,since:int}
	 */
	public static function summary( $days = 30 ) {
		$since = time() - ( (int) $days * DAY_IN_SECONDS );
		$out   = array(
			'backups'            => 0,
			'failures'           => 0,
			'rehearsals'         => 0,
			'rehearsal_failures' => 0,
			'since'              => $since,
		);

		foreach ( self::all() as $entry ) {
			if ( (int) ( $entry['at'] ?? 0 ) < $since ) {
				break;
			}

			if ( 'backup' === ( $entry['kind'] ?? '' ) ) {
				++$out['backups'];

				if ( empty( $entry['ok'] ) ) {
					++$out['failures'];
				}
			}

			if ( 'rehearsal' === ( $entry['kind'] ?? '' ) ) {
				++$out['rehearsals'];

				if ( empty( $entry['ok'] ) ) {
					++$out['rehearsal_failures'];
				}
			}
		}

		return $out;
	}

	/**
	 * Reads a package's manifest, or an empty array once it is gone.
	 *
	 * @param string $id Job id.
	 * @return array
	 */
	private static function manifest( $id ) {
		$path = Paths::job_file( $id, 'manifest.json' );

		if ( is_wp_error( $path ) || ! is_readable( $path ) ) {
			return array();
		}

		$manifest = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return is_array( $manifest ) ? $manifest : array();
	}
}
