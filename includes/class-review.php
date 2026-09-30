<?php
/**
 * A polite, dismissible request for a review on WordPress.org.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress.org forbids forcing a review, gating a feature behind one, or rewarding
 * one, and a notice that cannot be dismissed counts as hijacking the dashboard. So
 * this asks once, only after the plugin has visibly done its job, only on this
 * plugin's own Backups screen, and lets the answer be "later" or "I already did"
 * without a word of persuasion. Nothing is ever withheld either way.
 */
final class Review {

	const OPTION = 'sitecarry_review';

	/** Where a review is written. */
	const URL = 'https://wordpress.org/support/plugin/sitecarry/reviews/#new-post';

	/** How long the plugin has to have been here before it asks. */
	const WAIT = 7 * DAY_IN_SECONDS;

	/** How long "maybe later" stays quiet. */
	const SNOOZE = 30 * DAY_IN_SECONDS;

	/** Successful backups that show the plugin is being used. */
	const BACKUPS = 3;

	/**
	 * @return array installed: first time seen, snoozed_until, dismissed.
	 */
	public static function state() {
		$state = get_option( self::OPTION, array() );

		return array_merge(
			array(
				'installed'     => 0,
				'snoozed_until' => 0,
				'dismissed'     => false,
			),
			is_array( $state ) ? $state : array()
		);
	}

	/**
	 * Remembers when the plugin was first seen, so "a week" means something.
	 *
	 * @return void
	 */
	public static function touch() {
		$state = self::state();

		if ( $state['installed'] > 0 ) {
			return;
		}

		$state['installed'] = time();

		update_option( self::OPTION, $state, false );
	}

	/**
	 * Whether the request is worth showing now. Pure, so the rules are pinned.
	 *
	 * @param array $state    From state().
	 * @param int   $now      Current time.
	 * @param int   $packages Backups on this site.
	 * @param bool  $proven   Whether a restore rehearsal has passed.
	 * @return bool
	 */
	public static function due( array $state, $now, $packages, $proven ) {
		if ( ! empty( $state['dismissed'] ) || (int) $state['installed'] < 1 ) {
			return false;
		}

		if ( $now < (int) $state['snoozed_until'] ) {
			return false;
		}

		if ( $now - (int) $state['installed'] < self::WAIT ) {
			return false;
		}

		return $packages >= self::BACKUPS || $proven;
	}

	/**
	 * Records an answer.
	 *
	 * @param string $choice 'later' or 'done'.
	 * @return bool Whether the choice was understood.
	 */
	public static function answer( $choice ) {
		$state = self::state();

		if ( 'later' === $choice ) {
			$state['snoozed_until'] = time() + self::SNOOZE;
		} elseif ( 'done' === $choice ) {
			$state['dismissed'] = true;
		} else {
			return false;
		}

		update_option( self::OPTION, $state, false );

		return true;
	}
}
