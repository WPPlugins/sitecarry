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
	 * The newest complete packages, described for a message.
	 *
	 * Read when the message is built rather than when a job ends, so a failure email
	 * names the last backup that can actually be used.
	 *
	 * @param int $limit How many.
	 * @return array[] Facts per package, newest first.
	 */
	public static function recent_packages( $limit = 3 ) {
		$with_secret = (bool) Settings::get( 'notify_passphrase' );
		$out         = array();

		foreach ( array_slice( Chain::manifests(), 0, $limit, true ) as $id => $manifest ) {
			$out[] = self::package_facts( (string) $id, (array) $manifest, $with_secret ? Secret::read( (string) $id ) : '' );
		}

		return $out;
	}

	/**
	 * Everything someone would need to find and restore one package.
	 *
	 * @param string $id         Package id.
	 * @param array  $manifest   Its manifest.
	 * @param string $passphrase Restore passphrase, or an empty string to leave it out.
	 * @return array
	 */
	public static function package_facts( $id, array $manifest, $passphrase ) {
		$stamp  = isset( $manifest['created_at'] ) ? strtotime( (string) $manifest['created_at'] ) : 0;
		$remote = isset( $manifest['remote'] ) ? (array) $manifest['remote'] : array();
		$key    = isset( $remote['key'] ) ? (string) $remote['key'] : '';
		$where  = __( 'This server only', 'sitecarry' );
		$link   = '';

		switch ( isset( $remote['provider'] ) ? (string) $remote['provider'] : '' ) {
			case 'drive':
				$where = __( 'Google Drive', 'sitecarry' );
				$link  = '' !== $key ? 'https://drive.google.com/file/d/' . rawurlencode( $key ) . '/view' : '';
				break;
			case 's3':
				/* translators: 1: bucket, 2: object key. */
				$where = sprintf( __( 'Amazon S3 or compatible storage: %1$s / %2$s', 'sitecarry' ), (string) ( $remote['bucket'] ?? '' ), $key );
				break;
			case 'ftp':
				/* translators: 1: FTP host, 2: path of the file on it. */
				$where = sprintf( __( 'FTP: %1$s, %2$s', 'sitecarry' ), (string) ( $remote['host'] ?? '' ), $key );
				break;
		}

		return array(
			'id'         => $id,
			'when'       => $stamp ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $stamp ) : $id,
			'size'       => Plugin::format_bytes( isset( $manifest['archive']['bytes'] ) ? $manifest['archive']['bytes'] : 0 ),
			'files'      => number_format_i18n( isset( $manifest['files']['count'] ) ? (int) $manifest['files']['count'] : 0 ),
			'tables'     => isset( $manifest['database']['tables'] ) ? count( (array) $manifest['database']['tables'] ) : 0,
			'checksum'   => isset( $manifest['archive']['sha256'] ) ? (string) $manifest['archive']['sha256'] : '',
			'archive'    => $id . '_archive.zip',
			'where'      => $where,
			'offsite'    => '' !== $key,
			'link'       => $link,
			'passphrase' => $passphrase,
		);
	}

	/**
	 * The email itself. Inline styles and nothing external, because it has to render
	 * in the one inbox a person still trusts on the day the site is down.
	 *
	 * Every value is escaped here, at the point it is written into markup.
	 *
	 * @param array $m tone (ok|bad|info), badge, heading, paras[], error, facts[[k,v]], packages[].
	 * @return string HTML.
	 */
	public static function email_html( array $m ) {
		$tones = array(
			'ok'   => array( '#E2F3E8', '#17803D' ),
			'bad'  => array( '#FDE7E4', '#B42318' ),
			'info' => array( '#E3F3F0', '#095F56' ),
		);

		list( $badge_bg, $badge_fg ) = $tones[ isset( $tones[ $m['tone'] ] ) ? $m['tone'] : 'info' ];

		$font = "-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
		$mono = 'ui-monospace,SFMono-Regular,Consolas,monospace';

		$html  = '<div style="background:#F3F5F6;padding:24px 12px;font-family:' . $font . ';color:#0F1C24">';
		$html .= '<div style="max-width:620px;margin:0 auto;background:#FFFFFF;border:1px solid #E1E6E8;border-radius:16px;overflow:hidden">';
		$html .= '<div style="padding:22px 28px 6px"><span style="display:inline-block;padding:5px 12px;border-radius:999px;background:' . $badge_bg . ';color:' . $badge_fg . ';font-size:13px;font-weight:700">' . esc_html( (string) $m['badge'] ) . '</span></div>';
		$html .= '<div style="padding:8px 28px 4px"><h1 style="margin:0;font-size:21px;line-height:1.3;font-weight:800">' . esc_html( (string) $m['heading'] ) . '</h1></div>';

		if ( ! empty( $m['error'] ) ) {
			$html .= '<div style="margin:14px 28px 0;padding:12px 14px;border-radius:10px;background:#10202A;color:#E6EEF1;font-family:' . $mono . ';font-size:12px;line-height:1.6;white-space:pre-wrap">' . esc_html( (string) $m['error'] ) . '</div>';
		}

		foreach ( (array) ( $m['paras'] ?? array() ) as $para ) {
			$html .= '<p style="margin:14px 28px 0;font-size:14px;line-height:1.6;color:#56666F">' . esc_html( (string) $para ) . '</p>';
		}

		if ( ! empty( $m['facts'] ) ) {
			$html .= '<table role="presentation" style="margin:16px 28px 0;width:calc(100% - 56px);border-collapse:collapse;font-size:13.5px">';

			foreach ( $m['facts'] as $fact ) {
				$html .= '<tr><td style="padding:5px 12px 5px 0;color:#56666F;width:110px">' . esc_html( (string) $fact[0] ) . '</td><td style="padding:5px 0;font-weight:600">' . esc_html( (string) $fact[1] ) . '</td></tr>';
			}

			$html .= '</table>';
		}

		if ( ! empty( $m['packages'] ) ) {
			$html .= '<div style="margin:22px 28px 0;font-size:12px;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:#56666F">' . esc_html__( 'Your newest backups', 'sitecarry' ) . '</div>';

			foreach ( $m['packages'] as $package ) {
				$html .= self::package_html( $package, $mono );
			}

			$html .= self::recovery_html( $m['packages'] );
		}

		// The button names the one thing to do, when there is one (Reconnect Google Drive).
		$cta   = isset( $m['cta'] ) && is_array( $m['cta'] ) ? $m['cta'] : array( __( 'Open Sitecarry', 'sitecarry' ), admin_url( 'admin.php?page=sitecarry' ) );
		$html .= '<div style="margin:22px 28px 26px;padding-top:16px;border-top:1px solid #EDF0F1"><a href="' . esc_url( (string) $cta[1] ) . '" style="display:inline-block;padding:11px 18px;border-radius:10px;background:#0B7A6E;color:#FFFFFF;font-size:14px;font-weight:700;text-decoration:none">' . esc_html( (string) $cta[0] ) . '</a>';
		$html .= '<div style="margin-top:14px;font-size:12px;color:#7A8A93">' . esc_html__( 'Sent by Sitecarry on your own site. Change what is reported under Sitecarry, Notifications.', 'sitecarry' ) . '</div></div>';
		$html .= '</div></div>';

		return $html;
	}

	/**
	 * One package, as a card.
	 *
	 * @param array  $p    From package_facts().
	 * @param string $mono Monospace font stack.
	 * @return string HTML.
	 */
	private static function package_html( array $p, $mono ) {
		$rows = array(
			array( __( 'Taken', 'sitecarry' ), esc_html( $p['when'] ) ),
			array(
				__( 'Contents', 'sitecarry' ),
				esc_html(
					sprintf(
						/* translators: 1: size, 2: number of files, 3: number of database tables. */
						__( '%1$s, %2$s files, %3$s database tables', 'sitecarry' ),
						$p['size'],
						$p['files'],
						number_format_i18n( (int) $p['tables'] )
					)
				),
			),
			array( __( 'Archive', 'sitecarry' ), '<span style="font-family:' . $mono . ';font-size:12px">' . esc_html( $p['archive'] ) . '</span>' ),
			array(
				__( 'Stored at', 'sitecarry' ),
				'' !== $p['link']
					? esc_html( $p['where'] ) . ' &middot; <a href="' . esc_url( $p['link'] ) . '" style="color:#0B7A6E">' . esc_html__( 'open the file', 'sitecarry' ) . '</a>'
					: esc_html( $p['where'] ),
			),
		);

		if ( '' !== $p['checksum'] ) {
			$rows[] = array( __( 'SHA-256', 'sitecarry' ), '<span style="font-family:' . $mono . ';font-size:11px;word-break:break-all">' . esc_html( $p['checksum'] ) . '</span>' );
		}

		if ( '' !== $p['passphrase'] ) {
			$rows[] = array( __( 'Restore passphrase', 'sitecarry' ), '<span style="font-family:' . $mono . ';font-size:13px;font-weight:700">' . esc_html( $p['passphrase'] ) . '</span>' );
		}

		$html = '<div style="margin:10px 28px 0;padding:14px 16px;border:1px solid #E1E6E8;border-radius:12px;background:#F7F9F9"><table role="presentation" style="width:100%;border-collapse:collapse;font-size:13px">';

		foreach ( $rows as $row ) {
			$html .= '<tr><td style="padding:4px 12px 4px 0;color:#56666F;width:120px;vertical-align:top">' . esc_html( $row[0] ) . '</td><td style="padding:4px 0;vertical-align:top">' . $row[1] . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value was escaped where the row was built above.
		}

		return $html . '</table></div>';
	}

	/**
	 * What to do if the site itself cannot be opened.
	 *
	 * Honest about what is needed: the archive, the installer for that package and
	 * the passphrase. The installer is made on the Backups screen and is never written
	 * to disk or attached, so the one thing this email cannot carry is the one thing
	 * to fetch beforehand.
	 *
	 * @param array[] $packages From package_facts().
	 * @return string HTML.
	 */
	private static function recovery_html( array $packages ) {
		$newest     = reset( $packages );
		$has_secret = '' !== $newest['passphrase'];
		$offsite    = ! empty( $newest['offsite'] );

		$steps = array(
			$offsite
				? __( 'The archive is stored away from this site, at the place named above, so a locked or damaged site does not take it with it.', 'sitecarry' )
				: __( 'This backup exists only on this server. If the server cannot be reached, neither can the backup. Choose somewhere to send copies under Sitecarry, Storage.', 'sitecarry' ),
			$has_secret
				? __( 'To restore without opening wp-admin you need three things: the archive, installer.php for that package, and the restore passphrase, which is above. Get installer on the Backups screen makes installer.php. Download it while the site still works and keep it with the archive.', 'sitecarry' )
				: __( 'To restore without opening wp-admin you need three things: the archive, installer.php for that package, and its restore passphrase. The passphrase is on the Backups screen and is not in this email; you can include it under Sitecarry, Notifications.', 'sitecarry' ),
			__( 'With all three: upload installer.php and the archive into the site folder, open installer.php in a browser, enter the passphrase and follow the three steps.', 'sitecarry' ),
		);

		$html = '<div style="margin:18px 28px 0;padding:14px 16px;border-radius:12px;background:#FFF1D6;color:#5E3E00;font-size:13px;line-height:1.6"><div style="font-weight:800;margin-bottom:6px">' . esc_html__( 'If the site is locked or down', 'sitecarry' ) . '</div><ol style="margin:0;padding-left:18px">';

		foreach ( $steps as $step ) {
			$html .= '<li style="margin:3px 0">' . esc_html( $step ) . '</li>';
		}

		return $html . '</ol></div>';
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
			'id'       => $job->id(),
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

		$failed = 'failed' === $data['status'];

		$this->send(
			$subject,
			self::summary( $data ),
			self::email_html(
				array(
					'tone'     => $failed ? 'bad' : 'ok',
					'badge'    => $failed ? __( 'Backup failed', 'sitecarry' ) : __( 'Backup complete', 'sitecarry' ),
					'heading'  => $failed
						/* translators: %s: site name. */
						? sprintf( __( 'The backup of %s did not finish.', 'sitecarry' ), $data['site'] )
						/* translators: %s: site name. */
						: sprintf( __( 'The backup of %s finished.', 'sitecarry' ), $data['site'] ),
					'error'    => $failed
						? sprintf(
							/* translators: 1: step the backup stopped in, 2: the reason. */
							__( 'Stopped during: %1$s. %2$s', 'sitecarry' ),
							$data['step'],
							'' !== $data['message'] ? $data['message'] : __( 'No reason was recorded.', 'sitecarry' )
						)
						: '',
					'paras'    => $failed
						? array( __( 'What the backup had written is still in the backups folder, but it is incomplete and must not be relied on. The packages below are the newest complete ones.', 'sitecarry' ) )
						: array(),
					'facts'    => array(
						array( __( 'Site', 'sitecarry' ), $data['url'] ),
						array( __( 'Started', 'sitecarry' ), $data['started'] ),
						array( __( 'Took', 'sitecarry' ), self::duration( $data['seconds'] ) ),
					),
					'packages' => self::recent_packages(),
				)
			)
		);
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
			implode( "\n", $lines ),
			self::email_html(
				array(
					'tone'     => 'bad',
					'badge'    => __( 'Rehearsal failed', 'sitecarry' ),
					'heading'  => __( 'A backup was tested and did not pass.', 'sitecarry' ),
					'error'    => implode( "\n", array_slice( $lines, 4 ) ),
					'paras'    => array( __( 'This package should not be relied on. Take a fresh backup and rehearse that one.', 'sitecarry' ) ),
					'facts'    => array(
						array( __( 'Package', 'sitecarry' ), (string) ( $report['id'] ?? '' ) ),
						array( __( 'Site', 'sitecarry' ), home_url() ),
					),
					'packages' => self::recent_packages(),
				)
			)
		);
	}

	/**
	 * @param string $subject Subject line.
	 * @param string $body    Plain message, which is what a webhook gets.
	 * @param string $html    The email, when it is richer than the plain message.
	 */
	private function send( $subject, $body, $html = '' ) {
		self::deliver( $subject, $body, $html );
	}

	/**
	 * Sends one of the standing alerts — a late backup, storage that stopped working.
	 *
	 * Gated twice: never when notifications are off altogether, and only when the
	 * alert's own switch is on.
	 *
	 * @param string $setting Setting that switches this alert on (notify_late, notify_storage).
	 * @param string $subject Subject line.
	 * @param array  $m       What email_html() takes.
	 * @param string $plain   The same message as plain text, for webhooks.
	 * @return bool Whether it was sent.
	 */
	public static function alert( $setting, $subject, array $m, $plain ) {
		if ( 'never' === (string) Settings::get( 'notify' ) || ! Settings::get( $setting ) ) {
			return false;
		}

		self::deliver( $subject, $plain, self::email_html( $m ) );

		return true;
	}

	/**
	 * @param string $subject Subject line.
	 * @param string $body    Plain message, which is what a webhook gets.
	 * @param string $html    The email, when it is richer than the plain message.
	 */
	private static function deliver( $subject, $body, $html = '' ) {
		$email = trim( (string) Settings::get( 'notify_email' ) );
		$email = '' !== $email ? $email : (string) get_option( 'admin_email' );

		if ( '' !== $email && is_email( $email ) ) {
			if ( '' !== $html ) {
				wp_mail( $email, $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
			} else {
				wp_mail( $email, $subject, $body );
			}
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
			"This is a test from Sitecarry.\n\nIf you are reading it, backup notifications will reach you.",
			self::email_html(
				array(
					'tone'     => 'info',
					'badge'    => __( 'Test', 'sitecarry' ),
					'heading'  => __( 'If you are reading this, backup notifications will reach you.', 'sitecarry' ),
					'paras'    => array( __( 'This is what every message looks like. A real one also says what happened and where your newest backups are.', 'sitecarry' ) ),
					'facts'    => array( array( __( 'Site', 'sitecarry' ), home_url() ) ),
					'packages' => self::recent_packages(),
				)
			)
		);

		return true;
	}
}
