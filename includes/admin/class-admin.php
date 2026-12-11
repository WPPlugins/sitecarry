<?php
/**
 * Admin screen, AJAX endpoints and package downloads.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry\Admin;

use Dotance\Sitecarry\Chain;
use Dotance\Sitecarry\Connect;
use Dotance\Sitecarry\History;
use Dotance\Sitecarry\Import;
use Dotance\Sitecarry\Installer;
use Dotance\Sitecarry\Job;
use Dotance\Sitecarry\Notifier;
use Dotance\Sitecarry\Paths;
use Dotance\Sitecarry\Plugin;
use Dotance\Sitecarry\Protection;
use Dotance\Sitecarry\Pull;
use Dotance\Sitecarry\Review;
use Dotance\Sitecarry\Runner;
use Dotance\Sitecarry\Background;
use Dotance\Sitecarry\Rehearsal;
use Dotance\Sitecarry\Restore;
use Dotance\Sitecarry\Rehearsal_Schedule;
use Dotance\Sitecarry\Schedule;
use Dotance\Sitecarry\Secret;
use Dotance\Sitecarry\Settings;
use Dotance\Sitecarry\Storage\Storage;
use Dotance\Sitecarry\Verifier;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The browser drives the backup by polling `sitecarry_tick`. That keeps the whole
 * job resumable on hosts where WP-Cron is unreliable, and gives real progress.
 */
final class Admin {

	const MENU_SLUG = 'sitecarry';
	const NONCE     = 'sitecarry_admin';
	const CAPABILITY = 'manage_options';

	/**
	 * Screens, in menu order: slug => [label, render method, settings section].
	 *
	 * Split across screens rather than tabbed into one, because each screen then
	 * owns a plain form with its own submit — no tab state to keep, and no way for
	 * one form to overwrite settings that belong to another.
	 */
	const SCREENS = array(
		'sitecarry'               => array( 'Backups', 'render_backups', '' ),
		'sitecarry-restore'       => array( 'Restore', 'render_restore', '' ),
		'sitecarry-settings'      => array( 'Settings', 'render_settings', 'general' ),
		'sitecarry-storage'       => array( 'Storage', 'render_storage', 'storage' ),
		'sitecarry-notifications' => array( 'Notifications', 'render_notifications', 'notify' ),
	);

	/**
	 * Admin page hooks this plugin owns, for asset loading.
	 *
	 * @var string[]
	 */
	private $hooks = array();

	/**
	 * Registers admin hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		// An add-on's screen draws the same header bar, tabs and status pill.
		add_action( 'sitecarry_admin_header', array( $this, 'render_header' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_sitecarry_start', array( $this, 'ajax_start' ) );
		add_action( 'wp_ajax_sitecarry_send', array( $this, 'ajax_send' ) );
		add_action( 'wp_ajax_sitecarry_tick', array( $this, 'ajax_tick' ) );
		add_action( 'wp_ajax_sitecarry_status', array( $this, 'ajax_status' ) );
		add_action( 'wp_ajax_sitecarry_delete', array( $this, 'ajax_delete' ) );
		add_action( 'wp_ajax_sitecarry_cancel', array( $this, 'ajax_cancel' ) );
		add_action( 'wp_ajax_sitecarry_test_storage', array( $this, 'ajax_test_storage' ) );
		add_action( 'wp_ajax_sitecarry_test_notify', array( $this, 'ajax_test_notify' ) );
		add_action( 'wp_ajax_sitecarry_verify', array( $this, 'ajax_verify' ) );
		add_action( 'wp_ajax_sitecarry_rehearse', array( $this, 'ajax_rehearse' ) );
		add_action( 'wp_ajax_sitecarry_restore', array( $this, 'ajax_restore' ) );
		add_action( 'wp_ajax_sitecarry_restore_check', array( $this, 'ajax_restore_check' ) );
		add_action( 'wp_ajax_sitecarry_clear_history', array( $this, 'ajax_clear_history' ) );
		add_action( 'wp_ajax_sitecarry_review', array( $this, 'ajax_review' ) );
		add_action( 'wp_ajax_sitecarry_pull_create', array( $this, 'ajax_pull_create' ) );
		add_action( 'wp_ajax_sitecarry_pull_revoke', array( $this, 'ajax_pull_revoke' ) );
		add_action( 'admin_post_sitecarry_download', array( $this, 'download' ) );
		add_action( 'admin_post_sitecarry_installer', array( $this, 'download_installer' ) );
		add_action( 'admin_post_sitecarry_settings', array( $this, 'save_settings' ) );
		add_action( 'admin_post_sitecarry_drive_connect', array( $this, 'drive_connect' ) );
		add_action( 'admin_post_sitecarry_drive_quick', array( $this, 'drive_quick' ) );
		add_action( 'admin_post_sitecarry_drive_disconnect', array( $this, 'drive_disconnect' ) );
	}

	/**
	 * Where Google sends the operator back to after consent.
	 *
	 * @return string The address Google must be told to send the operator back to.
	 */
	public static function drive_redirect() {
		return admin_url( 'admin.php?page=sitecarry-storage' );
	}

	/**
	 * Sends the operator to Google to grant access.
	 */
	public function drive_connect() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'sitecarry' ), 403 );
		}

		check_admin_referer( 'sitecarry_drive_connect' );

		$settings = Settings::all();

		if ( '' === $settings['drive_client_id'] || '' === $settings['drive_client_secret'] ) {
			wp_die( esc_html__( 'Save the Google client id and secret first.', 'sitecarry' ), 400 );
		}

		Storage::load();

		// The state is a nonce: it comes back untouched from Google and proves the
		// redirect belongs to the person who started it.
		wp_redirect( // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Google's consent screen is not a local URL.
			\Sitecarry_Drive::consent_url(
				$settings['drive_client_id'],
				self::drive_redirect(),
				wp_create_nonce( 'sitecarry_drive_state' )
			)
		);
		exit;
	}

	/**
	 * Sends the operator to dotance.com, which lends them its Google app.
	 *
	 * Nothing is stored yet: the broker hands the token back to this site through a
	 * one-time code, which the next screen load collects server to server.
	 */
	public function drive_quick() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'sitecarry' ), 403 );
		}

		check_admin_referer( 'sitecarry_drive_quick' );

		wp_redirect( // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the connection service is not a local URL.
			Connect::start_url( self::drive_redirect(), wp_create_nonce( 'sitecarry_drive_state' ) )
		);
		exit;
	}

	/**
	 * Forgets the stored Google connection.
	 */
	public function drive_disconnect() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'sitecarry' ), 403 );
		}

		check_admin_referer( 'sitecarry_drive_disconnect' );

		$settings                        = Settings::all();
		$settings['drive_refresh_token'] = '';
		$settings['drive_mode']          = 'own';

		update_option( Settings::OPTION, $settings );

		wp_safe_redirect( admin_url( 'admin.php?page=sitecarry-storage' ) );
		exit;
	}

	/**
	 * Finishes the Google handshake when the operator lands back on this screen.
	 *
	 * @return string An error to show, or an empty string.
	 */
	private function complete_quick_connect() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the state parameter is the nonce, checked below.
		if ( ! isset( $_GET['sitecarry-connect'] ) ) {
			return isset( $_GET['sitecarry-connect-error'] )
				? __( 'Google did not complete the connection. Start it again, or connect with your own Google app.', 'sitecarry' )
				: '';
		}

		$claim = sanitize_text_field( wp_unslash( $_GET['sitecarry-connect'] ) );
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! wp_verify_nonce( $state, 'sitecarry_drive_state' ) ) {
			return __( 'That response did not match this site. Start the connection again.', 'sitecarry' );
		}

		$token = Connect::claim( $claim );

		if ( is_wp_error( $token ) ) {
			return $token->get_error_message();
		}

		$settings                        = Settings::all();
		$settings['drive_refresh_token'] = $token;
		$settings['drive_mode']          = 'quick';
		$settings['destination']         = 'drive';

		update_option( Settings::OPTION, $settings );

		// A fresh sign-in ends a "Drive stopped accepting Sitecarry".
		\Dotance\Sitecarry\Health::storage_ok();

		// The one-time code leaves the address bar, so a reload cannot fail on a code
		// that has already been spent.
		wp_safe_redirect( add_query_arg( 'sitecarry-saved', '1', admin_url( 'admin.php?page=sitecarry-storage' ) ) );
		exit;
	}

	private function complete_drive() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the state parameter is the nonce, checked below.
		if ( ! isset( $_GET['code'] ) || ! isset( $_GET['state'] ) ) {
			return '';
		}

		$code  = sanitize_text_field( wp_unslash( $_GET['code'] ) );
		$state = sanitize_text_field( wp_unslash( $_GET['state'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! wp_verify_nonce( $state, 'sitecarry_drive_state' ) ) {
			return __( 'That Google response did not match this site. Start the connection again.', 'sitecarry' );
		}

		$settings = Settings::all();

		Storage::load();

		try {
			$settings['drive_refresh_token'] = \Sitecarry_Drive::exchange_code(
				$settings['drive_client_id'],
				$settings['drive_client_secret'],
				$code,
				self::drive_redirect()
			);
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}

		update_option( Settings::OPTION, $settings );

		\Dotance\Sitecarry\Health::storage_ok();

		// Redirect so the one-time code leaves the address bar and the browser
		// history — reloading with it still there would fail confusingly.
		wp_safe_redirect( add_query_arg( 'sitecarry-saved', '1', admin_url( 'admin.php?page=sitecarry-storage' ) ) );
		exit;
	}

	/**
	 * Stores the settings form and rewrites the cron event to match.
	 */
	public function save_settings() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'sitecarry' ), 403 );
		}

		check_admin_referer( 'sitecarry_settings' );

		$page    = isset( $_POST['screen'] ) ? sanitize_key( wp_unslash( $_POST['screen'] ) ) : self::MENU_SLUG;
		$page    = isset( self::SCREENS[ $page ] ) ? $page : self::MENU_SLUG;
		$section = self::SCREENS[ $page ][2];

		if ( ! isset( Settings::SECTIONS[ $section ] ) ) {
			wp_die( esc_html__( 'That screen has no settings to save.', 'sitecarry' ), 400 );
		}

		// Only this screen's own fields are read, so submitting one form cannot reset
		// settings that live on another. Settings::sanitize() then validates each
		// sanitized value against its allowed range or list.
		$submitted = array();

		foreach ( Settings::SECTIONS[ $section ] as $key ) {
			if ( ! isset( $_POST[ $key ] ) || ! is_scalar( $_POST[ $key ] ) ) {
				continue;
			}

			switch ( $key ) {
				case 'exclude':
					$submitted[ $key ] = sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) );
					break;
				case 'notify_email':
					$submitted[ $key ] = sanitize_email( wp_unslash( $_POST[ $key ] ) );
					break;
				case 'notify_webhook':
				case 's3_endpoint':
					$submitted[ $key ] = esc_url_raw( wp_unslash( $_POST[ $key ] ) );
					break;
				case 'ftp_password':
					// sanitize_text_field() would silently change a password that contains
					// "<" or "%xx", and the login would then fail. Control characters are
					// the only thing a password can never contain, so only those go. It is
					// stored, never output, and sent only to the FTP server.
					$submitted[ $key ] = preg_replace( '/[\x00-\x1F\x7F]/', '', (string) wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by the control-character strip on this line, explained above.
					break;
				default:
					$submitted[ $key ] = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
			}
		}

		Settings::update( $submitted, $section );

		if ( 'general' === $section ) {
			// Rewritten immediately, so the stored schedule can never disagree with
			// the stored settings.
			Schedule::reschedule();
			Rehearsal_Schedule::reschedule();

			// Retention may have been tightened; apply it now rather than at the next
			// backup, or the user is left looking at packages they asked to be gone.
			Schedule::apply_retention();
		}

		$args = array( 'sitecarry-saved' => '1' );

		// What was pasted into the folder field was neither an id nor an address with
		// one in it: the stored folder was kept, and the screen says so beside the field.
		if ( 'storage' === $section && isset( $submitted['drive_folder'] ) && null === Settings::drive_folder( $submitted['drive_folder'] ) ) {
			$args['sitecarry-folder'] = 'bad';
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . $page ) ) );
		exit;
	}

	/**
	 * Screens an add-on has put beside the free ones.
	 *
	 * An add-on hooks `sitecarry_addon_screens` and returns slug => array( 'label' =>
	 * the tab's name, 'callback' => what draws the screen ). Slugs must begin with
	 * `sitecarry-` and must not be one of this plugin's own.
	 *
	 * @return array<string,array{label:string,callback:callable}>
	 */
	public static function addon_screens() {
		$found = array();

		/**
		 * Lets an add-on add screens to the Sitecarry menu and tab bar.
		 *
		 * @param array $screens Slug => array( 'label' => string, 'callback' => callable ).
		 */
		foreach ( (array) apply_filters( 'sitecarry_addon_screens', array() ) as $slug => $screen ) {
			$slug = sanitize_key( $slug );

			if ( 0 !== strpos( $slug, 'sitecarry-' ) || isset( self::SCREENS[ $slug ] ) || empty( $screen['label'] ) || empty( $screen['callback'] ) || ! is_callable( $screen['callback'] ) ) {
				continue;
			}

			$found[ $slug ] = array(
				'label'    => (string) $screen['label'],
				'callback' => $screen['callback'],
			);
		}

		return $found;
	}

	/**
	 * Draws the bar every Sitecarry screen opens with, for a screen an add-on owns.
	 *
	 * @param string $screen Menu slug of the screen being drawn.
	 * @return void
	 */
	public function render_header( $screen ) {
		list( , $pill ) = $this->protection( Chain::manifests(), Settings::all() );

		require SITECARRY_PLUGIN_DIR . 'includes/admin/partial-header.php';
	}

	/**
	 * Adds the top-level menu.
	 */
	public function register_menu() {
		$labels = array(
			'sitecarry'               => __( 'Backups', 'sitecarry' ),
			'sitecarry-restore'       => __( 'Restore', 'sitecarry' ),
			'sitecarry-settings'      => __( 'Settings', 'sitecarry' ),
			'sitecarry-storage'       => __( 'Storage', 'sitecarry' ),
			'sitecarry-notifications' => __( 'Notifications', 'sitecarry' ),
		);

		$this->hooks[] = add_menu_page(
			__( 'Sitecarry', 'sitecarry' ),
			__( 'Sitecarry', 'sitecarry' ),
			self::CAPABILITY,
			self::MENU_SLUG,
			array( $this, 'render_backups' ),
			'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyMCAyMCI+PHBhdGggZmlsbD0iI2E3YWFhZCIgZmlsbC1ydWxlPSJldmVub2RkIiBkPSJNMTAgMS44IDE4IDQuNFY5LjJDMTggMTMuNiAxNC42IDE2LjQgMTAgMTguNCA1LjQgMTYuNCAyIDEzLjYgMiA5LjJWNC40Wk05IDQuOGgydjQuNmwxLjgtMS44IDEuNCAxLjRMMTAgMTMuMiA1LjggOWwxLjQtMS40TDkgOS40Wk02LjIgMTQuMmg3LjZ2MS41SDYuMloiLz48L3N2Zz4=',
			81
		);

		foreach ( self::SCREENS as $slug => $screen ) {
			$this->hooks[] = add_submenu_page(
				self::MENU_SLUG,
				$labels[ $slug ],
				$labels[ $slug ],
				self::CAPABILITY,
				$slug,
				array( $this, $screen[1] )
			);
		}

		foreach ( self::addon_screens() as $slug => $screen ) {
			$this->hooks[] = add_submenu_page(
				self::MENU_SLUG,
				$screen['label'],
				$screen['label'],
				self::CAPABILITY,
				$slug,
				$screen['callback']
			);
		}
	}

	/**
	 * Loads the admin script and stylesheet, on this plugin's screens only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue( $hook ) {
		// The page slug is checked as well as the hook. Hook suffixes depend on how
		// WordPress happens to name a submenu, and a screen whose script never loads
		// is a screen whose controls quietly do nothing.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $hook, $this->hooks, true ) && ! isset( self::SCREENS[ $page ] ) && ! isset( self::addon_screens()[ $page ] ) ) {
			return;
		}

		$css = SITECARRY_PLUGIN_DIR . 'assets/css/admin.css';
		$js  = SITECARRY_PLUGIN_DIR . 'assets/js/admin.js';

		wp_enqueue_style(
			'sitecarry-admin',
			SITECARRY_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			file_exists( $css ) ? (string) filemtime( $css ) : SITECARRY_VERSION
		);

		wp_enqueue_script(
			'sitecarry-admin',
			SITECARRY_PLUGIN_URL . 'assets/js/admin.js',
			array(),
			file_exists( $js ) ? (string) filemtime( $js ) : SITECARRY_VERSION,
			true
		);

		if ( 'sitecarry-restore' === $page ) {
			$this->enqueue_restore();
		}

		wp_localize_script(
			'sitecarry-admin',
			'sitecarryData',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				// Lets the screen re-attach to a backup that is already running, which
				// is what makes "you can close this tab" actually true.
				'running' => $this->running_job_id(),
				// A restore the last tab started and did not finish. Reopening this screen
				// carries it on rather than leaving the site held shut.
				'restoring' => $this->resumable_restore(),
				'i18n'    => array(
					'starting'  => __( 'Starting…', 'sitecarry' ),
					'failed'    => __( 'Backup failed', 'sitecarry' ),
					'done'      => __( 'Backup complete', 'sitecarry' ),
					'confirm'   => __( 'Delete this backup permanently?', 'sitecarry' ),
					/* translators: %s: when the backup was taken. */
					'restoreTitle' => __( 'Restore this site from %s?', 'sitecarry' ),
					/* translators: %s: when the backup was taken. */
					'restoreLoss'  => __( 'Anything written since %s is gone. That includes posts, orders and form entries made after the backup.', 'sitecarry' ),
					/* translators: 1: size of the package, 2: where it is stored. */
					'fetching'  => __( 'This package is not on the server any more. About %1$s will be downloaded from %2$s first, which can take a few minutes.', 'sitecarry' ),
					'restoring' => __( 'Restoring — leave this tab open.', 'sitecarry' ),
					'restored'  => __( 'Restored. Reloading…', 'sitecarry' ),
					/* translators: %s: when the backup was taken. */
					'restoreFrom' => __( 'From the package of %s', 'sitecarry' ),
					'skipped'   => __( 'Skipped', 'sitecarry' ),
					'failedSwapped' => __( 'The restore stopped after the database was swapped in, so the site is part old and part new. Run the restore again, or restore the safety backup that appears in the list.', 'sitecarry' ),
					'failedClean' => __( 'The restore stopped before anything on the site was replaced, so the site is exactly as it was.', 'sitecarry' ),
					/* translators: %s: when the backup was taken. */
					'pullTitle' => __( 'Migration link for %s', 'sitecarry' ),
					/* translators: 1: storage name, 2: percent done. */
					'sending'   => __( 'Sending to %1$s… %2$s%% — keep this page open.', 'sitecarry' ),
					'copied'    => __( 'Copied', 'sitecarry' ),
					'copy'      => __( 'Copy', 'sitecarry' ),
					'of'        => __( 'of', 'sitecarry' ),
					'leaveOpen' => __( 'Leave this tab open', 'sitecarry' ),
					'restoreStopped' => __( 'Restore stopped', 'sitecarry' ),
					'restoreLost' => __( 'The restore may still be running. Reload this page to see where it stands: it picks up where it stopped.', 'sitecarry' ),
					'forget'    => __( "Clear the activity history?

The backups themselves are not touched — only the record of what has happened.", 'sitecarry' ),
					'network'   => __( 'Lost contact with the server. The backup may still be resumable — reload and try again.', 'sitecarry' ),
					'unattended' => __( 'Running in the background — you can close this tab.', 'sitecarry' ),
					'attended'  => __( 'Keep this tab open until the backup finishes.', 'sitecarry' ),
					'testing'    => __( 'Testing…', 'sitecarry' ),
					'howToFix'   => __( 'How to fix it:', 'sitecarry' ),
					'rehearsing' => __( 'Starting the rehearsal…', 'sitecarry' ),
					'found'     => __( 'files found', 'sitecarry' ),
					'stop'      => __( "Stop this backup and delete what it has built so far?\n\nA half-finished package cannot be restored from, so nothing of value is lost — but the work done so far is.", 'sitecarry' ),
					'stopped'   => __( 'Backup stopped', 'sitecarry' ),
					'tookover'  => __( 'The server stopped working on its own, so this tab has taken over. Keep it open until the backup finishes.', 'sitecarry' ),
				),
			)
		);
	}

	/**
	 * The script and the words the Restore tab needs.
	 *
	 * @return void
	 */
	private function enqueue_restore() {
		$js = SITECARRY_PLUGIN_DIR . 'assets/js/restore.js';

		wp_enqueue_script(
			'sitecarry-restore',
			SITECARRY_PLUGIN_URL . 'assets/js/restore.js',
			array( 'sitecarry-admin' ),
			file_exists( $js ) ? (string) filemtime( $js ) : SITECARRY_VERSION,
			true
		);

		// A piece must fit inside what the host lets one request carry.
		$limit = (int) wp_max_upload_size();
		$piece = max( 262144, min( 8388608, (int) floor( $limit * 0.8 ) ) );

		wp_localize_script(
			'sitecarry-restore',
			'sitecarryRestore',
			array(
				'piece'    => $piece,
				'folder'   => 'wp-content/uploads/sitecarry/',
				'running'  => (string) ( Restore::running()['id'] ?? '' ),
				'stopped'  => Import::stopped_card(),
				'loginUrl' => wp_login_url(),
				'homeUrl'  => home_url( '/' ),
				'host'     => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
				'i18n'     => array(
					'chooseFile'    => __( 'Choose a file', 'sitecarry' ),
					'uploading'     => __( 'Uploading', 'sitecarry' ),
					'downloading'   => __( 'Downloading from the other site', 'sitecarry' ),
					'checking'      => __( 'Checking the package…', 'sitecarry' ),
					'of'            => __( 'of', 'sitecarry' ),
					'piece'         => __( 'piece', 'sitecarry' ),
					'paused'        => __( 'Paused', 'sitecarry' ),
					'pause'         => __( 'Pause', 'sitecarry' ),
					'resume'        => __( 'Resume', 'sitecarry' ),
					'cancelled'     => __( 'Cancelled.', 'sitecarry' ),
					'resumeNote'    => __( 'Keep this page open. If the connection drops, choose the same file again and it carries on from where it stopped.', 'sitecarry' ),
					/* translators: %s: the other site's address. */
					'linkWorks'     => __( 'The link works. Package from %s', 'sitecarry' ),
					/* translators: 1: number of files, 2: size of the package, 3: when it was made. */
					'linkFacts'     => __( '%1$s files · %2$s · made %3$s', 'sitecarry' ),
					'noneFound'     => __( 'No package found on this server yet.', 'sitecarry' ),
					'useThis'       => __( 'Use this package', 'sitecarry' ),
					'fromHere'      => __( 'This site', 'sitecarry' ),
					'keyWrong'      => __( 'That key is not the one for this package.', 'sitecarry' ),
					'keyOk'         => __( 'Key is right', 'sitecarry' ),
					'keyOnFile'     => __( 'The key is stored on this server', 'sitecarry' ),
					'keyUnchecked'  => __( 'Enter the key to go on', 'sitecarry' ),
					'roomOk'        => __( 'Room on the disk', 'sitecarry' ),
					/* translators: 1: free disk space, 2: space the restore needs. */
					'roomDetail'    => __( '%1$s free, about %2$s needed', 'sitecarry' ),
					'renameOk'      => __( 'The database can rename tables', 'sitecarry' ),
					'renameDetail'  => __( 'so the swap happens in one step', 'sitecarry' ),
					'writeOk'       => __( 'WordPress can write to this site\'s files', 'sitecarry' ),
					/* translators: 1: WordPress version of the package, 2: PHP version of the package, 3: WordPress version here, 4: PHP version here. */
					'versions'      => __( 'Made with WordPress %1$s and PHP %2$s; this site runs WordPress %3$s and PHP %4$s', 'sitecarry' ),
					/* translators: 1: database server the package was made on, 2: database server here. */
					'collations'    => __( 'Database made on %1$s, this server runs %2$s: these collations do not exist here and are changed to their closest match while importing', 'sitecarry' ),
					/* translators: 1: address the package was made on, 2: this site's address. */
					'elsewhere'     => __( 'The package is from %1$s; this site is %2$s', 'sitecarry' ),
					'elsewhereNote' => __( 'Addresses inside the content are changed to this site\'s automatically, and the users become the old site\'s.', 'sitecarry' ),
					'sameSite'      => __( 'This package was made on this site, so the users stay as they are.', 'sitecarry' ),
					'cannot'        => __( 'This package cannot be restored here', 'sitecarry' ),
					/* translators: %s: when the package was made. */
					'reviewTitle'   => __( 'Restore this site from the package of %s?', 'sitecarry' ),
					/* translators: %s: this site's address. */
					'reviewLoss'    => __( 'Every file and the whole database on %s are replaced by what that package holds. Posts, orders and form entries here now will be gone.', 'sitecarry' ),
					'running'       => __( 'Restoring — leave this page open.', 'sitecarry' ),
					'stepSafety'    => __( 'Safety backup of this site', 'sitecarry' ),
					'stepDatabase'  => __( 'Importing the database into spare tables', 'sitecarry' ),
					'stepReplace'   => __( 'Changing the old site\'s addresses to this one\'s', 'sitecarry' ),
					'stepFiles'     => __( 'Extracting site files', 'sitecarry' ),
					'stepSwap'      => __( 'Swapping the database in', 'sitecarry' ),
					'stepFinish'    => __( 'Finishing', 'sitecarry' ),
					'keptTwoDays'   => __( 'kept for two days', 'sitecarry' ),
					/* translators: 1: files done, 2: files in all. */
					'filesOf'       => __( '%1$s of %2$s files', 'sitecarry' ),
					/* translators: 1: tables done, 2: tables in all. */
					'tablesOf'      => __( '%1$s of %2$s tables', 'sitecarry' ),
					/* translators: 1: this step, 2: how many steps. */
					'stepOf'        => __( 'step %1$s of %2$s', 'sitecarry' ),
					'stopped'       => __( 'The restore stopped', 'sitecarry' ),
					'stoppedSwapped' => __( 'It stopped after the database was swapped in, so the site is part old and part new. Resume carries on from where it stopped.', 'sitecarry' ),
					'stoppedClean'  => __( 'It stopped before anything on the site was replaced, so the site is exactly as it was. Resume carries on from where it stopped.', 'sitecarry' ),
					'lostContact'   => __( 'Lost contact with the server. Reload this page; if the restore is still running it carries on, and the site comes back by itself after a while otherwise.', 'sitecarry' ),
					'doneSame'      => __( 'Reloading…', 'sitecarry' ),
					'filesWord'     => __( 'files', 'sitecarry' ),
					/* translators: %s: when the package was made. */
					'stoppedTitle'  => __( 'A restore of the package of %s stopped', 'sitecarry' ),
					'notZip'        => __( 'That is not a .zip file. A package ends in _archive.zip.', 'sitecarry' ),
					/* translators: %s: when the package was made. */
					'packageOf'     => __( 'Package of %s', 'sitecarry' ),
					'statFiles'     => __( 'files put back', 'sitecarry' ),
					'statRows'      => __( 'database rows with addresses changed', 'sitecarry' ),
					'statSafety'    => __( 'safety backup kept', 'sitecarry' ),
					'twoDays'       => __( '2 days', 'sitecarry' ),
					/* translators: 1: this site's address, 2: when the package was made. */
					'nowHolds'      => __( '%1$s now holds the package of %2$s.', 'sitecarry' ),
					'network'       => __( 'Lost contact with the server.', 'sitecarry' ),
				),
			)
		);
	}

	/**
	 * The restore this screen may carry on: one this site's own account started.
	 *
	 * An import is carried on by a secret its own tab holds, so it is left to that tab.
	 *
	 * @return string Job id, or an empty string.
	 */
	private function resumable_restore() {
		$id    = (string) ( Restore::running()['id'] ?? '' );
		$state = '' === $id ? null : Restore::state( $id );

		return '' !== $id && empty( $state['import'] ) ? $id : '';
	}

	/**
	 * The background job this screen should re-attach to.
	 *
	 * @return string Id of a backup currently running in the background, if any.
	 */
	private function running_job_id() {
		$id  = Background::running_job_id();
		$job = '' === $id ? null : Job::load( $id );

		// Only a background job is worth re-attaching to; a browser-driven one died
		// with the page that started it.
		return $job && ! is_wp_error( $job ) && $job->get( 'background' ) ? $id : '';
	}

	/**
	 * Rejects any request that is not an authenticated, intentional admin action.
	 */
	private function guard() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to manage backups.', 'sitecarry' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );
	}

	/**
	 * Creates a job and returns its id.
	 */
	public function ajax_start() {
		$this->guard();

		// Where the site can call itself, the loopback chain does the work and the
		// browser only watches — so closing the tab no longer stops the backup.
		$background = Background::loopback_available();
		$options    = Plugin::default_options();

		// "This server only", picked in the dialog for this one backup. Scheduled
		// backups never pass it, so they always follow the Storage settings.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
		if ( ! empty( $_POST['local_only'] ) && Storage::enabled() ) {
			$options['local_only'] = true;
		}

		// Said on the screen straight away; no message is sent for a backup the
		// person watching it was refused.
		$room = \Dotance\Sitecarry\Health::room_problem();

		if ( '' !== $room ) {
			History::record( 'space', '', false, $room );
			wp_send_json_error( array( 'message' => $room ) );
		}

		$job = Job::create( $options, $background );

		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'message' => $job->get_error_message() ) );
		}

		if ( $background ) {
			Background::kick( $job );
		}

		wp_send_json_success(
			array(
				'id'         => $job->id(),
				'background' => $background,
			)
		);
	}

	/**
	 * Sends a package that was kept on this server to storage, one slice per request.
	 *
	 * The package's own job state carries the upload's progress, so a send that is
	 * interrupted carries on where it stopped. The tab drives it, as a restore is
	 * driven, and the package is never rebuilt.
	 */
	public function ajax_send() {
		$this->guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
		$id    = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$fresh = ! empty( $_POST['restart'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! Storage::enabled() ) {
			wp_send_json_error( array( 'message' => __( 'No storage is set up. Choose one under Storage first.', 'sitecarry' ) ) );
		}

		$manifest = isset( Chain::manifests()[ $id ] ) ? Chain::manifests()[ $id ] : null;
		$archive  = Paths::job_file( $id, 'archive.zip' );
		$job      = Job::load( $id );

		if ( ! $manifest || is_wp_error( $job ) || is_wp_error( $archive ) || ! is_readable( $archive ) ) {
			wp_send_json_error( array( 'message' => __( 'That package is not on this server.', 'sitecarry' ) ) );
		}

		if ( ! empty( $manifest['remote']['key'] ) ) {
			wp_send_json_success( array( 'done' => true, 'percent' => 100 ) );
		}

		if ( ! Background::acquire( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'This package is busy. Try again in a minute.', 'sitecarry' ) ) );
		}

		try {
			if ( $fresh ) {
				$job->set( 'upload', array() );
			}

			// The package was kept on this server on purpose; sending it now is the
			// change of mind, so the upload step must not skip it.
			$options = (array) $job->get( 'options', array() );
			unset( $options['local_only'] );
			$job->set( 'options', $options );

			$step = new \Dotance\Sitecarry\Steps\Step_Upload();
			$done = $step->run( $job, \Dotance\Sitecarry\Budget::from_environment() );

			$job->save();
		} catch ( \Throwable $e ) {
			$job->save();
			Background::release( $id );

			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}

		Background::release( $id );

		if ( $done ) {
			History::record( 'sent', $id, true, Storage::client()->label() );
		}

		wp_send_json_success(
			array(
				'done'    => (bool) $done,
				'percent' => $done ? 100 : $step->percent( $job ),
			)
		);
	}

	/**
	 * Reports a job's progress without advancing it.
	 *
	 * Used while a background job runs: the work is happening in another process,
	 * so the browser must not also be ticking it.
	 */
	public function ajax_status() {
		$this->guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
		$id  = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$job = Job::load( $id );

		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'message' => $job->get_error_message() ) );
		}

		$runner = new Runner();

		wp_send_json_success( $runner->progress( $job ) );
	}

	/**
	 * Advances a job by one budgeted tick.
	 */
	public function ajax_tick() {
		$this->guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
		$id  = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$job = Job::load( $id );

		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'message' => $job->get_error_message() ) );
		}

		$runner = new Runner();

		// The browser can end up driving a job the background chain also thinks it
		// owns. Two writers on one state file lose work, so whoever holds the lock
		// does the work and the other just reports.
		if ( ! Background::acquire( $job->id() ) ) {
			wp_send_json_success( $runner->progress( $job ) );
		}

		try {
			$progress = $runner->tick( $job );
		} finally {
			Background::release( $job->id() );
		}

		wp_send_json_success( $progress );
	}

	/**
	 * Stops a running backup and clears away what it had built.
	 */
	public function ajax_cancel() {
		$this->guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';

		if ( ! Paths::is_valid_job_id( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid backup id.', 'sitecarry' ) ) );
		}

		wp_send_json_success(
			array(
				'message' => 'stopped' === Job::cancel( $id )
					? __( 'Backup stopped. The partial package has been removed.', 'sitecarry' )
					// Something is mid-tick and owns the files; it checks between
					// steps, so this resolves itself within a few seconds.
					: __( 'Stopping — the server is finishing what it was in the middle of.', 'sitecarry' ),
			)
		);
	}

	/**
	 * Deletes a package and everything belonging to it.
	 */
	/**
	 * Empties the activity log. The packages it describes are left alone.
	 */
	/**
	 * What would stop this package being restored here, before anything is asked of
	 * the operator. The dialog is built from the answer.
	 */
	public function ajax_restore_check() {
		$this->guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';

		if ( ! Paths::is_valid_job_id( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid backup id.', 'sitecarry' ) ) );
		}

		$problems = Restore::preflight( $id );

		wp_send_json_success(
			array(
				'ok'       => empty( $problems ),
				'problems' => array_values( $problems ),
				// Said before anyone agrees, not after: a restore that has to fetch the
				// package first takes minutes longer and costs bandwidth.
				'download' => Restore::download_note( $id ),
			)
		);
	}

	/**
	 * Starts a restore, or advances the one already running.
	 *
	 * The browser drives it the same way it drives a backup, so closing the tab does
	 * not lose the job — reopening the screen picks it up where it stopped.
	 */
	public function ajax_restore() {
		$this->guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
		$id    = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$start = ! empty( $_POST['start'] );
		$safe  = ! empty( $_POST['safety'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( $start ) {
			$state = Restore::start( $id, array( 'safety' => $safe ) );

			if ( is_wp_error( $state ) ) {
				wp_send_json_error( array( 'message' => $state->get_error_message() ) );
			}
		}

		$progress = Restore::tick( $id );

		if ( is_wp_error( $progress ) ) {
			wp_send_json_error( array( 'message' => $progress->get_error_message() ) );
		}

		if ( 'failed' === $progress['step'] ) {
			wp_send_json_error(
				array(
					'message' => $progress['error'],
					'swapped' => $progress['swapped'],
					'safety'  => $progress['safety'],
				)
			);
		}

		wp_send_json_success( $progress );
	}

	public function ajax_clear_history() {
		$this->guard();

		if ( ! History::clear() ) {
			wp_send_json_error( array( 'message' => __( 'The activity history could not be cleared.', 'sitecarry' ) ) );
		}

		wp_send_json_success();
	}

	public function ajax_delete() {
		$this->guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';

		if ( ! Paths::delete_job( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid backup id.', 'sitecarry' ) ) );
		}

		wp_send_json_success();
	}

	/**
	 * Streams a package to the browser.
	 *
	 * Packages are never linked to directly: the storage folder holds a full copy
	 * of the database, so every read goes through this capability check instead.
	 */
	public function download() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to download backups.', 'sitecarry' ), 403 );
		}

		$id = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';

		check_admin_referer( 'sitecarry_download_' . $id );

		$path = Paths::job_file( $id, 'archive.zip' );

		if ( is_wp_error( $path ) || ! is_readable( $path ) ) {
			wp_die( esc_html__( 'That backup could not be found.', 'sitecarry' ), 404 );
		}

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="sitecarry-' . $id . '.zip"' );
		header( 'Content-Length: ' . filesize( $path ) );

		// Buffers would try to hold a multi-gigabyte file in memory.
		while ( ob_get_level() ) {
			ob_end_clean();
		}

		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/**
	 * Proves the stored storage credentials can write and delete.
	 *
	 * Uses the saved settings rather than what is currently typed in the form, so
	 * a pass here means the next backup will genuinely upload.
	 */
	public function ajax_test_storage() {
		$this->guard();

		if ( ! Storage::enabled() ) {
			wp_send_json_error(
				array( 'message' => __( 'Choose a destination and save the settings first.', 'sitecarry' ) )
			);
		}

		try {
			$client = Storage::client();
		} catch ( \RuntimeException $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}

		$report = Storage::run_test( $client );

		if ( ! $report['ok'] ) {
			wp_send_json_error(
				array(
					/* translators: %s: destination name, e.g. "Amazon S3". */
					'message' => sprintf( __( '%s failed the test.', 'sitecarry' ), $client->label() ),
					'steps'   => $report['steps'],
					'error'   => $report['error'],
					'advice'  => $report['advice'],
				)
			);
		}

		// Whatever was wrong with storage before, it works now.
		\Dotance\Sitecarry\Health::storage_ok();

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %s: destination name, e.g. "Amazon S3". */
					__( '%s passed: a backup can go up, be read back and be pruned.', 'sitecarry' ),
					$client->label()
				),
				'steps'   => $report['steps'],
			)
		);
	}

	/**
	 * Sends a sample notification using the saved settings.
	 */
	public function ajax_test_notify() {
		$this->guard();

		$notifier = new Notifier();
		$result   = $notifier->send_test();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				// wp_mail() returning true only means it was handed to the mailer, so
				// promising delivery here would be a lie.
				'message' => __( 'Test sent. If nothing arrives, the site cannot send mail — check with your host.', 'sitecarry' ),
			)
		);
	}

	/**
	 * Checks a package, and everything it depends on, against its manifest.
	 */
	public function ajax_verify() {
		$this->guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
		$id     = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$result = Verifier::verify( $id );

		if ( ! $result['ok'] ) {
			$failed = array();

			foreach ( $result['packages'] as $report ) {
				foreach ( $report['checks'] as $check ) {
					if ( ! $check['ok'] ) {
						$failed[] = $check['label'] . ( '' !== $check['detail'] ? ' — ' . $check['detail'] : '' );
					}
				}
			}

			wp_send_json_error(
				array( 'message' => $result['message'] . ' ' . implode( '; ', array_slice( $failed, 0, 4 ) ) )
			);
		}

		wp_send_json_success( array( 'message' => $result['message'] ) );
	}

	/**
	 * Starts a rehearsal, or advances one already running.
	 *
	 * One endpoint rather than two: the browser polls it until `done`, and a
	 * rehearsal that was interrupted picks up from its state file on the next call
	 * instead of starting the import again.
	 */
	public function ajax_rehearse() {
		$this->guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
		$restart = ! empty( $_POST['restart'] );

		if ( $restart ) {
			$started = Rehearsal::start( $id );

			if ( is_wp_error( $started ) ) {
				wp_send_json_error( array( 'message' => $started->get_error_message() ) );
			}
		}

		$progress = Rehearsal::tick( $id );

		if ( is_wp_error( $progress ) ) {
			wp_send_json_error( array( 'message' => $progress->get_error_message() ) );
		}

		if ( empty( $progress['done'] ) ) {
			wp_send_json_success(
				array(
					'done'    => false,
					'step'    => $progress['step'],
					'message' => $this->rehearsal_step_label( $progress['step'] ),
				)
			);
		}

		$report = Rehearsal::report( $id );
		$failed = array();

		foreach ( (array) ( $report['levels'] ?? array() ) as $level ) {
			if ( empty( $level['ok'] ) ) {
				$failed[] = $level['detail'];
			}
		}

		if ( empty( $report['passed'] ) ) {
			wp_send_json_error(
				array(
					'done'    => true,
					'message' => $failed
						? implode( ' ', $failed )
						: ( '' !== ( $report['fatal'] ?? '' ) ? $report['fatal'] : __( 'The rehearsal did not pass.', 'sitecarry' ) ),
				)
			);
		}

		wp_send_json_success(
			array(
				'done'    => true,
				'message' => __( 'Restored on a scratch database. This package works.', 'sitecarry' ),
			)
		);
	}

	/**
	 * The most recent rehearsal across the packages on this screen.
	 *
	 * @param string[] $ids Package ids, newest first.
	 * @return array{when:int,passed:bool,id:string}|array Empty when none has run.
	 */
	private function latest_rehearsal( array $ids ) {
		$latest = array();

		foreach ( $ids as $id ) {
			$report = Rehearsal::report( $id );

			if ( ! $report || empty( $report['finished_at'] ) ) {
				continue;
			}

			if ( ! $latest || $report['finished_at'] > $latest['when'] ) {
				$latest = array(
					'when'   => (int) $report['finished_at'],
					'passed' => ! empty( $report['passed'] ),
					'id'     => (string) $id,
				);
			}
		}

		return $latest;
	}

	/**
	 * What to tell the operator a rehearsal is doing right now.
	 *
	 * @param string $step Rehearsal step name.
	 * @return string What to show while it runs.
	 */
	private function rehearsal_step_label( $step ) {
		$labels = array(
			'verify'   => __( 'Checking the archive…', 'sitecarry' ),
			'files'    => __( 'Decompressing every file…', 'sitecarry' ),
			'database' => __( 'Importing the database…', 'sitecarry' ),
			'rows'     => __( 'Counting rows…', 'sitecarry' ),
			'probe'    => __( 'Testing a domain change…', 'sitecarry' ),
			'usable'   => __( 'Checking the result would work as a site…', 'sitecarry' ),
		);

		return isset( $labels[ $step ] ) ? $labels[ $step ] : __( 'Rehearsing…', 'sitecarry' );
	}

	/**
	 * Where finished packages are going, in one line.
	 *
	 * This is the strip that answers "is this site protected?", so every
	 * destination has to be named. Saying "this server only" while packages are
	 * going to Drive is worse than saying nothing at all.
	 *
	 * @param array $settings Stored settings.
	 * @return string
	 */
	private function destination_label( array $settings ) {
		// No "Uploaded to" prefix: the label above this value already reads STORED,
		// and the two together wrapped onto a second line, which left the five items
		// of the strip at different heights.
		switch ( $settings['destination'] ) {
			case 's3':
				return '' !== $settings['s3_bucket'] ? $settings['s3_bucket'] : __( 'Amazon S3', 'sitecarry' );

			case 'ftp':
				return '' !== $settings['ftp_host'] ? $settings['ftp_host'] : __( 'FTP', 'sitecarry' );

			case 'drive':
				return __( 'Google Drive', 'sitecarry' );
		}

		return __( 'This server only', 'sitecarry' );
	}
	/**
	 * Builds and sends the standalone restore installer for a package.
	 */
	public function download_installer() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to download backups.', 'sitecarry' ), 403 );
		}

		$id = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';

		check_admin_referer( 'sitecarry_installer_' . $id );

		$source = Installer::build( $id );

		if ( is_wp_error( $source ) ) {
			wp_die( esc_html( $source->get_error_message() ), 500 );
		}

		// Held in memory and streamed straight to the browser. The installer is a
		// program, so it is never written to this server's disk — not even for the
		// moment a download takes, and not even inside the plugin's own folder.
		$stream = fopen( 'php://temp', 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A memory stream, not a file on disk.

		if ( false === $stream ) {
			wp_die( esc_html__( 'The installer could not be prepared.', 'sitecarry' ), 500 );
		}

		fwrite( $stream, $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes into the memory stream opened above.
		$bytes = ftell( $stream );
		rewind( $stream );

		nocache_headers();

		// Sent as an opaque download, never as text/html: this file must arrive on
		// the target server intact, and must never be rendered by this one.
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="installer.php"' );
		header( 'Content-Length: ' . (int) $bytes );

		while ( ob_get_level() ) {
			ob_end_clean();
		}

		fpassthru( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fpassthru -- Sends the memory stream as the download body; echoing it instead would be unescaped output of a PHP file.
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the memory stream opened above.
		exit;
	}

	/**
	 * What every screen's header says about the site, and the state behind it.
	 *
	 * @param array $packages Job id => manifest, newest first.
	 * @param array $settings Stored settings.
	 * @return array{0:string,1:array} Protection state, and the pill that shows it.
	 */
	private function protection( array $packages, array $settings ) {
		$newest = $packages ? reset( $packages ) : array();
		$state  = Protection::assess(
			array(
				'count'     => count( $packages ),
				'last'      => isset( $newest['created_at'] ) ? (int) strtotime( (string) $newest['created_at'] ) : 0,
				'frequency' => (string) $settings['frequency'],
				'offsite'   => ! empty( $newest['remote']['key'] ),
				'now'       => time(),
			)
		);

		return array( $state, Protection::pill( $state ) );
	}

	/**
	 * Makes a migration link for a package.
	 */
	public function ajax_pull_create() {
		$this->guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
		$id       = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$lifetime = isset( $_POST['lifetime'] ) ? sanitize_key( wp_unslash( $_POST['lifetime'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$link = Pull::create( $id, $lifetime );

		if ( is_wp_error( $link ) ) {
			wp_send_json_error( array( 'message' => $link->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'url'     => $link['url'],
				'key'     => $link['key'],
				'hash'    => $link['hash'],
				'expires' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $link['expires'] ),
			)
		);
	}

	/**
	 * Ends a migration link.
	 */
	public function ajax_pull_revoke() {
		$this->guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
		$hash = isset( $_POST['hash'] ) ? sanitize_key( wp_unslash( $_POST['hash'] ) ) : '';

		if ( ! Pull::revoke( $hash ) ) {
			wp_send_json_error( array( 'message' => __( 'That link no longer exists.', 'sitecarry' ) ) );
		}

		wp_send_json_success();
	}

	/**
	 * Records the answer to the review request.
	 */
	public function ajax_review() {
		$this->guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above ran check_ajax_referer().
		$choice = isset( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';

		if ( ! Review::answer( $choice ) ) {
			wp_send_json_error( array( 'message' => __( 'That answer was not understood.', 'sitecarry' ) ) );
		}

		wp_send_json_success();
	}

	/**
	 * Whether this request is the redirect that follows a settings save.
	 *
	 * @return bool Whether a save just redirected back here.
	 */
	private function just_saved() {
		return isset( $_GET['sitecarry-saved'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Backups: create one, see what exists, restore.
	 */
	public function render_backups() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$packages = Chain::manifests();
		$secrets  = array();

		foreach ( array_keys( $packages ) as $id ) {
			$secrets[ $id ] = Secret::read( $id );
		}

		$settings = Settings::all();
		$next_run = Schedule::next_run();
		$newest   = $packages ? reset( $packages ) : array();

		// The one thing this screen has to answer before anything else: is this site
		// actually protected right now?
		$status = array(
			'last'        => isset( $newest['created_at'] ) ? strtotime( (string) $newest['created_at'] ) : 0,
			'count'       => count( $packages ),
			'next'        => $next_run,
			'destination' => $this->destination_label( $settings ),
			'notify'      => 'never' === $settings['notify']
				? __( 'No notifications', 'sitecarry' )
				: ( 'always' === $settings['notify'] ? __( 'Every backup', 'sitecarry' ) : __( 'On failure', 'sitecarry' ) ),
			// Which package was proven, not only when. "Rehearsed 3 days ago" would
			// be true and still imply something about packages never tested.
			'rehearsal'   => $this->latest_rehearsal( array_keys( $packages ) ),
		);

		// Empty on every ordinary site. On one whose database this plugin cannot
		// export into a restorable package, it is what the screen says instead.
		$database_problem = Plugin::database_problem();

		Review::touch();

		$pull_links = Pull::listing();

		$screen                 = self::MENU_SLUG;
		list( $protect, $pill ) = $this->protection( $packages, $settings );
		$review_due             = Review::due( Review::state(), time(), count( $packages ), ! empty( $status['rehearsal']['passed'] ) );

		require SITECARRY_PLUGIN_DIR . 'includes/admin/view-backups.php';
	}

	/**
	 * Restore: bring a package in by upload, by migration link, or from this server.
	 */
	public function render_restore() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$settings = Settings::all();
		$site     = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		Review::touch();

		$screen         = 'sitecarry-restore';
		list( , $pill ) = $this->protection( Chain::manifests(), $settings );

		require SITECARRY_PLUGIN_DIR . 'includes/admin/view-restore.php';
	}

	/**
	 * Settings: when backups run and what goes in them.
	 */
	public function render_settings() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$settings = Settings::all();
		$saved    = $this->just_saved();
		$next_run = Schedule::next_run();

		Review::touch();

		$screen            = 'sitecarry-settings';
		list( , $pill ) = $this->protection( Chain::manifests(), $settings );

		require SITECARRY_PLUGIN_DIR . 'includes/admin/view-settings.php';
	}

	/**
	 * Storage: where finished packages are sent.
	 */
	public function render_storage() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// Both run before the settings are read, because a successful handshake stores
		// a refresh token and redirects.
		$drive_error = $this->complete_quick_connect();

		if ( '' === $drive_error ) {
			$drive_error = $this->complete_drive();
		}

		$settings = Settings::all();
		$saved    = $this->just_saved();
		$packages = Chain::manifests();

		Review::touch();

		$screen            = 'sitecarry-storage';
		list( , $pill ) = $this->protection( $packages, $settings );

		require SITECARRY_PLUGIN_DIR . 'includes/admin/view-storage.php';
	}

	/**
	 * Notifications: who hears about it.
	 */
	public function render_notifications() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$settings = Settings::all();
		$saved    = $this->just_saved();

		Review::touch();

		$screen            = 'sitecarry-notifications';
		list( , $pill ) = $this->protection( Chain::manifests(), $settings );

		require SITECARRY_PLUGIN_DIR . 'includes/admin/view-notifications.php';
	}
}
