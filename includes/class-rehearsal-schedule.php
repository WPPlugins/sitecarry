<?php
/**
 * Decides when a backup gets proven, without anybody remembering to press anything.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A rehearsal nobody runs proves nothing, and "I'll check it next week" is exactly
 * the promise a backup plugin exists to stop relying on. This is the timer.
 *
 * Three decisions are baked in rather than exposed, because each has one defensible
 * answer and a setting for it would only be a way to get it wrong:
 *
 *   Weekly.        Daily would re-prove the same archive most days; monthly is too
 *                  long to find out the dumps have been short since the 3rd.
 *   Newest full.   Chains are not replayed, so the target is the most recent package
 *                  that stands on its own — not simply the most recent one.
 *   Off-peak.      Derived from the backup hour rather than asked for, so it cannot
 *                  be set to collide with the site's own backup window.
 */
final class Rehearsal_Schedule {

	/** Cron hook that starts a scheduled rehearsal. */
	const HOOK = 'sitecarry_scheduled_rehearsal';

	/** One-off hook that carries an unfinished rehearsal to the end. */
	const CONTINUE_HOOK = 'sitecarry_rehearsal_continue';

	/** Allowed frequencies. `weekly` is WordPress's own recurrence name. */
	const FREQUENCIES = array( 'off', 'weekly' );

	/** Day of the week rehearsals run on, 0 being Sunday. */
	const DAY = 0;

	/** Hours after the backup hour, so the two never land on top of each other. */
	const OFFSET_HOURS = 3;

	/** How long a continuation waits before picking the work up again, in seconds. */
	const RESUME_DELAY = 60;

	/** How long to stand off when a backup is running, in seconds. */
	const BUSY_DELAY = HOUR_IN_SECONDS;

	/**
	 * Registers hooks. Loaded on every request, because cron is not an admin one.
	 */
	public function __construct() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::CONTINUE_HOOK, array( __CLASS__, 'advance' ) );
	}

	/**
	 * Rewrites the cron event to match the current settings.
	 *
	 * Called after every settings save, on the same principle as {@see Schedule}:
	 * the stored event and the stored settings can then never drift apart.
	 *
	 * @return void
	 */
	public static function reschedule() {
		self::unschedule();

		$next = self::next_run();

		if ( $next ) {
			wp_schedule_event( $next, 'weekly', self::HOOK );
		}
	}

	/**
	 * Clears the weekly event. Any continuation already queued is left alone: it
	 * belongs to a rehearsal that is part-way through and should finish and tidy up.
	 *
	 * @return void
	 */
	public static function unschedule() {
		$existing = wp_next_scheduled( self::HOOK );

		if ( $existing ) {
			wp_unschedule_event( $existing, self::HOOK );
		}
	}

	/**
	 * When the next rehearsal is due.
	 *
	 * @return int|null UTC timestamp of the next scheduled rehearsal, or null when off.
	 */
	public static function next_run() {
		if ( 'weekly' !== (string) Settings::get( 'rehearse' ) ) {
			return null;
		}

		$next = Schedule::next_occurrence(
			'weekly',
			self::hour(),
			self::DAY,
			new \DateTimeImmutable( 'now', wp_timezone() )
		);

		return $next ? $next->getTimestamp() : null;
	}

	/**
	 * The hour rehearsals run at, in the site's timezone.
	 *
	 * Not a setting. It follows the backup hour so the two cannot be pointed at each
	 * other, and a rehearsal that collided with a backup would only ever stand off
	 * and reschedule itself anyway.
	 *
	 * @return int Hour of day, 0-23.
	 */
	public static function hour() {
		return ( max( 0, min( 23, (int) Settings::get( 'hour' ) ) ) + self::OFFSET_HOURS ) % 24;
	}

	/**
	 * Starts the weekly rehearsal of the newest full package.
	 *
	 * @return void
	 */
	public static function run() {
		if ( 'weekly' !== (string) Settings::get( 'rehearse' ) ) {
			return;
		}

		// Never rehearse beside a backup. Rehearsal::start() refuses anyway, but
		// refusing silently once a week would mean the schedule quietly stopped
		// proving anything on exactly the sites that back up most often.
		if ( '' !== Background::running_job_id() ) {
			wp_schedule_single_event( time() + self::BUSY_DELAY, self::HOOK );

			return;
		}

		$id = Rehearsal::newest_full();

		if ( '' === $id ) {
			return;
		}

		$started = Rehearsal::start( $id );

		if ( is_wp_error( $started ) ) {
			return;
		}

		self::advance( $id );
	}

	/**
	 * Carries a rehearsal forward for as long as this request may last.
	 *
	 * Each tick builds its own budget, so looping without an outer one would run
	 * until the host killed the request — and a rehearsal killed mid-import is the
	 * one that leaves scratch tables behind.
	 *
	 * @param string $id Job id.
	 * @return void
	 */
	public static function advance( $id ) {
		$id = (string) $id;

		if ( ! Paths::is_valid_job_id( $id ) ) {
			return;
		}

		// Cron gets a longer leash than the browser does: nobody is waiting on a
		// response, so the only limit that matters is the host's own.
		$deadline = microtime( true ) + self::window();

		do {
			$progress = Rehearsal::tick( $id );

			if ( is_wp_error( $progress ) ) {
				return;
			}

			if ( ! empty( $progress['done'] ) ) {
				return;
			}
		} while ( microtime( true ) < $deadline );

		// Out of time with work left. A single event picks it up where the state
		// file says it stopped, which is the same resume the browser and WP-CLI use.
		wp_schedule_single_event( time() + self::RESUME_DELAY, self::CONTINUE_HOOK, array( $id ) );
	}

	/**
	 * How long one cron request may spend ticking, in seconds.
	 *
	 * A tick may overrun this — the check happens between ticks — so the window is
	 * kept a good margin under the execution limit rather than right up against it.
	 *
	 * @return float
	 */
	public static function window() {
		$limit = (int) ini_get( 'max_execution_time' );

		// Unlimited, which is usual on the command line and on some cron setups.
		if ( $limit <= 0 ) {
			return 120.0;
		}

		// Room for the last tick to start before the window closes and still finish
		// inside the limit. At 0 the loop runs exactly one tick per request.
		return (float) min( 120.0, max( 0.0, $limit - 2 * Budget::seconds_for( $limit ) ) );
	}
}
