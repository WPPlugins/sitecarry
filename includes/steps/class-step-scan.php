<?php
/**
 * Walks the site and writes the list of files to archive.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry\Steps;

use Dotance\Sitecarry\Budget;
use Dotance\Sitecarry\Chain;
use Dotance\Sitecarry\Job;
use Dotance\Sitecarry\Paths;
use Dotance\Sitecarry\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Exception messages here are not output. One reaches a screen only after being
 * escaped at the point of display — `wp_die( esc_html( … ) )` in PHP, and
 * `element.textContent` in admin.js, which cannot render markup at all. Escaping
 * at the throw site as well would double-escape those, and would put HTML entities
 * into log files, WP-CLI output and failure emails.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * The walk is an explicit directory queue rather than a RecursiveIteratorIterator,
 * because an iterator cannot be paused and resumed across separate HTTP requests —
 * which is the entire problem this plugin has to solve.
 */
final class Step_Scan implements Step_Interface {

	/** Entries per inner loop before the budget is re-checked. */
	const CHECK_EVERY = 200;

	/**
	 * Directory prefixes never worth archiving. A trailing `*` matches any suffix.
	 *
	 * Most of these are other backup plugins: including them is what turns a 400MB
	 * site into a 40GB package that then fails to build at all. The ones that can be
	 * left in on purpose live in Settings::DEFAULT_EXCLUDES instead, where the person
	 * can see and remove them.
	 */
	const EXCLUDE_PATHS = array(
		// wp-config.php holds this site's authentication keys and salts, and its
		// database password. Those are secrets that must never leave the server, and
		// a package can be uploaded to storage that is not ours — so they are never
		// archived. A restore writes the file itself: onto an existing install it
		// updates the one already there, and into an empty folder it generates a new
		// one with fresh keys.
		'wp-config.php',
		'wp-content/cache',
		'wp-content/upgrade',
		'wp-content/uploads/cache',
		'wp-content/et-cache',
		'wp-content/wpvivid*',
		'wp-content/uploads/wp-clone',
		'wp-snapshots',
	);

	/**
	 * Basenames excluded wherever they appear.
	 */
	const EXCLUDE_NAMES = array(
		'node_modules',
		'.git',
		'.svn',
		'.hg',
		'.DS_Store',
		'.sass-cache',
		'debug.log',
		'error_log',
		'.wp-cli',
	);

	/**
	 * Whether a file is too big to put in a package. Pure.
	 *
	 * @param int $size  Bytes.
	 * @param int $limit Limit in megabytes; 0 or less means no limit.
	 * @return bool
	 */
	public static function too_large( $size, $limit ) {
		return (int) $limit > 0 && (int) $size > (int) $limit * 1048576;
	}

	/**
	 * Decides whether a path is excluded. Pure, so it is directly unit-testable.
	 *
	 * @param string   $relative Path relative to the site root, forward slashes.
	 * @param string[] $paths    Path prefixes, optionally ending in `*`.
	 * @param string[] $names    Excluded basenames.
	 * @return bool
	 */
	public static function is_excluded( $relative, array $paths, array $names ) {
		// Every segment is tested, not just the basename: the walk normally rejects
		// `node_modules` as a directory before descending, but a path handed in from
		// a filter or a resumed queue must be judged correctly on its own.
		foreach ( explode( '/', $relative ) as $segment ) {
			if ( in_array( $segment, $names, true ) ) {
				return true;
			}
		}

		foreach ( $paths as $prefix ) {
			if ( '' === $prefix ) {
				continue;
			}

			if ( '*' === substr( $prefix, -1 ) ) {
				if ( 0 === strpos( $relative, substr( $prefix, 0, -1 ) ) ) {
					return true;
				}
			} elseif ( $relative === $prefix || 0 === strpos( $relative, $prefix . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * One saved path, back in raw bytes. Pure, so it is testable.
	 *
	 * @param string $value   Saved value.
	 * @param bool   $encoded Whether the state says it was encoded.
	 * @return string
	 */
	public static function unpack_path( $value, $encoded ) {
		return $encoded ? rawurldecode( $value ) : $value;
	}

	/**
	 * A saved list of paths, back in raw bytes.
	 *
	 * @param string[] $values  Saved values.
	 * @param bool     $encoded Whether the state says they were encoded.
	 * @return string[]
	 */
	public static function unpack_paths( array $values, $encoded ) {
		return $encoded ? array_map( 'rawurldecode', $values ) : $values;
	}

	/**
	 * Builds the exclusion lists for a job, including Sitecarry's own storage.
	 *
	 * Public and static: the finalize step uses the same rules to keep paths that
	 * are merely excluded now out of an increment's deletions list.
	 *
	 * @param Job $job Job being run.
	 * @return array{0:string[],1:string[]}
	 */
	public static function exclusions( Job $job ) {
		$paths = self::EXCLUDE_PATHS;
		$names = self::EXCLUDE_NAMES;

		// Never archive our own packages into a package.
		$root    = Paths::site_root();
		$storage = Paths::storage_dir();

		if ( 0 === strpos( $storage, $root ) ) {
			$paths[] = rtrim( substr( $storage, strlen( $root ) ), '/' );
		}

		foreach ( (array) $job->option( 'exclude', array() ) as $custom ) {
			$custom = trim( str_replace( '\\', '/', (string) $custom ), '/' );

			if ( '' !== $custom ) {
				$paths[] = $custom;
			}
		}

		/**
		 * Filters the scan exclusions, used by add-ons for selective backups.
		 *
		 * @param string[] $paths Path prefixes.
		 * @param Job      $job   Job being run.
		 */
		$paths = (array) apply_filters( 'sitecarry_scan_exclusions', $paths, $job );

		return array( $paths, $names );
	}

	/**
	 * Loads the index this package is measured against.
	 *
	 * @param Job $job Job being run.
	 * @return array<string,string>|null Null for a full backup, or when the parent
	 *                                   index is unusable — both mean archive
	 *                                   everything.
	 */
	private function parent_index( Job $job ) {
		$chain = (array) $job->get( 'chain', array() );

		if ( empty( $chain['parent'] ) || 'incremental' !== ( isset( $chain['type'] ) ? $chain['type'] : '' ) ) {
			return null;
		}

		$index = Paths::job_file( $chain['parent'], 'files.txt' );

		return is_wp_error( $index ) ? null : Chain::load_index( $index );
	}

	/**
	 * {@inheritDoc}
	 */
	public function run( Job $job, Budget $budget ) {
		$scan = (array) $job->get( 'scan', array() );
		$path = Paths::job_file( $job->id(), 'files.txt' );

		// Job::skip() writes straight to job state, so this local copy must not carry
		// a stale skip list back over it when the two are merged at the end.
		unset( $scan['skipped'] );

		$scan['files']         = isset( $scan['files'] ) ? (int) $scan['files'] : 0;
		$scan['bytes']         = isset( $scan['bytes'] ) ? (int) $scan['bytes'] : 0;
		$scan['changed']       = isset( $scan['changed'] ) ? (int) $scan['changed'] : 0;
		$scan['changed_bytes'] = isset( $scan['changed_bytes'] ) ? (int) $scan['changed_bytes'] : 0;
		$scan['dirs']          = isset( $scan['dirs'] ) ? (int) $scan['dirs'] : 0;
		$scan['txt_bytes']     = isset( $scan['txt_bytes'] ) ? (int) $scan['txt_bytes'] : 0;

		if ( is_wp_error( $path ) ) {
			throw new \RuntimeException( $path->get_error_message() );
		}

		// files.txt is append-only. A tick killed after writing index lines but before
		// its state was saved leaves lines past the last checkpoint; without discarding
		// them the resume re-scans the same directories and appends them again, so each
		// file lands in the archive twice and the parent index for the next incremental
		// is corrupt. Truncate back to the recorded length first.
		if ( file_exists( $path ) && (int) filesize( $path ) > $scan['txt_bytes'] ) {
			$truncate = fopen( $path, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

			if ( false !== $truncate ) {
				ftruncate( $truncate, (int) $scan['txt_bytes'] );
				fclose( $truncate ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}

		$handle = fopen( $path, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			throw new \RuntimeException( __( 'Could not write the file list.', 'sitecarry' ) );
		}

		$written = (int) $scan['txt_bytes'];

		list( $exclude_paths, $exclude_names ) = self::exclusions( $job );

		$max_file = (int) $job->option( 'max_file_mb', Settings::MAX_FILE_MB );

		// Reloaded each tick rather than carried in job state: it can be tens of
		// megabytes, and the state file is written on every save.
		$previous = $this->parent_index( $job );

		$root    = Paths::site_root();
		$queue   = isset( $scan['dir_queue'] ) ? self::unpack_paths( (array) $scan['dir_queue'], ! empty( $scan['enc'] ) ) : array( '' );
		$current = isset( $scan['current'] ) && is_array( $scan['current'] )
			? array(
				'rel'   => self::unpack_path( (string) $scan['current']['rel'], ! empty( $scan['enc'] ) ),
				'after' => self::unpack_path( (string) $scan['current']['after'], ! empty( $scan['enc'] ) ),
			)
			: null;

		while ( ! $budget->expired() ) {
			if ( null === $current ) {
				if ( ! $queue ) {
					break;
				}

				$current = array(
					'rel'   => (string) array_shift( $queue ),
					// The last entry name finished in this directory. Resuming by name
					// rather than by a numeric index means a file created or deleted
					// between ticks cannot shift the cursor and make the scan skip or
					// double a sibling.
					'after' => '',
				);
			}

			$relative = $current['rel'];
			$entries  = @scandir( $root . $relative, SCANDIR_SORT_NONE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( false === $entries ) {
				$job->skip( 'unreadable-dir', $relative );
				$current = null;
				continue;
			}

			// Sorted here with a fixed byte comparison, not by scandir's locale-
			// dependent order, so the name cursor below compares the same way the
			// list is iterated regardless of the server's locale.
			sort( $entries, SORT_STRING );

			$count = count( $entries );
			$after = (string) $current['after'];
			$done  = true;

			for ( $index = 0; $index < $count; $index++ ) {
				// Re-checking every entry would cost more than the work itself.
				if ( 0 === $index % self::CHECK_EVERY && $budget->expired() ) {
					$done = false;
					break;
				}

				$entry = $entries[ $index ];

				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}

				// Already handled before the last save: skip up to and including the
				// cursor. New entries sorting at or before it were passed in an earlier
				// tick; ones after it are picked up now.
				if ( '' !== $after && strcmp( $entry, $after ) <= 0 ) {
					continue;
				}

				// The entry is fully dealt with within this iteration (no break below),
				// so advance the cursor now and every branch inherits it.
				$after = $entry;

				$child = '' === $relative ? $entry : $relative . '/' . $entry;
				$full  = $root . $child;

				// Symlinks are recorded but never followed: they can point outside the
				// site or loop back into it, and either one breaks the archive.
				if ( is_link( $full ) ) {
					$job->skip( 'symlink', $child );
					continue;
				}

				if ( self::is_excluded( $child, $exclude_paths, $exclude_names ) ) {
					continue;
				}

				if ( is_dir( $full ) ) {
					$queue[] = $child;
					continue;
				}

				$size = @filesize( $full ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

				if ( false === $size || ! is_readable( $full ) ) {
					$job->skip( 'unreadable-file', $child );
					continue;
				}

				// Too big to write in one request: leaving it out and saying so beats a
				// backup that stalls on it for ever.
				if ( self::too_large( $size, $max_file ) ) {
					$job->skip( 'too-large', $child, $size );
					continue;
				}

				// The index is tab-separated, so a path containing a tab or newline
				// would corrupt it. Such names are vanishingly rare and not worth
				// risking the index over.
				if ( false !== strpbrk( $child, "\t\n\r" ) ) {
					$job->skip( 'unsupported-name', $child );
					continue;
				}

				$mtime   = (int) @filemtime( $full ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$changed = null === $previous || ! isset( $previous[ $child ] ) || $previous[ $child ] !== $size . ':' . $mtime;

				$line = Chain::index_line( $child, $size, $mtime, $changed );

				fwrite( $handle, $line ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				$written += strlen( $line );

				$scan['files'] = (int) $scan['files'] + 1;
				$scan['bytes'] = (int) $scan['bytes'] + $size;

				if ( $changed ) {
					$scan['changed'] = (int) $scan['changed'] + 1;
					$scan['changed_bytes'] = (int) $scan['changed_bytes'] + $size;
				}
			}

			if ( $done ) {
				$current      = null;
				$scan['dirs'] = (int) $scan['dirs'] + 1;
			} else {
				// Resume mid-directory from the last entry name finished.
				$current['after'] = $after;
				break;
			}
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		// The queue and the cursor hold real directory and file names, and a name
		// does not have to be valid UTF-8 — but the state file is JSON, and
		// wp_json_encode() quietly alters invalid UTF-8 instead of failing. Encoded
		// here and decoded on the next tick, so what resumes is what was saved.
		$scan['dir_queue'] = array_map( 'rawurlencode', array_values( $queue ) );
		$scan['current']   = null === $current
			? null
			: array(
				'rel'   => rawurlencode( (string) $current['rel'] ),
				'after' => rawurlencode( (string) $current['after'] ),
			);
		$scan['enc']       = 1;
		$scan['txt_bytes'] = $written;

		$existing = (array) $job->get( 'scan', array() );
		$job->set( 'scan', array_merge( $existing, $scan ) );

		return null === $current && ! $queue;
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Scanning files', 'sitecarry' );
	}

	/**
	 * A scan cannot know its own total until it has finished, so this is the share
	 * of directories dealt with out of those seen so far.
	 *
	 * The previous version subtracted the queue length from 100, which meant the
	 * number went *down* as more folders were discovered — a site with a deep tree
	 * would sit at 20% looking broken while working perfectly well.
	 *
	 * {@inheritDoc}
	 */
	public function percent( Job $job ) {
		$scan = (array) $job->get( 'scan', array() );

		return self::scan_percent(
			isset( $scan['dirs'] ) ? (int) $scan['dirs'] : 0,
			isset( $scan['dir_queue'] ) ? count( (array) $scan['dir_queue'] ) : 0
		);
	}

	/**
	 * Share of the folders seen so far that have been dealt with. Pure.
	 *
	 * @param int $done   Directories finished.
	 * @param int $queued Directories still waiting.
	 * @return int 0-99.
	 */
	public static function scan_percent( $done, $queued ) {
		$seen = (int) $done + (int) $queued;

		return $seen > 0 ? (int) min( 99, round( ( (int) $done / $seen ) * 100 ) ) : 0;
	}
}
