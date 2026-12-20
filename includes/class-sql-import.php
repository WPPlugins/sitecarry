<?php
/**
 * Replaying a package's database export into tables of a chosen prefix.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The most dangerous code in the plugin, so it exists once.
 *
 * A rehearsal imports into scratch tables to prove a package works; a restore imports
 * into scratch tables and then swaps them into place. Both are the same job: read the
 * export a statement at a time, retarget every table name onto the prefix we were
 * given, refuse anything that lands outside it, and stop when the tick's budget runs
 * out so the next request can resume mid-file.
 */
final class Sql_Import {

	/**
	 * This server's collations, asked once per request.
	 *
	 * @var array<string,bool>|null
	 */
	private static $supported = null;

	/**
	 * Collations changed during the current tick, from => to.
	 *
	 * @var array<string,string>
	 */
	private static $changed = array();

	/**
	 * Statements left out this tick because their table is outside the prefix
	 * this import owns.
	 *
	 * @var int
	 */
	private static $foreign = 0;

	/**
	 * This server's collations as a lookup set; empty when it would not say.
	 *
	 * @return array<string,bool>
	 */
	public static function supported_collations() {
		global $wpdb;

		if ( null === self::$supported ) {
			self::load_shared();

			$wpdb->suppress_errors( true );
			$names = $wpdb->get_col( 'SHOW COLLATION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- server metadata, not table data.
			$wpdb->suppress_errors( false );

			self::$supported = \Sitecarry_Collation::supported( (array) $names );
		}

		return self::$supported;
	}

	/**
	 * Imports as much of the export as the budget allows.
	 *
	 * @param string $archive Path to the package archive.
	 * @param array  $cursor  offset: byte to resume at, statements: how many ran.
	 *                        Written back by reference.
	 * @param Budget $budget  Time slice.
	 * @param string $from    Prefix the package was taken under.
	 * @param string $to      Prefix to write, which every statement must stay inside.
	 * @return array{done:bool,error:string} Whether the export is exhausted.
	 */
	public static function tick( $archive, array &$cursor, Budget $budget, $from, $to ) {
		global $wpdb;

		self::load_shared();

		$zip = new \ZipArchive();

		if ( true !== $zip->open( $archive ) ) {
			return array(
				'done'  => false,
				'error' => __( 'The archive could not be opened.', 'sitecarry' ),
			);
		}

		// Streamed straight out of the archive: unpacking it first would want disk
		// the size of the whole database export, for no benefit.
		$stream = $zip->getStream( 'database.sql' );

		if ( ! $stream ) {
			$zip->close();

			return array(
				'done'  => false,
				'error' => __( 'The archive holds no database export.', 'sitecarry' ),
			);
		}

		if ( ! self::skip_to( $stream, (int) $cursor['offset'] ) ) {
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$zip->close();

			return array(
				'done'  => false,
				'error' => __( 'Could not carry on reading the database export from where the last request stopped. Start the import again.', 'sitecarry' ),
			);
		}

		// The export turns foreign key checks off in its first line. That is a
		// session setting and this import spans requests, so by the second tick it
		// is back on and a CREATE TABLE referencing a table the dump has not
		// reached yet fails outright. Per tick is the only scope that covers it.
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session setting, not a query against any table.

		self::supported_collations();
		self::$changed = array();
		self::$foreign = 0;

		$reader = new \Sitecarry_Sql_Reader();
		$count  = (int) $cursor['statements'];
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
		$cursor['offset']     = $done ? 0 : ( ftell( $stream ) - $reader->buffered() );
		$cursor['statements'] = $count;

		// Kept across ticks, so whoever reports the import can say what was changed
		// and what was left out.
		$cursor['collations'] = array_merge( isset( $cursor['collations'] ) ? (array) $cursor['collations'] : array(), self::$changed );
		$cursor['foreign']    = (int) ( $cursor['foreign'] ?? 0 ) + self::$foreign;

		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$zip->close();

		// Handed back as it was found: this is the live site's connection, and the
		// rest of the request is nothing to do with the import.
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session setting, not a query against any table.

		return array(
			'done'  => $done,
			'error' => $error,
		);
	}

	/**
	 * Gets a stream to the byte an earlier request stopped at.
	 *
	 * A stream out of a compressed zip entry is not always seekable: it depends on the
	 * zip library the host was built with. Where it is not, fseek() fails, the read
	 * silently starts at the top of the export again, and a database too big for one
	 * request is imported from its first table over and over, never reaching the end,
	 * at the host's full CPU limit. So the seek is checked, and when it did not happen
	 * the bytes before the offset are read and thrown away instead.
	 *
	 * @param resource $stream An open stream positioned at the start.
	 * @param int      $offset Byte to be at.
	 * @return bool Whether the stream is now at the offset.
	 */
	public static function skip_to( $stream, $offset ) {
		if ( $offset < 1 ) {
			return true;
		}

		if ( 0 === @fseek( $stream, $offset ) && $offset === (int) ftell( $stream ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a stream that cannot seek says so by returning -1, which is checked.
			return true;
		}

		$left = $offset - (int) ftell( $stream );

		if ( $left < 0 ) {
			return false;
		}

		while ( $left > 0 && ! feof( $stream ) ) {
			$chunk = fread( $stream, min( 1048576, $left ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- discarding bytes of a stream that cannot seek.

			if ( false === $chunk || '' === $chunk ) {
				break;
			}

			$left -= strlen( $chunk );
		}

		return 0 === $left;
	}

	/**
	 * Loads the namespace-free classes this borrows from the installer.
	 *
	 * They are not autoloaded: they carry no namespace precisely so the standalone
	 * installer can inline them, which puts them outside the autoloader's prefix.
	 *
	 * @return void
	 */
	private static function load_shared() {
		foreach ( array( 'sitecarry-prefix.php', 'sitecarry-sql-reader.php', 'sitecarry-collation.php' ) as $file ) {
			require_once SITECARRY_PLUGIN_DIR . 'includes/shared/' . $file;
		}
	}

	/**
	 * Moves the half of a prefix that lives in the data, not in table names.
	 *
	 * The roles option and every capabilities key are named after the prefix, so a
	 * set of tables that moved without them is a site nobody can administer.
	 *
	 * The keys are named for the prefix the tables will be read under, which is not
	 * always the prefix they sit under while this runs: a restore imports into
	 * scratch tables and renames them onto the live prefix afterwards, so its keys
	 * must say `wp_` while its rows are still in `scyres_options`. Naming them after
	 * the scratch prefix locked every administrator out of the restored site.
	 *
	 * @param string $from   Prefix the package was taken under.
	 * @param string $to     Prefix the site will run under.
	 * @param string $tables Prefix of the tables holding the rows right now, when
	 *                       that is not $to.
	 * @return bool
	 */
	public static function move_prefix_in_data( $from, $to, $tables = '' ) {
		global $wpdb;

		if ( '' === $from || $from === $to ) {
			return true;
		}

		$tables = '' === $tables ? $to : $tables;

		// The same two updates the installer runs through Sitecarry_Prefix::data_updates().
		$moved = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'UPDATE %i SET option_name = %s WHERE option_name = %s', $tables . 'options', $to . 'user_roles', $from . 'user_roles' )
		);

		if ( false === $moved ) {
			return false;
		}

		// CONCAT plus SUBSTRING rather than REPLACE, so a prefix that also appears
		// in the middle of a key is left where it is.
		return false !== $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'UPDATE %i SET meta_key = CONCAT( %s, SUBSTRING( meta_key, %d ) ) WHERE meta_key LIKE %s', $tables . 'usermeta', $to, strlen( $from ) + 1, $wpdb->esc_like( $from ) . '%' )
		);
	}

	/**
	 * Turns WordPress's placeholder hash back into the % it stands for.
	 *
	 * Packages made before 1.39.0 hold the hash where the data had a %, one
	 * hash per request that wrote them. Left alone it breaks the restored site.
	 *
	 * @param string $statement Statement from the export.
	 * @return string
	 */
	public static function restore_percent( $statement ) {
		return preg_replace( '/\{[0-9a-f]{64}\}/', '%', $statement );
	}

	/**
	 * Runs one statement, retargeted and checked.
	 *
	 * @param \wpdb  $db        Database.
	 * @param string $statement Statement from the export.
	 * @param string $from      Prefix it was written with.
	 * @param string $to        Prefix it must be written to.
	 * @return string Error, or an empty string.
	 */
	private static function run( $db, $statement, $from, $to ) {
		if ( '' === trim( $statement ) ) {
			return '';
		}

		$statement = \Sitecarry_Prefix::retable( $statement, $from, $to );
		$statement = self::restore_percent( $statement );

		if ( ! preg_match( '/^\s*(?:' . \Sitecarry_Prefix::HEADS . ')\s+`([^`]+)`/i', $statement, $m ) ) {
			// Anything that is not a table statement — a SET, a stray blank — is
			// skipped rather than trusted.
			return '';
		}

		if ( 0 !== strpos( $m[1], $to ) ) {
			/*
			 * A table outside the prefix this import owns. With "every table in the
			 * database" switched on, a package legitimately carries other prefixes;
			 * this import's sandbox (a rehearsal's scratch tables, a restore's staged
			 * set) can only ever hold the site's own. The statement is not executed —
			 * that is the safety line — but it must not abort the import either, or a
			 * perfectly good all-tables package can never be rehearsed or restored
			 * from inside WordPress. Counted, so the report says what was left to the
			 * standalone installer, which restores every table.
			 */
			++self::$foreign;

			return '';
		}

		// The import shares one database with the live site, and InnoDB requires
		// foreign key constraint names to be unique across the whole database — so a
		// second copy of a table collides with the constraint the real one already
		// has. The name is dropped and the server picks its own. Renaming instead
		// would only move the problem: names are capped at 64 characters, and a long
		// one plus a prefix would fail the same way.
		$statement = preg_replace( '/\bCONSTRAINT\s+`[^`]+`\s+(?=FOREIGN\s+KEY)/i', '', $statement );

		// A package from MySQL 8 onto MariaDB, or the other way round, names
		// collations this server has never heard of.
		$statement = \Sitecarry_Collation::rewrite( $statement, (array) self::$supported, self::$changed );

		$db->suppress_errors( true );
		$result = $db->query( $statement ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- a statement from the package's own export, retargeted above and proven to stay inside the prefix this import owns.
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
}
