<?php
/**
 * The standing checks: storage that stopped working, a backup that is late,
 * leftovers on disk, and room for the next package.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

use Dotance\Sitecarry\Storage\Storage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A backup fails loudly. These are the ways it goes wrong quietly: a Google
 * sign-in that was revoked, a schedule that stopped running, a disk that fills
 * up. Each one is said once, on the screen and by message, and then nothing
 * more is said until it has been put right and gone wrong again.
 */
final class Health {

	/** Option: the storage problem in force, if any. */
	const PROBLEM = 'sitecarry_storage_problem';

	/** Option: creation time of the newest package when a late alert went out. */
	const LATE = 'sitecarry_late_alerted';

	/** Option: what the last clean-up removed. */
	const CLEANED = 'sitecarry_last_cleanup';

	/** Transient: the hourly checks ran recently. */
	const THROTTLE = 'sitecarry_health_ran';

	/** A backup is not started if it would leave less than this free. */
	const MIN_FREE = 1073741824;

	/**
	 * Above this, "free space" is a shared server's whole disk, not the plan's.
	 *
	 * PHP can only ask the disk, and on shared hosting the disk is many terabytes
	 * shared by every account on the server (Hostinger: 7 TB, 3 TB free) while the
	 * plan allows 100 GB or so. A number that size says nothing about this site.
	 */
	const SHARED_DISK = 214748364800;

	/** A stopped backup's files are cleared once it is this old. */
	const LEFTOVER_AGE = DAY_IN_SECONDS;

	/** Problem kinds. */
	const AUTH     = 'auth';
	const MISMATCH = 'mismatch';

	/**
	 * Registers the hourly checks on the five-minute watchdog.
	 */
	public static function init() {
		add_action( Background::WATCHDOG, array( __CLASS__, 'watch' ) );
	}

	/* ===============================================================
	 * Storage
	 * ============================================================ */

	/**
	 * @return array|null kind, label, message, at — or null when storage is fine.
	 */
	public static function storage_problem() {
		$problem = get_option( self::PROBLEM, null );

		return is_array( $problem ) && ! empty( $problem['kind'] ) ? $problem : null;
	}

	/**
	 * Records that storage stopped working, and says so once.
	 *
	 * @param string $kind    self::AUTH or self::MISMATCH.
	 * @param string $label   Destination name, e.g. "Google Drive".
	 * @param string $message What the destination said.
	 * @param string $id      Package involved, if any.
	 * @return void
	 */
	public static function storage_failed( $kind, $label, $message, $id = '' ) {
		$before = self::storage_problem();

		update_option(
			self::PROBLEM,
			array(
				'kind'    => (string) $kind,
				'label'   => (string) $label,
				'message' => (string) $message,
				'id'      => (string) $id,
				'at'      => time(),
			),
			false
		);

		// Already reported and not yet fixed: one message is enough.
		if ( $before && $before['kind'] === $kind ) {
			return;
		}

		History::record( 'storage', (string) $id, false, self::storage_headline( $kind, $label ) );

		$facts = array( array( __( 'Site', 'sitecarry' ), home_url() ) );

		if ( '' !== (string) $id ) {
			$facts[] = array( __( 'Package', 'sitecarry' ), (string) $id );
		}

		$paras = self::AUTH === $kind
			? array(
				__( 'New backups stay on this server until you connect again. Nothing at the destination was deleted.', 'sitecarry' ),
				__( 'Usually the access was removed in the account, its password changed, or the keys were deleted.', 'sitecarry' ),
			)
			: array( __( 'The copy at the destination is not the same size or checksum as the backup here, so it was not counted as an off-site copy. The backup here is fine. Send it again from its menu.', 'sitecarry' ) );

		Notifier::alert(
			'notify_storage',
			sprintf(
				/* translators: 1: destination name, 2: site name. */
				__( '[Storage problem] %1$s — %2$s', 'sitecarry' ),
				$label,
				(string) get_bloginfo( 'name' )
			),
			array(
				'tone'    => 'bad',
				'badge'   => __( 'Storage problem', 'sitecarry' ),
				'heading' => self::storage_headline( $kind, $label ),
				'error'   => (string) $message,
				'paras'   => $paras,
				'facts'   => $facts,
				'cta'     => array(
					self::AUTH === $kind ? __( 'Open the Storage settings', 'sitecarry' ) : __( 'Open Backups', 'sitecarry' ),
					admin_url( self::AUTH === $kind ? 'admin.php?page=sitecarry-storage' : 'admin.php?page=sitecarry' ),
				),
			),
			self::storage_headline( $kind, $label ) . "\n\n" . $message . "\n\n" . implode( "\n", $paras )
		);
	}

	/**
	 * Clears a storage problem once storage works again.
	 *
	 * @return void
	 */
	public static function storage_ok() {
		$before = self::storage_problem();

		if ( ! $before ) {
			return;
		}

		delete_option( self::PROBLEM );

		History::record( 'storage', '', true, sprintf( /* translators: %s: destination name. */ __( '%s works again.', 'sitecarry' ), (string) $before['label'] ) );
	}

	/**
	 * One line on what went wrong with storage.
	 *
	 * @param string $kind  Problem kind.
	 * @param string $label Destination name.
	 * @return string
	 */
	public static function storage_headline( $kind, $label ) {
		if ( self::MISMATCH === $kind ) {
			/* translators: %s: destination name. */
			return sprintf( __( 'The copy on %s does not match the backup.', 'sitecarry' ), $label );
		}

		/* translators: %s: destination name. */
		return sprintf( __( '%s stopped accepting Sitecarry.', 'sitecarry' ), $label );
	}

	/* ===============================================================
	 * The hourly round
	 * ============================================================ */

	/**
	 * Runs at most once an hour, riding the five-minute watchdog.
	 *
	 * @return void
	 */
	public static function watch() {
		if ( get_transient( self::THROTTLE ) ) {
			return;
		}

		set_transient( self::THROTTLE, 1, HOUR_IN_SECONDS );

		self::check_late( time() );
		self::cleanup( time() );
	}

	/**
	 * Whether the newest backup is overdue on a schedule. Pure, so it is testable.
	 *
	 * Manual-only sites are never "late": nobody promised a backup.
	 *
	 * @param string $frequency Schedule.
	 * @param int    $last      Creation time of the newest package, 0 when none.
	 * @param int    $now       Current time.
	 * @return bool
	 */
	public static function is_late( $frequency, $last, $now ) {
		if ( 'off' === (string) $frequency || (int) $last < 1 ) {
			return false;
		}

		return (int) $now - (int) $last > Protection::max_age( (string) $frequency );
	}

	/**
	 * Sends the late alert once per lateness.
	 *
	 * @param int $now Current time.
	 * @return bool Whether an alert went out.
	 */
	public static function check_late( $now ) {
		$frequency = (string) Settings::get( 'frequency' );
		$packages  = Chain::manifests();
		$newest    = $packages ? reset( $packages ) : array();
		$last      = isset( $newest['created_at'] ) ? (int) strtotime( (string) $newest['created_at'] ) : 0;

		if ( ! self::is_late( $frequency, $last, $now ) ) {
			// On time (again): the next lateness is news.
			delete_option( self::LATE );

			return false;
		}

		if ( (int) get_option( self::LATE, 0 ) === $last ) {
			return false;
		}

		update_option( self::LATE, $last, false );

		$ago = human_time_diff( $last, $now );

		/* translators: %s: how long ago, e.g. "2 days". */
		History::record( 'late', '', false, sprintf( __( 'No backup for %s.', 'sitecarry' ), $ago ) );

		$where = ! empty( $newest['remote']['key'] )
			/* translators: %s: destination name. */
			? sprintf( __( 'on %s', 'sitecarry' ), Storage::label_for( (string) ( $newest['remote']['provider'] ?? '' ), isset( $newest['remote']['endpoint'] ) ? (string) $newest['remote']['endpoint'] : null ) )
			: __( 'on this server only', 'sitecarry' );

		$reason = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON
			? __( 'WordPress\'s own scheduler is switched off on this site (DISABLE_WP_CRON), so scheduled backups depend on a server cron job. Check that it still runs.', 'sitecarry' )
			: __( 'WordPress runs scheduled tasks when the site has visitors. A quiet site, or a host setting that blocks them, stops scheduled backups.', 'sitecarry' );

		/* translators: %s: how long ago, e.g. "2 days". */
		$heading = sprintf( __( 'No backup has finished for %s.', 'sitecarry' ), $ago );

		return Notifier::alert(
			'notify_late',
			sprintf(
				/* translators: 1: site name, 2: how long ago. */
				__( '[Backup late] %1$s — no backup for %2$s', 'sitecarry' ),
				(string) get_bloginfo( 'name' ),
				$ago
			),
			array(
				'tone'     => 'bad',
				'badge'    => __( 'Backup late', 'sitecarry' ),
				'heading'  => $heading,
				'paras'    => array(
					$reason,
					__( 'You get this once. The next message comes only after a backup works again and is then late again.', 'sitecarry' ),
				),
				'facts'    => array(
					array( __( 'Last good backup', 'sitecarry' ), wp_date( 'D j M, H:i', $last ) . ' · ' . $where ),
					array( __( 'Schedule', 'sitecarry' ), $frequency ),
					array( __( 'Site', 'sitecarry' ), home_url() ),
				),
				'packages' => Notifier::recent_packages(),
			),
			$heading . "\n\n" . $reason
		);
	}

	/* ===============================================================
	 * Disk
	 * ============================================================ */

	/**
	 * Jobs that stopped without making a package and are old enough to clear.
	 * Pure, so it is testable.
	 *
	 * @param array $jobs Job id => status ('running', 'failed', 'cancelled', 'done' …).
	 * @param array $made Ids that have a finished package.
	 * @param int   $now  Current time.
	 * @return string[]
	 */
	public static function leftovers( array $jobs, array $made, $now ) {
		$out = array();

		foreach ( $jobs as $id => $status ) {
			if ( in_array( $id, $made, true ) || ! in_array( (string) $status, array( 'failed', 'cancelled' ), true ) ) {
				continue;
			}

			// Ids start with the UTC time they were made: 20261025_124703_…
			$made_at = \DateTimeImmutable::createFromFormat( 'Ymd_His', substr( (string) $id, 0, 15 ), new \DateTimeZone( 'UTC' ) );

			if ( $made_at && (int) $now - $made_at->getTimestamp() >= self::LEFTOVER_AGE ) {
				$out[] = (string) $id;
			}
		}

		return $out;
	}

	/**
	 * Deletes what stopped backups left behind.
	 *
	 * @param int $now Current time.
	 * @return array{files:int,bytes:int}
	 */
	public static function cleanup( $now ) {
		$made = Paths::list_job_ids();
		$jobs = array();

		foreach ( Paths::list_running_job_ids() as $id ) {
			if ( in_array( $id, $made, true ) ) {
				continue;
			}

			$job = Job::load( $id );

			$jobs[ $id ] = is_wp_error( $job ) ? '' : (string) $job->get( 'status' );
		}

		$freed = array(
			'files' => 0,
			'bytes' => 0,
		);

		foreach ( self::leftovers( $jobs, $made, $now ) as $id ) {
			foreach ( Paths::SUFFIXES as $suffix ) {
				$path = Paths::job_file( $id, $suffix );

				if ( ! is_wp_error( $path ) && file_exists( $path ) ) {
					$freed['bytes'] += (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					++$freed['files'];
				}
			}

			Paths::delete_job( $id );
		}

		if ( $freed['files'] > 0 ) {
			update_option( self::CLEANED, array_merge( $freed, array( 'at' => (int) $now ) ), false );

			History::record(
				'cleaned',
				'',
				true,
				sprintf(
					/* translators: 1: number of files, 2: size freed. */
					_n( '%1$d leftover file from a stopped backup · %2$s freed', '%1$d leftover files from stopped backups · %2$s freed', $freed['files'], 'sitecarry' ),
					$freed['files'],
					Plugin::format_bytes( $freed['bytes'] )
				)
			);
		}

		return $freed;
	}

	/**
	 * Bytes the finished packages on this server take.
	 *
	 * @param string[] $ids Package ids.
	 * @return int
	 */
	public static function packages_bytes( array $ids ) {
		$total = 0;

		foreach ( $ids as $id ) {
			$archive = Paths::job_file( $id, 'archive.zip' );

			if ( ! is_wp_error( $archive ) && is_readable( $archive ) ) {
				$total += (int) @filesize( $archive ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}

		return $total;
	}

	/**
	 * What the Space card shows.
	 *
	 * @param array $packages Id => manifest, newest first.
	 * @return array{packages:int,count:int,site:int,free:int|null,limit:int,next:int,cleaned:array|null}
	 */
	public static function space( array $packages ) {
		$newest = $packages ? reset( $packages ) : array();
		$raw    = @disk_free_space( Paths::storage_dir() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- hosts that hide this answer false, shown as unknown.
		$clean  = get_option( self::CLEANED, null );

		return array(
			'packages' => self::packages_bytes( array_keys( $packages ) ),
			'count'    => count( $packages ),
			// The newest package measured the site: its files plus its database.
			'site'     => (int) ( $newest['files']['bytes'] ?? 0 ) + (int) ( $newest['database']['bytes'] ?? 0 ),
			'free'     => self::usable_free( $raw ),
			// True when the host answered with a shared disk's size, so the screen can say why.
			'shared'   => false !== $raw && null === self::usable_free( $raw ),
			'limit'    => (int) Settings::get( 'retain_gb' ) * 1073741824,
			'next'     => self::next_estimate( $newest ),
			'cleaned'  => is_array( $clean ) ? $clean : null,
		);
	}

	/**
	 * How much room the next backup is likely to need: the newest package, plus a
	 * tenth for growth, plus the uncompressed export it writes on the way.
	 *
	 * @param array $newest Newest manifest, or empty.
	 * @return int Bytes, 0 when there is nothing to go on.
	 */
	public static function next_estimate( array $newest ) {
		$archive = (int) ( $newest['archive']['bytes'] ?? 0 );

		if ( $archive < 1 ) {
			return 0;
		}

		return (int) ( $archive * 1.1 ) + (int) ( $newest['database']['bytes'] ?? 0 );
	}

	/**
	 * Free space worth showing, or null when the host hid it or reported a shared
	 * disk. Pure, so it is testable.
	 *
	 * @param int|float|false $raw What disk_free_space() said.
	 * @return int|null
	 */
	public static function usable_free( $raw ) {
		if ( false === $raw || null === $raw || $raw > self::SHARED_DISK ) {
			return null;
		}

		return (int) $raw;
	}

	/**
	 * Whether a backup of the estimated size fits. Pure, so it is testable.
	 *
	 * An unknown free space (a host that hides it) or no estimate never blocks.
	 *
	 * @param int      $estimate Bytes the backup is expected to need.
	 * @param int|null $free     Bytes free, or null when unknown.
	 * @return bool
	 */
	public static function fits( $estimate, $free ) {
		if ( null === $free || (int) $estimate < 1 ) {
			return true;
		}

		return (int) $free - (int) $estimate >= self::MIN_FREE;
	}

	/**
	 * Whether a backup could never fit under the size limit, even with every older
	 * package gone. Pure, so it is testable. No limit, or no estimate, never blocks.
	 *
	 * @param int $estimate Bytes the backup is expected to need.
	 * @param int $limit    Size limit in bytes; 0 is none.
	 * @return bool
	 */
	public static function over_own_limit( $estimate, $limit ) {
		return (int) $limit > 0 && (int) $estimate > (int) $limit;
	}

	/**
	 * Checks there is room before a backup starts, when the guard is on.
	 *
	 * @return string Why the backup must not start, or an empty string.
	 */
	public static function room_problem() {
		if ( ! Settings::get( 'space_guard' ) ) {
			return '';
		}

		$packages = Chain::manifests();
		$newest   = $packages ? reset( $packages ) : array();
		$estimate = self::next_estimate( $newest );
		$free     = self::usable_free( @disk_free_space( Paths::storage_dir() ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unknown never blocks.

		// No real free space to go on (shared hosting): the size limit is all there is.
		if ( null === $free ) {
			$limit = (int) Settings::get( 'retain_gb' ) * 1073741824;

			if ( ! self::over_own_limit( $estimate, $limit ) ) {
				return '';
			}

			return sprintf(
				/* translators: 1: estimated size of the backup, 2: the size limit. */
				__( 'Not started: this backup alone needs about %1$s, more than the %2$s limit set under Settings. This host does not report the space your plan has left, so the limit is what Sitecarry goes by. Raise it, or exclude large folders.', 'sitecarry' ),
				Plugin::format_bytes( $estimate ),
				Plugin::format_bytes( $limit )
			);
		}

		if ( self::fits( $estimate, $free ) ) {
			return '';
		}

		return sprintf(
			/* translators: 1: estimated size of the backup, 2: free space on the server. */
			__( 'Not started: this backup needs about %1$s and the server has %2$s free. Sitecarry keeps at least 1 GB free, because a full disk takes the whole site down. Delete old packages, lower how many are kept under Settings, or turn this check off there.', 'sitecarry' ),
			Plugin::format_bytes( $estimate ),
			Plugin::format_bytes( (int) $free )
		);
	}

	/**
	 * Says that a backup was not started for lack of room: on the screen every time,
	 * by message at most once a day (an hourly schedule would otherwise send 24).
	 *
	 * @param string $why From room_problem().
	 * @return void
	 */
	public static function refused_for_room( $why ) {
		History::record( 'space', '', false, (string) $why );

		if ( get_transient( 'sitecarry_space_alerted' ) ) {
			return;
		}

		set_transient( 'sitecarry_space_alerted', 1, DAY_IN_SECONDS );

		Notifier::alert(
			'space_guard',
			sprintf(
				/* translators: %s: site name. */
				__( '[Backup not started] %s — the server is nearly full', 'sitecarry' ),
				(string) get_bloginfo( 'name' )
			),
			array(
				'tone'     => 'bad',
				'badge'    => __( 'Backup not started', 'sitecarry' ),
				'heading'  => __( 'A backup was not started, because the server is nearly full.', 'sitecarry' ),
				'paras'    => array( (string) $why ),
				'facts'    => array( array( __( 'Site', 'sitecarry' ), home_url() ) ),
				'packages' => Notifier::recent_packages(),
			),
			(string) $why
		);
	}

	/**
	 * Which packages must go so the rest fit under the size limit.
	 * Pure, so it is testable.
	 *
	 * Whole chains go, oldest first, for the same reason the count limit works on
	 * chains: half a chain restores to nothing. The newest chain is never chosen,
	 * even when it alone is over the limit.
	 *
	 * @param array<string,string[]> $chains Chain id => member ids, oldest chain first (Chain::group()).
	 * @param array<string,int>      $sizes  Package id => bytes.
	 * @param int                    $limit  Bytes allowed; 0 means no limit.
	 * @return string[] Ids to delete.
	 */
	public static function over_limit( array $chains, array $sizes, $limit ) {
		$limit = (int) $limit;

		if ( $limit < 1 || count( $chains ) < 2 ) {
			return array();
		}

		$total  = array_sum( array_map( 'intval', $sizes ) );
		$delete = array();
		$older  = array_slice( $chains, 0, count( $chains ) - 1, true );

		foreach ( $older as $members ) {
			if ( $total <= $limit ) {
				break;
			}

			$bytes = 0;

			foreach ( (array) $members as $id ) {
				$bytes += (int) ( $sizes[ $id ] ?? 0 );
			}

			// A chain whose archives are no longer on this server takes no local
			// space, so deleting it frees nothing here — it would only destroy the
			// off-site copy, and this limit is about space on this server.
			if ( $bytes < 1 ) {
				continue;
			}

			foreach ( (array) $members as $id ) {
				$delete[] = (string) $id;
			}

			$total -= $bytes;
		}

		return $delete;
	}
}
