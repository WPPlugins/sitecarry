<?php
/**
 * Notifications screen.
 *
 * @package Sitecarry
 *
 * @var array $settings Stored settings.
 * @var bool  $saved    Whether settings were just saved.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * This file is required from inside a render method, so everything it declares is
 * a local variable of that method — nothing here is ever a global. The sniff reads
 * the file on its own and cannot know that.
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

?>
<div class="wrap sitecarry-wrap">
	<header class="sitecarry-head">
		<div>
			<h1><?php esc_html_e( 'Notifications', 'sitecarry' ); ?></h1>
			<p class="sitecarry-lede"><?php esc_html_e( 'A backup that stops running is only a problem once you need it. This is how you find out sooner.', 'sitecarry' ); ?></p>
		</div>
		<span class="sitecarry-version"><?php echo esc_html( 'Sitecarry ' . SITECARRY_VERSION ); ?></span>
	</header>

	<?php if ( $saved ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'sitecarry' ); ?></p></div>
	<?php endif; ?>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="sitecarry_settings">
		<input type="hidden" name="screen" value="sitecarry-notifications">
		<?php wp_nonce_field( 'sitecarry_settings' ); ?>

		<section class="sitecarry-card sitecarry-section">
			<div class="sitecarry-section-intro">
				<h2><?php esc_html_e( 'Where to send it', 'sitecarry' ); ?></h2>
				<p><?php esc_html_e( 'Email from this site, a Slack or Discord channel, or both. Failures only is the setting that stays read.', 'sitecarry' ); ?></p>
			</div>
			<div class="sitecarry-section-body">
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="scy-notify"><?php esc_html_e( 'Notify me', 'sitecarry' ); ?></label></th>
				<td>
					<select name="notify" id="scy-notify">
						<option value="failures" <?php selected( $settings['notify'], 'failures' ); ?>>
							<?php esc_html_e( 'Only when a backup fails', 'sitecarry' ); ?>
						</option>
						<option value="always" <?php selected( $settings['notify'], 'always' ); ?>>
							<?php esc_html_e( 'After every backup', 'sitecarry' ); ?>
						</option>
						<option value="never" <?php selected( $settings['notify'], 'never' ); ?>>
							<?php esc_html_e( 'Never', 'sitecarry' ); ?>
						</option>
					</select>
					<p class="description">
						<?php esc_html_e( 'Failures only is the useful setting. A message after every successful backup stops being read within a fortnight — and the one that mattered goes unread with it.', 'sitecarry' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="scy-notify-email"><?php esc_html_e( 'Email', 'sitecarry' ); ?></label></th>
				<td>
					<input type="email" name="notify_email" id="scy-notify-email" class="regular-text"
						value="<?php echo esc_attr( (string) $settings['notify_email'] ); ?>"
						placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
					<p class="description"><?php esc_html_e( 'Leave empty to use the site administrator address.', 'sitecarry' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="scy-notify-webhook"><?php esc_html_e( 'Slack or Discord', 'sitecarry' ); ?></label></th>
				<td>
					<input type="url" name="notify_webhook" id="scy-notify-webhook" class="regular-text"
						value="<?php echo esc_attr( (string) $settings['notify_webhook'] ); ?>"
						placeholder="https://hooks.slack.com/services/…">
					<p class="description">
						<?php esc_html_e( 'Optional incoming webhook URL. Slack and Discord URLs both work — paste either. HTTPS only, since the message names the site and can quote an error.', 'sitecarry' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Check it works', 'sitecarry' ); ?></th>
				<td>
					<button type="button" class="button" id="sitecarry-test-notify">
						<?php esc_html_e( 'Send a test', 'sitecarry' ); ?>
					</button>
					<span id="sitecarry-notify-result" class="sitecarry-test-result"></span>
					<p class="description"><?php esc_html_e( 'Uses the saved settings, so save first.', 'sitecarry' ); ?></p>
				</td>
			</tr>
		</table>
			</div>
		</section>

		<div class="sitecarry-save"><?php submit_button( __( 'Save settings', 'sitecarry' ) ); ?></div>
	</form>
</div>
