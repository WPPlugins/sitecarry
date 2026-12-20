<?php
/**
 * Backup chains: a full package plus the increments that build on it.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An incremental package is not a backup on its own — it is a diff. Restoring one
 * means replaying its whole chain from the base forward, which changes two things
 * that were previously simple:
 *
 * - **Retention** can no longer delete the oldest package, because the oldest
 *   package is the base every later one depends on. Whole chains go, or nothing.
 * - **Restore** has to consume several archives in order, and apply the deletions
 *   each increment recorded, or files removed from the site come back.
 *
 * Everything in here that can be pure is pure, because getting chain arithmetic
 * wrong destroys backups rather than merely failing loudly.
 */
final class Chain {

	/**
	 * A parent index larger than this is not worth holding in memory to diff
	 * against; such a site takes a full backup instead.
	 */
	const MAX_INDEX_ENTRIES = 300000;

	/**
	 * Whether the next package in a chain has to be a full one.
	 *
	 * Chains are capped so a restore never has to replay an unbounded number of
	 * archives, and so one damaged increment cannot poison months of history.
	 *
	 * @param int $position   How many packages the chain already holds.
	 * @param int $full_every Maximum packages per chain.
	 * @return bool
	 */
	public static function is_full_due( $position, $full_every ) {
		$full_every = max( 1, (int) $full_every );

		return (int) $position < 1 || (int) $position >= $full_every;
	}

	/**
	 * Formats one line of a package's file index.
	 *
	 * The index doubles as the archive work list: it names every file on the site,
	 * and the last column says whether this package actually carries it. Keeping
	 * both in one file means the scan writes once and stays resumable.
	 *
	 * @param string $path    Path relative to the site root.
	 * @param int    $size    Bytes.
	 * @param int    $mtime   Modification time.
	 * @param bool   $changed Whether this package archives the file.
	 * @return string
	 */
	public static function index_line( $path, $size, $mtime, $changed = true ) {
		return $path . "\t" . (int) $size . "\t" . (int) $mtime . "\t" . ( $changed ? '1' : '0' ) . "\n";
	}

	/**
	 * Parses one line of a package's file index.
	 *
	 * @param string $line Raw line.
	 * @return array{0:string,1:int,2:int,3:bool}|null Null when the line is unusable.
	 */
	public static function parse_index_line( $line ) {
		$line = rtrim( $line, "\r\n" );

		if ( '' === $line ) {
			return null;
		}

		$parts = explode( "\t", $line );

		// A line without the metadata columns predates them, or was truncated. Both
		// mean "state unknown", and re-archiving is the safe direction to fail.
		if ( count( $parts ) < 3 ) {
			return array( $parts[0], -1, -1, true );
		}

		return array(
			$parts[0],
			(int) $parts[1],
			(int) $parts[2],
			! isset( $parts[3] ) || '0' !== $parts[3],
		);
	}

	/**
	 * Loads a file index as a lookup of path to its size and modification time.
	 *
	 * @param string $path Index file.
	 * @return array<string,string>|null Null when it cannot or should not be used.
	 */
	public static function load_index( $path ) {
		if ( ! is_readable( $path ) ) {
			return null;
		}

		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			return null;
		}

		$index = array();
		$count = 0;

		while ( false !== ( $line = fgets( $handle ) ) ) {
			$parsed = self::parse_index_line( $line );

			if ( null === $parsed ) {
				continue;
			}

			++$count;

			if ( $count > self::MAX_INDEX_ENTRIES ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

				return null;
			}

			// A size of -1 means the entry predates size tracking, and can never
			// compare equal — so such a file is always re-archived.
			$index[ $parsed[0] ] = $parsed[1] . ':' . $parsed[2];
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $index;
	}

	/**
	 * Works out which files the parent had and this package does not.
	 *
	 * Without this, a file deleted from the site would reappear on restore: the
	 * base archive still contains it and no later archive says otherwise.
	 *
	 * @param string $parent_index Index of the parent package.
	 * @param string $new_index    Index of the package being built.
	 * @return string[] Paths deleted since the parent.
	 */
	public static function deletions( $parent_index, $new_index ) {
		$previous = self::load_index( $parent_index );

		if ( null === $previous || ! is_readable( $new_index ) ) {
			return array();
		}

		$handle = fopen( $new_index, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			return array();
		}

		// Streamed rather than loaded, so only one index is ever in memory at once.
		while ( false !== ( $line = fgets( $handle ) ) ) {
			$parsed = self::parse_index_line( $line );

			if ( null !== $parsed ) {
				unset( $previous[ $parsed[0] ] );
			}
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return array_keys( $previous );
	}

	/**
	 * Takes out of a deletions list everything that is absent for a reason other
	 * than deletion. Pure, so it is testable.
	 *
	 * The raw list is "in the parent index, not in this one" — but a path also
	 * leaves the index when its directory stopped being readable, when the file
	 * grew past the size limit, or when someone added it to the exclusions. Each
	 * of those files is still on the site, and a chain restore that replays the
	 * raw list would delete it.
	 *
	 * @param string[] $deleted       Raw deletions, from deletions().
	 * @param array    $skipped       This backup's skip list: [reason, path] rows.
	 * @param int      $skip_cap      Size at which the skip list stops recording.
	 * @param string[] $exclude_paths Current exclusion prefixes.
	 * @param string[] $exclude_names Current excluded basenames.
	 * @return string[]
	 */
	public static function filter_deletions( array $deleted, array $skipped, $skip_cap, array $exclude_paths, array $exclude_names ) {
		if ( ! $deleted ) {
			return array();
		}

		// A skip list that hit its cap no longer names everything that was left
		// out, so nothing can be subtracted with confidence. An empty deletions
		// list only means deleted files come back on restore; a wrong one deletes
		// files that are alive.
		if ( count( $skipped ) >= (int) $skip_cap ) {
			return array();
		}

		$exact    = array();
		$prefixes = array();

		foreach ( $skipped as $skip ) {
			$reason = (string) ( $skip['reason'] ?? '' );
			$path   = (string) ( $skip['path'] ?? '' );

			if ( '' === $path || 'vanished' === $reason ) {
				// A vanished file really is gone: it belongs on the list.
				continue;
			}

			$exact[ $path ] = true;

			// An unreadable directory took its whole subtree out of the index.
			if ( 'unreadable-dir' === $reason ) {
				$prefixes[] = $path . '/';
			}
		}

		$kept = array();

		foreach ( $deleted as $path ) {
			if ( isset( $exact[ $path ] ) ) {
				continue;
			}

			$under = false;

			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( $path, $prefix ) ) {
					$under = true;
					break;
				}
			}

			if ( $under || \Dotance\Sitecarry\Steps\Step_Scan::is_excluded( $path, $exclude_paths, $exclude_names ) ) {
				continue;
			}

			$kept[] = $path;
		}

		return $kept;
	}

	/**
	 * Groups packages into chains. Pure.
	 *
	 * @param array $manifests Job id => manifest.
	 * @return array<string,string[]> Chain id => member ids, oldest first.
	 */
	public static function group( array $manifests ) {
		$chains = array();

		foreach ( $manifests as $id => $manifest ) {
			// A package with no chain information is its own chain, which is exactly
			// right for the packages built before chains existed.
			$chain = isset( $manifest['chain']['id'] ) && '' !== $manifest['chain']['id']
				? (string) $manifest['chain']['id']
				: (string) $id;

			$chains[ $chain ][] = (string) $id;
		}

		foreach ( $chains as $chain => $ids ) {
			sort( $ids );
			$chains[ $chain ] = $ids;
		}

		// Job ids begin with a timestamp, so sorting them is sorting by age.
		ksort( $chains );

		return $chains;
	}

	/**
	 * Decides which packages retention may delete. Pure.
	 *
	 * Retention counts *chains*, not packages, because deleting half a chain leaves
	 * the rest unrestorable — which would be a backup tool quietly destroying
	 * backups.
	 *
	 * @param array $manifests Job id => manifest.
	 * @param int   $keep      How many chains to keep. 0 keeps everything.
	 * @return string[] Ids safe to delete.
	 */
	public static function expendable( array $manifests, $keep ) {
		$keep = (int) $keep;

		if ( $keep < 1 ) {
			return array();
		}

		$chains = self::group( $manifests );

		if ( count( $chains ) <= $keep ) {
			return array();
		}

		$expendable = array();
		$surplus    = array_slice( array_keys( $chains ), 0, count( $chains ) - $keep );

		foreach ( $surplus as $chain ) {
			foreach ( $chains[ $chain ] as $id ) {
				$expendable[] = $id;
			}
		}

		return $expendable;
	}

	/**
	 * Reads every package manifest in storage.
	 *
	 * @return array Job id => manifest.
	 */
	public static function manifests() {
		$manifests = array();

		foreach ( Paths::list_job_ids() as $id ) {
			$path = Paths::job_file( $id, 'manifest.json' );

			if ( is_wp_error( $path ) || ! is_readable( $path ) ) {
				continue;
			}

			$manifest = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

			if ( is_array( $manifest ) ) {
				$manifests[ $id ] = $manifest;
			}
		}

		return $manifests;
	}

	/**
	 * Chooses what the next backup should be.
	 *
	 * @return array{type:string,parent:string,chain:string,position:int,reason:string}
	 */
	public static function plan() {
		$full = array(
			'type'     => 'full',
			'parent'   => '',
			'chain'    => '',
			'position' => 0,
			'reason'   => '',
		);

		if ( ! Settings::get( 'incremental' ) ) {
			return $full;
		}

		$manifests = self::manifests();

		if ( ! $manifests ) {
			return $full;
		}

		$chains = self::group( $manifests );
		$latest = end( $chains );
		$parent = is_array( $latest ) && $latest ? (string) end( $latest ) : '';

		if ( '' === $parent ) {
			return $full;
		}

		if ( self::is_full_due( count( $latest ), (int) Settings::get( 'full_every' ) ) ) {
			$full['reason'] = __( 'the chain reached its length limit', 'sitecarry' );

			return $full;
		}

		// Without the parent's index there is nothing to compare against, so an
		// increment would silently archive nothing.
		$index = Paths::job_file( $parent, 'files.txt' );

		if ( is_wp_error( $index ) || ! is_readable( $index ) ) {
			$full['reason'] = __( 'the previous package has no file index', 'sitecarry' );

			return $full;
		}

		$chain_id = isset( $manifests[ $parent ]['chain']['id'] ) && '' !== $manifests[ $parent ]['chain']['id']
			? (string) $manifests[ $parent ]['chain']['id']
			: $parent;

		return array(
			'type'     => 'incremental',
			'parent'   => $parent,
			'chain'    => $chain_id,
			'position' => count( $latest ),
			'reason'   => '',
		);
	}

	/**
	 * Lists a chain's packages, oldest first, for a restore to replay.
	 *
	 * @param string $id Any package in the chain.
	 * @return string[] Job ids from the base up to and including $id.
	 */
	public static function members( $id ) {
		$manifests = self::manifests();

		if ( ! isset( $manifests[ $id ] ) ) {
			return array( $id );
		}

		$chain = isset( $manifests[ $id ]['chain']['id'] ) && '' !== $manifests[ $id ]['chain']['id']
			? (string) $manifests[ $id ]['chain']['id']
			: $id;

		$members = array();

		foreach ( self::group( $manifests ) as $chain_id => $ids ) {
			if ( $chain_id !== $chain ) {
				continue;
			}

			foreach ( $ids as $member ) {
				$members[] = $member;

				// Restoring an older package must not replay the increments that
				// came after it.
				if ( $member === $id ) {
					break;
				}
			}
		}

		return $members ? $members : array( $id );
	}
}
