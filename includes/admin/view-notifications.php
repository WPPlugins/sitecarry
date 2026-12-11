<?php
/**
 * Notifications screen.
 *
 * @package Sitecarry
 *
 * @var array  $settings Stored settings.
 * @var bool   $saved    Whether settings were just saved.
 * @var string $screen   Menu slug.
 * @var array  $pill     Header pill.
 */

use Dotance\Sitecarry\Admin\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * This file is required from inside a render method, so everything it declares is
 * a local variable of that method — nothing here is ever a global. The sniff reads
 * the file on its own and cannot know that.
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$modes = array(
	'failures' => array(
		__( 'Only when a backup fails', 'sitecarry' ),
		__( 'The setting that stays read. Failures only is the useful setting: a message after every successful backup stops being read within a fortnight — and the one that mattered goes unread with it.', 'sitecarry' ),
	),
	'always'   => array(
		__( 'After every backup', 'sitecarry' ),
		__( 'A message per run, success or failure.', 'sitecarry' ),
	),
	'never'    => array(
		__( 'Never', 'sitecarry' ),
		__( 'Check the Backups screen yourself.', 'sitecarry' ),
	),
);

$site = (string) get_bloginfo( 'name' );

?>
<div class="wrap sitecarry-wrap">
	<?php require SITECARRY_PLUGIN_DIR . 'includes/admin/partial-header.php'; ?>

	<form class="sitecarry-main" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="sitecarry_settings">
		<input type="hidden" name="screen" value="sitecarry-notifications">
		<?php wp_nonce_field( 'sitecarry_settings' ); ?>

		<div class="sitecarry-title">
			<div>
				<h1><?php esc_html_e( 'Notifications', 'sitecarry' ); ?></h1>
				<p class="sitecarry-lede"><?php esc_html_e( 'A backup that stops running is only a problem once you need it. This is how you find out sooner.', 'sitecarry' ); ?></p>
			</div>
		</div>

		<?php if ( $saved ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'sitecarry' ); ?></p></div>
		<?php endif; ?>

		<div class="sitecarry-cols">
			<section class="sitecarry-card sitecarry-col">
				<div>
					<h2><?php esc_html_e( 'Where to send it', 'sitecarry' ); ?></h2>
					<p class="sitecarry-card-sub"><?php esc_html_e( 'Email from this site, a Slack or Discord channel, or both. Failures only is the setting that stays read.', 'sitecarry' ); ?></p>
				</div>

				<div class="sitecarry-options" role="radiogroup" aria-label="<?php esc_attr_e( 'Notify me', 'sitecarry' ); ?>">
					<?php foreach ( $modes as $value => $mode ) : ?>
						<label class="sitecarry-option">
							<input type="radio" name="notify" value="<?php echo esc_attr( $value ); ?>" <?php checked( $settings['notify'], $value ); ?>>
							<span class="sitecarry-option-text">
								<strong>
									<?php echo esc_html( $mode[0] ); ?>
									<?php if ( 'failures' === $value ) : ?>
										<span class="sitecarry-pill is-tint"><?php esc_html_e( 'Recommended', 'sitecarry' ); ?></span>
									<?php endif; ?>
								</strong>
								<span><?php echo esc_html( $mode[1] ); ?></span>
							</span>
						</label>
					<?php endforeach; ?>
				</div>

				<div class="sitecarry-row">
					<div class="sitecarry-row-text">
						<strong><label for="scy-notify-late"><?php esc_html_e( 'Also tell me when a backup is late', 'sitecarry' ); ?></label></strong>
						<span><?php esc_html_e( 'When no backup has finished for longer than the schedule allows (daily: 2 days, weekly: 9 days). Checked once an hour. One message, then quiet until a backup works again.', 'sitecarry' ); ?></span>
					</div>
					<input class="sitecarry-toggle" type="checkbox" name="notify_late" id="scy-notify-late" value="1" <?php checked( ! empty( $settings['notify_late'] ) ); ?>>
				</div>
				<div class="sitecarry-row">
					<div class="sitecarry-row-text">
						<strong><label for="scy-notify-storage"><?php esc_html_e( 'Also tell me when storage stops working', 'sitecarry' ); ?></label></strong>
						<span><?php esc_html_e( 'Google Drive sign-in removed, S3 keys refused, FTP login failing, or a copy that does not match after upload. Sent the moment it happens, not at the next backup.', 'sitecarry' ); ?></span>
					</div>
					<input class="sitecarry-toggle" type="checkbox" name="notify_storage" id="scy-notify-storage" value="1" <?php checked( ! empty( $settings['notify_storage'] ) ); ?>>
				</div>

				<div class="sitecarry-fields">
					<label class="sitecarry-field"><span><?php esc_html_e( 'Email', 'sitecarry' ); ?></span>
						<input type="email" name="notify_email" id="scy-notify-email"
							value="<?php echo esc_attr( (string) $settings['notify_email'] ); ?>"
							placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
						<span class="sitecarry-hint"><?php esc_html_e( 'Leave empty to use the site administrator address.', 'sitecarry' ); ?></span></label>
					<label class="sitecarry-field"><span><?php esc_html_e( 'Slack or Discord', 'sitecarry' ); ?></span>
						<input type="url" name="notify_webhook" id="scy-notify-webhook"
							value="<?php echo esc_attr( (string) $settings['notify_webhook'] ); ?>"
							placeholder="https://hooks.slack.com/services/…">
						<span class="sitecarry-hint"><?php esc_html_e( 'Optional incoming webhook URL. Slack and Discord URLs both work — paste either. HTTPS only, since the message names the site and can quote an error.', 'sitecarry' ); ?></span></label>
				</div>

				<div class="sitecarry-row">
					<div class="sitecarry-row-text">
						<strong><label for="scy-notify-passphrase"><?php esc_html_e( 'Include the restore passphrase in the email', 'sitecarry' ); ?></label></strong>
						<span><?php esc_html_e( 'The passphrase lives only on this server, so a server that is lost takes it along. The email is the one copy that is not on it. It is never sent to Slack or Discord.', 'sitecarry' ); ?></span>
					</div>
					<input class="sitecarry-toggle" type="checkbox" name="notify_passphrase" id="scy-notify-passphrase" value="1" <?php checked( ! empty( $settings['notify_passphrase'] ) ); ?>>
				</div>

				<div class="sitecarry-row">
					<div class="sitecarry-row-text">
						<strong><?php esc_html_e( 'Check it works', 'sitecarry' ); ?></strong>
						<span><?php esc_html_e( 'Uses the saved settings, so save first.', 'sitecarry' ); ?></span>
					</div>
					<div class="sitecarry-row-control">
						<button type="button" class="sitecarry-btn" id="sitecarry-test-notify"><?php Icons::render( 'send', 16, 2.2 ); ?><?php esc_html_e( 'Send a test', 'sitecarry' ); ?></button>
					</div>
				</div>
				<span id="sitecarry-notify-result" class="sitecarry-test-result" role="status" aria-live="polite"></span>
			</section>

			<aside class="sitecarry-mail">
				<p class="sitecarry-mail-eyebrow"><?php esc_html_e( 'What an email looks like', 'sitecarry' ); ?></p>
				<div class="sitecarry-mail-card">
					<div class="sitecarry-mail-head">
						<span>
							<?php
							/* translators: %s: the site name. */
							echo esc_html( sprintf( __( 'From %s', 'sitecarry' ), $site ) );
							?>
						</span>
						<strong>
							<?php
							/* translators: %s: the site name. */
							echo esc_html( sprintf( __( '[Backup failed] %s', 'sitecarry' ), $site ) );
							?>
						</strong>
					</div>
					<div class="sitecarry-mail-body">
						<span class="sitecarry-pill is-bad sitecarry-self-start"><?php Icons::render( 'alert', 13, 2.4 ); ?><?php esc_html_e( 'Backup failed', 'sitecarry' ); ?></span>
						<p><?php esc_html_e( 'The backup did not finish. It stopped while uploading, and says why:', 'sitecarry' ); ?></p>
						<pre class="sitecarry-code"><?php esc_html_e( 'Google Drive rejected the request (HTTP 403): the storage quota is full.', 'sitecarry' ); ?></pre>
						<p><?php esc_html_e( 'Below that, every message lists your newest backups: when each was taken, its size, where it is stored and a link to the file, its checksum, and the restore passphrase. So if the site itself will not open, everything needed to find the backup is already in your inbox.', 'sitecarry' ); ?></p>
						<p class="sitecarry-card-sub"><?php esc_html_e( 'Installer.php is made on the Backups screen and is never attached to an email, so download it while the site still works.', 'sitecarry' ); ?></p>
					</div>
				</div>
			</aside>
		</div>

		<div class="sitecarry-savebar">
			<span class="sitecarry-savebar-note"><?php esc_html_e( 'Changes apply when you save.', 'sitecarry' ); ?></span>
			<button type="submit" class="sitecarry-btn sitecarry-btn-primary"><?php esc_html_e( 'Save settings', 'sitecarry' ); ?></button>
		</div>
	</form>
</div>
