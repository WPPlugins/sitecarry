<?php
/**
 * Moving a database dump from one table prefix to another.
 *
 * Namespace-free and WordPress-free: the restore installer inlines this, and the
 * rehearsal runs it inside WordPress. One implementation, so the two can never
 * disagree about what a prefix rewrite means.
 *
 * @package Sitecarry
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A prefix is not only the start of a table name — WordPress also writes it into
 * two places in the data. Both halves live here.
 */
final class Sitecarry_Prefix {

	/**
	 * Statements whose first backticked identifier is the table being acted on.
	 *
	 * Anchoring to these, rather than replacing the prefix wherever it appears, is
	 * the whole point: row data routinely mentions table names, and a post that
	 * happens to discuss `wp_posts` must come through a restore unchanged.
	 */
	const HEADS = 'DROP\s+TABLE(?:\s+IF\s+EXISTS)?|CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|INSERT\s+INTO|REPLACE\s+INTO|ALTER\s+TABLE|TRUNCATE\s+TABLE|LOCK\s+TABLES';

	/**
	 * Whether a prefix is safe to put inside an identifier or a LIKE pattern.
	 *
	 * Refused rather than escaped: a prefix comes from a person typing in a box, and
	 * there is no legitimate reason for one to contain anything else.
	 *
	 * @param string $prefix Candidate.
	 * @return bool
	 */
	public static function is_valid( $prefix ) {
		return (bool) preg_match( '/^[A-Za-z0-9_]+$/', (string) $prefix );
	}

	/**
	 * Points one SQL statement at a different table prefix.
	 *
	 * @param string $statement One complete SQL statement.
	 * @param string $from      Prefix the dump was written with.
	 * @param string $to        Prefix to write instead.
	 * @return string
	 */
	public static function retable( $statement, $from, $to ) {
		if ( '' === $from || $from === $to ) {
			return $statement;
		}

		$quoted = preg_quote( $from, '/' );

		$statement = preg_replace_callback(
			'/^(\s*(?:' . self::HEADS . ')\s+)`' . $quoted . '([^`]*)`/i',
			static function ( $m ) use ( $to ) {
				return $m[1] . '`' . $to . $m[2] . '`';
			},
			$statement,
			1
		);

		// Foreign keys are rare in WordPress but WooCommerce and some plugins use
		// them, and a REFERENCES pointing at the old prefix would fail to create.
		if ( preg_match( '/^\s*CREATE\s+TABLE/i', $statement ) ) {
			$statement = preg_replace_callback(
				'/(REFERENCES\s+)`' . $quoted . '([^`]*)`/i',
				static function ( $m ) use ( $to ) {
					return $m[1] . '`' . $to . $m[2] . '`';
				},
				$statement
			);
		}

		return $statement;
	}

	/**
	 * Escapes a prefix for use as the head of a LIKE pattern.
	 *
	 * `_` is a single-character wildcard, and every WordPress prefix ends in one —
	 * so an unescaped `wp_` also matches `wpXposts`.
	 *
	 * @param string $prefix Prefix to match.
	 * @return string
	 */
	public static function like( $prefix ) {
		return str_replace( array( '\\', '_', '%' ), array( '\\\\', '\\_', '\\%' ), (string) $prefix );
	}

	/**
	 * The updates that move the prefix where it is stored as data rather than as a
	 * table name.
	 *
	 * Two places, and missing either one produces a restore that looks perfect and
	 * has quietly stripped every user of their role:
	 *
	 * - the `<prefix>user_roles` option;
	 * - every `<prefix>*` key in usermeta, which is where capabilities live.
	 *
	 * Options are treated surgically because plenty of core option names begin with
	 * `wp_` without being prefix-dependent. Usermeta is treated generally, which is
	 * what WordPress's own documentation prescribes.
	 *
	 * @param string   $from   Origin prefix.
	 * @param string   $to     Target prefix.
	 * @param callable $escape Escapes a string for this connection.
	 * @return string[] SQL statements, in order.
	 */
	public static function data_updates( $from, $to, $escape ) {
		if ( '' === $from || $from === $to ) {
			return array();
		}

		return array(
			'UPDATE `' . $to . "options` SET option_name = '" . call_user_func( $escape, $to . 'user_roles' )
				. "' WHERE option_name = '" . call_user_func( $escape, $from . 'user_roles' ) . "'",

			// CONCAT plus SUBSTRING rather than REPLACE, so a prefix that also
			// appears in the middle of a key is left where it is.
			'UPDATE `' . $to . 'usermeta` SET meta_key = CONCAT( '
				. "'" . call_user_func( $escape, $to ) . "', "
				. 'SUBSTRING( meta_key, ' . ( strlen( $from ) + 1 ) . ' ) ) '
				. "WHERE meta_key LIKE '" . call_user_func( $escape, self::like( $from ) ) . "%'",
		);
	}
}
