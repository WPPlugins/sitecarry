<?php
/**
 * Tells someone when a backup finishes or fails.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The default is failures only, and that is a deliberate choice rather than a
 * conservative one: a nightly "backup succeeded" email becomes noise within a
 * fortnight, gets filtered into a folder nobody opens, and the one message that
 * mattered goes with it. A backup tool that reports nothing until something breaks
 * is the one whose reports still get read.
 */
final class Notifier {

	/** How much to report. */
	const MODES = array( 'never', 'failures', 'always' );

	/**
	 * Registers hooks.
	 */
	public function __construct() {
		add_action( 'sitecarry_job_done', array( $this, 'on_done' ) );
		add_action( 'sitecarry_job_failed', array( $this, 'on_failed' ) );
		add_action( 'sitecarry_rehearsal_complete', array( $this, 'on_rehearsal' ) );
	}

	/**
	 * @param Job $job Finished job.
	 */
	public function on_done( Job $job ) {
		$this->dispatch( $this->describe( $job, 'done' ) );
	}

	/**
	 * @param Job $job Failed job.
	 */
	public function on_failed( Job $job ) {
		$this->dispatch( $this->describe( $job, 'failed' ) );
	}

	/**
	 * Whether a given outcome is worth reporting. Pure, so it is unit-testable.
	 *
	 * @param string $mode   One of self::MODES.
	 * @param string $status 'done' or 'failed'.
	 * @return bool
	 */
	public static function should_send( $mode, $status ) {
		if ( 'always' === $mode ) {
			return true;
		}

		return 'failures' === $mode && 'failed' === $status;
	}

	/**
	 * Renders a duration for humans. Pure.
	 *
	 * @param int $seconds Elapsed seconds.
	 * @return string
	 */
	public static function duration( $seconds ) {
		$seconds = max( 0, (int) $seconds );

		if ( $seconds < 60 ) {
			return $seconds . 's';
		}

		$minutes = (int) floor( $seconds / 60 );

		if ( $minutes < 60 ) {
			return $minutes . 'm ' . ( $seconds % 60 ) . 's';
		}

		return (int) floor( $minutes / 60 ) . 'h ' . ( $minutes % 60 ) . 'm';
	}

	/**
	 * Builds the message body. Pure, so its wording is pinned by tests.
	 *
	 * A failure names the step it died on and quotes the error, because a
	 * notification that only says "backup failed" leaves the reader exactly where
	 * they started.
	 *
	 * @param array $data Description of the finished job.
	 * @return string
	 */
	public static function summary( array $data ) {
		$failed = 'failed' === $data['status'];

		$lines = array(
			$failed
				? sprintf( 'Backup FAILED on %s', $data['site'] )
				: sprintf( 'Backup completed on %s', $data['site'] ),
			$data['url'],
			'',
		);

		if ( $failed ) {
			$lines[] = 'Stopped during: ' . $data['step'];
			$lines[] = 'Reason: ' . ( '' !== $data['message'] ? $data['message'] : 'no reason recorded.' );
			$lines[] = '';
			$lines[] = 'Whatever the job had already written is still in the backups folder,';
			$lines[] = 'but it is incomplete and must not be relied on.';
		} else {
			$lines[] = 'Files: ' . $data['files'];
			$lines[] = 'Size: ' . $data['size'];

			if ( '' !== $data['uploaded'] ) {
				$lines[] = 'Uploaded to: ' . $data['uploaded'];
			} else {
				$lines[] = 'Stored on this server only.';
			}
		}

		$lines[] = '';
		$lines[] = 'Took ' . self::duration( $data['seconds'] ) . '.';
		$lines[] = 'Started ' . $data['started'] . '.';

		return implode( "\n", $lines );
	}

	/**
	 * Builds a webhook payload.
	 *
	 * Sends `text` and `content` together: Slack reads the first and ignores the
	 * second, Discord does the reverse. One URL field then serves both, with no
	 * provider setting for the user to get wrong.
	 *
	 * @param string $text Message.
	 * @return string JSON.
	 */
	public static function webhook_payload( $text ) {
		return (string) wp_json_encode(
			array(
				'text'    => $text,
				'content' => $text,
			)
		);
	}

	/**
	 * Gathers everything the message needs from a job.
	 *
	 * @param Job    $job    Finished job.
	 * @param string $status 'done' or 'failed'.
	 * @return array
	 */
	private function describe( Job $job, $status ) {
		$result  = (array) $job->get( 'result', array() );
		$scan    = (array) $job->get( 'scan', array() );
		$started = strtotime( (string) $job->get( 'created_at', '' ) );
		$started = $started ? $started : time();

		return array(
			'status'   => $status,
			'site'     => get_bloginfo( 'name' ),
			'url'      => home_url(),
			'step'     => (string) $job->get( 'step', 'unknown' ),
			'message'  => (string) $job->get( 'message', '' ),
			'files'    => number_format_i18n( isset( $scan['files'] ) ? (int) $scan['files'] : 0 ),
			'size'     => Plugin::format_bytes( isset( $result['bytes'] ) ? $result['bytes'] : 0 ),
			'uploaded' => isset( $result['uploaded'] ) ? (string) $result['uploaded'] : '',
			'seconds'  => max( 0, time() - $started ),
			'started'  => gmdate( 'Y-m-d H:i', $started ) . ' UTC',
		);
	}

	/**
	 * Sends a description over every configured channel.
	 *
	 * @param array $data Description of the finished job.
	 */
	private function dispatch( array $data ) {
		if ( ! self::should_send( (string) Settings::get( 'notify' ), $data['status'] ) ) {
			return;
		}

		$subject = sprintf(
			'%s %s',
			'failed' === $data['status'] ? '[Backup failed]' : '[Backup complete]',
			$data['site']
		);

		$this->send( $subject, self::summary( $data ) );
	}

	/**
	 * Reports a rehearsal that did not pass.
	 *
	 * Only failures, and deliberately not on success: a message saying the backup is
	 * still fine, every week, stops being read within a month — and the one that
	 * mattered goes unread with it. Same reasoning as the backup default.
	 *
	 * @param array $report What the rehearsal checked and how it went.
	 * @return void
	 */
	public function on_rehearsal( array $report ) {
		if ( ! empty( $report['passed'] ) ) {
			return;
		}

		if ( ! self::should_send( (string) Settings::get( 'notify' ), 'failed' ) ) {
			return;
		}

		$lines = array(
			__( 'A backup was tested and did not pass.', 'sitecarry' ),
			'',
			/* translators: %s: package id. */
			sprintf( __( 'Package: %s', 'sitecarry' ), (string) ( $report['id'] ?? '' ) ),
			'',
		);

		foreach ( (array) ( $report['levels'] ?? array() ) as $level ) {
			$lines[] = sprintf(
				'%s %s  %s',
				empty( $level['ok'] ) ? '[FAILED]' : '[ok]',
				(string) $level['level'],
				(string) $level['detail']
			);
		}

		if ( '' !== (string) ( $report['fatal'] ?? '' ) ) {
			$lines[] = '';
			$lines[] = (string) $report['fatal'];
		}

		$lines[] = '';
		$lines[] = __( 'This package should not be relied on. Take a fresh backup and rehearse that one.', 'sitecarry' );

		$this->send(
			sprintf(
				/* translators: %s: site name. */
				__( '[Backup failed its rehearsal] %s', 'sitecarry' ),
				(string) get_bloginfo( 'name' )
			),
			implode( "\n", $lines )
		);
	}

	/**
	 * @param string $subject Subject line.
	 * @param string $body    Message body.
	 */
	private function send( $subject, $body ) {
		$email = trim( (string) Settings::get( 'notify_email' ) );
		$email = '' !== $email ? $email : (string) get_option( 'admin_email' );

		if ( '' !== $email && is_email( $email ) ) {
			wp_mail( $email, $subject, $body );
		}

		$webhook = trim( (string) Settings::get( 'notify_webhook' ) );

		if ( '' !== $webhook ) {
			wp_remote_post(
				$webhook,
				array(
					'timeout' => 15,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => self::webhook_payload( $subject . "\n\n" . $body ),
				)
			);
		}
	}

	/**
	 * Sends a sample message, so the settings can be proved before they are needed.
	 *
	 * @return true|\WP_Error
	 */
	public function send_test() {
		$email   = trim( (string) Settings::get( 'notify_email' ) );
		$email   = '' !== $email ? $email : (string) get_option( 'admin_email' );
		$webhook = trim( (string) Settings::get( 'notify_webhook' ) );

		if ( '' === $webhook && ( '' === $email || ! is_email( $email ) ) ) {
			return new \WP_Error( 'sitecarry_no_channel', __( 'Add an email address or a webhook URL first.', 'sitecarry' ) );
		}

		$this->send(
			sprintf( '[Backup test] %s', get_bloginfo( 'name' ) ),
			"This is a test from Sitecarry.\n\nIf you are reading it, backup notifications will reach you."
		);

		return true;
	}
}
