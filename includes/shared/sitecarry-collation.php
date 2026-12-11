<?php
/**
 * Collations a package was made with that the restoring server does not have.
 *
 * Namespace-free and WordPress-free: the restore installer inlines this file.
 *
 * @package Sitecarry
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The commonest reason a database import fails between hosts is a collation one
 * server has and the other does not: MySQL 8 writes utf8mb4_0900_ai_ci, which no
 * MariaDB knows, and MariaDB 10.10+ writes utf8mb4_uca1400_ai_ci, which no MySQL
 * knows. Either way the import stops with "#1273 Unknown collation".
 *
 * A collation only decides how text is sorted and compared, never what the text
 * is, so a CREATE TABLE is rewritten to the closest collation this server has
 * before it runs. Only CREATE TABLE: an INSERT holding the same words as data
 * is left exactly as it was.
 */
final class Sitecarry_Collation {

	/**
	 * Closest stand-ins, best first, by what the missing collation does.
	 * `%s` is the character set (utf8mb4, utf8mb3, latin1 …).
	 */
	const CASE_INSENSITIVE = array( '%s_0900_ai_ci', '%s_unicode_520_ci', '%s_unicode_ci', '%s_general_ci' );
	const CASE_SENSITIVE   = array( '%s_0900_as_cs', '%s_bin' );

	/**
	 * Collation names out of a SHOW COLLATION result, as a lookup set.
	 *
	 * @param string[] $names First column of SHOW COLLATION.
	 * @return array<string,bool>
	 */
	public static function supported( array $names ) {
		$set = array();

		foreach ( $names as $name ) {
			$name = strtolower( trim( (string) $name ) );

			if ( '' !== $name ) {
				$set[ $name ] = true;
			}
		}

		return $set;
	}

	/**
	 * What to use instead of a collation, or the collation itself when it is fine.
	 *
	 * An empty $supported means the server could not be asked, and nothing is changed:
	 * guessing would risk breaking an import that would have worked.
	 *
	 * @param string             $collation Collation from the package.
	 * @param array<string,bool> $supported This server's collations.
	 * @return string
	 */
	public static function choose( $collation, array $supported ) {
		$collation = strtolower( trim( (string) $collation ) );

		if ( '' === $collation || ! $supported || isset( $supported[ $collation ] ) ) {
			return $collation;
		}

		$charset = (string) strtok( $collation, '_' );

		// MariaDB 10.6+ calls MySQL's three-byte utf8 "utf8mb3"; older servers only
		// know it as "utf8". Same bytes, same rules: try the old name first.
		if ( 'utf8mb3' === $charset ) {
			$old = 'utf8' . substr( $collation, strlen( 'utf8mb3' ) );

			if ( isset( $supported[ $old ] ) ) {
				return $old;
			}
		}

		// Case-sensitive ones end in _bin or carry _cs: _as_cs, and MySQL's
		// language-specific _as_cs_ks.
		$sensitive = (bool) preg_match( '/_(?:cs|bin)(?:_|$)/', $collation );
		$order     = $sensitive ? self::CASE_SENSITIVE : self::CASE_INSENSITIVE;

		foreach ( array( $charset, 'utf8mb3' === $charset ? 'utf8' : '' ) as $set ) {
			if ( '' === $set ) {
				continue;
			}

			foreach ( $order as $pattern ) {
				$candidate = sprintf( $pattern, $set );

				if ( $candidate !== $collation && isset( $supported[ $candidate ] ) ) {
					return $candidate;
				}
			}
		}

		// Nothing close: leave it, so the server's own error names the real problem.
		return $collation;
	}

	/**
	 * Which of a package's collations will change on this server.
	 *
	 * @param string[]           $collations Collations the package's tables use.
	 * @param array<string,bool> $supported  This server's collations.
	 * @return array<int,array{from:string,to:string}> Only the ones that change.
	 */
	public static function plan( array $collations, array $supported ) {
		$plan = array();

		foreach ( array_unique( array_map( 'strtolower', array_map( 'strval', $collations ) ) ) as $from ) {
			$to = self::choose( $from, $supported );

			if ( '' !== $from && $to !== $from ) {
				$plan[] = array(
					'from' => $from,
					'to'   => $to,
				);
			}
		}

		return $plan;
	}

	/**
	 * Rewrites one statement's collations for this server.
	 *
	 * @param string             $statement SQL statement.
	 * @param array<string,bool> $supported This server's collations.
	 * @param array<string,string> $used    Filled with from => to for every change made.
	 * @return string
	 */
	public static function rewrite( $statement, array $supported, array &$used ) {
		if ( ! $supported || ! preg_match( '/^\s*CREATE\s+TABLE\b/i', $statement ) ) {
			return $statement;
		}

		$rewritten = preg_replace_callback(
			// COLLATE=x, COLLATE x and COLLATE 'x', as table option or column attribute.
			'/\bCOLLATE(\s*=\s*|\s+)([\'"`]?)([A-Za-z0-9_]+)\2/i',
			static function ( $m ) use ( $supported, &$used ) {
				$to = Sitecarry_Collation::choose( $m[3], $supported );

				if ( strtolower( $m[3] ) === $to ) {
					return $m[0];
				}

				$used[ strtolower( $m[3] ) ] = $to;

				return 'COLLATE' . $m[1] . $m[2] . $to . $m[2];
			},
			$statement
		);

		if ( null === $rewritten ) {
			return $statement;
		}

		// A table still naming the utf8mb3 character set on a server that only knows
		// it as utf8 would fail on that word next.
		if ( ! isset( $supported['utf8mb3_general_ci'] ) && isset( $supported['utf8_general_ci'] ) ) {
			$rewritten = preg_replace( '/\b(CHARSET|CHARACTER\s+SET)(\s*=\s*|\s+)utf8mb3\b/i', '$1$2utf8', $rewritten );
		}

		return null === $rewritten ? $statement : $rewritten;
	}
}
