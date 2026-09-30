<?php
/**
 * Whether this site is protected right now, in one word.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The header of every screen and the top of the Backups screen answer the same
 * question, so the answer is worked out once, here, from plain facts. Pure: no
 * database, no clock of its own, so its verdicts are pinned by the self-check.
 *
 * It is stricter than "a backup exists". A backup that only lives on the server it
 * protects is lost with that server, which is the whole argument of this plugin, so
 * it does not count as protected.
 */
final class Protection {

	/** Everything is in order. */
	const OK = 'ok';

	/** Nothing has ever been backed up. */
	const NONE = 'none';

	/** The newest backup is older than the schedule says it should be. */
	const STALE = 'stale';

	/** Backed up, but only on this server. */
	const LOCAL = 'local';

	/**
	 * How old the newest backup may be before it is called out of date.
	 *
	 * Generous on purpose: a daily schedule that ran 30 hours ago is late, not broken,
	 * and a header that cried wolf would be ignored the day it mattered.
	 *
	 * @param string $frequency One of Schedule::FREQUENCIES.
	 * @return int Seconds.
	 */
	public static function max_age( $frequency ) {
		switch ( $frequency ) {
			case 'hourly':
				return 6 * HOUR_IN_SECONDS;
			case 'twicedaily':
				return 26 * HOUR_IN_SECONDS;
			case 'daily':
				return 50 * HOUR_IN_SECONDS;
			case 'weekly':
				return 9 * DAY_IN_SECONDS;
		}

		// Manual only: the owner decides when, so a fortnight is the most that can be
		// called recent without the site having changed out from under the backup.
		return 14 * DAY_IN_SECONDS;
	}

	/**
	 * @param array $facts count: packages on disk, last: timestamp of the newest or 0,
	 *                     frequency: schedule, offsite: whether the newest has a copy
	 *                     elsewhere, now: the current time.
	 * @return string One of the class constants.
	 */
	public static function assess( array $facts ) {
		if ( (int) $facts['count'] < 1 || (int) $facts['last'] < 1 ) {
			return self::NONE;
		}

		if ( (int) $facts['now'] - (int) $facts['last'] > self::max_age( (string) $facts['frequency'] ) ) {
			return self::STALE;
		}

		if ( empty( $facts['offsite'] ) ) {
			return self::LOCAL;
		}

		return self::OK;
	}

	/**
	 * The pill in the header.
	 *
	 * @param string $state One of the class constants.
	 * @return array{label:string,tone:string} Words, and ok or warn.
	 */
	public static function pill( $state ) {
		if ( self::OK === $state ) {
			return array(
				'label' => __( 'Protected', 'sitecarry' ),
				'tone'  => 'ok',
			);
		}

		return array(
			'label' => self::NONE === $state ? __( 'Not protected yet', 'sitecarry' ) : __( 'Needs attention', 'sitecarry' ),
			'tone'  => 'warn',
		);
	}
}
