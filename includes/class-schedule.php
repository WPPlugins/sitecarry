<?php
/**
 * Decides when backups start, and how many are kept.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * This is the "when". {@see Background} is the "how" — once a job exists, that is
 * what keeps it moving. Scheduling is only worth anything because of it: cron fires
 * once, and something else has to carry the job to the end.
 */
final class Schedule {

	/** Cron hook that starts a scheduled backup. */
	const HOOK = 'sitecarry_scheduled_backup';

	/** Allowed frequencies. All but `off` are WordPress's own recurrence names. */
	const FREQUENCIES = array( 'off', 'hourly', 'twicedaily', 'daily', 'weekly' );

	/**
	 * Registers hooks. Loaded on every request because cron is not an admin request.
	 */
	public function __construct() {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'sitecarry_package_complete', array( __CLASS__, 'apply_retention' ) );
	}

	/**
	 * Rewrites the cron event to match the current settings.
	 *
	 * Called after every settings save rather than on a schedule, so the stored
	 * event and the stored settings can never drift apart.
	 */
	public static function reschedule() {
		$existing = wp_next_scheduled( self::HOOK );

		if ( $existing ) {
			wp_unschedule_event( $existing, self::HOOK );
		}

		$next = self::next_run();

		if ( $next ) {
			wp_schedule_event( $next, (string) Settings::get( 'frequency' ), self::HOOK );
		}
	}

	/**
	 * Clears the cron event.
	 */
	public static function unschedule() {
		$existing = wp_next_scheduled( self::HOOK );

		if ( $existing ) {
			wp_unschedule_event( $existing, self::HOOK );
		}
	}

	/**
	 * @return int|null UTC timestamp of the next scheduled backup, or null when off.
	 */
	public static function next_run() {
		$frequency = (string) Settings::get( 'frequency' );

		// Site timezone, not UTC: "3am" has to mean 3am to the person who set it.
		$now  = new \DateTimeImmutable( 'now', wp_timezone() );
		$next = self::next_occurrence( $frequency, (int) Settings::get( 'hour' ), (int) Settings::get( 'day' ), $now );

		return $next ? $next->getTimestamp() : null;
	}

	/**
	 * Works out when a frequency next comes round. Pure, so it is unit-testable.
	 *
	 * @param string             $frequency One of self::FREQUENCIES.
	 * @param int                $hour      Hour of day, 0-23.
	 * @param int                $day       Day of week, 0 (Sunday) to 6.
	 * @param \DateTimeImmutable $now       Reference time, in the site's timezone.
	 * @return \DateTimeImmutable|null Null when scheduling is off.
	 */
	public static function next_occurrence( $frequency, $hour, $day, \DateTimeImmutable $now ) {
		$hour = max( 0, min( 23, (int) $hour ) );

		switch ( $frequency ) {
			case 'hourly':
				// The chosen hour is meaningless here; run at each hour boundary.
				return $now->setTime( (int) $now->format( 'G' ), 0, 0 )->modify( '+1 hour' );

			case 'twicedaily':
				$first = $now->setTime( $hour, 0, 0 );

				foreach ( array( $first, $first->modify( '+12 hours' ), $first->modify( '+1 day' ) ) as $candidate ) {
					if ( $candidate > $now ) {
						return $candidate;
					}
				}

				return $first->modify( '+1 day' );

			case 'daily':
				$today = $now->setTime( $hour, 0, 0 );

				return $today > $now ? $today : $today->modify( '+1 day' );

			case 'weekly':
				$day       = max( 0, min( 6, (int) $day ) );
				$candidate = $now->setTime( $hour, 0, 0 );
				$offset    = ( $day - (int) $candidate->format( 'w' ) + 7 ) % 7;
				$candidate = $candidate->modify( '+' . $offset . ' days' );

				return $candidate > $now ? $candidate : $candidate->modify( '+7 days' );
		}

		return null;
	}

	/**
	 * Starts a scheduled backup.
	 */
	public function run() {
		if ( 'off' === Settings::get( 'frequency' ) ) {
			return;
		}

		// Never stack backups. A schedule tighter than the time a backup takes would
		// otherwise pile jobs up until the server falls over.
		if ( '' !== Background::running_job_id() ) {
			return;
		}

		// A backup that fills the disk takes the whole site down with it.
		$room = Health::room_problem();

		if ( '' !== $room ) {
			Health::refused_for_room( $room );

			return;
		}

		$job = Job::create( Plugin::default_options(), true );

		if ( is_wp_error( $job ) ) {
			return;
		}

		// Do the first tick right here, then hand off to the loopback chain. Where
		// loopbacks are blocked the kick goes nowhere and the watchdog takes over.
		$background = new Background();
		$background->advance( $job );
	}

	/**
	 * Deletes packages beyond the retention limit, oldest first.
	 *
	 * @param string $keep_id Package that has just been created; never deleted.
	 */
	public static function apply_retention( $keep_id = '' ) {
		$keep = (int) Settings::get( 'retain' );

		// Retention counts *chains*, not packages. Deleting the oldest package would
		// delete the base every increment after it depends on, leaving a pile of
		// diffs that restore to nothing. With incremental off every package is its
		// own chain, so this is the same as counting packages.
		if ( $keep > 0 ) {
			foreach ( Chain::expendable( Chain::manifests(), $keep ) as $id ) {
				if ( $id === $keep_id ) {
					continue;
				}

				Paths::delete_job( $id );
			}
		}

		// Then the size limit, when there is one: whichever limit is reached first wins.
		$limit = (int) Settings::get( 'retain_gb' ) * 1073741824;

		if ( $limit < 1 ) {
			return;
		}

		$manifests = Chain::manifests();
		$sizes     = array();

		foreach ( array_keys( $manifests ) as $id ) {
			$sizes[ $id ] = Health::packages_bytes( array( $id ) );
		}

		foreach ( Health::over_limit( Chain::group( $manifests ), $sizes, $limit ) as $id ) {
			if ( $id === $keep_id ) {
				continue;
			}

			Paths::delete_job( $id );
		}
	}
}
