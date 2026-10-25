<?php
/**
 * Sends the finished package to remote storage.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry\Steps;

use Dotance\Sitecarry\Budget;
use Dotance\Sitecarry\Job;
use Dotance\Sitecarry\Paths;
use Dotance\Sitecarry\Storage\Storage;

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
 * Uploading divides the same way everything else here does: open, send a bounded
 * chunk, record where you got to, stop when the budget runs out. A resumed run
 * continues at the next chunk rather than starting the transfer again.
 *
 * The three destinations reach that differently — S3 has multipart uploads, Drive
 * has resumable sessions, FTP has a byte offset — and none of that is visible here.
 * This step just moves the next chunk and keeps the count.
 */
final class Step_Upload implements Step_Interface {

	/**
	 * {@inheritDoc}
	 */
	public function run( Job $job, Budget $budget ) {
		// Chosen when this one backup was started: keep it on this server only. It
		// can still be sent later from the package's menu.
		if ( $job->option( 'local_only' ) ) {
			return true;
		}

		$archive = Paths::job_file( $job->id(), 'archive.zip' );

		if ( is_wp_error( $archive ) || ! is_readable( $archive ) ) {
			throw new \RuntimeException( __( 'The package archive is missing, so it cannot be uploaded.', 'sitecarry' ) );
		}

		// The client throws on failure, and Runner::tick() turns a thrown error into
		// a failed job with the message intact — so nothing here has to check.
		$client = Storage::client();
		$size   = (int) filesize( $archive );
		$chunk  = max( 262144, (int) $client->chunk_size() );
		$upload = (array) $job->get( 'upload', array() );

		if ( empty( $upload['key'] ) ) {
			$upload = array(
				'key'      => $client->key_for( basename( $archive ) ),
				'offset'   => 0,
				'number'   => 1,
				'receipts' => array(),
				'session'  => null,
			);
		}

		if ( null === $upload['session'] ) {
			$upload['session'] = (string) $client->begin( $upload['key'], $size );

			$job->set( 'upload', $upload );
		}

		$handle = fopen( $archive, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			throw new \RuntimeException( __( 'The package archive could not be read for upload.', 'sitecarry' ) );
		}

		fseek( $handle, (int) $upload['offset'] );

		while ( ! $budget->expired() && $upload['offset'] < $size ) {
			$bytes = fread( $handle, $chunk ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reads one upload part at a time; WP_Filesystem has no streaming read.

			if ( '' === $bytes || false === $bytes ) {
				break;
			}

			try {
				$receipt = $client->send(
					$upload['key'],
					$upload['session'],
					(int) $upload['number'],
					(int) $upload['offset'],
					$bytes,
					$size
				);
			} catch ( \RuntimeException $e ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

				// Saved before rethrowing, so a retry resumes at this chunk instead
				// of re-sending everything already accepted.
				$job->set( 'upload', $upload );

				throw $e;
			}

			if ( '' !== (string) $receipt ) {
				$upload['receipts'][] = (string) $receipt;
			}

			$upload['number'] = (int) $upload['number'] + 1;
			$upload['offset'] = (int) $upload['offset'] + strlen( $bytes );
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$job->set( 'upload', $upload );

		if ( $upload['offset'] < $size ) {
			return false;
		}

		try {
			// Some destinations only reveal the final identifier now: Google Drive
			// assigns its own file id, which is what a later delete has to use.
			$key = (string) $client->complete( $upload['key'], $upload['session'], (array) $upload['receipts'], $size );
		} catch ( \RuntimeException $e ) {
			$client->abort( $upload['key'], $upload['session'] );

			throw $e;
		}

		$this->finish( $job, $key, $size );

		return true;
	}

	/**
	 * @param Job    $job  Job being run.
	 * @param string $key  Remote identifier written.
	 * @param int    $size Bytes uploaded.
	 */
	private function finish( Job $job, $key, $size ) {
		Storage::record(
			$job->id(),
			array_merge(
				Storage::descriptor(),
				array(
					'key'     => $key,
					'bytes'   => $size,
					'sent_at' => gmdate( 'c' ),
				)
			)
		);

		$result             = (array) $job->get( 'result', array() );
		$result['uploaded'] = $key;

		$job->set( 'result', $result );
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Uploading to storage', 'sitecarry' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function percent( Job $job ) {
		$archive = Paths::job_file( $job->id(), 'archive.zip' );

		if ( is_wp_error( $archive ) || ! is_readable( $archive ) ) {
			return 0;
		}

		$size = (int) filesize( $archive );

		if ( $size < 1 ) {
			return 100;
		}

		$upload = (array) $job->get( 'upload', array() );
		$offset = isset( $upload['offset'] ) ? (int) $upload['offset'] : 0;

		return (int) min( 100, round( ( $offset / $size ) * 100 ) );
	}
}
