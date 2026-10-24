<?php
/**
 * Time and memory guard for resumable work.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A budget is checked *between* units of work, never inside one. Once it expires
 * the caller must persist its state and return, so the next request can resume.
 */
final class Budget {

	/** Hard ceiling on a single tick, so the browser always gets progress back. */
	const MAX_SECONDS = 20.0;

	/** Below this a tick does so little work that the request overhead dominates. */
	const MIN_SECONDS = 8.0;

	/** Fraction of memory_limit we refuse to cross. */
	const MEMORY_FRACTION = 0.75;

	/**
	 * Wall-clock moment this budget expires.
	 *
	 * @var float
	 */
	private $deadline;

	/**
	 * Bytes of memory usage at which the budget expires early. 0 disables the check.
	 *
	 * @var int
	 */
	private $memory_ceiling;

	/** Seconds between two calls of the pulse. */
	const PULSE_EVERY = 5.0;

	/**
	 * Called now and then while the budget is being checked.
	 *
	 * @var callable|null
	 */
	private $pulse = null;

	/**
	 * When the pulse was last called.
	 *
	 * @var float
	 */
	private $pulsed = 0.0;

	/**
	 * Sets what is called every few seconds while work is going on.
	 *
	 * @param callable $pulse Called with no arguments.
	 */
	public function set_pulse( callable $pulse ) {
		$this->pulse  = $pulse;
		$this->pulsed = microtime( true );
	}

	/**
	 * @param float $seconds        How long this budget lasts.
	 * @param int   $memory_ceiling Absolute byte ceiling, or 0 for no memory check.
	 */
	public function __construct( $seconds, $memory_ceiling = 0 ) {
		$this->deadline       = microtime( true ) + (float) $seconds;
		$this->memory_ceiling = (int) $memory_ceiling;
	}

	/**
	 * Builds a budget from the current PHP limits.
	 *
	 * The execution limit is never raised: each tick is sized to fit inside it, and
	 * the work resumes in the next request.
	 */
	public static function from_environment() {
		@ignore_user_abort( true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		return new self(
			self::seconds_for( (int) ini_get( 'max_execution_time' ) ),
			self::memory_ceiling_for( self::parse_bytes( (string) ini_get( 'memory_limit' ) ) )
		);
	}

	/**
	 * Picks a safe tick length for a given max_execution_time.
	 *
	 * @param int $max_execution_time Seconds, where 0 means unlimited.
	 * @return float
	 */
	public static function seconds_for( $max_execution_time ) {
		if ( $max_execution_time <= 0 ) {
			return self::MAX_SECONDS;
		}

		$seconds = $max_execution_time * 0.6;

		// Never spend so long that we risk the host killing us mid-write, but also
		// never go under the useful floor unless the limit itself is that tight.
		if ( $seconds < self::MIN_SECONDS ) {
			$seconds = min( self::MIN_SECONDS, $max_execution_time * 0.8 );
		}

		return (float) min( $seconds, self::MAX_SECONDS );
	}

	/**
	 * @param int $memory_limit Bytes, where -1 (or less) means unlimited.
	 * @return int Byte ceiling, or 0 when there is nothing to guard against.
	 */
	public static function memory_ceiling_for( $memory_limit ) {
		return $memory_limit > 0 ? (int) ( $memory_limit * self::MEMORY_FRACTION ) : 0;
	}

	/**
	 * Converts a PHP shorthand size ("128M", "1G", "-1") to bytes.
	 *
	 * @param string $value Raw ini value.
	 * @return int Bytes, or -1 for unlimited.
	 */
	public static function parse_bytes( $value ) {
		$value = trim( $value );

		if ( '' === $value ) {
			return -1;
		}

		$unit   = strtolower( substr( $value, -1 ) );
		$number = (float) $value;

		if ( 'g' === $unit ) {
			$number *= 1024 * 1024 * 1024;
		} elseif ( 'm' === $unit ) {
			$number *= 1024 * 1024;
		} elseif ( 'k' === $unit ) {
			$number *= 1024;
		}

		return (int) $number;
	}

	/**
	 * @return bool True once the caller must stop and save state.
	 */
	public function expired() {
		$now = microtime( true );

		// Asked between every piece of work, so it doubles as the sign of life a
		// running tick gives: without it a lock looks the same whether its tick is
		// busy or was killed.
		if ( null !== $this->pulse && $now - $this->pulsed >= self::PULSE_EVERY ) {
			$this->pulsed = $now;
			call_user_func( $this->pulse );
		}

		if ( $now >= $this->deadline ) {
			return true;
		}

		return $this->memory_ceiling > 0 && memory_get_usage( true ) >= $this->memory_ceiling;
	}

	/**
	 * @return float Seconds left, never negative.
	 */
	public function remaining() {
		return max( 0.0, $this->deadline - microtime( true ) );
	}
}
