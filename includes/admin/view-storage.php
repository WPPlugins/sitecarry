<?php
/**
 * Storage screen: where finished packages are sent.
 *
 * @package Sitecarry
 *
 * @var array  $settings    Stored settings.
 * @var bool   $saved       Whether settings were just saved.
 * @var string $drive_error A message from a failed Google handshake, or ''.
 * @var array  $packages    Job id => manifest, newest first.
 * @var string $screen      Menu slug.
 * @var array  $pill        Header pill.
 */

use Dotance\Sitecarry\Admin\Admin;
use Dotance\Sitecarry\Admin\Icons;
use Dotance\Sitecarry\Plugin;
use Dotance\Sitecarry\Storage\Storage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * This file is required from inside a render method, so everything it declares is
 * a local variable of that method — nothing here is ever a global. The sniff reads
 * the file on its own and cannot know that.
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$connected = '' !== (string) $settings['drive_refresh_token'];
$chosen    = (string) $settings['destination'];

/**
 * Hides a block unless it belongs to the destination currently chosen.
 *
 * Decided here rather than left to JavaScript. Rendering everything hidden and
 * relying on a script to reveal it means that if the script does not run — a
 * conflict, an optimiser, a stale cache — the settings are invisible with no way
 * to reach them at all. This way the page is right before any JavaScript, and the
 * script only handles switching between destinations.
 *
 * @param string $applies Space-separated destinations the block belongs to.
 * @return string ' hidden' or an empty string.
 */
$hidden = static function ( $applies ) use ( $chosen ) {
	return in_array( $chosen, explode( ' ', $applies ), true ) ? '' : ' hidden';
};

$destinations = array(
	'none'  => array( 'server', __( 'This server only', 'sitecarry' ), __( 'Packages stay in uploads. Fine for testing, not a backup plan.', 'sitecarry' ) ),
	'drive' => array( 'cloud', __( 'Google Drive', 'sitecarry' ), __( 'Connect in one click. Uploads go straight from your server to your Drive.', 'sitecarry' ) ),
	's3'    => array( 'db', __( 'Amazon S3 or compatible', 'sitecarry' ), __( 'Backblaze B2, Wasabi, DigitalOcean Spaces, MinIO, Google Cloud Storage.', 'sitecarry' ) ),
	'ftp'   => array( 'folder', __( 'FTP', 'sitecarry' ), __( 'Any FTP or FTPS server you already have.', 'sitecarry' ) ),
);

// Copies that exist away from this server, from what each package recorded about itself.
$sent       = array();
$sent_bytes = 0;

foreach ( $packages as $package_id => $manifest ) {
	if ( empty( $manifest['remote']['key'] ) ) {
		continue;
	}

	$sent[ $package_id ] = $manifest;
	$sent_bytes         += isset( $manifest['archive']['bytes'] ) ? (int) $manifest['archive']['bytes'] : 0;
}

$date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

?>
<div class="wrap sitecarry-wrap">
	<?php require SITECARRY_PLUGIN_DIR . 'includes/admin/partial-header.php'; ?>

	<form class="sitecarry-main" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="sitecarry_settings">
		<input type="hidden" name="screen" value="sitecarry-storage">
		<?php wp_nonce_field( 'sitecarry_settings' ); ?>

		<div class="sitecarry-title">
			<div>
				<h1><?php esc_html_e( 'Storage', 'sitecarry' ); ?></h1>
				<p class="sitecarry-lede"><?php esc_html_e( 'A backup that only exists on the server it protects is not really a backup. Send packages somewhere else as they are built.', 'sitecarry' ); ?></p>
			</div>
		</div>

		<?php if ( $saved ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'sitecarry' ); ?></p></div>
		<?php endif; ?>

		<?php if ( $drive_error ) : ?>
			<div class="notice notice-error"><p><?php echo esc_html( $drive_error ); ?></p></div>
		<?php endif; ?>

		<?php
		$storage_problem = \Dotance\Sitecarry\Health::storage_problem();

		if ( $storage_problem ) :
			$reconnect = 'drive' === $chosen
				? ( 'quick' === (string) $settings['drive_mode']
					? wp_nonce_url( admin_url( 'admin-post.php?action=sitecarry_drive_quick' ), 'sitecarry_drive_quick' )
					: wp_nonce_url( admin_url( 'admin-post.php?action=sitecarry_drive_connect' ), 'sitecarry_drive_connect' ) )
				: '';
			?>
			<div class="sitecarry-callout is-bad sitecarry-problem" role="alert">
				<?php Icons::render( 'alert', 20 ); ?>
				<div>
					<strong><?php echo esc_html( \Dotance\Sitecarry\Health::storage_headline( (string) $storage_problem['kind'], (string) $storage_problem['label'] ) ); ?></strong>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: date and time. */
							__( 'Since %s. New backups stay on this server until it is fixed; nothing at the destination was deleted.', 'sitecarry' ),
							wp_date( $date_format, (int) $storage_problem['at'] )
						)
					);
					?>
					<code class="sitecarry-problem-said"><?php echo esc_html( (string) $storage_problem['message'] ); ?></code>
					<?php
					$storage_advice = Storage::advice( (string) $storage_problem['message'] );

					if ( '' !== $storage_advice ) :
						?>
						<span class="sitecarry-problem-fix"><?php echo esc_html( $storage_advice ); ?></span>
					<?php elseif ( '' === $reconnect ) : ?>
						<span class="sitecarry-problem-fix"><?php esc_html_e( 'Check the settings below, save, and press Test connection.', 'sitecarry' ); ?></span>
					<?php endif; ?>
				</div>
				<?php if ( '' !== $reconnect && \Dotance\Sitecarry\Health::AUTH === $storage_problem['kind'] ) : ?>
					<a class="sitecarry-btn sitecarry-btn-primary sitecarry-btn-sm" href="<?php echo esc_url( $reconnect ); ?>"><?php esc_html_e( 'Reconnect Google Drive', 'sitecarry' ); ?></a>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<div class="sitecarry-dests" role="radiogroup" aria-label="<?php esc_attr_e( 'Where packages go', 'sitecarry' ); ?>">
			<?php foreach ( $destinations as $value => $destination ) : ?>
				<label class="sitecarry-dest">
					<input class="sitecarry-visually-hidden" type="radio" name="destination" value="<?php echo esc_attr( $value ); ?>" data-sitecarry-toggle <?php checked( $chosen, $value ); ?>>
					<span class="sitecarry-dest-head">
						<span class="sitecarry-dest-icon"><?php Icons::render( $destination[0], 20 ); ?></span>
						<span class="sitecarry-pill is-accent"><?php esc_html_e( 'In use', 'sitecarry' ); ?></span>
					</span>
					<strong><?php echo esc_html( $destination[1] ); ?></strong>
					<span><?php echo esc_html( $destination[2] ); ?></span>
				</label>
			<?php endforeach; ?>
		</div>

		<p class="sitecarry-hint">
			<?php esc_html_e( 'Uploaded after the package is built, as part of the same resumable job.', 'sitecarry' ); ?>
			<?php if ( 'none' === $chosen ) : ?>
				<strong><?php esc_html_e( 'Choose one to set it up.', 'sitecarry' ); ?></strong>
				<?php esc_html_e( 'Its settings appear here once you do.', 'sitecarry' ); ?>
			<?php endif; ?>
		</p>

		<div class="sitecarry-cols">
			<div class="sitecarry-col">

				<section class="sitecarry-destination sitecarry-card" data-destination="s3"<?php echo esc_attr( $hidden( 's3' ) ); ?>>
					<div>
						<h2><?php esc_html_e( 'Amazon S3', 'sitecarry' ); ?></h2>
						<p class="sitecarry-card-sub"><?php esc_html_e( 'Backblaze B2, Wasabi, DigitalOcean Spaces, MinIO and Google Cloud Storage all speak this — set their address in Endpoint.', 'sitecarry' ); ?></p>
					</div>

					<details class="sitecarry-guide">
						<summary><?php esc_html_e( 'How to set this up (about 5 minutes)', 'sitecarry' ); ?></summary>

						<ol>
							<li>
								<strong><?php esc_html_e( 'Make a bucket.', 'sitecarry' ); ?></strong>
								<?php esc_html_e( 'In the AWS console open S3 and create one. Leave "Block all public access" ON — a backup holds your whole database, and nobody but you should be able to read it. Note the region you picked.', 'sitecarry' ); ?>
							</li>
							<li>
								<strong><?php esc_html_e( 'Make a user for this site only.', 'sitecarry' ); ?></strong>
								<?php esc_html_e( 'In IAM create a user with no console access, and give it this policy. Replace YOUR-BUCKET. Do not use your root account keys — these can only touch this one bucket, so a leak costs you nothing else.', 'sitecarry' ); ?>
								<pre class="sitecarry-code">{
  "Version": "2012-10-17",
  "Statement": [{
    "Effect": "Allow",
    "Action": [
      "s3:PutObject",
      "s3:GetObject",
      "s3:DeleteObject",
      "s3:AbortMultipartUpload",
      "s3:ListBucketMultipartUploads",
      "s3:ListMultipartUploadParts"
    ],
    "Resource": "arn:aws:s3:::YOUR-BUCKET/*"
  }, {
    "Effect": "Allow",
    "Action": "s3:ListBucket",
    "Resource": "arn:aws:s3:::YOUR-BUCKET"
  }]
}</pre>
							</li>
							<li>
								<strong><?php esc_html_e( 'Create an access key for that user', 'sitecarry' ); ?></strong>
								<?php esc_html_e( 'and paste the key and secret below. The secret is shown once — if you lose it, make a new key.', 'sitecarry' ); ?>
							</li>
							<li>
								<strong><?php esc_html_e( 'Fill in Bucket and Region, leave Endpoint empty', 'sitecarry' ); ?></strong>
								<?php esc_html_e( 'for Amazon itself. Save, then press Test connection.', 'sitecarry' ); ?>
							</li>
						</ol>

						<p>
							<strong><?php esc_html_e( 'Using something other than Amazon?', 'sitecarry' ); ?></strong>
							<?php esc_html_e( 'Backblaze B2, Wasabi, DigitalOcean Spaces, MinIO and Google Cloud Storage all work. Everything above is the same, except you put their address in Endpoint — the origin only, no bucket and no path:', 'sitecarry' ); ?>
						</p>
						<ul class="sitecarry-list">
							<li><code>https://s3.us-west-004.backblazeb2.com</code> <?php esc_html_e( '— Backblaze B2', 'sitecarry' ); ?></li>
							<li><code>https://s3.eu-central-1.wasabisys.com</code> <?php esc_html_e( '— Wasabi', 'sitecarry' ); ?></li>
							<li><code>https://fra1.digitaloceanspaces.com</code> <?php esc_html_e( '— DigitalOcean Spaces', 'sitecarry' ); ?></li>
							<li><code>https://storage.googleapis.com</code> <?php esc_html_e( '— Google Cloud Storage, using its HMAC keys', 'sitecarry' ); ?></li>
						</ul>

						<p>
							<strong><?php esc_html_e( 'If Test connection fails:', 'sitecarry' ); ?></strong>
							<?php esc_html_e( '"SignatureDoesNotMatch" almost always means the Region is wrong for that bucket. "AccessDenied" means the policy is missing one of the actions above — most often the multipart ones, which only matter once a backup is large enough to be split.', 'sitecarry' ); ?>
						</p>
					</details>

					<div class="sitecarry-fields">
						<label class="sitecarry-field"><span><?php esc_html_e( 'Bucket', 'sitecarry' ); ?></span>
							<input type="text" name="s3_bucket" id="scy-bucket" value="<?php echo esc_attr( (string) $settings['s3_bucket'] ); ?>"></label>
						<label class="sitecarry-field"><span><?php esc_html_e( 'Region', 'sitecarry' ); ?></span>
							<input type="text" name="s3_region" id="scy-region" value="<?php echo esc_attr( (string) $settings['s3_region'] ); ?>" placeholder="eu-west-1"></label>
						<label class="sitecarry-field"><span><?php esc_html_e( 'Folder', 'sitecarry' ); ?></span>
							<input type="text" name="s3_prefix" id="scy-prefix" value="<?php echo esc_attr( (string) $settings['s3_prefix'] ); ?>" placeholder="backups/example.com">
							<span class="sitecarry-hint"><?php esc_html_e( 'Optional path inside the bucket.', 'sitecarry' ); ?></span></label>
						<label class="sitecarry-field"><span><?php esc_html_e( 'Endpoint', 'sitecarry' ); ?></span>
							<input type="text" name="s3_endpoint" id="scy-endpoint" value="<?php echo esc_attr( (string) $settings['s3_endpoint'] ); ?>" placeholder="https://s3.eu-central-1.wasabisys.com">
							<span class="sitecarry-hint"><?php esc_html_e( 'Leave empty for Amazon S3. Address only — no path.', 'sitecarry' ); ?></span></label>
						<label class="sitecarry-field"><span><?php esc_html_e( 'Access key', 'sitecarry' ); ?></span>
							<input type="text" name="s3_key" id="scy-key" autocomplete="off" value="<?php echo esc_attr( (string) $settings['s3_key'] ); ?>"></label>
						<label class="sitecarry-field"><span><?php esc_html_e( 'Secret key', 'sitecarry' ); ?></span>
							<input type="password" name="s3_secret" id="scy-secret" autocomplete="off"
								placeholder="<?php echo $settings['s3_secret'] ? esc_attr__( 'unchanged', 'sitecarry' ) : ''; ?>"></label>
					</div>
				</section>

				<section class="sitecarry-destination sitecarry-card" data-destination="ftp"<?php echo esc_attr( $hidden( 'ftp' ) ); ?>>
					<div>
						<h2><?php esc_html_e( 'FTP', 'sitecarry' ); ?></h2>
						<p class="sitecarry-card-sub"><?php esc_html_e( 'Plain FTP, on PHP\'s own support — no extra library. SFTP is not offered: it would need either an extension almost no host has, or a bundled crypto library as large as the SDK this plugin was built to avoid.', 'sitecarry' ); ?></p>
					</div>

					<details class="sitecarry-guide">
						<summary><?php esc_html_e( 'How to set this up (about 3 minutes)', 'sitecarry' ); ?></summary>

						<ol>
							<li>
								<strong><?php esc_html_e( 'Use a different server from this one.', 'sitecarry' ); ?></strong>
								<?php esc_html_e( 'Sending backups by FTP to the same hosting account they came from protects you from almost nothing — the point is a copy that survives this server. Another host, a home NAS or a cheap storage box all count.', 'sitecarry' ); ?>
							</li>
							<li>
								<strong><?php esc_html_e( 'Create an FTP account there', 'sitecarry' ); ?></strong>
								<?php esc_html_e( 'that can only see the backup folder. Your host\'s panel usually calls this a "restricted" or "per-folder" FTP user. Take the host, port, username and password from that panel.', 'sitecarry' ); ?>
							</li>
							<li>
								<strong><?php esc_html_e( 'Point Folder somewhere the web cannot reach.', 'sitecarry' ); ?></strong>
								<?php esc_html_e( 'Not public_html, not htdocs, not www. A package contains your entire database — anyone who guesses the address of a web-reachable backup owns the site. Sitecarry creates the folder if it is missing.', 'sitecarry' ); ?>
							</li>
							<li>
								<strong><?php esc_html_e( 'Leave both checkboxes on', 'sitecarry' ); ?></strong>
								<?php esc_html_e( 'unless something fails. Save, then press Test connection.', 'sitecarry' ); ?>
							</li>
						</ol>

						<p>
							<strong><?php esc_html_e( 'If Test connection fails:', 'sitecarry' ); ?></strong>
							<?php esc_html_e( 'A login that succeeds and then hangs is passive mode — turn it on. A refused connection is usually the port: 21 is plain FTP and FTP over TLS, while 22 is SFTP, which this is not. If TLS is refused outright the server does not offer it; ask your host to enable it before you settle for sending the password in clear.', 'sitecarry' ); ?>
						</p>
					</details>

					<div class="sitecarry-fields">
						<label class="sitecarry-field"><span><?php esc_html_e( 'Host', 'sitecarry' ); ?></span>
							<input type="text" name="ftp_host" id="scy-ftp-host" value="<?php echo esc_attr( (string) $settings['ftp_host'] ); ?>"></label>
						<label class="sitecarry-field"><span><?php esc_html_e( 'Port', 'sitecarry' ); ?></span>
							<input type="number" name="ftp_port" id="scy-ftp-port" min="1" max="65535" value="<?php echo esc_attr( (string) $settings['ftp_port'] ); ?>"></label>
						<label class="sitecarry-field"><span><?php esc_html_e( 'Username', 'sitecarry' ); ?></span>
							<input type="text" name="ftp_user" id="scy-ftp-user" autocomplete="off" value="<?php echo esc_attr( (string) $settings['ftp_user'] ); ?>"></label>
						<label class="sitecarry-field"><span><?php esc_html_e( 'Password', 'sitecarry' ); ?></span>
							<input type="password" name="ftp_password" id="scy-ftp-password" autocomplete="off"
								placeholder="<?php echo $settings['ftp_password'] ? esc_attr__( 'unchanged', 'sitecarry' ) : ''; ?>"></label>
						<label class="sitecarry-field is-wide"><span><?php esc_html_e( 'Folder', 'sitecarry' ); ?></span>
							<input type="text" name="ftp_path" id="scy-ftp-path" value="<?php echo esc_attr( (string) $settings['ftp_path'] ); ?>" placeholder="backups/example.com">
							<span class="sitecarry-hint"><?php esc_html_e( 'Created if it does not exist.', 'sitecarry' ); ?></span></label>
					</div>
					<div class="sitecarry-row">
						<div class="sitecarry-row-text">
							<strong><label for="scy-ftp-ssl"><?php esc_html_e( 'Use FTP over TLS', 'sitecarry' ); ?></label></strong>
							<span><strong><?php esc_html_e( 'Leave this on if the server allows it.', 'sitecarry' ); ?></strong> <?php esc_html_e( 'Without it, the password and the entire backup — your database included — cross the network in clear.', 'sitecarry' ); ?></span>
						</div>
						<input class="sitecarry-toggle" type="checkbox" name="ftp_ssl" id="scy-ftp-ssl" value="1" <?php checked( ! empty( $settings['ftp_ssl'] ) ); ?>>
					</div>
					<div class="sitecarry-row">
						<div class="sitecarry-row-text">
							<strong><label for="scy-ftp-passive"><?php esc_html_e( 'Passive mode', 'sitecarry' ); ?></label></strong>
							<span><?php esc_html_e( 'Nearly always required. Without it a connection logs in happily and then hangs on the first transfer.', 'sitecarry' ); ?></span>
						</div>
						<input class="sitecarry-toggle" type="checkbox" name="ftp_passive" id="scy-ftp-passive" value="1" <?php checked( ! empty( $settings['ftp_passive'] ) ); ?>>
					</div>
				</section>

				<section class="sitecarry-destination sitecarry-card" data-destination="drive"<?php echo esc_attr( $hidden( 'drive' ) ); ?>>
					<div class="sitecarry-card-head">
						<div>
							<h2><?php esc_html_e( 'Google Drive', 'sitecarry' ); ?></h2>
							<p class="sitecarry-card-sub"><?php esc_html_e( 'Drive has no static keys, so connecting needs a Google app. Either borrow ours and be done in a click, or make your own in about ten minutes and keep every part of this between you and Google.', 'sitecarry' ); ?></p>
						</div>
						<?php if ( $connected ) : ?>
							<span class="sitecarry-pill is-good sitecarry-push"><?php Icons::render( 'check', 12, 2.6 ); ?><?php esc_html_e( 'Connected', 'sitecarry' ); ?></span>
						<?php endif; ?>
					</div>

					<?php if ( $connected ) : ?>
						<div class="sitecarry-account">
							<span class="sitecarry-account-mark"><?php Icons::render( 'cloud', 18 ); ?></span>
							<strong class="sitecarry-connected">
								<?php
								echo esc_html(
									'quick' === (string) $settings['drive_mode']
										? __( 'Connected to Google Drive, using the app dotance.com lends.', 'sitecarry' )
										: __( 'Connected to Google Drive, using your own Google app.', 'sitecarry' )
								);
								?>
							</strong>
							<a class="sitecarry-btn sitecarry-btn-sm sitecarry-push" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sitecarry_drive_disconnect' ), 'sitecarry_drive_disconnect' ) ); ?>">
								<?php esc_html_e( 'Disconnect', 'sitecarry' ); ?>
							</a>
						</div>
					<?php else : ?>
						<div class="sitecarry-connect-choice">
							<p>
								<a class="sitecarry-btn sitecarry-btn-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sitecarry_drive_quick' ), 'sitecarry_drive_quick' ) ); ?>">
									<?php Icons::render( 'cloud', 16, 2.2 ); ?>
									<?php esc_html_e( 'Connect with Google', 'sitecarry' ); ?>
								</a>
							</p>
						</div>
					<?php endif; ?>

					<div class="sitecarry-callout"><?php Icons::render( 'lock', 18 ); ?><span>
						<?php esc_html_e( 'The quick way: you approve it at Google, and dotance.com hands the permission back to this site. Your backups still go straight from here to your Drive — what passes through dotance.com is the approval, and a token refresh once an hour. Nothing else, and never a backup.', 'sitecarry' ); ?>
					</span></div>

					<details class="sitecarry-guide">
						<summary><?php esc_html_e( 'Use my own Google app instead (about 10 minutes, once)', 'sitecarry' ); ?></summary>

						<p>
							<?php esc_html_e( 'Prefer nothing of yours touching anyone else? Everything happens at console.cloud.google.com, signed in as the Google account whose Drive you want the backups in.', 'sitecarry' ); ?>
						</p>

						<ol>
							<li>
								<strong><?php esc_html_e( 'Create a project', 'sitecarry' ); ?></strong>
								<?php esc_html_e( 'and give it any name. Then search for "Google Drive API" and press Enable.', 'sitecarry' ); ?>
							</li>
							<li>
								<strong><?php esc_html_e( 'Fill in the consent screen.', 'sitecarry' ); ?></strong>
								<?php esc_html_e( 'Open Google Auth Platform → Branding. Set an app name, a support email and a developer email. Add your domain under Authorised domains. Leave nothing required blank — Google will not let you finish the next step until this page is complete.', 'sitecarry' ); ?>
							</li>
							<li>
								<strong><?php esc_html_e( 'Publish the app.', 'sitecarry' ); ?></strong>
								<?php esc_html_e( 'Google Auth Platform → Audience → Publish app. Sitecarry asks only for the drive.file scope, which Google treats as non-sensitive, so there is no review and no waiting.', 'sitecarry' ); ?>
								<br>
								<em><?php esc_html_e( 'Skip this and you get "Access blocked: has not completed the Google verification process" when you press Connect — a new app starts in Testing, where nobody at all is allowed in.', 'sitecarry' ); ?></em>
							</li>
							<li>
								<strong><?php esc_html_e( 'Create the client.', 'sitecarry' ); ?></strong>
								<?php esc_html_e( 'Clients → Create client → Web application. Under Authorised redirect URIs add this address, exactly, with nothing after it:', 'sitecarry' ); ?>
								<br>
								<code class="sitecarry-code-inline"><?php echo esc_html( Admin::drive_redirect() ); ?></code>
							</li>
							<li>
								<strong><?php esc_html_e( 'Paste the client id and secret below, save, then press Connect', 'sitecarry' ); ?></strong>
								<?php esc_html_e( 'and approve the request in the Google window. Finish with Test connection.', 'sitecarry' ); ?>
							</li>
						</ol>

						<p>
							<strong><?php esc_html_e( 'If something goes wrong:', 'sitecarry' ); ?></strong>
							<?php esc_html_e( '"Access blocked" means step 3 was skipped. "redirect_uri_mismatch" means the address in step 4 does not match character for character. And if you added yourself as a Test user instead of publishing, it will work for about a week and then stop — Google expires those tokens after seven days. Publish the app instead.', 'sitecarry' ); ?>
						</p>

						<p>
							<?php esc_html_e( 'Storage is your own Drive quota. A free account has 15 GB shared with Gmail and Photos, so check the size of a package against what you have left before relying on it.', 'sitecarry' ); ?>
						</p>

						<div class="sitecarry-fields">
							<label class="sitecarry-field"><span><?php esc_html_e( 'Client id', 'sitecarry' ); ?></span>
								<input type="text" name="drive_client_id" id="scy-drive-id" autocomplete="off" value="<?php echo esc_attr( (string) $settings['drive_client_id'] ); ?>"></label>
							<label class="sitecarry-field"><span><?php esc_html_e( 'Client secret', 'sitecarry' ); ?></span>
								<input type="password" name="drive_client_secret" id="scy-drive-secret" autocomplete="off"
									placeholder="<?php echo $settings['drive_client_secret'] ? esc_attr__( 'unchanged', 'sitecarry' ) : ''; ?>"></label>
						</div>
						<?php if ( ! $connected ) : ?>
							<p>
								<a class="sitecarry-btn" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sitecarry_drive_connect' ), 'sitecarry_drive_connect' ) ); ?>">
									<?php esc_html_e( 'Connect Google Drive', 'sitecarry' ); ?>
								</a>
							</p>
						<?php endif; ?>
					</details>

					<label class="sitecarry-field"><span><?php esc_html_e( 'Folder id', 'sitecarry' ); ?></span>
						<input type="text" name="drive_folder" id="scy-drive-folder" value="<?php echo esc_attr( (string) $settings['drive_folder'] ); ?>">
						<?php if ( isset( $_GET['sitecarry-folder'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides whether a message is shown. ?>
							<span class="sitecarry-hint is-bad" role="alert"><?php esc_html_e( 'That is not a Drive folder id, so the folder was not changed. Paste the folder’s address from Drive, or just its id (letters, numbers, - and _).', 'sitecarry' ); ?></span>
						<?php endif; ?>
						<span class="sitecarry-hint"><?php esc_html_e( 'Optional. Open the folder in Drive and paste its address, or just the id after /folders/. Anything after the id, such as ?dmr=1, is dropped. Leave empty to upload to the root.', 'sitecarry' ); ?></span></label>

					<p class="sitecarry-hint">
						<?php esc_html_e( 'Sitecarry asks for the narrowest scope Google offers: it can only ever see files it created itself, never the rest of your Drive.', 'sitecarry' ); ?>
						<?php esc_html_e( 'A restore pulls a package back from Drive by itself when its archive is no longer on this server. Only the standalone installer cannot, because Sitecarry will not put a Google token into a file that can end up at a public URL; for that, download the archive from Drive and upload it beside the installer.', 'sitecarry' ); ?>
					</p>
				</section>

				<section class="sitecarry-destination sitecarry-card" data-destination="s3 ftp drive"<?php echo esc_attr( $hidden( 's3 ftp drive' ) ); ?>>
					<div>
						<h2><?php esc_html_e( 'Keys and a test', 'sitecarry' ); ?></h2>
						<p class="sitecarry-card-sub"><?php esc_html_e( 'Where the secrets are safest, and the one button that proves the whole thing works.', 'sitecarry' ); ?></p>
					</div>
					<?php if ( Storage::uses_constants() ) : ?>
						<p class="sitecarry-hint"><?php esc_html_e( 'Taken from wp-config.php, and not stored in the database. Good — leave it that way.', 'sitecarry' ); ?></p>
					<?php else : ?>
						<p class="sitecarry-hint">
							<?php esc_html_e( 'Anything saved here lives in the database — and the database goes into every package. So each backup would contain the keys to the storage holding your backups. Define SITECARRY_S3_KEY and SITECARRY_S3_SECRET, SITECARRY_FTP_PASSWORD, or SITECARRY_DRIVE_SECRET in wp-config.php instead, or use credentials restricted to this one destination.', 'sitecarry' ); ?>
						</p>
					<?php endif; ?>
					<div class="sitecarry-row">
						<div class="sitecarry-row-text">
							<strong><?php esc_html_e( 'Check it works', 'sitecarry' ); ?></strong>
							<span><?php esc_html_e( 'Uploads a 12 MB test file in pieces, the way a real backup goes up, reads it back to compare, then deletes it. Uses the saved settings, so save first.', 'sitecarry' ); ?></span>
						</div>
						<div class="sitecarry-row-control">
							<button type="button" class="sitecarry-btn sitecarry-btn-primary" id="sitecarry-test-storage">
								<?php Icons::render( 'zap', 16, 2.2 ); ?>
								<?php esc_html_e( 'Test connection', 'sitecarry' ); ?>
							</button>
						</div>
					</div>
					<span id="sitecarry-test-result" class="sitecarry-test-result" role="status" aria-live="polite"></span>
				</section>
			</div>

			<aside class="sitecarry-side">
				<section class="sitecarry-card">
					<div class="sitecarry-card-head">
						<h2><?php esc_html_e( 'Sent away from this server', 'sitecarry' ); ?></h2>
						<span class="sitecarry-card-meta">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: packages with an off-site copy, 2: all packages. */
									__( '%1$s of %2$s', 'sitecarry' ),
									number_format_i18n( count( $sent ) ),
									number_format_i18n( count( $packages ) )
								)
							);
							?>
						</span>
					</div>
					<?php if ( $sent ) : ?>
						<ul class="sitecarry-timeline">
							<?php foreach ( array_slice( $sent, 0, 6, true ) as $manifest ) : ?>
								<li class="is-good">
									<span class="sitecarry-log-line">
										<span class="sitecarry-log-kind"><?php echo esc_html( wp_date( $date_format, strtotime( (string) ( $manifest['created_at'] ?? '' ) ) ) ); ?></span>
										<span class="sitecarry-log-detail"><?php echo esc_html( Plugin::format_bytes( isset( $manifest['archive']['bytes'] ) ? $manifest['archive']['bytes'] : 0 ) ); ?></span>
									</span>
								</li>
							<?php endforeach; ?>
						</ul>
						<p class="sitecarry-fine">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: total size of the packages that have an off-site copy. */
									__( '%s in total. Deleting a package here also deletes its copy in storage, so the two never drift apart.', 'sitecarry' ),
									Plugin::format_bytes( $sent_bytes )
								)
							);
							?>
						</p>
					<?php else : ?>
						<p class="sitecarry-card-sub"><?php esc_html_e( 'Nothing yet. Once a destination is set up, every new backup is copied there as soon as it is built.', 'sitecarry' ); ?></p>
					<?php endif; ?>
				</section>
			</aside>
		</div>

		<div class="sitecarry-savebar">
			<span class="sitecarry-savebar-note"><?php esc_html_e( 'Changes apply when you save.', 'sitecarry' ); ?></span>
			<button type="submit" class="sitecarry-btn sitecarry-btn-primary"><?php esc_html_e( 'Save settings', 'sitecarry' ); ?></button>
		</div>
	</form>
</div>
