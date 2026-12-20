<?php
/**
 * Runs jobs without a browser.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Originally the browser was the scheduler: each tick was an AJAX call, so closing
 * the tab stopped the backup. That makes a migration tool, not a backup tool.
 *
 * The driver here is a **loopback chain** — a request finishes its tick and fires a
 * non-blocking request back at the site to run the next one. That keeps the job
 * moving at full speed with nobody watching, which WP-Cron alone cannot do: cron
 * only fires when someone visits, so a job needing fifty ticks could take days.
 *
 * Cron is still used, as a **watchdog**: if a chain dies (a killed worker, a fatal,
 * a host that drops loopbacks mid-run) it restarts the job from its saved state.
 *
 * Not to be confused with {@see Schedule}, which decides *when* backups start.
 * This class only decides *how* an already-created job keeps moving.
 */
final class Background {

	/** Cron hook that restarts stalled jobs. */
	const WATCHDOG = 'sitecarry_watchdog';

	/** Custom cron interval, in seconds. */
	const INTERVAL = 300;

	/** A job with no heartbeat for this long is considered stalled. */
	const STALL_SECONDS = 180;

	/**
	 * How long the watching browser waits before deciding the background chain is
	 * not running and taking over itself.
	 *
	 * Longer than one tick plus its overhead: the heartbeat is only written when a
	 * tick ends, so a legitimately busy job can look quiet for twenty seconds.
	 */
	const BROWSER_TAKEOVER = 45;

	/** Give up after this many restarts, rather than kicking a doomed job forever. */
	const MAX_RESTARTS = 5;

	/** A lock older than this is assumed to belong to a dead request. */
	const LOCK_TTL = 300;

	/**
	 * A lock this old, on a job whose heartbeat is this old too, belongs to a tick
	 * that died.
	 *
	 * A live tick refreshes its lock every few seconds (Budget's pulse between pieces
	 * of work, the file step's keepalive inside a big file), so it never looks like
	 * this. Waiting the full LOCK_TTL instead left a job standing still for five
	 * minutes after every killed request.
	 */
	const DEAD_AFTER = 120;

	/**
	 * Registers hooks. Loaded on every request, not just admin, because cron and
	 * the loopback endpoint are neither.
	 */
	public function __construct() {
		add_filter( 'cron_schedules', array( $this, 'add_interval' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
		add_action( self::WATCHDOG, array( $this, 'watchdog' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );

		// Both the runner endpoint and the ping are reached by an unauthenticated
		// loopback request, so they must exist for logged-out callers too.
		add_action( 'wp_ajax_sitecarry_run', array( $this, 'handle_run' ) );
		add_action( 'wp_ajax_nopriv_sitecarry_run', array( $this, 'handle_run' ) );
		add_action( 'wp_ajax_sitecarry_ping', array( $this, 'handle_ping' ) );
		add_action( 'wp_ajax_nopriv_sitecarry_ping', array( $this, 'handle_ping' ) );
	}

	/**
	 * @param array $schedules Existing cron schedules.
	 * @return array
	 */
	public function add_interval( $schedules ) {
		$schedules['sitecarry_watch'] = array(
			'interval' => self::INTERVAL,
			'display'  => __( 'Every 5 minutes (Sitecarry)', 'sitecarry' ),
		);

		return $schedules;
	}

	/**
	 * Keeps the watchdog event registered.
	 */
	public function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::WATCHDOG ) ) {
			wp_schedule_event( time() + self::INTERVAL, 'sitecarry_watch', self::WATCHDOG );
		}
	}

	/**
	 * Removes the watchdog event.
	 */
	public static function unschedule() {
		$timestamp = wp_next_scheduled( self::WATCHDOG );

		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::WATCHDOG );
		}
	}

	/**
	 * Whether this site can call itself over HTTP.
	 *
	 * Some hosts block loopback requests outright. Testing once and remembering the
	 * answer is what lets the admin fall back to browser-driven ticks instead of
	 * showing a progress bar that will never move.
	 *
	 * @param bool $force Re-test instead of using the cached answer.
	 * @return bool
	 */
	public static function loopback_available( $force = false ) {
		$cached = $force ? false : get_transient( 'sitecarry_loopback' );

		if ( false !== $cached ) {
			return 'yes' === $cached;
		}

		// Sent the same way a kick is, so the test resembles the thing it is
		// testing. It still cannot prove a *non-blocking* request arrives, which is
		// why the watching browser takes over if nothing happens.
		$response = wp_remote_get(
			add_query_arg( 'action', 'sitecarry_ping', admin_url( 'admin-ajax.php' ) ),
			array(
				'timeout'   => 10,
				// Core's filter for requests a site makes to itself, as its cron spawn uses.
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- a core hook.
				'cookies'   => array(),
			)
		);

		$ok = ! is_wp_error( $response ) && 'sitecarry-pong' === trim( (string) wp_remote_retrieve_body( $response ) );

		// Re-test a failure sooner than a success: hosting changes, and being stuck
		// in browser-driven mode for a day is worse than one extra request.
		set_transient( 'sitecarry_loopback', $ok ? 'yes' : 'no', $ok ? DAY_IN_SECONDS : 10 * MINUTE_IN_SECONDS );

		return $ok;
	}

	/**
	 * Answers the loopback test.
	 */
	public function handle_ping() {
		// Deliberately reveals nothing beyond "this responds".
		echo 'sitecarry-pong';
		exit;
	}

	/**
	 * Fires the next tick without waiting for it.
	 *
	 * @param Job $job Job to advance.
	 */
	public static function kick( Job $job ) {
		// On LiteSpeed the tick this starts is killed as soon as this side lets go,
		// unless .htaccess says otherwise. Written once, before the first kick.
		Litespeed::ensure();

		// Everything goes in the query string, never the body.
		//
		// A non-blocking request is abandoned almost as soon as it is made, and the
		// body may never finish being written — so parameters sent that way simply
		// vanish and the far end sees a request with nothing in it. WordPress core
		// puts its own cron-spawn parameters in the URL for exactly this reason.
		// Getting this wrong made every backup stall silently before it began.
		wp_remote_get(
			self::run_url( admin_url( 'admin-ajax.php' ), $job->id(), (string) $job->get( 'token', '' ) ),
			array(
				// Returns immediately so the chain runs in a fresh process with a
				// fresh execution limit.
				'blocking'  => false,
				'timeout'   => 0.01,
				// The same filter, and default, core's own cron spawn uses for a
				// request to itself.
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- a core hook.
				'cookies'   => array(),
			)
		);
	}

	/**
	 * Builds the address a kick is sent to. Pure, so the rule is unit-testable.
	 *
	 * @param string $base  admin-ajax.php.
	 * @param string $id    Job id.
	 * @param string $token The job's token.
	 * @return string
	 */
	public static function run_url( $base, $id, $token ) {
		return $base
			. ( false === strpos( $base, '?' ) ? '?' : '&' )
			. 'action=sitecarry_run'
			. '&id=' . rawurlencode( $id )
			. '&token=' . rawurlencode( $token );
	}

	/**
	 * Runs one tick on behalf of a loopback request, then chains the next.
	 *
	 * There is no logged-in user here, so authorisation is the job's own token —
	 * which lives in the job state file, inside the protected storage folder. It
	 * grants nothing but "advance this one job".
	 */
	public function handle_run() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the per-job token below is the authorisation.
		$id    = isset( $_REQUEST['id'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['id'] ) ) : '';
		$token = isset( $_REQUEST['token'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['token'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$job = Job::load( $id );

		if ( is_wp_error( $job ) ) {
			wp_die( '', '', array( 'response' => 404 ) );
		}

		$expected = (string) $job->get( 'token', '' );

		if ( '' === $expected || ! hash_equals( $expected, $token ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}

		// Returning to the caller first means the loopback request is already closed
		// while this keeps working, so nothing is waiting on it.
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}

		$this->advance( $job );
		exit;
	}

	/**
	 * Ticks a job under a lock and chains the next tick if there is more to do.
	 *
	 * @param Job $job Job to advance.
	 */
	public function advance( Job $job ) {
		if ( ! self::acquire( $job->id() ) ) {
			return;
		}

		try {
			$runner = new Runner();
			$runner->tick( $job );
		} finally {
			self::release( $job->id() );
		}

		// Reload: tick() wrote the file, and this decides whether to continue.
		$fresh = Job::load( $job->id() );

		if ( ! is_wp_error( $fresh ) && 'running' === $fresh->get( 'status' ) ) {
			self::kick( $fresh );
		}
	}

	/**
	 * Restarts jobs whose loopback chain died.
	 */
	public function watchdog() {
		// A job that ended without announcing it (a stop, a crash) still leaves the
		// LiteSpeed rule to be taken out. Does nothing while anything is running.
		Litespeed::clear();

		foreach ( Paths::list_running_job_ids() as $id ) {
			$job = Job::load( $id );

			if ( is_wp_error( $job ) || 'running' !== $job->get( 'status' ) ) {
				continue;
			}

			// Asked to stop. Restarting it would be the watchdog undoing exactly
			// what the operator just asked for.
			if ( Job::cancel_requested( $id ) ) {
				continue;
			}

			// Only background jobs are ours to restart. A browser-driven job that
			// looks stalled is usually just a closed tab, and its owner chose that.
			if ( ! $job->get( 'background' ) ) {
				continue;
			}

			if ( time() - (int) $job->get( 'heartbeat', 0 ) < self::STALL_SECONDS ) {
				continue;
			}

			$restarts = (int) $job->get( 'restarts', 0 );

			if ( $restarts >= self::MAX_RESTARTS ) {
				$job->finish(
					'error',
					__( 'The backup stopped repeatedly and was abandoned. The server may be running out of memory or time.', 'sitecarry' )
				);
				$job->save();
				continue;
			}

			$job->set( 'restarts', $restarts + 1 );
			$job->set( 'heartbeat', time() );
			$job->save();

			// Where loopbacks are blocked this kick goes nowhere and the next
			// watchdog pass advances the job instead — slow, but it finishes.
			self::kick( $job );
			$this->advance( $job );
		}
	}

	/**
	 * @return string Id of a job currently running in the background, if any.
	 */
	public static function running_job_id() {
		foreach ( Paths::list_running_job_ids() as $id ) {
			$job = Job::load( $id );

			if ( ! is_wp_error( $job ) && 'running' === $job->get( 'status' ) ) {
				return $id;
			}
		}

		return '';
	}

	/**
	 * Takes the run lock for a job.
	 *
	 * Without it the watchdog could start a second tick while one is already
	 * running, and two writers on the same state file lose work.
	 *
	 * @param string $id Job id.
	 * @return bool Whether the lock was taken.
	 */
	public static function acquire( $id ) {
		$lock = Paths::job_file( $id, 'lock' );

		if ( is_wp_error( $lock ) ) {
			return false;
		}

		$job = Job::load( $id );

		return self::take_lock( $lock, self::lock_ttl( is_wp_error( $job ) ? 0 : (int) $job->get( 'heartbeat', 0 ) ) );
	}

	/**
	 * How old a job's lock may be before it is taken over. Pure.
	 *
	 * @param int      $heartbeat When the job last reported in.
	 * @param int|null $now       Current time, for tests.
	 * @return int Seconds.
	 */
	public static function lock_ttl( $heartbeat, $now = null ) {
		$now = null === $now ? time() : (int) $now;

		return (int) $heartbeat > 0 && $now - (int) $heartbeat >= self::DEAD_AFTER ? self::DEAD_AFTER : self::LOCK_TTL;
	}

	/**
	 * The lock itself, free of WordPress so it can be tested directly.
	 *
	 * @param string $lock Lock file path.
	 * @param int    $ttl  Seconds after which an existing lock is treated as dead.
	 * @return bool Whether the lock was taken.
	 */
	public static function take_lock( $lock, $ttl = self::LOCK_TTL ) {
		if ( file_exists( $lock ) ) {
			if ( time() - (int) filemtime( $lock ) < $ttl ) {
				return false;
			}

			/*
			 * Stale: whoever held it died without releasing. Moved aside rather than
			 * unlinked, because rename is atomic where unlink-then-create is not: two
			 * processes finding the same stale lock would otherwise interleave as
			 * "A creates, B unlinks A's fresh lock, B creates" — and both would hold
			 * it. Only one rename of the same file can succeed; the loser falls
			 * through to the create below, which 'x' makes a fair race of.
			 */
			$claim = $lock . '.stale';

			if ( @rename( $lock, $claim ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- losing this race is handled: the create below stays the one gate.
				@unlink( $claim ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			} elseif ( file_exists( $lock ) ) {
				// Not renamed and still there: it cannot be cleared, so it holds.
				return false;
			}
		}

		// 'x' fails if the file appeared in the meantime, which is what makes this
		// a lock rather than a suggestion.
		$handle = @fopen( $lock, 'x' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			return false;
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return true;
	}

	/**
	 * Bumps a held lock's timestamp so a long-running tick is not judged dead.
	 *
	 * @param string $id Job id.
	 */
	public static function touch_lock( $id ) {
		$lock = Paths::job_file( $id, 'lock' );

		if ( ! is_wp_error( $lock ) && file_exists( $lock ) ) {
			@touch( $lock ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_touch
		}
	}

	/**
	 * @param string $id Job id.
	 */
	public static function release( $id ) {
		$lock = Paths::job_file( $id, 'lock' );

		if ( ! is_wp_error( $lock ) && file_exists( $lock ) ) {
			wp_delete_file( $lock );
		}
	}
}
