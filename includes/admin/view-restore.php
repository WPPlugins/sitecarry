<?php
/**
 * Restore screen: bring a package in from a file, a migration link, or this server.
 *
 * @package Sitecarry
 *
 * @var string $screen Menu slug.
 * @var array  $pill   Header pill.
 * @var string $site   This site's host.
 */

use Dotance\Sitecarry\Admin\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- locals of the render method that includes this file.

$steps = array(
	__( 'Package', 'sitecarry' ),
	__( 'Key', 'sitecarry' ),
	__( 'Restore', 'sitecarry' ),
);

?>
<div class="wrap sitecarry-wrap">
	<?php require SITECARRY_PLUGIN_DIR . 'includes/admin/partial-header.php'; ?>

	<div class="sitecarry-main">
		<div class="sitecarry-title">
			<div>
				<h1><?php esc_html_e( 'Restore', 'sitecarry' ); ?></h1>
				<p class="sitecarry-lede"><?php esc_html_e( 'Bring a site back from a package: upload it, or pull it from another site.', 'sitecarry' ); ?></p>
			</div>
		</div>

		<div class="sitecarry-imp-cols">
			<section class="sitecarry-card sitecarry-imp-main" id="scy-card">
				<?php // A restore that stopped is offered first: carrying it on is almost always what is wanted. ?>
				<div class="sitecarry-callout is-bad sitecarry-imp-stopped" id="scy-stopped" role="alert" hidden>
					<?php Icons::render( 'alert', 20, 2.2 ); ?>
					<span><strong id="scy-stopped-title"></strong><br><span id="scy-stopped-text"></span></span>
					<button type="button" class="sitecarry-btn sitecarry-btn-primary" id="scy-stopped-resume"><?php Icons::render( 'rotate', 16, 2.2 ); ?><?php esc_html_e( 'Resume', 'sitecarry' ); ?></button>
				</div>

				<ol class="sitecarry-stepper sitecarry-imp-steps" id="scy-steps" aria-label="<?php esc_attr_e( 'Progress', 'sitecarry' ); ?>">
					<?php foreach ( $steps as $index => $label ) : ?>
						<li data-step="<?php echo esc_attr( (string) $index ); ?>"><i><?php echo esc_html( (string) ( $index + 1 ) ); ?></i><span><?php echo esc_html( $label ); ?></span></li>
					<?php endforeach; ?>
				</ol>

				<?php // Step 1: where is the package? ?>
				<div class="sitecarry-imp-pane" id="scy-s1">
					<h2><?php esc_html_e( 'Where is the package?', 'sitecarry' ); ?></h2>
					<div class="sitecarry-seg" role="radiogroup" aria-label="<?php esc_attr_e( 'Where the package is', 'sitecarry' ); ?>">
						<label><input class="sitecarry-visually-hidden" type="radio" name="scy-source" value="upload" checked><span><?php esc_html_e( 'Upload a file', 'sitecarry' ); ?></span></label>
						<label><input class="sitecarry-visually-hidden" type="radio" name="scy-source" value="link"><span><?php esc_html_e( 'Migration link', 'sitecarry' ); ?></span></label>
						<label><input class="sitecarry-visually-hidden" type="radio" name="scy-source" value="server"><span><?php esc_html_e( 'On this server', 'sitecarry' ); ?></span></label>
					</div>

					<div class="sitecarry-imp-source" id="scy-src-upload">
						<div class="sitecarry-imp-drop" id="scy-drop">
							<span class="sitecarry-imp-drop-icon"><?php Icons::render( 'upload', 27, 2.1 ); ?></span>
							<strong><?php esc_html_e( 'Drop the archive here', 'sitecarry' ); ?></strong>
							<p><?php
								printf(
									/* translators: %s: the file ending, in code. */
									esc_html__( 'It ends in %s. Any size: it goes up in small pieces and carries on if the connection drops.', 'sitecarry' ),
									'<code>_archive.zip</code>'
								);
							?></p>
							<label class="sitecarry-btn sitecarry-btn-primary sitecarry-btn-big" for="scy-file"><?php Icons::render( 'folder', 16, 2.2 ); ?><?php esc_html_e( 'Choose a file', 'sitecarry' ); ?></label>
							<input type="file" id="scy-file" class="sitecarry-visually-hidden" accept=".zip,application/zip">
						</div>
						<p class="sitecarry-imp-hint"><?php Icons::render( 'info', 16, 2.2 ); ?><span><?php
							printf(
								/* translators: %s: a folder, in code. */
								esc_html__( 'Too big for your browser? Put the file in %s by FTP, then open "On this server" and scan.', 'sitecarry' ),
								'<code>' . esc_html( 'wp-content/uploads/sitecarry/' ) . '</code>'
							);
						?></span></p>
					</div>

					<div class="sitecarry-imp-source" id="scy-src-link" hidden>
						<label class="sitecarry-field"><span><?php esc_html_e( 'Migration link', 'sitecarry' ); ?></span>
							<input type="text" id="scy-link" class="sitecarry-mono" placeholder="https://the-other-site.com/?sitecarry-pull=…" autocomplete="off" spellcheck="false">
						</label>
						<label class="sitecarry-field"><span><?php esc_html_e( 'Key', 'sitecarry' ); ?></span>
							<input type="text" id="scy-link-key" class="sitecarry-mono" placeholder="carry-xxxx-xxxx-xxxx" autocomplete="off" spellcheck="false">
							<span class="sitecarry-hint"><?php esc_html_e( 'The link works once and only for a limited time. The key is the restore passphrase of the package; it is never sent to the other site, only used to prove you have it.', 'sitecarry' ); ?></span>
						</label>
						<div class="sitecarry-callout is-bad" id="scy-link-error" role="alert" hidden><?php Icons::render( 'alert', 19, 2.2 ); ?><span></span></div>
						<div class="sitecarry-callout is-ok" id="scy-link-found" hidden><?php Icons::render( 'check', 19, 2.6 ); ?><span><strong></strong><br><span></span><br><span><?php esc_html_e( 'It comes straight from that server to this one. Nothing is downloaded to your computer.', 'sitecarry' ); ?></span></span></div>
						<div class="sitecarry-imp-actions">
							<button type="button" class="sitecarry-btn" id="scy-link-check"><?php Icons::render( 'link', 16, 2.2 ); ?><?php esc_html_e( 'Check link', 'sitecarry' ); ?></button>
							<button type="button" class="sitecarry-btn sitecarry-btn-primary" id="scy-link-go" hidden><?php Icons::render( 'download', 16, 2.2 ); ?><?php esc_html_e( 'Download and continue', 'sitecarry' ); ?></button>
						</div>
						<p class="sitecarry-imp-note"><?php esc_html_e( 'If the download is interrupted, the same link carries on from where it stopped.', 'sitecarry' ); ?></p>
					</div>

					<div class="sitecarry-imp-source" id="scy-src-server" hidden>
						<div class="sitecarry-imp-actions">
							<button type="button" class="sitecarry-btn" id="scy-scan"><?php Icons::render( 'rotate', 16, 2.2 ); ?><?php esc_html_e( 'Scan this server', 'sitecarry' ); ?></button>
						</div>
						<ul class="sitecarry-imp-packages" id="scy-packages"></ul>
						<p class="sitecarry-imp-note" id="scy-scan-note"></p>
					</div>
				</div>

				<?php // Upload or download in progress. ?>
				<div class="sitecarry-imp-pane" id="scy-xfer" hidden>
					<h2 id="scy-xfer-title"></h2>
					<div class="sitecarry-imp-file">
						<span class="sitecarry-imp-file-icon"><?php Icons::render( 'archive', 20, 2.1 ); ?></span>
						<div>
							<span class="sitecarry-mono" id="scy-xfer-name"></span>
							<span id="scy-xfer-size"></span>
						</div>
						<div class="sitecarry-imp-file-actions">
							<button type="button" class="sitecarry-btn sitecarry-btn-sm" id="scy-xfer-pause"><?php esc_html_e( 'Pause', 'sitecarry' ); ?></button>
							<button type="button" class="sitecarry-btn sitecarry-btn-sm" id="scy-xfer-cancel"><?php esc_html_e( 'Cancel', 'sitecarry' ); ?></button>
						</div>
					</div>
					<div class="sitecarry-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-label="<?php esc_attr_e( 'Transfer progress', 'sitecarry' ); ?>"><span id="scy-xfer-fill"></span></div>
					<div class="sitecarry-imp-meta"><span id="scy-xfer-stat"></span></div>
					<div class="sitecarry-callout is-bad" id="scy-xfer-error" role="alert" hidden><?php Icons::render( 'alert', 19, 2.2 ); ?><span></span></div>
					<p class="sitecarry-imp-note" id="scy-xfer-note"></p>
				</div>

				<?php // Step 2: is this the right package, and is the key right? ?>
				<div class="sitecarry-imp-pane" id="scy-s2" hidden>
					<h2><?php esc_html_e( 'Is this the right package?', 'sitecarry' ); ?></h2>
					<div class="sitecarry-imp-package">
						<span class="sitecarry-imp-file-icon"><?php Icons::render( 'archive', 22, 2.1 ); ?></span>
						<div>
							<strong id="scy-pkg-when"></strong>
							<span class="sitecarry-mono" id="scy-pkg-name"></span>
						</div>
						<span class="sitecarry-pill is-good" id="scy-pkg-whole"><?php esc_html_e( 'Zip is whole', 'sitecarry' ); ?></span>
					</div>
					<dl class="sitecarry-imp-facts">
						<div><dt><?php esc_html_e( 'From', 'sitecarry' ); ?></dt><dd id="scy-pkg-from"></dd></div>
						<div><dt><?php esc_html_e( 'Files', 'sitecarry' ); ?></dt><dd id="scy-pkg-files"></dd></div>
						<div><dt><?php esc_html_e( 'Size', 'sitecarry' ); ?></dt><dd id="scy-pkg-size"></dd></div>
						<div><dt><?php esc_html_e( 'WordPress', 'sitecarry' ); ?></dt><dd id="scy-pkg-wp"></dd></div>
					</dl>

					<label class="sitecarry-field"><span><?php esc_html_e( 'Key (the restore passphrase)', 'sitecarry' ); ?></span>
						<span class="sitecarry-copyrow">
							<input type="text" id="scy-key" class="sitecarry-mono" placeholder="carry-xxxx-xxxx-xxxx" autocomplete="off" spellcheck="false">
							<span class="sitecarry-pill" id="scy-key-state"></span>
						</span>
						<span class="sitecarry-hint"><?php esc_html_e( 'Checked against the package itself. The key is never sent anywhere else.', 'sitecarry' ); ?></span>
					</label>

					<div class="sitecarry-imp-checks-head"><h3><?php esc_html_e( 'Checked for this site', 'sitecarry' ); ?></h3></div>
					<ul class="sitecarry-imp-checks" id="scy-checks"></ul>

					<div class="sitecarry-imp-actions is-split">
						<button type="button" class="sitecarry-btn" id="scy-back"><?php esc_html_e( 'Back', 'sitecarry' ); ?></button>
						<button type="button" class="sitecarry-btn sitecarry-btn-primary sitecarry-btn-big" id="scy-review" disabled><?php esc_html_e( 'Continue to review', 'sitecarry' ); ?><?php Icons::render( 'arrow', 16, 2.2 ); ?></button>
					</div>
				</div>

				<?php // The restore itself. ?>
				<div class="sitecarry-imp-pane" id="scy-run" hidden>
					<div class="sitecarry-imp-run-head">
						<span class="sitecarry-dialog-icon"><?php Icons::render( 'rotate', 22, 2.1 ); ?></span>
						<div>
							<h2><?php esc_html_e( 'Restoring this site', 'sitecarry' ); ?></h2>
							<p><?php esc_html_e( 'Keep this page open. Nothing live is touched until the new database is in place.', 'sitecarry' ); ?></p>
						</div>
					</div>
					<div class="sitecarry-imp-now">
						<div><strong id="scy-run-label"></strong><span id="scy-run-step"></span></div>
						<div class="sitecarry-bar is-indeterminate" id="scy-run-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-label="<?php esc_attr_e( 'Restore progress', 'sitecarry' ); ?>"><span id="scy-run-fill"></span></div>
						<span id="scy-run-count"></span>
					</div>
					<ol class="sitecarry-imp-list" id="scy-run-list"></ol>
					<div class="sitecarry-callout is-bad" id="scy-run-fail" role="alert" hidden><?php Icons::render( 'alert', 19, 2.2 ); ?><span></span></div>
					<div class="sitecarry-imp-actions">
						<button type="button" class="sitecarry-btn sitecarry-btn-primary" id="scy-run-resume" hidden><?php Icons::render( 'rotate', 16, 2.2 ); ?><?php esc_html_e( 'Resume', 'sitecarry' ); ?></button>
						<button type="button" class="sitecarry-btn" id="scy-run-reload" hidden><?php esc_html_e( 'Back to Restore', 'sitecarry' ); ?></button>
					</div>
				</div>

				<?php // Done. ?>
				<div class="sitecarry-imp-pane" id="scy-done" hidden>
					<div class="sitecarry-imp-run-head">
						<span class="sitecarry-imp-done-mark"><?php Icons::render( 'check', 28, 3 ); ?></span>
						<div>
							<h2><?php esc_html_e( 'The site is restored.', 'sitecarry' ); ?></h2>
							<p id="scy-done-lede"></p>
						</div>
					</div>
					<div class="sitecarry-imp-stats" id="scy-done-stats"></div>
					<div class="sitecarry-callout" id="scy-done-signout"><?php Icons::render( 'user', 22, 2.1 ); ?><span><strong><?php esc_html_e( 'You have been signed out, on purpose.', 'sitecarry' ); ?></strong><br><?php esc_html_e( 'This site\'s users are now the ones from the old site. Log in with the username and password its administrator used there.', 'sitecarry' ); ?></span></div>
					<div class="sitecarry-imp-actions">
						<a class="sitecarry-btn sitecarry-btn-primary sitecarry-btn-big" id="scy-done-login" href="<?php echo esc_url( wp_login_url() ); ?>"><?php Icons::render( 'logout', 16, 2.2 ); ?><?php esc_html_e( 'Go to the login page', 'sitecarry' ); ?></a>
						<a class="sitecarry-btn sitecarry-btn-big" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Open the site', 'sitecarry' ); ?></a>
					</div>
				</div>
			</section>

			<aside class="sitecarry-imp-side">
				<section class="sitecarry-card">
					<h2><?php esc_html_e( 'What you need', 'sitecarry' ); ?></h2>
					<ul class="sitecarry-imp-need">
						<li><span class="sitecarry-imp-need-icon"><?php Icons::render( 'archive', 16, 2.2 ); ?></span><span><strong><?php esc_html_e( 'The archive', 'sitecarry' ); ?></strong><em><?php esc_html_e( 'the _archive.zip file', 'sitecarry' ); ?></em></span><span class="sitecarry-pill is-accent"><?php esc_html_e( 'Required', 'sitecarry' ); ?></span></li>
						<li><span class="sitecarry-imp-need-icon"><?php Icons::render( 'key', 16, 2.2 ); ?></span><span><strong><?php esc_html_e( 'The key', 'sitecarry' ); ?></strong><em><?php esc_html_e( 'the restore passphrase, carry-xxxx-xxxx-xxxx', 'sitecarry' ); ?></em></span><span class="sitecarry-pill is-accent"><?php esc_html_e( 'Required', 'sitecarry' ); ?></span></li>
						<li><span class="sitecarry-imp-need-icon is-quiet"><?php Icons::render( 'file', 16, 2.2 ); ?></span><span><strong>installer.php</strong><em><?php esc_html_e( 'only for a server with no WordPress yet', 'sitecarry' ); ?></em></span><span class="sitecarry-pill"><?php esc_html_e( 'Not needed here', 'sitecarry' ); ?></span></li>
					</ul>
				</section>
				<div class="sitecarry-callout is-warn" id="scy-warn"><?php Icons::render( 'alert', 19, 2.2 ); ?><span><strong><?php esc_html_e( 'A restore replaces this whole site:', 'sitecarry' ); ?></strong> <?php esc_html_e( 'every file and the whole database. Nothing is changed until you confirm on the last step, and a backup of what is here now is offered first.', 'sitecarry' ); ?></span></div>
			</aside>
		</div>
	</div>

	<dialog class="sitecarry-dialog" id="scy-dialog" aria-labelledby="scy-dialog-title">
		<div class="sitecarry-dialog-head">
			<span class="sitecarry-dialog-icon"><?php Icons::render( 'rotate', 20, 2.2 ); ?></span>
			<h2 id="scy-dialog-title"></h2>
		</div>
		<div class="sitecarry-dialog-body">
			<div class="sitecarry-callout is-warn"><?php Icons::render( 'alert', 19, 2.2 ); ?><span id="scy-dialog-loss"></span></div>
			<label class="sitecarry-check-card">
				<input type="checkbox" id="scy-safety" checked>
				<span><strong><?php esc_html_e( 'Take a backup of this site as it is now, first', 'sitecarry' ); ?></strong>
				<span><?php esc_html_e( 'Recommended. It is the way back if the restore is not what you wanted.', 'sitecarry' ); ?></span></span>
			</label>
			<div class="sitecarry-imp-addresses" id="scy-dialog-addresses" hidden>
				<code id="scy-addr-from"></code><?php Icons::render( 'arrow', 16, 2.2 ); ?><code id="scy-addr-to"></code>
				<span><?php esc_html_e( 'addresses inside the content are changed for you', 'sitecarry' ); ?></span>
			</div>
			<div class="sitecarry-callout" id="scy-dialog-signout" hidden><?php Icons::render( 'user', 20, 2.1 ); ?><span><strong><?php esc_html_e( 'After the restore you are signed out.', 'sitecarry' ); ?></strong> <?php esc_html_e( 'The users are the old site\'s, and the account you are using now is not among them. You log in again as the old site\'s administrator.', 'sitecarry' ); ?></span></div>
		</div>
		<div class="sitecarry-dialog-foot">
			<span><?php esc_html_e( 'wp-config.php, your backups and Sitecarry itself are left exactly as they are.', 'sitecarry' ); ?></span>
			<div>
				<button type="button" class="sitecarry-btn" id="scy-dialog-cancel"><?php esc_html_e( 'Cancel', 'sitecarry' ); ?></button>
				<button type="button" class="sitecarry-btn sitecarry-btn-primary" id="scy-dialog-go"><?php Icons::render( 'rotate', 16, 2.2 ); ?><?php esc_html_e( 'Restore this site', 'sitecarry' ); ?></button>
			</div>
		</div>
	</dialog>
</div>
