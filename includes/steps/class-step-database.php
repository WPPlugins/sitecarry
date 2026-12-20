<?php
/**
 * Dumps the database to SQL in resumable chunks.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry\Steps;

use Dotance\Sitecarry\Budget;
use Dotance\Sitecarry\Job;
use Dotance\Sitecarry\Paths;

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
 * Pure PHP via $wpdb rather than mysqldump: shell access is absent on most shared
 * hosting, and a dump that only works on good hosts is not a backup plugin.
 */
final class Step_Database implements Step_Interface {

	/** Rows fetched per query before the budget is re-checked. */
	const CHUNK_ROWS = 500;

	/** Halve the chunk when one chunk's SQL exceeds this, to bound memory. */
	const CHUNK_BYTES = 2097152;

	/** Never shrink below this, or a big table would take forever. */
	const MIN_CHUNK_ROWS = 25;

	/**
	 * Renders one column value as a SQL literal. Pure, so it is unit-testable.
	 *
	 * Binary columns become hex literals because a BLOB is not guaranteed to be
	 * valid text in the dump's charset — quoting it would corrupt the data on import.
	 *
	 * @param string|null $value     Raw column value.
	 * @param bool        $is_binary Whether the column is BLOB/BINARY.
	 * @param callable    $escape    Escaper, injected so this needs no database.
	 * @return string
	 */
	public static function format_value( $value, $is_binary, $escape ) {
		if ( null === $value ) {
			return 'NULL';
		}

		if ( '' === $value ) {
			return "''";
		}

		if ( $is_binary ) {
			return '0x' . bin2hex( $value );
		}

		return "'" . call_user_func( $escape, $value ) . "'";
	}

	/**
	 * {@inheritDoc}
	 */
	public function run( Job $job, Budget $budget ) {
		global $wpdb;

		$path = Paths::job_file( $job->id(), 'database.sql' );

		if ( is_wp_error( $path ) ) {
			throw new \RuntimeException( $path->get_error_message() );
		}

		$db = (array) $job->get( 'db', array() );

		if ( ! isset( $db['tables'] ) || null === $db['tables'] ) {
			$db['tables'] = $this->tables( $job );
			$db['chunk']  = self::CHUNK_ROWS;
			$db['bytes']  = 0;
			$db['key']    = null;

			$this->write( $path, $this->header(), 'w' );
			$db['bytes'] = strlen( $this->header() );
		} else {
			// Discard anything a killed tick flushed past the last saved position.
			// database.sql is append-only, and without this a resumed tick re-queries
			// and re-appends rows that are already on disk — producing duplicate
			// INSERTs that fail the restore on a duplicate primary key.
			$this->truncate_to( $path, (int) $db['bytes'] );
		}

		$tables    = (array) $db['tables'];
		$chunk     = isset( $db['chunk'] ) ? max( self::MIN_CHUNK_ROWS, (int) $db['chunk'] ) : self::CHUNK_ROWS;
		$describe  = array();
		$complete  = false;
		// _real_escape() swaps every % for a per-request hash that only prepare()
		// and query() turn back. Written to the dump as it came, each % in the data
		// (Elementor's encoded settings, URLs) became a hash that never came back.
		$escape    = static function ( $value ) use ( $wpdb ) {
			return $wpdb->remove_placeholder_escape( $wpdb->_real_escape( $value ) );
		};
		$collected = '';
		$bytes     = isset( $db['bytes'] ) ? (int) $db['bytes'] : 0;

		while ( ! $budget->expired() ) {
			$index = (int) $db['table_index'];

			if ( $index >= count( $tables ) ) {
				$collected .= $this->footer();
				$complete   = true;
				break;
			}

			$table  = (string) $tables[ $index ];
			$offset = (int) $db['row_offset'];

			if ( 0 === $offset ) {
				$collected .= $this->structure( $table );
			}

			if ( ! isset( $describe[ $table ] ) ) {
				$describe[ $table ] = $this->describe( $table );
			}

			$info      = $describe[ $table ];
			$requested = $chunk;
			$rows      = $this->page( $table, $info, self::unpack_key( $db ), $offset, $requested, $job );

			if ( ! is_array( $rows ) || ! $rows ) {
				$db['table_index'] = $index + 1;
				$db['row_offset']  = 0;
				$db['key']         = null;
				continue;
			}

			$safe = str_replace( '`', '', $table );
			$sql  = '';

			foreach ( $rows as $row ) {
				$values = array();

				foreach ( array_values( (array) $row ) as $column => $value ) {
					$values[] = self::format_value( $value, ! empty( $info['binary'][ $column ] ), $escape );
				}

				$sql .= 'INSERT INTO `' . $safe . '` VALUES (' . implode( ',', $values ) . ");\n";
			}

			$collected       .= $sql;
			$db['row_offset']  = $offset + count( $rows );
			$db['rows']        = (int) $db['rows'] + count( $rows );

			// Remember the last row's primary key, so the next page continues after it
			// rather than re-counting rows from an OFFSET that is neither stable nor free.
			// Hex, because this travels through the state file as JSON: a BINARY key's
			// raw bytes are not valid UTF-8, and wp_json_encode() quietly alters such
			// bytes instead of failing — the resumed cursor would not be the saved one,
			// and the dump would skip or repeat rows without a word.
			if ( $info['keys'] ) {
				$last       = $rows[ count( $rows ) - 1 ];
				$db['key']  = array();

				foreach ( $info['keys'] as $position ) {
					$db['key'][] = isset( $last[ $position ] ) ? bin2hex( (string) $last[ $position ] ) : null;
				}

				$db['key_hex'] = true;
			}

			// A table of very wide rows would otherwise build a huge string in memory.
			if ( strlen( $sql ) > self::CHUNK_BYTES && $chunk > self::MIN_CHUNK_ROWS ) {
				$chunk = max( self::MIN_CHUNK_ROWS, (int) floor( $chunk / 2 ) );
			}

			// Compare against what was actually requested, not the possibly-just-halved
			// chunk size, or a full result set would be mistaken for the end of a table.
			if ( count( $rows ) < $requested ) {
				$db['table_index'] = $index + 1;
				$db['row_offset']  = 0;
				$db['key']         = null;
			}

			if ( strlen( $collected ) >= self::CHUNK_BYTES ) {
				$this->write( $path, $collected, 'a' );
				$bytes    += strlen( $collected );
				$collected = '';
			}
		}

		if ( '' !== $collected ) {
			$this->write( $path, $collected, 'a' );
			$bytes += strlen( $collected );
		}

		$db['chunk'] = $chunk;
		$db['bytes'] = $bytes;
		$job->set( 'db', $db );

		return $complete;
	}

	/**
	 * The saved keyset cursor, back in raw bytes. Pure, so it is testable.
	 *
	 * A state written by 1.42.0 or earlier carries the raw values; one written from
	 * now on carries hex and says so.
	 *
	 * @param array $db The step's state.
	 * @return array|null Raw key values, or null when there is no cursor.
	 */
	public static function unpack_key( array $db ) {
		if ( ! isset( $db['key'] ) || ! is_array( $db['key'] ) ) {
			return null;
		}

		if ( empty( $db['key_hex'] ) ) {
			return $db['key'];
		}

		$values = array();

		foreach ( $db['key'] as $value ) {
			if ( null === $value ) {
				$values[] = null;
				continue;
			}

			$raw      = @hex2bin( (string) $value ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a mangled value decodes to false, handled below.
			$values[] = false === $raw ? (string) $value : $raw;
		}

		return $values;
	}

	/**
	 * Fetches one page of a table.
	 *
	 * Keyset pagination on the primary key when there is one: a total order that
	 * cannot skip or duplicate rows, and that MySQL can seek to instead of walking
	 * and discarding an ever-growing OFFSET. Tables without a primary key fall back
	 * to OFFSET paging over *all* columns — still a total order (identical rows are
	 * interchangeable), just not seekable.
	 *
	 * @param string   $table  Table name.
	 * @param array    $info   describe() output.
	 * @param mixed    $cursor Last row's key values, or null for the first page.
	 * @param int      $offset Rows already taken (fallback paging only).
	 * @param int      $limit  Page size.
	 * @param Job      $job    Job being run.
	 * @return array Rows as ARRAY_N.
	 */
	private function page( $table, array $info, $cursor, $offset, $limit, Job $job ) {
		global $wpdb;

		// Built from placeholders only — every identifier goes through %i and every
		// value through %s or %d — then prepared in one call.
		$sql   = 'SELECT * FROM %i';
		$args  = array( $table );
		$conds = array();
		$where = $this->where_condition( $table, $job );

		if ( $where ) {
			$conds[] = $where[0];
			$args    = array_merge( $args, $where[1] );
		}

		if ( $info['keys'] ) {
			// Order by the primary-key columns, in key order — the same tuple the
			// cursor compares against, so the two correspond.
			$columns = array();

			foreach ( $info['keys'] as $position ) {
				$columns[] = (string) $info['names'][ $position ];
			}

			$order = implode( ', ', array_fill( 0, count( $columns ), '%i' ) );

			if ( is_array( $cursor ) ) {
				$values = array();
				$args   = array_merge( $args, $columns );

				foreach ( $info['keys'] as $n => $position ) {
					$value = isset( $cursor[ $n ] ) ? $cursor[ $n ] : null;

					if ( null === $value ) {
						$values[] = 'NULL';
					} elseif ( ! empty( $info['binary'][ $position ] ) && '' !== $value ) {
						$values[] = 'UNHEX( %s )';
						$args[]   = bin2hex( $value );
					} else {
						$values[] = '%s';
						$args[]   = (string) $value;
					}
				}

				// Row-value comparison: the next row after the whole key tuple.
				$conds[] = '( ' . $order . ' ) > ( ' . implode( ', ', $values ) . ' )';
			}

			if ( $conds ) {
				$sql .= ' WHERE ' . implode( ' AND ', $conds );
			}

			$sql .= ' ORDER BY ' . $order . ' LIMIT %d';
			$args = array_merge( $args, $columns, array( (int) $limit ) );
		} else {
			// No primary key: order by every column so the sort is total, and page by
			// offset because there is no key to seek on.
			if ( $conds ) {
				$sql .= ' WHERE ' . implode( ' AND ', $conds );
			}

			$count = count( $info['names'] );
			$sql  .= ' ORDER BY ' . implode( ', ', array_fill( 0, $count, '%d' ) ) . ' LIMIT %d, %d';
			$args  = array_merge( $args, range( 1, max( 1, $count ) ), array( (int) $offset, (int) $limit ) );
		}

		return $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql holds only fixed text and placeholders; the column count decides how many, so it cannot be a literal.
	}
	/**
	 * Truncates a file to a known length, discarding anything past it.
	 *
	 * @param string $path   File.
	 * @param int    $length Bytes to keep.
	 */
	private function truncate_to( $path, $length ) {
		if ( ! file_exists( $path ) || (int) filesize( $path ) <= $length ) {
			return;
		}

		$handle = fopen( $path, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false !== $handle ) {
			ftruncate( $handle, (int) $length );
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/**
	 * @param string $path     Target file.
	 * @param string $contents What to write.
	 * @param string $mode     fopen mode.
	 */
	private function write( $path, $contents, $mode ) {
		// Always binary: the byte counters and the resume truncation depend on
		// what is written being exactly what was counted, on every platform.
		$handle = fopen( $path, $mode . 'b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			throw new \RuntimeException( __( 'Could not write the database export.', 'sitecarry' ) );
		}

		fwrite( $handle, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/**
	 * @param Job $job Job being run.
	 * @return string[] Tables to export.
	 */
	private function tables( Job $job ) {
		global $wpdb;

		if ( $job->option( 'all_tables', false ) ) {
			$tables = $wpdb->get_col( 'SHOW TABLES' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			// Never Sitecarry's own scratch: a rehearsal's copy of the database, a
			// restore's staged tables, or the set a restore kept as its way back.
			// Left in, "every table" would hold the site's data twice over.
			$tables = array_values(
				array_filter(
					(array) $tables,
					static function ( $table ) {
						foreach ( array( 'scyreh_', 'scyres_', 'scyold_' ) as $scratch ) {
							if ( 0 === strpos( (string) $table, $scratch ) ) {
								return false;
							}
						}

						return true;
					}
				)
			);
		} else {
			// esc_like matters: `_` is a LIKE wildcard, so a raw `wp_` prefix would
			// also match tables belonging to a different install such as `wpx_`.
			$tables = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' )
			);
		}

		$tables = array_values( array_filter( (array) $tables ) );
		sort( $tables );

		/**
		 * Filters the tables included in the export.
		 *
		 * @param string[] $tables Table names.
		 * @param Job      $job    Job being run.
		 */
		return (array) apply_filters( 'sitecarry_db_tables', $tables, $job );
	}

	/**
	 * Optional row filter for a table, as a bare SQL condition (no WHERE keyword).
	 *
	 * @param string $table Table name.
	 * @param Job    $job   Job being run.
	 * @return array|null [ SQL condition with placeholders, its values ], or null.
	 */
	private function where_condition( $table, Job $job ) {
		global $wpdb;

		if ( $table !== $wpdb->options || ! $job->option( 'skip_transients', true ) ) {
			return null;
		}

		// Transients are a cache: they regenerate, they expire, and on a neglected
		// site they are frequently the single largest thing in the database.
		return array(
			'option_name NOT LIKE %s AND option_name NOT LIKE %s',
			array( $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%' ),
		);
	}

	/**
	 * Describes a table's columns and primary key in one pass.
	 *
	 * @param string $table Table name.
	 * @return array{names:string[],binary:bool[],keys:int[]} Column names by ordinal,
	 *         which ordinals hold binary data, and the ordinals of the primary-key
	 *         columns in key order.
	 */
	private function describe( $table ) {
		global $wpdb;

		$columns = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$names    = array();
		$binary   = array();
		$position = array();

		foreach ( (array) $columns as $index => $column ) {
			$field            = isset( $column['Field'] ) ? (string) $column['Field'] : '';
			$type             = isset( $column['Type'] ) ? strtolower( (string) $column['Type'] ) : '';
			$names[ $index ]  = $field;
			$binary[ $index ] = ( false !== strpos( $type, 'blob' ) || false !== strpos( $type, 'binary' ) );

			if ( '' !== $field ) {
				$position[ $field ] = $index;
			}
		}

		// SHOW KEYS gives the exact key-column order, which SHOW COLUMNS does not for
		// a composite PRIMARY KEY defined out of table order.
		$keys = array();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW KEYS FROM %i WHERE Key_name = %s', $table, 'PRIMARY' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( is_array( $rows ) ) {
			usort(
				$rows,
				static function ( $a, $b ) {
					return (int) $a['Seq_in_index'] - (int) $b['Seq_in_index'];
				}
			);

			foreach ( $rows as $row ) {
				$name = isset( $row['Column_name'] ) ? (string) $row['Column_name'] : '';

				if ( isset( $position[ $name ] ) ) {
					$keys[] = $position[ $name ];
				}
			}
		}

		return array(
			'names'  => $names,
			'binary' => $binary,
			'keys'   => $keys,
		);
	}

	/**
	 * @param string $table Table name.
	 * @return string DROP + CREATE statements.
	 */
	private function structure( $table ) {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- SHOW CREATE TABLE reads the schema, it does not change it.

		if ( ! isset( $row[1] ) ) {
			throw new \RuntimeException(
				sprintf( /* translators: %s: database table name. */ __( 'Could not read the structure of table %s.', 'sitecarry' ), $table )
			);
		}

		$safe = str_replace( '`', '', $table );

		return "\n-- Table: " . $safe . "\nDROP TABLE IF EXISTS `" . $safe . "`;\n" . $row[1] . ";\n";
	}

	/**
	 * @return string
	 */
	private function header() {
		global $wpdb;

		$charset = preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $wpdb->charset ) );
		$charset = '' !== $charset ? $charset : 'utf8mb4';

		return "-- Sitecarry database export\n"
			. '-- Generated: ' . gmdate( 'c' ) . "\n"
			. "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n"
			. "SET FOREIGN_KEY_CHECKS = 0;\n"
			. 'SET NAMES ' . $charset . ";\n";
	}

	/**
	 * @return string
	 */
	private function footer() {
		return "\nSET FOREIGN_KEY_CHECKS = 1;\n-- End of export\n";
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Exporting database', 'sitecarry' );
	}

	/**
	 * Which table of how many. See {@see Step_Files::detail()} for why.
	 *
	 * @param Job $job Job being run.
	 * @return string
	 */
	public function detail( Job $job ) {
		$db     = (array) $job->get( 'db', array() );
		$tables = isset( $db['tables'] ) ? count( (array) $db['tables'] ) : 0;

		if ( $tables < 1 ) {
			return '';
		}

		return sprintf(
			/* translators: 1: table number, 2: total tables. */
			__( 'table %1$s of %2$s', 'sitecarry' ),
			number_format_i18n( min( $tables, (int) ( $db['table_index'] ?? 0 ) + 1 ) ),
			number_format_i18n( $tables )
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function percent( Job $job ) {
		$db     = (array) $job->get( 'db', array() );
		$tables = isset( $db['tables'] ) ? count( (array) $db['tables'] ) : 0;

		if ( $tables < 1 ) {
			return 0;
		}

		return (int) min( 100, round( ( (int) $db['table_index'] / $tables ) * 100 ) );
	}
}
