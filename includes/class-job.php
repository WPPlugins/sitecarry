<?php
/**
 * One backup job and its persisted state.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * State lives in a JSON file beside the package rather than in the database,
 * because the database is the very thing being dumped: it may be locked, huge, or
 * mid-restore. A flat file also survives a fatal error, so a crashed job can be
 * inspected instead of vanishing.
 */
final class Job {

	/** Most skips recorded per job; past this the list stops naming them. */
	const SKIP_CAP = 500;

	/**
	 * @var string
	 */
	private $id;

	/**
	 * @var array
	 */
	private $state;

	/**
	 * @param string $id    Job id.
	 * @param array  $state Persisted state.
	 */
	private function __construct( $id, array $state ) {
		$this->id    = $id;
		$this->state = $state;
	}

	/**
	 * @param array $options    Job options; see Plugin::default_options().
	 * @param bool  $background Whether the loopback chain drives this job.
	 * @return Job|\WP_Error
	 */
	public static function create( array $options, $background = false ) {
		// Every backup — manual, scheduled or WP-CLI — starts here, so this is the one
		// place that has to refuse a database the package could never be restored into.
		$problem = Plugin::database_problem();

		if ( '' !== $problem ) {
			return new \WP_Error( 'sitecarry_database_unsupported', $problem );
		}

		// The mirror of Rehearsal::start()'s "a backup is running" check. Without
		// it, a backup with "every table" switched on dumps the rehearsal's scratch
		// copy of the database into the package — the site's data twice over.
		if ( Rehearsal::active() ) {
			return new \WP_Error(
				'sitecarry_rehearsing',
				__( 'A rehearsal is running. Back up once it has finished — a few minutes.', 'sitecarry' )
			);
		}

		$dir = Paths::ensure_storage();

		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		$id  = Paths::new_job_id();
		$job = new self(
			$id,
			array(
				'id'         => $id,
				'version'    => SITECARRY_VERSION,
				'created_at' => gmdate( 'c' ),
				'status'     => 'running',
				'step'       => 'scan',
				'message'    => '',
				'options'    => $options,
				// Authorises the unauthenticated loopback request that advances this
				// job. It never leaves the protected storage folder.
				'token'      => bin2hex( random_bytes( 16 ) ),
				// Decided once, up front: whether this is a full package or an
				// increment on the last one, and which chain it joins.
				'chain'      => Chain::plan(),
				'background' => (bool) $background,
				'heartbeat'  => time(),
				'restarts'   => 0,
				'scan'       => array(
					'dir_queue' => array( '' ),
					'files'     => 0,
					'bytes'     => 0,
					'skipped'   => array(),
				),
				'db'         => array(
					'tables'      => null,
					'table_index' => 0,
					'row_offset'  => 0,
					'rows'        => 0,
				),
				'files'      => array(
					'offset' => 0,
					'added'  => 0,
				),
				'result'     => array(),
			)
		);

		$saved = $job->save();

		return is_wp_error( $saved ) ? $saved : $job;
	}

	/**
	 * @param string $id Job id.
	 * @return Job|\WP_Error
	 */
	public static function load( $id ) {
		$path = Paths::job_file( $id, 'state.json' );

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		if ( ! is_readable( $path ) ) {
			return new \WP_Error( 'sitecarry_no_job', __( 'That backup job no longer exists.', 'sitecarry' ) );
		}

		$state = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( ! is_array( $state ) ) {
			return new \WP_Error( 'sitecarry_bad_state', __( 'The backup job state file is unreadable.', 'sitecarry' ) );
		}

		return new self( $id, $state );
	}

	/**
	 * Writes state to disk atomically, so a mid-write crash cannot corrupt it.
	 *
	 * @return true|\WP_Error
	 */
	public function save() {
		$path = Paths::job_file( $this->id, 'state.json' );

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		// A finished job stays finished. Something holding an older copy of this job
		// — a request that was killed and restarted, a second driver that began
		// before the job ended — would otherwise write it back into existence as a
		// half-done backup, next to the finished package it had already produced.
		if ( 'running' === ( isset( $this->state['status'] ) ? $this->state['status'] : '' ) ) {
			$stored = self::stored_status( $path );

			if ( 'done' === $stored || 'error' === $stored ) {
				return true;
			}
		}

		$temp    = $path . '.tmp';
		$written = file_put_contents( $temp, wp_json_encode( $this->state ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		if ( false === $written || ! rename( $temp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- The atomic rename is the point: a half-written job file must never be readable.
			return new \WP_Error( 'sitecarry_state_write', __( 'Could not write the backup job state file.', 'sitecarry' ) );
		}

		return true;
	}

	/**
	 * Reads just the status out of a state file on disk.
	 *
	 * @param string $path State file.
	 * @return string Status, or an empty string when there is nothing to read.
	 */
	private static function stored_status( $path ) {
		if ( ! is_readable( $path ) ) {
			return '';
		}

		$state = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return isset( $state['status'] ) ? (string) $state['status'] : '';
	}

	/**
	 * @return string
	 */
	public function id() {
		return $this->id;
	}

	/**
	 * @return array
	 */
	public function state() {
		return $this->state;
	}

	/**
	 * Reads a dot-free top-level section of state.
	 *
	 * @param string $key     Section key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public function get( $key, $default = null ) {
		return array_key_exists( $key, $this->state ) ? $this->state[ $key ] : $default;
	}

	/**
	 * @param string $key   Section key.
	 * @param mixed  $value New value.
	 */
	public function set( $key, $value ) {
		$this->state[ $key ] = $value;
	}

	/**
	 * @param string $key Option key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public function option( $key, $default = null ) {
		$options = isset( $this->state['options'] ) ? (array) $this->state['options'] : array();

		return array_key_exists( $key, $options ) ? $options[ $key ] : $default;
	}

	/**
	 * Moves a job to a terminal state, once.
	 *
	 * The single place a job ends, so anything that cares — notifications today,
	 * anything else later — hears about it no matter which code path finished the
	 * job: the runner completing, the runner catching a fatal, or the watchdog
	 * giving up on a job that kept dying.
	 *
	 * @param string $status  Either 'done' or 'error'.
	 * @param string $message Why, for a failure.
	 */
	public function finish( $status, $message = '' ) {
		if ( $this->get( 'status' ) === $status ) {
			return;
		}

		$this->set( 'status', $status );
		$this->set( 'finished_at', time() );

		if ( '' !== $message ) {
			$this->set( 'message', $message );
		}

		/**
		 * Fires once, when a backup finishes or fails.
		 *
		 * Written as two literal calls rather than one with a conditional hook name:
		 * static analysis — WordPress.org's Plugin Check included — cannot see that a
		 * computed name is prefixed, and neither can anyone grepping for the hook.
		 *
		 * @param Job $job The finished job.
		 */
		if ( 'done' === $status ) {
			do_action( 'sitecarry_job_done', $this );
		} else {
			do_action( 'sitecarry_job_failed', $this );
		}
	}

	/**
	 * @return string Current step name.
	 */
	public function step() {
		return (string) $this->get( 'step', 'scan' );
	}

	/**
	 * Records a non-fatal problem (a vanished file, an unreadable directory) so the
	 * finished package can report exactly what it did not contain.
	 *
	 * @param string $reason What happened.
	 * @param string $path   Which path it happened to.
	 * @param int    $bytes  Size of the file, when that is part of the reason.
	 */
	public function skip( $reason, $path, $bytes = 0 ) {
		$scan = (array) $this->get( 'scan', array() );

		if ( ! isset( $scan['skipped'] ) || ! is_array( $scan['skipped'] ) ) {
			$scan['skipped'] = array();
		}

		// Cap the list: a broken permissions setup could otherwise log a million lines.
		if ( count( $scan['skipped'] ) < self::SKIP_CAP ) {
			$scan['skipped'][] = array(
				'reason' => $reason,
				'path'   => $path,
			);

			if ( $bytes > 0 ) {
				$scan['skipped'][ count( $scan['skipped'] ) - 1 ]['bytes'] = (int) $bytes;
			}
		}

		$this->set( 'scan', $scan );
	}

	/**
	 * Deletes every file belonging to this job.
	 */
	public function delete() {
		Paths::delete_job( $this->id );
	}

	/**
	 * Whether someone has asked for this job to stop.
	 *
	 * A file rather than a flag in the state, because the request that wants to
	 * stop the job and the request currently running it are different processes
	 * with different copies of that state — and the running one would otherwise
	 * write its copy back over the top and carry on.
	 *
	 * @param string $id Job id.
	 * @return bool
	 */
	public static function cancel_requested( $id ) {
		$marker = Paths::job_file( $id, 'cancel' );

		return ! is_wp_error( $marker ) && file_exists( $marker );
	}

	/**
	 * Asks a job to stop, and clears it away if nothing is working on it.
	 *
	 * @param string $id Job id.
	 * @return string 'stopped' when it is already gone, 'stopping' when a request
	 *                is mid-tick and will notice shortly.
	 */
	public static function cancel( $id ) {
		$marker = Paths::job_file( $id, 'cancel' );

		if ( is_wp_error( $marker ) ) {
			return 'stopped';
		}

		file_put_contents( $marker, (string) time() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		// The lock answers the only question that matters: is anything actually
		// working on this job? If nothing is — the case when a backup has hung —
		// clearing up here is safe. If something is, it owns the files, and it will
		// see the marker and tidy up itself.
		if ( ! Background::acquire( $id ) ) {
			return 'stopping';
		}

		self::abandon( $id );
		Background::release( $id );
		Paths::delete_job( $id );

		return 'stopped';
	}

	/**
	 * Lets anything holding remote state for this job let go of it.
	 *
	 * @param string   $id  Job id.
	 * @param Job|null $job The live in-memory job, when the caller has one. An
	 *                      upload session opened during the current tick lives only
	 *                      here — the disk copy is a tick behind — so passing it is
	 *                      what lets the abort actually reach an in-flight upload
	 *                      instead of reading an empty session and billing forever.
	 */
	public static function abandon( $id, $job = null ) {
		if ( null === $job ) {
			$loaded = self::load( $id );
			$job    = is_wp_error( $loaded ) ? null : $loaded;
		}

		/**
		 * Fires when a job is abandoned partway. Remote storage uses this to cancel
		 * an upload in progress, which would otherwise sit there being charged for.
		 *
		 * @param string   $id  Job id.
		 * @param Job|null $job The job, if its state is available.
		 */
		do_action( 'sitecarry_cancel_job', $id, $job );
	}
}
