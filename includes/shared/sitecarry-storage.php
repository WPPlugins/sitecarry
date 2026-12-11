<?php
/**
 * What a remote destination has to be able to do.
 *
 * Namespace-free and WordPress-free: the restore installer inlines these so it can
 * reach storage on a server where WordPress no longer exists.
 *
 * @package Sitecarry
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The contract is shaped around one hard requirement: **a transfer must survive
 * being cut off**. Nothing here may assume it can move a whole archive in one PHP
 * request, so an upload is begin → many sends → complete, and a download reports
 * whether it finished rather than blocking until it does.
 *
 * The three providers reach that differently — S3 has multipart uploads, Drive has
 * resumable sessions, FTP has a byte offset — and the differences stay inside the
 * implementations. Everything above them just moves the next chunk.
 *
 * Failures throw. WP_Error does not exist inside the installer, and a transfer that
 * quietly returns false is how a restore ends up with half a file.
 */
interface Sitecarry_Storage {

	/**
	 * @return string Name for the operator, e.g. "Amazon S3".
	 */
	public function label();

	/**
	 * @param string $name Package file name.
	 * @return string The remote identifier this file should have.
	 */
	public function key_for( $name );

	/**
	 * @return int Bytes to move per request.
	 */
	public function chunk_size();

	/**
	 * Whether the standalone installer can pull archives back from here.
	 *
	 * False for destinations whose credentials cannot safely be written into a file
	 * in somebody's web root — Google Drive, whose token is worth more than the
	 * backup. A restore running inside WordPress already holds those credentials, so
	 * it fetches from every destination and does not consult this.
	 *
	 * @return bool
	 */
	public function can_fetch();

	/**
	 * Opens an upload.
	 *
	 * @param string $key   Remote identifier.
	 * @param int    $total Total bytes to be sent.
	 * @return string Opaque session token, or an empty string when none is needed.
	 * @throws RuntimeException On failure.
	 */
	public function begin( $key, $total );

	/**
	 * Sends one chunk.
	 *
	 * @param string $key     Remote identifier.
	 * @param string $session Token from begin().
	 * @param int    $number  Chunk number, starting at 1.
	 * @param int    $offset  Byte offset of this chunk within the whole.
	 * @param string $chunk   The bytes.
	 * @param int    $total   Total bytes.
	 * @return string Receipt to hand back to complete(), or an empty string.
	 * @throws RuntimeException On failure.
	 */
	public function send( $key, $session, $number, $offset, $chunk, $total );

	/**
	 * Closes an upload.
	 *
	 * @param string $key      Remote identifier.
	 * @param string $session  Token from begin().
	 * @param array  $receipts Receipts from send(), in order.
	 * @param int    $total    Total bytes sent.
	 * @return string The final remote identifier, which some providers only learn now.
	 * @throws RuntimeException On failure.
	 */
	public function complete( $key, $session, array $receipts, $total );

	/**
	 * Abandons an upload, so a half-sent archive does not linger and bill.
	 *
	 * @param string $key     Remote identifier.
	 * @param string $session Token from begin().
	 */
	public function abort( $key, $session );

	/**
	 * @param string $key Remote identifier.
	 * @throws RuntimeException On failure.
	 */
	public function delete( $key );

	/**
	 * Downloads towards a local file, appending, until finished or out of time.
	 *
	 * The target is written to directly and the bytes already there are the resume
	 * point, so no offset has to be kept in step with the file.
	 *
	 * @param string $key      Remote identifier.
	 * @param string $target   Local path to append to.
	 * @param float  $deadline Stop by this time.
	 * @return bool True when the whole file has arrived.
	 * @throws RuntimeException On failure.
	 */
	public function fetch_into( $key, $target, $deadline );

	/**
	 * Proves the credentials can do what a backup needs — which listing does not.
	 *
	 * @throws RuntimeException When the destination is unusable.
	 */
	public function test();
}

/**
 * The destination refused who we are, rather than failing for a moment.
 *
 * A revoked Google sign-in, S3 keys that were deleted, an FTP password that was
 * changed: retrying will not help, and every backup until someone acts stays on
 * the server. Kept apart from a dropped connection so the plugin can say so at
 * once instead of at the next failed backup.
 */
class Sitecarry_Auth_Exception extends RuntimeException {
}
