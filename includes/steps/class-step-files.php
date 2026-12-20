<?php
/**
 * Streams the scanned files into the package archive.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry\Steps;

use Dotance\Sitecarry\Background;
use Dotance\Sitecarry\Budget;
use Dotance\Sitecarry\Chain;
use Dotance\Sitecarry\Job;
use Dotance\Sitecarry\Paths;
use Dotance\Sitecarry\Zip;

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
 * Files are appended straight to the end of the archive and nothing already written
 * is touched again, so the cost of a build is proportional to the data rather than
 * to its square. {@see Zip} explains why that had to be written by hand.
 *
 * There is no batch limit any more. The old one existed because ZipArchive held a
 * descriptor per pending entry; this holds exactly one, so the only thing that
 * stops a tick is the clock.
 */
final class Step_Files implements Step_Interface {

	/** Site files live under this prefix so the archive root stays ours. */
	const PREFIX = 'www/';

	/**
	 * A file this big is written under a checkpoint: where the job was is saved before
	 * it starts and again once it is in, so a request killed in the middle of it
	 * neither forgets the files already written nor repeats this one for ever.
	 */
	const BIG_FILE = 67108864;

	/** Attempts at one big file before it is left out and reported. */
	const MAX_TRIES = 2;

	/**
	 * {@inheritDoc}
	 */
	public function run( Job $job, Budget $budget ) {
		$archive  = Paths::job_file( $job->id(), 'archive.zip' );
		$manifest = Paths::job_file( $job->id(), 'files.txt' );

		if ( is_wp_error( $archive ) ) {
			throw new \RuntimeException( $archive->get_error_message() );
		}

		if ( is_wp_error( $manifest ) ) {
			throw new \RuntimeException( $manifest->get_error_message() );
		}

		$directory = Paths::job_file( $job->id(), 'cd.bin' );

		if ( is_wp_error( $directory ) ) {
			throw new \RuntimeException( $directory->get_error_message() );
		}

		$files  = (array) $job->get( 'files', array() );
		$offset = isset( $files['offset'] ) ? (int) $files['offset'] : 0;

		$handle = fopen( $manifest, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			throw new \RuntimeException( __( 'Could not read the file list.', 'sitecarry' ) );
		}

		fseek( $handle, $offset );

		$zip   = new Zip( $archive, $directory, isset( $files['zip'] ) ? (array) $files['zip'] : array() );
		$level = (int) $job->option( 'compression', 6 );
		$root  = Paths::site_root();
		$added = isset( $files['added'] ) ? (int) $files['added'] : 0;
		$done  = false;

		// A single file larger than one tick can write streams without a budget
		// break, so this keeps the job's lock and heartbeat fresh during it —
		// otherwise the watchdog would judge the live process stalled, steal the
		// lock, and start a second tick writing into the same archive. Throttled so
		// it costs a couple of writes a minute, not one per megabyte.
		$keepalive = $this->keepalive( $job );

		try {
			while ( ! $budget->expired() ) {
				$line = fgets( $handle );

				if ( false === $line ) {
					$done = true;
					break;
				}

				$entry    = Chain::parse_index_line( $line );
				$position = ftell( $handle );

				if ( null !== $entry && $entry[3] ) {
					$relative = $entry[0];
					$full     = $root . $relative;

					// A file can disappear between the scan and now (cache purges,
					// cron cleanup). That is normal on a live site and must not fail
					// the backup.
					if ( is_file( $full ) && is_readable( $full ) ) {
						$size = (int) filesize( $full );
						$big  = $size >= self::BIG_FILE;

						if ( $big ) {
							// The stored path is rawurlencoded: it goes into the state
							// file as JSON, and wp_json_encode() alters a name that is
							// not valid UTF-8 — the comparison would then never match,
							// and MAX_TRIES would never trigger for that file.
							$tries = isset( $files['trying']['path'] ) && $files['trying']['path'] === rawurlencode( $relative ) ? (int) $files['trying']['count'] + 1 : 1;

							// The same file has now been started more often than a request
							// can be expected to be killed by chance. Leave it out and say
							// so, rather than abandon the whole backup over it.
							if ( $tries > self::MAX_TRIES ) {
								$job->skip( 'failed-repeatedly', $relative, $size );
								unset( $files['trying'] );
								$offset = $position;
								$this->checkpoint( $job, $files, $offset, $added, $zip );
								continue;
							}

							$files['trying'] = array(
								'path'  => rawurlencode( $relative ),
								'count' => $tries,
							);
							$this->checkpoint( $job, $files, $offset, $added, $zip );
						}

						$zip->add_file( self::PREFIX . $relative, $full, $level, $keepalive );
						++$added;

						if ( $big ) {
							unset( $files['trying'] );
							$offset = $position;
							$this->checkpoint( $job, $files, $offset, $added, $zip );
						}
					} else {
						$job->skip( 'vanished', $relative );
					}
				}

				// Advanced only once the entry is completely written, so a request
				// killed mid-file resumes at that file rather than past it.
				$offset = $position;
			}
		} finally {
			$zip->release();
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			$files['offset'] = $offset;
			$files['added']  = $added;
			$files['zip']    = $zip->state();

			$job->set( 'files', $files );
		}

		return $done;
	}

	/**
	 * Saves how far the file step has got, between files.
	 *
	 * @param Job   $job    Job being run.
	 * @param array $files  The step's state.
	 * @param int   $offset Where the file list has been read to.
	 * @param int   $added  Files written so far.
	 * @param Zip   $zip    The archive being written.
	 */
	private function checkpoint( Job $job, array &$files, $offset, $added, Zip $zip ) {
		$files['offset'] = $offset;
		$files['added']  = $added;
		$files['zip']    = $zip->state();

		$job->set( 'files', $files );
		$job->save();
	}

	/**
	 * Builds a throttled keepalive that refreshes the job's lock and heartbeat.
	 *
	 * @param Job $job Job being run.
	 * @return callable
	 */
	private function keepalive( Job $job ) {
		$last = microtime( true );

		return function () use ( $job, &$last ) {
			$now = microtime( true );

			if ( $now - $last < 5.0 ) {
				return;
			}

			$last = $now;

			// Refresh the lock's mtime so take_lock() does not treat this live
			// process as dead, and the heartbeat so the watchdog does not restart it.
			Background::touch_lock( $job->id() );
			$job->set( 'heartbeat', time() );
			$job->save();
		};
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Archiving files', 'sitecarry' );
	}

	/**
	 * What this step is doing, in the terms the person watching cares about.
	 *
	 * Optional by design: the runner asks for it only if a step defines one, so a
	 * step added through the `sitecarry_steps` filter needs no change.
	 *
	 * Percent alone is a poor thing to watch on a large site — it sits still for
	 * minutes at a time. A count that keeps moving says the same thing honestly.
	 *
	 * @param Job $job Job being run.
	 * @return string
	 */
	public function detail( Job $job ) {
		$files = (array) $job->get( 'files', array() );
		$scan  = (array) $job->get( 'scan', array() );
		$added = isset( $files['added'] ) ? (int) $files['added'] : 0;
		$total = isset( $scan['files'] ) ? (int) $scan['files'] : 0;

		if ( $total < 1 ) {
			return '';
		}

		return sprintf(
			/* translators: 1: files packed so far, 2: total files. */
			__( '%1$s of %2$s files', 'sitecarry' ),
			number_format_i18n( $added ),
			number_format_i18n( $total )
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function percent( Job $job ) {
		$manifest = Paths::job_file( $job->id(), 'files.txt' );

		if ( is_wp_error( $manifest ) || ! is_readable( $manifest ) ) {
			return 0;
		}

		$total = (int) filesize( $manifest );

		if ( $total < 1 ) {
			return 100;
		}

		$files  = (array) $job->get( 'files', array() );
		$offset = isset( $files['offset'] ) ? (int) $files['offset'] : 0;

		return (int) min( 100, round( ( $offset / $total ) * 100 ) );
	}
}
