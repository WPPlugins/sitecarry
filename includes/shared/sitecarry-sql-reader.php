<?php
/**
 * Splits a SQL dump into executable statements.
 *
 * Namespace-free and WordPress-free: the standalone restore installer inlines
 * this file verbatim.
 *
 * @package Sitecarry
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Splitting on ";\n" is the obvious approach and it is wrong: a CREATE TABLE
 * spans many lines, and a semicolon inside a quoted default or a post's content
 * would cut a statement in half. This tracks quoting state across chunks instead,
 * so a statement only ends at a semicolon that is genuinely outside a string.
 */
class Sitecarry_Sql_Reader {

	/**
	 * Bytes accepted but not yet formed into a complete statement.
	 *
	 * @var string
	 */
	private $buffer = '';

	/**
	 * Whether the scanner is currently inside a quoted string.
	 *
	 * @var bool
	 */
	private $in_string = false;

	/**
	 * Which quote character opened the current string.
	 *
	 * @var string
	 */
	private $quote = '';

	/**
	 * Whether the previous byte was a backslash inside a string.
	 *
	 * @var bool
	 */
	private $escaped = false;

	/**
	 * How far into the buffer the scanner has already looked.
	 *
	 * @var int
	 */
	private $scanned = 0;

	/**
	 * Accepts more of the dump and returns any statements it completed.
	 *
	 * @param string $chunk Next slice of the dump.
	 * @return string[] Complete statements, without their trailing semicolon.
	 */
	public function feed( $chunk ) {
		$this->buffer .= $chunk;

		$statements = array();
		$length     = strlen( $this->buffer );

		for ( $offset = $this->scanned; $offset < $length; $offset++ ) {
			$character = $this->buffer[ $offset ];

			if ( $this->escaped ) {
				$this->escaped = false;
				continue;
			}

			if ( $this->in_string ) {
				if ( '\\' === $character ) {
					$this->escaped = true;
				} elseif ( $character === $this->quote ) {
					$this->in_string = false;
				}

				continue;
			}

			if ( "'" === $character || '"' === $character ) {
				$this->in_string = true;
				$this->quote     = $character;
				continue;
			}

			if ( ';' === $character ) {
				$statement = trim( substr( $this->buffer, 0, $offset ) );

				if ( '' !== $statement ) {
					$statements[] = $statement;
				}

				$this->buffer = substr( $this->buffer, $offset + 1 );
				$length       = strlen( $this->buffer );
				$offset       = -1;
			}
		}

		$this->scanned = strlen( $this->buffer );

		return $statements;
	}

	/**
	 * Returns a trailing statement that was never terminated by a semicolon.
	 *
	 * @return string[]
	 */
	public function flush() {
		$statement = trim( $this->buffer );

		$this->buffer  = '';
		$this->scanned = 0;

		return '' !== $statement ? array( $statement ) : array();
	}

	/**
	 * Bytes of an incomplete statement still held in the buffer.
	 *
	 * A resumable reader must persist its file position at the start of the
	 * unfinished statement, not at the last byte read — otherwise the buffered head
	 * of a multi-line statement is lost and the resumed read begins mid-statement.
	 *
	 * @return int
	 */
	public function buffered() {
		return strlen( $this->buffer );
	}

	/**
	 * Whether a dump line is a comment and can be dropped before feeding.
	 *
	 * @param string $line One line of the dump.
	 * @return bool
	 */
	public static function is_comment( $line ) {
		$line = ltrim( $line );

		return 0 === strpos( $line, '--' ) || 0 === strpos( $line, '#' );
	}
}
