<?php
/**
 * Serialization-safe search and replace.
 *
 * Deliberately namespace-free, WordPress-free and dependency-free: the standalone
 * restore installer inlines this file verbatim, and it must run before WordPress
 * exists. Keep it that way.
 *
 * @package Sitecarry
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Why this class exists at all:
 *
 * PHP serializes a string as `s:19:"https://old-site.com"` — where 19 is the
 * *byte length*. Replacing the URL with a longer or shorter one without fixing
 * that number produces a blob PHP can no longer unserialize, so every widget,
 * option and meta value stored that way is silently destroyed. A plain
 * str_replace across the database is the single most common way a migration
 * ruins a site.
 *
 * The usual fix is unserialize() → recurse → re-serialize, but unserialize() on
 * database content is an object-injection sink, and objects of classes that do
 * not exist yet cannot be re-serialized faithfully. So this parses the
 * serialized form directly instead: the declared lengths are still correct while
 * reading, which makes the end of every string unambiguous even when the content
 * itself contains quotes, semicolons or NUL bytes.
 */
class Sitecarry_Replacer {

	/**
	 * Builds the replacement map for a move from one site to another.
	 *
	 * @param string $old_url  Origin site URL, e.g. https://old.com.
	 * @param string $new_url  Destination site URL.
	 * @param string $old_path Origin absolute path.
	 * @param string $new_path Destination absolute path.
	 * @return array<string,string> Search => replace.
	 */
	public static function map( $old_url, $new_url, $old_path, $new_path ) {
		$old_url  = rtrim( trim( (string) $old_url ), '/' );
		$new_url  = rtrim( trim( (string) $new_url ), '/' );
		$old_path = rtrim( str_replace( '\\', '/', trim( (string) $old_path ) ), '/' );
		$new_path = rtrim( str_replace( '\\', '/', trim( (string) $new_path ) ), '/' );

		$map = array();

		if ( '' !== $old_url && $old_url !== $new_url ) {
			$map[ $old_url ] = $new_url;

			// The origin may have been reachable over both schemes; content written
			// while it was on http still points there after a move to https.
			$swapped = self::swap_scheme( $old_url );

			if ( $swapped !== $old_url && ! isset( $map[ $swapped ] ) ) {
				$map[ $swapped ] = $new_url;
			}

			$old_host = self::host( $old_url );
			$new_host = self::host( $new_url );

			// Protocol-relative references (//old.com/x) are common in themes. Skipped
			// when one host contains the other, where replacing could match twice.
			if ( '' !== $old_host && $old_host !== $new_host
				&& false === strpos( $new_host, $old_host ) && false === strpos( $old_host, $new_host ) ) {
				$map[ '//' . $old_host ] = '//' . $new_host;
			}
		}

		if ( '' !== $old_path && $old_path !== $new_path ) {
			$map[ $old_path ] = $new_path;
		}

		// JSON stored inside the database escapes forward slashes, so the same URL
		// also appears as https:\/\/old.com. Elementor's page data is the big one:
		// miss this and every migrated Elementor page keeps pointing at the old site.
		foreach ( $map as $search => $replace ) {
			$escaped = str_replace( '/', '\\/', $search );

			if ( $escaped !== $search && ! isset( $map[ $escaped ] ) ) {
				$map[ $escaped ] = str_replace( '/', '\\/', $replace );
			}
		}

		return $map;
	}

	/**
	 * Replaces throughout a value, repairing serialized string lengths as it goes.
	 *
	 * @param mixed                $value Column value.
	 * @param array<string,string> $map   Search => replace.
	 * @return mixed The value, replaced where applicable.
	 */
	public static function replace( $value, array $map ) {
		if ( ! is_string( $value ) || '' === $value || ! $map ) {
			return $value;
		}

		if ( ! self::looks_serialized( $value ) ) {
			// strtr makes one left-to-right pass, always taking the longest matching
			// key and never re-examining what it just wrote. str_replace() with array
			// arguments does the opposite and can replace inside its own output.
			return strtr( $value, $map );
		}

		return self::walk( $value, $map );
	}

	/**
	 * Rewrites a serialized blob, emitting corrected lengths.
	 *
	 * @param string               $data Serialized data.
	 * @param array<string,string> $map  Search => replace.
	 * @return string
	 */
	private static function walk( $data, array $map ) {
		$out    = '';
		$offset = 0;
		$length = strlen( $data );

		while ( $offset < $length ) {
			if ( 's' === $data[ $offset ] && preg_match( '/\Gs:(\d+):"/', $data, $matches, 0, $offset ) ) {
				$declared = (int) $matches[1];
				$start    = $offset + strlen( $matches[0] );

				// The declared length is still trustworthy here, so the end of the
				// string is exact — no guessing, no non-greedy regex to be fooled by
				// a quote inside the content.
				if ( $start + $declared + 2 > $length || '";' !== substr( $data, $start + $declared, 2 ) ) {
					// Not actually well-formed. Returning it untouched loses a
					// replacement; rewriting it blindly would lose the data.
					return $data;
				}

				$content = substr( $data, $start, $declared );

				// Recursing handles doubly-serialized values, which WordPress produces
				// whenever a serialized string is itself stored in a serialized array.
				$replaced = self::replace( $content, $map );

				$out   .= 's:' . strlen( $replaced ) . ':"' . $replaced . '";';
				$offset = $start + $declared + 2;
				continue;
			}

			// Integers, floats, booleans, array headers and class names are copied
			// verbatim: nothing outside a string body may be rewritten.
			$out .= $data[ $offset ];
			++$offset;
		}

		return $out;
	}

	/**
	 * Strict serialization test, matching WordPress's own is_serialized().
	 *
	 * Strictness matters in both directions: a false negative corrupts serialized
	 * data, and a false positive stops an ordinary string being replaced.
	 *
	 * @param mixed $data Candidate.
	 * @return bool
	 */
	public static function looks_serialized( $data ) {
		if ( ! is_string( $data ) ) {
			return false;
		}

		$data = trim( $data );

		if ( 'N;' === $data ) {
			return true;
		}

		if ( strlen( $data ) < 4 || ':' !== $data[1] ) {
			return false;
		}

		$last = $data[ strlen( $data ) - 1 ];

		switch ( $data[0] ) {
			case 's':
				if ( '"' !== $data[ strlen( $data ) - 2 ] ) {
					return false;
				}
				// Fall through.
			case 'a':
			case 'O':
				if ( ';' !== $last && '}' !== $last ) {
					return false;
				}

				return 1 === preg_match( '/^[aOs]:[0-9]+:/s', $data );

			case 'b':
			case 'i':
			case 'd':
				return ';' === $last && 1 === preg_match( '/^[bid]:[0-9.E+-]+;$/', $data );
		}

		return false;
	}

	/**
	 * @param string $url Absolute URL.
	 * @return string The same URL under the other scheme.
	 */
	private static function swap_scheme( $url ) {
		if ( 0 === strpos( $url, 'https://' ) ) {
			return 'http://' . substr( $url, 8 );
		}

		if ( 0 === strpos( $url, 'http://' ) ) {
			return 'https://' . substr( $url, 7 );
		}

		return $url;
	}

	/**
	 * @param string $url Absolute URL.
	 * @return string Host and any path, without the scheme.
	 */
	private static function host( $url ) {
		$position = strpos( $url, '://' );

		return false === $position ? '' : substr( $url, $position + 3 );
	}
}
