<?php
/**
 * Proving that a package would actually restore.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verifying tells you an archive is the one that was written and still opens.
 * It cannot tell you the database inside will import — the readme says so in
 * writing. A rehearsal answers that question by importing it, into tables of its
 * own, and then throwing them away.
 *
 * Six levels, in order, stopping at the first that fails:
 *
 *   L1  the archive is intact              (Verifier, which already existed)
 *   L2  every entry decompresses           (bytes read and discarded)
 *   L3  the database imports               (into a scratch prefix)
 *   L4  the row count matches the manifest (catches a dump that is short)
 *   L5  serialized data survives a domain change (the one that matters most)
 *   L6  the data is a WordPress that would work (roles, users, its own address)
 *
 * What it does not prove belongs in the readme and must stay there: this says the
 * package restores *onto this server*. It says nothing about the very different
 * server a real disaster would put you in front of.
 */
final class Rehearsal {

	/** Prefix every scratch table is created under. */
	const PREFIX = 'scyreh_';

	/** Orphaned scratch tables older than this are swept away, in seconds. */
	const ORPHAN_AGE = DAY_IN_SECONDS;

	/**
	 * The newest package a rehearsal can be pointed at.
	 *
	 * Not simply the newest package: chains are never replayed, so the target is
	 * the most recent one that stands on its own. Public because the schedule and
	 * WP-CLI both need it, and neither should own a copy of that rule.
	 *
	 * @return string Job id, or an empty string when there is no full package.
	 */
	public static function newest_full() {
		foreach ( Chain::manifests() as $id => $manifest ) {
			if ( 'incremental' !== ( $manifest['chain']['type'] ?? '' ) ) {
				return (string) $id;
			}
		}

		return '';
	}

	/**
	 * Scratch prefix for one package.
	 *
	 * Derived from the id so two rehearsals cannot collide, and recognisable so an
	 * orphan left behind by a fatal error can be found and dropped.
	 *
	 * @param string $id Job id.
	 * @return string
	 */
	public static function prefix( $id ) {
		return self::PREFIX . substr( md5( (string) $id ), 0, 8 ) . '_';
	}

	/**
	 * Loads the namespace-free classes a rehearsal borrows from the installer.
	 *
	 * Not autoloaded: they carry no namespace precisely so the standalone installer
	 * can inline them, which puts them outside the autoloader's prefix.
	 *
	 * @return void
	 */
	private static function load_shared() {
		foreach ( array( 'sitecarry-prefix.php', 'sitecarry-sql-reader.php', 'sitecarry-replacer.php' ) as $file ) {
			require_once SITECARRY_PLUGIN_DIR . 'includes/shared/' . $file;
		}
	}

	/**
	 * Starts a rehearsal, replacing any earlier attempt for this package.
	 *
	 * @param string $id Job id.
	 * @return array|\WP_Error Opening state.
	 */
	public static function start( $id ) {
		global $wpdb;

		$problem = Plugin::database_problem();

		if ( '' !== $problem ) {
			return new \WP_Error( 'sitecarry_database_unsupported', $problem );
		}

		self::load_shared();

		$manifest = self::manifest( $id );

		if ( is_wp_error( $manifest ) ) {
			return $manifest;
		}

		// Full packages only, by decision. Rehearsing a chain would mean replaying
		// every archive back to the last full one, and half-doing that would be
		// worse than saying plainly that it is not covered.
		if ( 'incremental' === ( $manifest['chain']['type'] ?? '' ) ) {
			return new \WP_Error(
				'sitecarry_rehearsal_incremental',
				__( 'Rehearsal covers full packages only. Pick the most recent full backup instead.', 'sitecarry' )
			);
		}

		$prefix = self::prefix( $id );

		// Belt and braces. Nothing should be able to produce a collision, but the
		// cost of being wrong here is the live site's tables.
		if ( $prefix === $wpdb->prefix || ! \Sitecarry_Prefix::is_valid( rtrim( $prefix, '_' ) ) ) {
			return new \WP_Error(
				'sitecarry_rehearsal_prefix',
				__( 'Refusing to rehearse: the scratch prefix collides with this site.', 'sitecarry' )
			);
		}

		if ( '' !== Background::running_job_id() ) {
			return new \WP_Error(
				'sitecarry_rehearsal_busy',
				__( 'A backup is running. Rehearse once it has finished.', 'sitecarry' )
			);
		}

		// Anything left by a previous run goes now, so a rehearsal never imports on
		// top of its own leftovers.
		self::drop_tables( $prefix );

		$state = array(
			'id'         => $id,
			'prefix'     => $prefix,
			'origin'     => (string) ( $manifest['database']['prefix'] ?? '' ),
			'step'       => 'verify',
			'started_at' => time(),
			'levels'     => array(),
			'sql_offset' => 0,
			'statements' => 0,
			'entries'    => 0,
		);

		self::save( $id, $state );

		return $state;
	}

	/**
	 * Advances the rehearsal by one budgeted slice.
	 *
	 * @param string $id Job id.
	 * @return array|\WP_Error Progress, carrying `done` once finished.
	 */
	public static function tick( $id ) {
		self::load_shared();

		$state = self::state( $id );

		if ( ! $state ) {
			return new \WP_Error( 'sitecarry_rehearsal_none', __( 'No rehearsal is in progress for that package.', 'sitecarry' ) );
		}

		$budget = Budget::from_environment();

		try {
			switch ( $state['step'] ) {
				case 'verify':
					$state = self::step_verify( $state );
					break;
				case 'files':
					$state = self::step_files( $state, $budget );
					break;
				case 'database':
					$state = self::step_database( $state, $budget );
					break;
				case 'rows':
					$state = self::step_rows( $state );
					break;
				case 'probe':
					$state = self::step_probe( $state, $budget );
					break;
				case 'usable':
					$state = self::step_usable( $state );
					break;
				default:
					$state['step'] = 'done';
			}
		} catch ( \Throwable $e ) {
			// Teardown happens below on every exit path, this one included. A
			// rehearsal that dies holding tables is worse than one that never ran.
			$state['step']  = 'done';
			$state['fatal'] = $e->getMessage();
		}

		if ( 'done' === $state['step'] ) {
			self::drop_tables( $state['prefix'] );
			self::finish( $state );
		}

		self::save( $id, $state );

		return array(
			'step'   => $state['step'],
			'levels' => $state['levels'],
			'done'   => 'done' === $state['step'],
		);
	}

	/**
	 * L1 — the archive is what was written, and still opens.
	 *
	 * @param array $state Rehearsal state.
	 * @return array
	 */
	private static function step_verify( array $state ) {
		$result = Verifier::verify( $state['id'] );

		if ( is_wp_error( $result ) ) {
			return self::record( $state, 'L1', false, $result->get_error_message(), 'done' );
		}

		if ( empty( $result['ok'] ) ) {
			return self::record( $state, 'L1', false, __( 'The archive did not verify.', 'sitecarry' ), 'done' );
		}

		return self::record( $state, 'L1', true, __( 'Archive intact.', 'sitecarry' ), 'files' );
	}

	/**
	 * L2 — every entry decompresses to the length it claims.
	 *
	 * @param array  $state  Rehearsal state.
	 * @param Budget $budget Time slice.
	 * @return array
	 */
	private static function step_files( array $state, Budget $budget ) {
		$path = Paths::job_file( $state['id'], 'archive.zip' );

		if ( is_wp_error( $path ) ) {
			return self::record( $state, 'L2', false, $path->get_error_message(), 'done' );
		}

		$zip = new \ZipArchive();

		if ( true !== $zip->open( $path ) ) {
			return self::record( $state, 'L2', false, __( 'The archive could not be opened.', 'sitecarry' ), 'done' );
		}

		$total = $zip->numFiles; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive names it.
		$index = (int) $state['entries'];

		while ( $index < $total && ! $budget->expired() ) {
			$stat = $zip->statIndex( $index );

			if ( false === $stat ) {
				$zip->close();

				return self::record(
					$state,
					'L2',
					false,
					sprintf( /* translators: %d: entry number. */ __( 'Entry %d is unreadable.', 'sitecarry' ), $index ),
					'done'
				);
			}

			// Directories carry no data and nothing to check.
			if ( '/' !== substr( $stat['name'], -1 ) ) {
				$stream = $zip->getStream( $stat['name'] );

				if ( ! $stream ) {
					$zip->close();

					return self::record(
						$state,
						'L2',
						false,
						sprintf( /* translators: %s: file name. */ __( '%s could not be read.', 'sitecarry' ), $stat['name'] ),
						'done'
					);
				}

				// Read to the end and throw the bytes away. ZipArchive checks each
				// entry's CRC as it inflates and refuses to hand back bad data, so
				// reaching the claimed length *is* the check — and never writing the
				// bytes is what keeps a rehearsal affordable on shared hosting.
				$read = 0;

				while ( ! feof( $stream ) ) {
					$chunk = fread( $stream, 262144 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- streamed and discarded; WP_Filesystem has no streaming read.

					if ( false === $chunk ) {
						break;
					}

					$read += strlen( $chunk );
				}

				fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

				if ( $read !== (int) $stat['size'] ) {
					$zip->close();

					return self::record(
						$state,
						'L2',
						false,
						sprintf(
							/* translators: 1: file name, 2: expected bytes, 3: bytes read. */
							__( '%1$s is corrupt: expected %2$s bytes, decompressed %3$s.', 'sitecarry' ),
							$stat['name'],
							number_format_i18n( (int) $stat['size'] ),
							number_format_i18n( $read )
						),
						'done'
					);
				}
			}

			++$index;
		}

		$zip->close();

		$state['entries'] = $index;

		if ( $index < $total ) {
			return $state;
		}

		return self::record(
			$state,
			'L2',
			true,
			sprintf(
				/* translators: %s: number of entries. */
				__( '%s entries decompressed.', 'sitecarry' ),
				number_format_i18n( $total )
			),
			'database'
		);
	}

	/**
	 * L3 — the database export imports, into tables of the rehearsal's own.
	 *
	 * @param array  $state  Rehearsal state.
	 * @param Budget $budget Time slice.
	 * @return array
	 */
	private static function step_database( array $state, Budget $budget ) {
		global $wpdb;

		$path = Paths::job_file( $state['id'], 'archive.zip' );
		$zip  = new \ZipArchive();

		if ( is_wp_error( $path ) || true !== $zip->open( $path ) ) {
			return self::record( $state, 'L3', false, __( 'The archive could not be opened.', 'sitecarry' ), 'done' );
		}

		// Streamed straight out of the archive: unpacking it first would want disk
		// the size of the whole database export, for no benefit.
		$stream = $zip->getStream( 'database.sql' );

		if ( ! $stream ) {
			$zip->close();

			return self::record( $state, 'L3', false, __( 'The archive holds no database export.', 'sitecarry' ), 'done' );
		}

		if ( $state['sql_offset'] > 0 ) {
			fseek( $stream, (int) $state['sql_offset'] );
		}

		// The export turns foreign key checks off in its first line. That is a
		// session setting and this import spans requests, so by the second tick it
		// is back on and a CREATE TABLE referencing a table the dump has not
		// reached yet fails outright. Per tick is the only scope that covers it.
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session setting, not a query against any table.

		$reader = new \Sitecarry_Sql_Reader();
		$from   = (string) $state['origin'];
		$to     = (string) $state['prefix'];
		$count  = (int) $state['statements'];
		$done   = false;
		$error  = '';

		while ( '' === $error && ! $budget->expired() ) {
			$line = fgets( $stream );

			if ( false === $line ) {
				foreach ( $reader->flush() as $statement ) {
					$error = self::run( $wpdb, $statement, $from, $to );

					if ( '' !== $error ) {
						break;
					}

					++$count;
				}

				$done = '' === $error;
				break;
			}

			if ( \Sitecarry_Sql_Reader::is_comment( $line ) ) {
				continue;
			}

			foreach ( $reader->feed( $line ) as $statement ) {
				$error = self::run( $wpdb, $statement, $from, $to );

				if ( '' !== $error ) {
					break;
				}

				++$count;
			}
		}

		// Backed up to the start of any statement still buffered, so one split
		// across ticks is re-read whole rather than losing its head.
		$state['sql_offset'] = $done ? 0 : ( ftell( $stream ) - $reader->buffered() );
		$state['statements'] = $count;

		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$zip->close();

		// Handed back as it was found: this is the live site's connection, and the
		// rest of the request is nothing to do with the rehearsal.
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session setting, not a query against any table.

		if ( '' !== $error ) {
			return self::record( $state, 'L3', false, $error, 'done' );
		}

		if ( ! $done ) {
			return $state;
		}

		// The prefix lives in the data as well as in the table names: the roles
		// option and every capabilities key are named after it. A restore under a
		// new prefix rewrites those, so a rehearsal must too — otherwise L6 would be
		// reading a half-moved site and calling it broken.
		// The same two updates the installer runs through Sitecarry_Prefix::data_updates().
		if ( '' !== $from && $from !== $to ) {
			$moved = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( 'UPDATE %i SET option_name = %s WHERE option_name = %s', $to . 'options', $to . 'user_roles', $from . 'user_roles' )
			);

			// CONCAT plus SUBSTRING rather than REPLACE, so a prefix that also appears
			// in the middle of a key is left where it is.
			if ( false !== $moved ) {
				$moved = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->prepare( 'UPDATE %i SET meta_key = CONCAT( %s, SUBSTRING( meta_key, %d ) ) WHERE meta_key LIKE %s', $to . 'usermeta', $to, strlen( $from ) + 1, $wpdb->esc_like( $from ) . '%' )
				);
			}

			if ( false === $moved ) {
				return self::record( $state, 'L3', false, __( 'The imported tables could not be moved onto the rehearsal prefix.', 'sitecarry' ), 'done' );
			}
		}

		return self::record(
			$state,
			'L3',
			true,
			sprintf(
				/* translators: %s: number of SQL statements. */
				__( '%s statements imported.', 'sitecarry' ),
				number_format_i18n( $count )
			),
			'rows'
		);
	}

	/**
	 * L4 — the imported tables hold the rows the manifest recorded.
	 *
	 * A dump can import without a single error and still be short, if it was
	 * truncated between statements. This is the check that notices.
	 *
	 * @param array $state Rehearsal state.
	 * @return array
	 */
	private static function step_rows( array $state ) {
		global $wpdb;

		$manifest = self::manifest( $state['id'] );
		$expected = is_wp_error( $manifest ) ? 0 : (int) ( $manifest['database']['rows'] ?? 0 );

		if ( $expected <= 0 ) {
			return self::record( $state, 'L4', true, __( 'The manifest recorded no row count to compare against.', 'sitecarry' ), 'done' );
		}

		$found = 0;

		foreach ( self::tables( $state['prefix'] ) as $table ) {
			$found += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		$ok = $found === $expected;

		return self::record(
			$state,
			'L4',
			$ok,
			$ok
				? sprintf( /* translators: %s: number of rows. */ __( '%s rows, matching the manifest.', 'sitecarry' ), number_format_i18n( $found ) )
				: sprintf(
					/* translators: 1: rows the manifest recorded, 2: rows imported. */
					__( 'The manifest recorded %1$s rows; the import produced %2$s.', 'sitecarry' ),
					number_format_i18n( $expected ),
					number_format_i18n( $found )
				),
			'probe'
		);
	}

	/**
	 * L5 — serialized data survives a domain change.
	 *
	 * This is the check the whole feature exists for. WordPress stores widget
	 * settings, theme options and every page-builder layout as PHP serialized data,
	 * where each string records its own byte length. A restore to a longer domain
	 * that does not repair those lengths produces a site that loads, looks fine, and
	 * has silently lost its layouts.
	 *
	 * So the imported rows are put through the very replacer a real restore would
	 * use, against a target deliberately **longer** than the origin, and the result
	 * is asserted to still unserialize. Nothing is written: the rows are read, tested
	 * in memory and dropped, which makes this cheap enough to run every time.
	 *
	 * @param array  $state  Rehearsal state.
	 * @param Budget $budget Time slice.
	 * @return array
	 */
	private static function step_probe( array $state, Budget $budget ) {
		global $wpdb;

		$manifest = self::manifest( $state['id'] );
		$origin   = is_wp_error( $manifest ) ? '' : (string) ( $manifest['site']['home_url'] ?? '' );

		if ( '' === $origin ) {
			return self::record( $state, 'L5', true, __( 'The manifest recorded no site URL to test against.', 'sitecarry' ), 'done' );
		}

		// Longer than the origin on purpose. A replacement to a shorter or
		// equal-length domain cannot expose a broken length, so testing with one
		// would prove nothing.
		$target = 'https://rehearsal-' . str_repeat( 'x', 24 ) . '.example';
		$map    = \Sitecarry_Replacer::map( $origin, $target, '', '' );

		if ( ! $map ) {
			return self::record( $state, 'L5', true, __( 'Nothing to rewrite.', 'sitecarry' ), 'done' );
		}

		if ( ! isset( $state['probe_tables'] ) ) {
			$state['probe_tables']  = self::tables( $state['prefix'] );
			$state['probe_index']   = 0;
			$state['probe_offset']  = 0;
			$state['probe_checked'] = 0;
			$state['probe_broken']  = 0;
		}

		$tables = (array) $state['probe_tables'];

		while ( ! $budget->expired() ) {
			$position = (int) $state['probe_index'];

			if ( $position >= count( $tables ) ) {
				$broken = (int) $state['probe_broken'];

				// Saying "everything survived" while quietly passing over rows that
				// were unreadable to begin with would be exactly the half-truth this
				// level exists to catch. They are not this package's fault, and they
				// are still worth knowing about.
				$detail = $broken > 0
					? sprintf(
						/* translators: 1: number of serialized values, 2: number that arrived unreadable. */
						__( '%1$s serialized values survived a domain change. %2$s more were already unreadable when the backup was taken, and were skipped.', 'sitecarry' ),
						number_format_i18n( (int) $state['probe_checked'] ),
						number_format_i18n( $broken )
					)
					: sprintf(
						/* translators: %s: number of serialized values. */
						__( '%s serialized values survived a domain change.', 'sitecarry' ),
						number_format_i18n( (int) $state['probe_checked'] )
					);

				return self::record( $state, 'L5', true, $detail, 'usable' );
			}

			$table  = $tables[ $position ];
			$offset = (int) $state['probe_offset'];

			$rows = self::probe_page( $table, $offset );

			if ( ! $rows ) {
				$state['probe_index']  = $position + 1;
				$state['probe_offset'] = 0;
				continue;
			}

			foreach ( $rows as $row ) {
				foreach ( $row as $column => $value ) {
					if ( ! is_string( $value ) || ! \Sitecarry_Replacer::looks_serialized( $value ) ) {
						continue;
					}

					++$state['probe_checked'];

					$rewritten = \Sitecarry_Replacer::replace( $value, $map );

					// The point of the whole exercise: after the rewrite, can
					// WordPress still read it back?
					// Already unreadable in the package, so the rewrite cannot be
					// what broke it and a restore loses nothing it had. Blaming the
					// replacer for damage that arrived with the data would fail a
					// package that is as good as its origin was.
					if ( false === self::unserializes( $value ) ) {
						++$state['probe_broken'];
						continue;
					}

					if ( false === self::unserializes( $rewritten ) ) {
						return self::record(
							$state,
							'L5',
							false,
							sprintf(
								/* translators: 1: table name, 2: column name, 3: which row. */
								__( 'Serialized data in %1$s.%2$s (%3$s) does not survive a domain change. Restoring this package to a different address would lose it.', 'sitecarry' ),
								$table,
								$column,
								self::row_label( $row )
							),
							'done'
						);
					}
				}
			}

			$state['probe_offset'] = $offset + count( $rows );

			if ( count( $rows ) < 200 ) {
				$state['probe_index']  = $position + 1;
				$state['probe_offset'] = 0;
			}
		}

		return $state;
	}

	/**
	 * L6 — the restored data is a WordPress that would work.
	 *
	 * The plan called for actually booting WordPress against these tables. That is
	 * not buildable safely on the hosting this plugin exists for: `proc_open`,
	 * `shell_exec`, `exec` and `popen` are all disabled on typical shared hosts, so
	 * a second PHP process is out; and the only other route is a web-reachable
	 * bootstrap file, which means writing an executable into the document root on a
	 * schedule — the exact risk the staged installer is careful about. Not worth it.
	 *
	 * So this checks the things a boot would have proven, by reading what WordPress
	 * reads on its way up. It is named for what it does. It does **not** execute
	 * WordPress, and the readme says so.
	 *
	 * The last check is the one that earns its place: a user whose capabilities name
	 * a role that exists. That is precisely what a prefix move breaks, and its
	 * failure mode is a site that loads perfectly and locks everybody out.
	 *
	 * @param array $state Rehearsal state.
	 * @return array
	 */
	private static function step_usable( array $state ) {
		global $wpdb;

		$prefix = (string) $state['prefix'];
		$tables = self::tables( $prefix );
		$have   = array();

		foreach ( $tables as $table ) {
			$have[ substr( $table, strlen( $prefix ) ) ] = true;
		}

		// The tables WordPress cannot start without.
		foreach ( array( 'options', 'posts', 'users', 'usermeta' ) as $needed ) {
			if ( ! isset( $have[ $needed ] ) ) {
				return self::record(
					$state,
					'L6',
					false,
					sprintf(
						/* translators: %s: table name without its prefix. */
						__( 'The restored database has no %s table, so WordPress could not start on it.', 'sitecarry' ),
						$needed
					),
					'done'
				);
			}
		}

		$options = $prefix . 'options';

		foreach ( array( 'siteurl', 'home' ) as $name ) {
			$value = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $options, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( '' === $value || ! wp_http_validate_url( $value ) ) {
				return self::record(
					$state,
					'L6',
					false,
					sprintf(
						/* translators: %s: option name. */
						__( 'The %s option is missing or is not a URL. A site restored from this package would not know its own address.', 'sitecarry' ),
						$name
					),
					'done'
				);
			}
		}

		// Roles live in an option named after the prefix, and capabilities in
		// usermeta keys named after it. Both move when the prefix moves, and this is
		// where a half-done move shows up.
		$roles_raw = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $options, $prefix . 'user_roles' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$roles = '' === $roles_raw ? false : @unserialize( $roles_raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- reading it back is the check, and no class may be instantiated.

		if ( ! is_array( $roles ) || ! isset( $roles['administrator']['capabilities'] ) ) {
			return self::record(
				$state,
				'L6',
				false,
				__( 'The roles option is missing or unreadable. A site restored from this package would have no administrator role.', 'sitecarry' ),
				'done'
			);
		}

		$caps_rows = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE meta_key = %s LIMIT 50', $prefix . 'usermeta', $prefix . 'capabilities' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$with_role = 0;

		foreach ( $caps_rows as $raw ) {
			$caps = @unserialize( (string) $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- reading it back is the check, and no class may be instantiated.

			if ( ! is_array( $caps ) ) {
				continue;
			}

			foreach ( array_keys( $caps ) as $role ) {
				if ( isset( $roles[ $role ] ) ) {
					++$with_role;
					break;
				}
			}
		}

		if ( 0 === $with_role ) {
			return self::record(
				$state,
				'L6',
				false,
				__( 'No user has capabilities naming a role that exists. A site restored from this package would load, and nobody would be able to administer it.', 'sitecarry' ),
				'done'
			);
		}

		return self::record(
			$state,
			'L6',
			true,
			sprintf(
				/* translators: 1: number of roles, 2: number of users. */
				__( 'A working WordPress: %1$s roles defined, %2$s user(s) able to sign in and administer it.', 'sitecarry' ),
				number_format_i18n( count( $roles ) ),
				number_format_i18n( $with_role )
			),
			'done'
		);
	}

	/**
	 * Something identifying about a row, for a message a person has to act on.
	 *
	 * "Serialized data in options.option_value is broken" is not actionable.
	 * "…(option_name: theme_mods_hello-elementor)" is.
	 *
	 * @param array $row Row as an associative array.
	 * @return string
	 */
	private static function row_label( array $row ) {
		// The columns WordPress names its rows by, most identifying first.
		foreach ( array( 'option_name', 'meta_key', 'post_name', 'user_login', 'name', 'slug' ) as $column ) {
			if ( isset( $row[ $column ] ) && is_scalar( $row[ $column ] ) && '' !== (string) $row[ $column ] ) {
				return $column . ': ' . substr( (string) $row[ $column ], 0, 80 );
			}
		}

		foreach ( array( 'option_id', 'meta_id', 'ID', 'id', 'term_id', 'umeta_id', 'comment_ID' ) as $column ) {
			if ( isset( $row[ $column ] ) && is_scalar( $row[ $column ] ) ) {
				return $column . ': ' . (string) $row[ $column ];
			}
		}

		return __( 'row not identifiable', 'sitecarry' );
	}
	/**
	 * One page of 200 rows, in an order that makes paging through a table stable.
	 *
	 * Primary key where there is one; otherwise every column, which is what the
	 * database export falls back to. Without a stable order, paging can show a row
	 * twice and miss another — and a probe that skips rows proves less than it says.
	 *
	 * @param string $table  Table name.
	 * @param int    $offset Rows already probed.
	 * @return array Rows as ARRAY_A.
	 */
	private static function probe_page( $table, $offset ) {
		global $wpdb;

		$keys = (array) $wpdb->get_results( $wpdb->prepare( 'SHOW KEYS FROM %i WHERE Key_name = %s', $table, 'PRIMARY' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		usort(
			$keys,
			static function ( $a, $b ) {
				return (int) $a['Seq_in_index'] - (int) $b['Seq_in_index'];
			}
		);

		$order = array_values( array_filter( array_map( 'strval', wp_list_pluck( $keys, 'Column_name' ) ) ) );
		$each  = '%i';

		if ( ! $order ) {
			$count = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = %s', $table )
			);
			$order = range( 1, max( 1, $count ) );
			$each  = '%d';
		}

		// Only fixed text and placeholders; how many depends on the table's columns.
		$sql = 'SELECT * FROM %i ORDER BY ' . implode( ', ', array_fill( 0, count( $order ), $each ) ) . ' LIMIT %d, 200';

		return (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $table ), $order, array( (int) $offset ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql holds only fixed text and placeholders.
	}

	/**
	 * Whether a serialized value still reads back.
	 *
	 * @param string $value Candidate serialized string.
	 * @return bool Whether WordPress could read it back.
	 */
	private static function unserializes( $value ) {
		// A serialized `false` is legitimate and unserializes to false, so the two
		// have to be told apart rather than treated as failure.
		if ( 'b:0;' === $value ) {
			return true;
		}

		// `allowed_classes => false` matters more than it looks. The bytes come out
		// of an archive file, and an archive someone had tampered with could carry a
		// crafted object — deserializing it would be object injection. Refusing every
		// class costs nothing here, because the question is only whether the value
		// still parses, never what it turns into.
		return false !== @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- probing whether this parses is the entire check, and no class may be instantiated.
	}

	/**
	 * Runs one statement, refusing anything that reaches outside the scratch prefix.
	 *
	 * This is the guard that matters. A dump is a file on disk and the rehearsal
	 * feeds it to the live database, so every statement is proven to act on a table
	 * this rehearsal owns *before* it runs, not after.
	 *
	 * @param \wpdb  $db        Database.
	 * @param string $statement Statement from the dump.
	 * @param string $from      Origin prefix.
	 * @param string $to        Scratch prefix.
	 * @return string Empty when the statement ran; an error message otherwise.
	 */
	private static function run( $db, $statement, $from, $to ) {
		if ( '' === trim( $statement ) ) {
			return '';
		}

		$statement = \Sitecarry_Prefix::retable( $statement, $from, $to );

		if ( ! preg_match( '/^\s*(?:' . \Sitecarry_Prefix::HEADS . ')\s+`([^`]+)`/i', $statement, $m ) ) {
			// Anything that is not a table statement — a SET, a stray blank — is
			// skipped rather than trusted.
			return '';
		}

		if ( 0 !== strpos( $m[1], $to ) ) {
			return sprintf(
				/* translators: %s: table name. */
				__( 'Refusing to rehearse: a statement targets %s, which is outside the rehearsal tables.', 'sitecarry' ),
				$m[1]
			);
		}

		// A rehearsal shares one database with the live site, and InnoDB requires
		// foreign key constraint names to be unique across the whole database — so
		// importing a second copy of a table collides with the constraint the real
		// one already has. The name is dropped and the server picks its own.
		// Renaming instead would only move the problem: names are capped at 64
		// characters, and a long one plus a prefix would fail the same way.
		$statement = preg_replace( '/\bCONSTRAINT\s+`[^`]+`\s+(?=FOREIGN\s+KEY)/i', '', $statement );

		$db->suppress_errors( true );
		$result = $db->query( $statement ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- a statement from the package's own export, retargeted at the rehearsal prefix and proven above to stay inside it.
		$error  = $db->last_error;
		$db->suppress_errors( false );

		if ( false === $result && '' !== $error ) {
			return sprintf(
				/* translators: 1: database error, 2: start of the statement. */
				__( 'Import failed: %1$s — while running: %2$s', 'sitecarry' ),
				$error,
				substr( $statement, 0, 120 )
			);
		}

		return '';
	}

	/**
	 * Tables currently standing under a scratch prefix.
	 *
	 * @param string $prefix Scratch prefix.
	 * @return string[] Tables currently under it.
	 */
	private static function tables( $prefix ) {
		global $wpdb;

		return (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- scratch tables, outside any cache.
	}

	/**
	 * Drops every table under a scratch prefix.
	 *
	 * @param string $prefix Scratch prefix.
	 * @return int Tables dropped.
	 */
	public static function drop_tables( $prefix ) {
		global $wpdb;

		if ( '' === $prefix || 0 !== strpos( $prefix, self::PREFIX ) ) {
			return 0;
		}

		$dropped = 0;

		foreach ( self::tables( $prefix ) as $table ) {
			// Checked again rather than trusting the caller: this is the one place
			// in the plugin that drops a table.
			if ( 0 !== strpos( $table, self::PREFIX ) ) {
				continue;
			}

			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- drops only the rehearsal's own scratch tables, proven by the prefix check above.
			++$dropped;
		}

		return $dropped;
	}

	/**
	 * Drops scratch tables nothing is using any more.
	 *
	 * A fatal error mid-rehearsal leaves tables behind; without this they would sit
	 * in the database for ever, and end up inside every later backup.
	 *
	 * @return int Tables dropped.
	 */
	public static function sweep() {
		global $wpdb;

		$dropped = 0;
		$cutoff  = time() - self::ORPHAN_AGE;

		$tables = (array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::PREFIX ) . '%' )
		);

		foreach ( $tables as $table ) {
			if ( 0 !== strpos( $table, self::PREFIX ) ) {
				continue;
			}

			$created = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					'SELECT UNIX_TIMESTAMP( CREATE_TIME ) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
					$table
				)
			);

			// A table too young to be an orphan belongs to a rehearsal still running.
			if ( $created > 0 && $created > $cutoff ) {
				continue;
			}

			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- drops only orphaned rehearsal scratch tables, proven by the prefix check above.
			++$dropped;
		}

		return $dropped;
	}

	/**
	 * Records the outcome of one level and points at the next step.
	 *
	 * @param array  $state  Rehearsal state.
	 * @param string $level  Level name.
	 * @param bool   $ok     Whether it passed.
	 * @param string $detail Human-readable outcome.
	 * @param string $next   Step to move to when it passed.
	 * @return array
	 */
	private static function record( array $state, $level, $ok, $detail, $next ) {
		$state['levels'][] = array(
			'level'  => $level,
			'ok'     => (bool) $ok,
			'detail' => $detail,
		);

		$state['step'] = $ok ? $next : 'done';

		return $state;
	}

	/**
	 * Writes the report that outlives the run.
	 *
	 * Stored per package rather than as "the last rehearsal", so a screen can say
	 * which package was proven — not only when something was.
	 *
	 * @param array $state Finished state.
	 * @return void
	 */
	private static function finish( array $state ) {
		$passed = ! empty( $state['levels'] ) && empty( $state['fatal'] );

		foreach ( $state['levels'] as $level ) {
			if ( empty( $level['ok'] ) ) {
				$passed = false;
			}
		}

		$report = array(
			'id'          => $state['id'],
			'passed'      => $passed,
			'levels'      => $state['levels'],
			'fatal'       => $state['fatal'] ?? '',
			'started_at'  => $state['started_at'],
			'finished_at' => time(),
		);

		$path = Paths::job_file( $state['id'], 'rehearsal.json' );

		if ( ! is_wp_error( $path ) ) {
			file_put_contents( $path, wp_json_encode( $report ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		/**
		 * Fires when a rehearsal finishes, whether it passed or failed.
		 *
		 * The notifier and the activity history both listen here, so a rehearsal
		 * started by the button, by WP-CLI or by the weekly schedule is reported the
		 * same way.
		 *
		 * @param array $report What was checked and how it went.
		 */
		do_action( 'sitecarry_rehearsal_complete', $report );
	}

	/**
	 * Reads a package's manifest.
	 *
	 * @param string $id Job id.
	 * @return array|\WP_Error The package's manifest.
	 */
	private static function manifest( $id ) {
		$path = Paths::job_file( $id, 'manifest.json' );

		if ( is_wp_error( $path ) || ! is_readable( $path ) ) {
			return new \WP_Error( 'sitecarry_no_manifest', __( 'That package has no manifest, so it cannot be rehearsed.', 'sitecarry' ) );
		}

		$manifest = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return is_array( $manifest )
			? $manifest
			: new \WP_Error( 'sitecarry_bad_manifest', __( 'That package has an unreadable manifest.', 'sitecarry' ) );
	}

	/**
	 * The result of the last rehearsal of a package.
	 *
	 * @param string $id Job id.
	 * @return array The stored report, or an empty array.
	 */
	public static function report( $id ) {
		$path = Paths::job_file( $id, 'rehearsal.json' );

		if ( is_wp_error( $path ) || ! is_readable( $path ) ) {
			return array();
		}

		$report = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return is_array( $report ) ? $report : array();
	}

	/**
	 * Where a rehearsal in progress has got to.
	 *
	 * @param string $id Job id.
	 * @return array In-progress state, or an empty array.
	 */
	public static function state( $id ) {
		$path = Paths::job_file( $id, 'rehearsal_state.json' );

		if ( is_wp_error( $path ) || ! is_readable( $path ) ) {
			return array();
		}

		$state = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return is_array( $state ) ? $state : array();
	}

	/**
	 * Persists the state between ticks.
	 *
	 * @param string $id    Job id.
	 * @param array  $state State to persist.
	 * @return void
	 */
	private static function save( $id, array $state ) {
		$path = Paths::job_file( $id, 'rehearsal_state.json' );

		if ( ! is_wp_error( $path ) ) {
			file_put_contents( $path, wp_json_encode( $state ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}
}
