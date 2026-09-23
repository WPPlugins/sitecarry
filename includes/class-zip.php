<?php
/**
 * Append-only ZIP writer.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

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
 * Why this exists instead of ZipArchive.
 *
 * ZipArchive keeps changes in memory and commits them on close(), and libzip
 * commits by **writing the whole archive out again**. A backup adds files across
 * hundreds of separate requests, so every one of those closes rewrote everything
 * added so far: the disk cost grows with the square of the site's size. At a few
 * hundred megabytes nobody notices. At five gigabytes it is terabytes of writing,
 * and it is why builds got slower the bigger they got. `addFile()` also holds a
 * file descriptor per pending entry, which is what forced the small batch size.
 *
 * This writes entries straight to the end of the file and never touches what is
 * already there. One descriptor, one pass, cost proportional to the data. The
 * central directory is accumulated in a side file and appended when the archive is
 * sealed, so nothing large is ever held in memory or in the job state.
 *
 * Everything it produces is read back with ZipArchive — by the verifier, and by the
 * restore installer — so the tests write with this and read with that.
 */
final class Zip {

	const STORE   = 0;
	const DEFLATE = 8;

	/** Version 4.5 signals ZIP64 support to the reader. */
	const VERSION_ZIP64 = 45;

	/** Version 2.0 is the floor for deflate. */
	const VERSION_BASE = 20;

	/** Above this a 32-bit field cannot hold the value and ZIP64 is required. */
	const LIMIT_32 = 4294967295;

	/** Bytes read from a source file at a time. */
	const READ_CHUNK = 1048576;

	/**
	 * Extensions whose contents are already compressed.
	 *
	 * Deflating a JPEG costs real CPU and saves almost nothing. On a typical
	 * WordPress site the uploads folder is most of the backup, so skipping these is
	 * the difference between a build that is disk-bound and one that is CPU-bound.
	 */
	const INCOMPRESSIBLE = array(
		'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'ico',
		'mp4', 'm4v', 'mov', 'avi', 'mkv', 'webm', 'flv', 'wmv',
		'mp3', 'm4a', 'aac', 'ogg', 'oga', 'opus', 'flac', 'wma',
		'zip', 'gz', 'tgz', 'bz2', 'xz', 'zst', 'br', '7z', 'rar',
		'woff', 'woff2', 'pdf', 'docx', 'xlsx', 'pptx',
	);

	/**
	 * @var string
	 */
	private $path;

	/**
	 * @var string
	 */
	private $directory_path;

	/**
	 * @var resource|null
	 */
	private $handle = null;

	/**
	 * @var array
	 */
	private $state;

	/**
	 * @param string $path           Archive file.
	 * @param string $directory_path Side file holding central directory records.
	 * @param array  $state          offset, entries, zip64 — from the job.
	 */
	public function __construct( $path, $directory_path, array $state = array() ) {
		$this->path           = $path;
		$this->directory_path = $directory_path;
		$this->state          = array_merge(
			array(
				'offset'  => 0,
				'entries' => 0,
				// Byte length of the central-directory side file at the last
				// checkpoint. Tracked so a resume can truncate cd.bin back in step
				// with archive.zip — otherwise records for entries the resume
				// discards survive and the sealed package is corrupt.
				'cd'      => 0,
				'zip64'   => false,
			),
			$state
		);
	}

	/**
	 * @return array State to persist between requests.
	 */
	public function state() {
		return $this->state;
	}

	/**
	 * Chooses how to store a file. Pure, so the policy is unit-testable.
	 *
	 * @param string $name  File name.
	 * @param int    $size  Bytes.
	 * @param int    $level Deflate level, 0 for none.
	 * @return int One of the method constants.
	 */
	public static function method_for( $name, $size, $level ) {
		if ( (int) $level < 1 ) {
			return self::STORE;
		}

		// A file this large is stored so its local header can carry known sizes and
		// the write stays a straight copy at disk speed.
		if ( (int) $size >= self::LIMIT_32 ) {
			return self::STORE;
		}

		// Nothing to gain and a whole core to lose.
		if ( in_array( strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ), self::INCOMPRESSIBLE, true ) ) {
			return self::STORE;
		}

		return function_exists( 'deflate_init' ) ? self::DEFLATE : self::STORE;
	}

	/**
	 * Opens the archive for appending, discarding any half-written entry.
	 *
	 * A request killed mid-entry leaves bytes after the last known-good offset.
	 * Truncating to that offset is what makes a resumed build correct rather than
	 * merely hopeful.
	 *
	 * @throws \RuntimeException When the archive cannot be opened.
	 */
	private function open() {
		if ( $this->handle ) {
			return;
		}

		$offset = (int) $this->state['offset'];
		$fresh  = 0 === $offset;

		// A resume with a real offset but no archive — or an archive shorter than the
		// offset — cannot be continued without building over a hole of nothing. That
		// is a silently corrupt package, so fail loudly and let the job error and
		// restart from scratch instead.
		// Both files are written through handles this class holds open, and PHP's
		// stat cache does not follow those writes. Every size read here asks the
		// filesystem again.
		clearstatcache( true, $this->path );
		clearstatcache( true, $this->directory_path );

		if ( ! $fresh && ( ! file_exists( $this->path ) || (int) filesize( $this->path ) < $offset ) ) {
			throw new \RuntimeException( __( 'The package archive went missing or was truncated mid-build; the backup cannot be resumed.', 'sitecarry' ) );
		}

		$handle = fopen( $this->path, $fresh ? 'w+b' : 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			throw new \RuntimeException( __( 'Could not open the package archive for writing.', 'sitecarry' ) );
		}

		// Discard anything written past the last checkpoint — in both files, together.
		// A tick that was killed after writing an entry's bytes but before its state
		// was saved leaves the entry in archive.zip and its record in cd.bin; the
		// resume must drop both or the two disagree.
		ftruncate( $handle, $offset );
		$this->truncate_directory( (int) $this->state['cd'] );

		fseek( $handle, (int) $this->state['offset'] );

		$this->handle = $handle;
	}

	/**
	 * Truncates the central-directory side file to a known length.
	 *
	 * @param int $length Bytes to keep.
	 */
	private function truncate_directory( $length ) {
		if ( ! file_exists( $this->directory_path ) ) {
			return;
		}

		if ( 0 === $length ) {
			wp_delete_file( $this->directory_path );

			return;
		}

		clearstatcache( true, $this->directory_path );

		if ( (int) filesize( $this->directory_path ) > $length ) {
			$handle = fopen( $this->directory_path, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

			if ( false !== $handle ) {
				ftruncate( $handle, $length );
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
	}

	/**
	 * Releases the file handle, leaving the archive resumable.
	 */
	public function release() {
		if ( $this->handle ) {
			fclose( $this->handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			$this->handle = null;
		}
	}

	/**
	 * Appends a file on disk.
	 *
	 * @param string        $name      Name inside the archive.
	 * @param string        $source    Absolute path to read.
	 * @param int           $level     Deflate level, 0 for none.
	 * @param callable|null $keepalive Called periodically during a long read, so a
	 *                                 single huge file cannot look like a stalled
	 *                                 job and get its lock stolen.
	 * @return int Bytes written to the archive for this entry.
	 * @throws \RuntimeException When the source cannot be read.
	 */
	public function add_file( $name, $source, $level, $keepalive = null ) {
		$size   = (int) filesize( $source );
		$method = self::method_for( $name, $size, $level );

		$input = fopen( $source, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $input ) {
			throw new \RuntimeException( sprintf( /* translators: %s: file path. */ __( 'Could not read %s.', 'sitecarry' ), $name ) );
		}

		$written = $this->write_entry(
			$name,
			$method,
			$size,
			(int) filemtime( $source ),
			$input,
			(int) $level,
			$keepalive
		);

		fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $written;
	}

	/**
	 * Appends content already in memory.
	 *
	 * @param string $name     Name inside the archive.
	 * @param string $contents The bytes.
	 * @param int    $level    Deflate level, 0 for none.
	 * @return int Bytes written.
	 */
	public function add_string( $name, $contents, $level = 6 ) {
		$stream = fopen( 'php://temp', 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		fwrite( $stream, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		rewind( $stream );

		$written = $this->write_entry(
			$name,
			self::method_for( $name, strlen( $contents ), $level ),
			strlen( $contents ),
			time(),
			$stream,
			(int) $level
		);

		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $written;
	}

	/**
	 * Writes one complete entry: local header, data, then the header patched with
	 * the sizes and checksum that were only knowable afterwards.
	 *
	 * Seeking back to fix the header is deliberate. The alternative — a trailing
	 * data descriptor — is legal but not every reader in the wild handles it, and
	 * this archive has to be readable by whatever is on the target server.
	 *
	 * @param string        $name      Name inside the archive.
	 * @param int           $method    Compression method.
	 * @param int           $size      Uncompressed size.
	 * @param int           $mtime     Modification time.
	 * @param resource      $input     Stream to read from.
	 * @param int           $level     Deflate level, 1-9.
	 * @param callable|null $keepalive Called between reads of a long file.
	 * @return int Bytes written.
	 * @throws \RuntimeException When the archive cannot be written.
	 */
	private function write_entry( $name, $method, $size, $mtime, $input, $level = 6, $keepalive = null ) {
		$this->open();

		$name  = str_replace( '\\', '/', (string) $name );
		$start = (int) $this->state['offset'];
		$zip64 = $size >= self::LIMIT_32 || $start >= self::LIMIT_32;
		$dos   = self::dos_time( $mtime );

		// Placeholder header: the sizes and CRC go in once the data has been read.
		$header = $this->local_header( $name, $method, $dos, 0, 0, 0, $zip64 );

		$this->put( $header );

		$data_start = $start + strlen( $header );
		$crc        = hash_init( 'crc32b' );
		$compressed = 0;
		$read       = 0;
		// The chosen level finally reaches the encoder — until now every level ran at
		// 6, so "Light" cost as much CPU as "Normal" and "Maximum" was silently
		// downgraded. Clamped to deflate's valid 1-9.
		$deflate = self::DEFLATE === $method
			? deflate_init( ZLIB_ENCODING_RAW, array( 'level' => max( 1, min( 9, (int) $level ) ) ) )
			: null;

		while ( ! feof( $input ) ) {
			$chunk = fread( $input, self::READ_CHUNK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Streams the archive in fixed chunks; WP_Filesystem has no streaming read and would load the whole file into memory.

			if ( false === $chunk || '' === $chunk ) {
				break;
			}

			if ( null !== $keepalive ) {
				call_user_func( $keepalive );
			}

			$read += strlen( $chunk );

			hash_update( $crc, $chunk );

			$out = null === $deflate ? $chunk : deflate_add( $deflate, $chunk, ZLIB_NO_FLUSH );

			if ( '' !== $out ) {
				$this->put( $out );
				$compressed += strlen( $out );
			}
		}

		if ( null !== $deflate ) {
			$tail = deflate_add( $deflate, '', ZLIB_FINISH );

			if ( '' !== $tail ) {
				$this->put( $tail );
				$compressed += strlen( $tail );
			}
		}

		$checksum = hexdec( hash_final( $crc ) );
		$end      = $data_start + $compressed;

		// The file may have changed length since it was measured, and the header
		// must describe what was actually written.
		$patched = $this->local_header( $name, $method, $dos, $checksum, $compressed, $read, $zip64 );

		fseek( $this->handle, $start );
		$this->put( $patched );
		fseek( $this->handle, $end );

		$this->state['cd'] = $this->append_directory_record( $name, $method, $dos, $checksum, $compressed, $read, $start );

		$this->state['offset']  = $end;
		$this->state['entries'] = (int) $this->state['entries'] + 1;

		if ( $zip64 || $read >= self::LIMIT_32 || $compressed >= self::LIMIT_32 || $end >= self::LIMIT_32 ) {
			$this->state['zip64'] = true;
		}

		return $end - $start;
	}

	/**
	 * @param string $bytes Data to write.
	 * @throws \RuntimeException When the write is short, which means a full disk.
	 */
	private function put( $bytes ) {
		$written = fwrite( $this->handle, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		if ( false === $written || $written < strlen( $bytes ) ) {
			throw new \RuntimeException( __( 'Could not write to the package archive. The disk may be full.', 'sitecarry' ) );
		}
	}

	/**
	 * @param string $name       Entry name.
	 * @param int    $method     Compression method.
	 * @param int    $dos        DOS-format timestamp.
	 * @param int    $crc        CRC-32 of the contents.
	 * @param int    $compressed Stored size.
	 * @param int    $size       Original size.
	 * @param bool   $zip64      Whether to reserve the 64-bit fields.
	 * @return string
	 */
	private function local_header( $name, $method, $dos, $crc, $compressed, $size, $zip64 ) {
		$extra = '';

		if ( $zip64 ) {
			// 0x0001 is the ZIP64 extended information field. Both sizes are always
			// present in the local header's copy of it.
			$extra = pack( 'vv', 0x0001, 16 ) . self::pack64( $size ) . self::pack64( $compressed );
		}

		return "PK\x03\x04"
			. pack(
				'vvvVVVVvv',
				$zip64 ? self::VERSION_ZIP64 : self::VERSION_BASE,
				0,
				$method,
				$dos,
				$crc,
				$zip64 ? self::LIMIT_32 : $compressed,
				$zip64 ? self::LIMIT_32 : $size,
				strlen( $name ),
				strlen( $extra )
			)
			. $name
			. $extra;
	}

	/**
	 * Appends this entry's central directory record to the side file.
	 *
	 * Kept out of the job state on purpose: fifty thousand entries would be
	 * megabytes of JSON rewritten on every single tick.
	 *
	 * @param string $name       Entry name.
	 * @param int    $method     Compression method.
	 * @param int    $dos        DOS-format timestamp.
	 * @param int    $crc        CRC-32.
	 * @param int    $compressed Stored size.
	 * @param int    $size       Original size.
	 * @param int    $offset     Where the local header begins.
	 * @return int New total byte length of the central-directory side file.
	 * @throws \RuntimeException When the record cannot be stored.
	 */
	private function append_directory_record( $name, $method, $dos, $crc, $compressed, $size, $offset ) {
		$extra = '';
		$needs = $size >= self::LIMIT_32 || $compressed >= self::LIMIT_32 || $offset >= self::LIMIT_32;

		if ( $needs ) {
			// Only the fields that actually overflowed are included, in a fixed order.
			$body = '';

			if ( $size >= self::LIMIT_32 ) {
				$body .= self::pack64( $size );
			}

			if ( $compressed >= self::LIMIT_32 ) {
				$body .= self::pack64( $compressed );
			}

			if ( $offset >= self::LIMIT_32 ) {
				$body .= self::pack64( $offset );
			}

			$extra = pack( 'vv', 0x0001, strlen( $body ) ) . $body;
		}

		$record = "PK\x01\x02"
			. pack(
				'vvvvVVVVvvvvvVV',
				$needs ? self::VERSION_ZIP64 : self::VERSION_BASE,
				$needs ? self::VERSION_ZIP64 : self::VERSION_BASE,
				0,
				$method,
				$dos,
				$crc,
				$compressed >= self::LIMIT_32 ? self::LIMIT_32 : $compressed,
				$size >= self::LIMIT_32 ? self::LIMIT_32 : $size,
				strlen( $name ),
				strlen( $extra ),
				0,
				0,
				0,
				0,
				$offset >= self::LIMIT_32 ? self::LIMIT_32 : $offset
			)
			. $name
			. $extra;

		$appended = file_put_contents( $this->directory_path, $record, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		if ( false === $appended || $appended < strlen( $record ) ) {
			throw new \RuntimeException( __( 'Could not record an entry in the package index. The disk may be full.', 'sitecarry' ) );
		}

		// The checkpoint length advances only after the record is fully written, so
		// resume can truncate cd.bin back to exactly the entries archive.zip still holds.
		return (int) $this->state['cd'] + $appended;
	}

	/**
	 * Seals the archive: appends the central directory and the end record.
	 *
	 * @throws \RuntimeException When the archive cannot be finished.
	 */
	public function close() {
		$this->open();

		$start   = (int) $this->state['offset'];
		$entries = (int) $this->state['entries'];

		// The index's length comes from the running total this class keeps, never from
		// a stat of the file.
		// PHP caches stat results per path, and nothing here invalidates that cache:
		// a tick that stat'ed cd.bin on resume and then appended more records would
		// read back the pre-append length, write it into the end-of-central-directory
		// record, and produce an archive every zip reader rejects as inconsistent.
		// It only ever happened on sites big enough to need more than one tick.
		$size = (int) $this->state['cd'];

		if ( $size > 0 ) {
			$directory = fopen( $this->directory_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

			if ( false === $directory ) {
				throw new \RuntimeException( __( 'Could not read the package index.', 'sitecarry' ) );
			}

			// Streamed rather than read whole: the directory for a large site is
			// several megabytes, and there is no reason to hold it. Exactly $size
			// bytes are copied, so what the end record claims and what was written
			// cannot drift apart.
			$remaining = $size;

			while ( $remaining > 0 ) {
				$chunk = fread( $directory, (int) min( self::READ_CHUNK, $remaining ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Streams the archive in fixed chunks; WP_Filesystem has no streaming read and would load the whole file into memory.

				if ( false === $chunk || '' === $chunk ) {
					throw new \RuntimeException( __( 'The package index is shorter than the backup recorded; the archive cannot be closed safely.', 'sitecarry' ) );
				}

				$this->put( $chunk );

				$remaining -= strlen( $chunk );
			}

			fclose( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		$zip64 = $this->state['zip64'] || $entries >= 0xFFFF || $start >= self::LIMIT_32 || $size >= self::LIMIT_32;

		if ( $zip64 ) {
			$end = $start + $size;

			// ZIP64 end record, then the locator that points a reader at it.
			$this->put(
				"PK\x06\x06" . self::pack64( 44 )
					. pack( 'vv', self::VERSION_ZIP64, self::VERSION_ZIP64 )
					. pack( 'VV', 0, 0 )
					. self::pack64( $entries ) . self::pack64( $entries )
					. self::pack64( $size ) . self::pack64( $start )
			);

			$this->put( "PK\x06\x07" . pack( 'V', 0 ) . self::pack64( $end ) . pack( 'V', 1 ) );
		}

		$this->put(
			"PK\x05\x06"
			. pack(
				'vvvvVVv',
				0,
				0,
				$entries >= 0xFFFF ? 0xFFFF : $entries,
				$entries >= 0xFFFF ? 0xFFFF : $entries,
				$size >= self::LIMIT_32 ? self::LIMIT_32 : $size,
				$start >= self::LIMIT_32 ? self::LIMIT_32 : $start,
				0
			)
		);

		$this->release();
	}

	/**
	 * @param int $value Number up to 2^63.
	 * @return string Eight bytes, little-endian.
	 */
	private static function pack64( $value ) {
		return pack( 'VV', $value & 0xFFFFFFFF, ( $value >> 32 ) & 0xFFFFFFFF );
	}

	/**
	 * Converts a timestamp to the MS-DOS form ZIP has used since 1989.
	 *
	 * @param int $timestamp Unix time.
	 * @return int
	 */
	public static function dos_time( $timestamp ) {
		$parts = getdate( $timestamp > 315532800 ? (int) $timestamp : 315532800 );

		return ( ( $parts['year'] - 1980 ) << 25 )
			| ( $parts['mon'] << 21 )
			| ( $parts['mday'] << 16 )
			| ( $parts['hours'] << 11 )
			| ( $parts['minutes'] << 5 )
			| ( (int) ( $parts['seconds'] / 2 ) );
	}
}
