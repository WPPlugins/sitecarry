<?php
/**
 * Drives a job through its steps, one budgeted tick at a time.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The runner is deliberately transport-agnostic: Phase 1 calls tick() from an AJAX
 * poll loop, and scheduled backups will call the very same method from cron.
 */
final class Runner {

	/**
	 * Ordered step names mapped to their implementing classes.
	 *
	 * @return array<string,string>
	 */
	public static function steps() {
		$steps = array(
			'scan'     => Steps\Step_Scan::class,
			'database' => Steps\Step_Database::class,
			'files'    => Steps\Step_Files::class,
			'finalize' => Steps\Step_Finalize::class,
		);

		/**
		 * Filters the step machine, so add-ons can insert steps such as `upload`.
		 *
		 * @param array<string,string> $steps Step name => class name.
		 */
		return (array) apply_filters( 'sitecarry_steps', $steps );
	}

	/**
	 * Runs one budgeted tick and persists the result.
	 *
	 * @param Job         $job    Job to advance.
	 * @param Budget|null $budget Optional budget; defaults to the environment's.
	 * @return array Progress payload for the UI.
	 */
	public function tick( Job $job, Budget $budget = null ) {
		$budget = $budget ? $budget : Budget::from_environment();
		$steps  = self::steps();
		$id     = $job->id();

		// Keeps the run lock fresh while this tick works, so a lock that has gone
		// quiet really does belong to a request that died.
		$budget->set_pulse(
			static function () use ( $id ) {
				Background::touch_lock( $id );
			}
		);

		if ( 'running' !== $job->get( 'status' ) ) {
			return $this->progress( $job );
		}

		try {
			while ( ! $budget->expired() ) {
				// Checked between steps as well as at the start: a stop asked for
				// during a long tick should take effect at the next boundary, not
				// after another twenty seconds of work nobody wants.
				if ( Job::cancel_requested( $job->id() ) ) {
					return $this->stop( $job );
				}

				$name = $job->step();

				if ( ! isset( $steps[ $name ] ) ) {
					// The step machine is rebuilt from live settings each tick, so a
					// step can vanish mid-job — most easily by switching the storage
					// destination to 'none' while an upload is in flight. Breaking here
					// left the job 'running' with a fresh heartbeat, and Background kept
					// kicking it: an infinite no-op loopback the watchdog never reaped.
					// Failing it is honest — the package on disk is already sealed and
					// usable; only the vanished step (the upload) did not happen.
					$job->finish( 'error', __( 'The backup could not finish because a required step is no longer available. This usually means a setting — most often the storage destination — was changed while the backup was running. Start a new backup.', 'sitecarry' ) );
					break;
				}

				$step = new $steps[ $name ]();

				if ( ! $step->run( $job, $budget ) ) {
					continue;
				}

				$names = array_keys( $steps );
				$next  = array_search( $name, $names, true );
				$next  = ( false !== $next && isset( $names[ $next + 1 ] ) ) ? $names[ $next + 1 ] : null;

				if ( null === $next ) {
					$job->set( 'step', 'done' );
					$job->finish( 'done' );
					break;
				}

				$job->set( 'step', $next );
			}
		} catch ( \Throwable $e ) {
			$job->finish( 'error', $e->getMessage() );
		}

		// Asked for while this tick was working. Saving now would write the job
		// straight back into existence after the stop had already cleared it.
		if ( Job::cancel_requested( $job->id() ) ) {
			return $this->stop( $job );
		}

		// The watchdog uses this to tell a working job from a dead one.
		$job->set( 'heartbeat', time() );
		$job->save();

		return $this->progress( $job );
	}

	/**
	 * Abandons a job that has been asked to stop, and clears away what it built.
	 *
	 * A half-written package is worse than none: it looks like a backup.
	 *
	 * @param Job $job Job being abandoned.
	 * @return array Progress payload describing the stop.
	 */
	private function stop( Job $job ) {
		$id = $job->id();

		// Pass the live job: an upload session opened during this very tick is only
		// in this in-memory copy, and delete_job() below is about to erase the disk
		// state, so a reload would find no session to abort.
		Job::abandon( $id, $job );
		Paths::delete_job( $id );

		return array(
			'id'         => $id,
			'status'     => 'cancelled',
			'step'       => 'cancelled',
			'label'      => __( 'Stopped', 'sitecarry' ),
			'background' => false,
			'stalled'    => false,
			'percent'    => 0,
			'files'      => 0,
			'bytes'      => 0,
			'message'    => __( 'The backup was stopped, and the partial package has been removed.', 'sitecarry' ),
			'result'     => array(),
		);
	}

	/**
	 * Builds the payload the progress UI polls for.
	 *
	 * Public because the admin polls it directly for background jobs, where the
	 * browser must report progress without doing any of the work.
	 *
	 * @param Job $job Job to describe.
	 * @return array
	 */
	public function progress( Job $job ) {
		$steps  = self::steps();
		$name   = $job->step();
		$names  = array_keys( $steps );
		$done   = 'done' === $name;
		$index  = $done ? count( $names ) : (int) array_search( $name, $names, true );
		$within = 0;
		$label  = __( 'Finished', 'sitecarry' );

		if ( ! $done && isset( $steps[ $name ] ) ) {
			$step   = new $steps[ $name ]();
			$label  = $step->label();
			$within = $step->percent( $job );
		}

		$total = count( $names );
		$scan  = (array) $job->get( 'scan', array() );

		// Optional, so a step contributed through the `sitecarry_steps` filter does
		// not have to know this exists. Adding it to the interface would break every
		// one of them for the sake of a progress line.
		$detail = isset( $step ) && method_exists( $step, 'detail' ) ? (string) $step->detail( $job ) : '';

		$heartbeat = (int) $job->get( 'heartbeat', 0 );

		return array(
			'id'         => $job->id(),
			'status'     => $job->get( 'status' ),
			'step'       => $name,
			'label'      => $label,
			'background' => (bool) $job->get( 'background' ),
			// The watching browser uses this to notice that the background chain is
			// not actually running and start driving the job itself. A loopback that
			// answers a test request is not proof that it delivers a real one.
			'stalled'    => (bool) $job->get( 'background' )
				&& 'running' === $job->get( 'status' )
				&& $heartbeat > 0
				&& ( time() - $heartbeat ) > Background::BROWSER_TAKEOVER,
			'percent' => $total > 0 ? (int) min( 100, round( ( ( $index * 100 ) + $within ) / $total ) ) : 0,
			'detail'  => $detail,
			'files'   => isset( $scan['files'] ) ? (int) $scan['files'] : 0,
			'bytes'   => isset( $scan['bytes'] ) ? (int) $scan['bytes'] : 0,
			'message' => (string) $job->get( 'message', '' ),
			'result'  => (array) $job->get( 'result', array() ),
		);
	}
}
