<?php
/**
 * Storage screen: where finished packages are sent.
 *
 * @package Sitecarry
 *
 * @var array  $settings    Stored settings.
 * @var bool   $saved       Whether settings were just saved.
 * @var string $drive_error A message from a failed Google handshake, or ''.
 */

use Dotance\Sitecarry\Admin\Admin;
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

?>
<div class="wrap sitecarry-wrap">
	<header class="sitecarry-head">
		<div>
			<h1><?php esc_html_e( 'Storage', 'sitecarry' ); ?></h1>
			<p class="sitecarry-lede"><?php esc_html_e( 'A backup that only exists on the server it protects is not really a backup. Send packages somewhere else as they are built.', 'sitecarry' ); ?></p>
		</div>
		<span class="sitecarry-version"><?php echo esc_html( 'Sitecarry ' . SITECARRY_VERSION ); ?></span>
	</header>

	<?php if ( $saved ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'sitecarry' ); ?></p></div>
	<?php endif; ?>

	<?php if ( $drive_error ) : ?>
		<div class="notice notice-error"><p><?php echo esc_html( $drive_error ); ?></p></div>
	<?php endif; ?>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="sitecarry_settings">
		<input type="hidden" name="screen" value="sitecarry-storage">
		<?php wp_nonce_field( 'sitecarry_settings' ); ?>

		<section class="sitecarry-card sitecarry-section">
			<div class="sitecarry-section-intro">
				<h2><?php esc_html_e( 'Where packages go', 'sitecarry' ); ?></h2>
				<p><?php esc_html_e( 'Where finished packages go. Choose one and its settings appear below.', 'sitecarry' ); ?></p>
			</div>
			<div class="sitecarry-section-body">
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="scy-destination"><?php esc_html_e( 'Destination', 'sitecarry' ); ?></label></th>
				<td>
					<select name="destination" id="scy-destination" data-sitecarry-toggle>
						<option value="none" <?php selected( $settings['destination'], 'none' ); ?>>
							<?php esc_html_e( 'Keep packages on this server only', 'sitecarry' ); ?>
						</option>
						<option value="s3" <?php selected( $settings['destination'], 's3' ); ?>>
							<?php esc_html_e( 'Amazon S3 (or any S3-compatible storage)', 'sitecarry' ); ?>
						</option>
						<option value="ftp" <?php selected( $settings['destination'], 'ftp' ); ?>>
							<?php esc_html_e( 'FTP', 'sitecarry' ); ?>
						</option>
						<option value="drive" <?php selected( $settings['destination'], 'drive' ); ?>>
							<?php esc_html_e( 'Google Drive', 'sitecarry' ); ?>
						</option>
					</select>
					<p class="description">
						<?php esc_html_e( 'Uploaded after the package is built, as part of the same resumable job.', 'sitecarry' ); ?>
					</p>
					<?php if ( 'none' === $chosen ) : ?>
						<p class="description">
							<strong><?php esc_html_e( 'Choose one to set it up.', 'sitecarry' ); ?></strong>
							<?php esc_html_e( 'Its settings appear here once you do.', 'sitecarry' ); ?>
						</p>
					<?php endif; ?>
				</td>
			</tr>
		</table>
			</div>
		</section>

		<div class="sitecarry-destination sitecarry-card" data-destination="s3"<?php echo esc_attr( $hidden( 's3' ) ); ?>>
			<h3><?php esc_html_e( 'Amazon S3', 'sitecarry' ); ?></h3>
			<p class="description">
				<?php esc_html_e( 'Backblaze B2, Wasabi, DigitalOcean Spaces, MinIO and Google Cloud Storage all speak this — set their address in Endpoint.', 'sitecarry' ); ?>
			</p>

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

				<p class="description">
					<strong><?php esc_html_e( 'If Test connection fails:', 'sitecarry' ); ?></strong>
					<?php esc_html_e( '"SignatureDoesNotMatch" almost always means the Region is wrong for that bucket. "AccessDenied" means the policy is missing one of the actions above — most often the multipart ones, which only matter once a backup is large enough to be split.', 'sitecarry' ); ?>
				</p>
			</details>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="scy-bucket"><?php esc_html_e( 'Bucket', 'sitecarry' ); ?></label></th>
					<td><input type="text" name="s3_bucket" id="scy-bucket" class="regular-text" value="<?php echo esc_attr( (string) $settings['s3_bucket'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="scy-region"><?php esc_html_e( 'Region', 'sitecarry' ); ?></label></th>
					<td><input type="text" name="s3_region" id="scy-region" class="regular-text" value="<?php echo esc_attr( (string) $settings['s3_region'] ); ?>" placeholder="eu-west-1"></td>
				</tr>
				<tr>
					<th scope="row"><label for="scy-prefix"><?php esc_html_e( 'Folder', 'sitecarry' ); ?></label></th>
					<td>
						<input type="text" name="s3_prefix" id="scy-prefix" class="regular-text" value="<?php echo esc_attr( (string) $settings['s3_prefix'] ); ?>" placeholder="backups/example.com">
						<p class="description"><?php esc_html_e( 'Optional path inside the bucket.', 'sitecarry' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="scy-endpoint"><?php esc_html_e( 'Endpoint', 'sitecarry' ); ?></label></th>
					<td>
						<input type="text" name="s3_endpoint" id="scy-endpoint" class="regular-text" value="<?php echo esc_attr( (string) $settings['s3_endpoint'] ); ?>" placeholder="https://s3.eu-central-1.wasabisys.com">
						<p class="description"><?php esc_html_e( 'Leave empty for Amazon S3. Address only — no path.', 'sitecarry' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="scy-key"><?php esc_html_e( 'Access key', 'sitecarry' ); ?></label></th>
					<td><input type="text" name="s3_key" id="scy-key" class="regular-text" autocomplete="off" value="<?php echo esc_attr( (string) $settings['s3_key'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="scy-secret"><?php esc_html_e( 'Secret key', 'sitecarry' ); ?></label></th>
					<td>
						<input type="password" name="s3_secret" id="scy-secret" class="regular-text" autocomplete="off"
							placeholder="<?php echo $settings['s3_secret'] ? esc_attr__( 'unchanged', 'sitecarry' ) : ''; ?>">
					</td>
				</tr>
			</table>
		</div>

		<div class="sitecarry-destination sitecarry-card" data-destination="ftp"<?php echo esc_attr( $hidden( 'ftp' ) ); ?>>
			<h3><?php esc_html_e( 'FTP', 'sitecarry' ); ?></h3>
			<p class="description">
				<?php esc_html_e( 'Plain FTP, on PHP\'s own support — no extra library. SFTP is not offered: it would need either an extension almost no host has, or a bundled crypto library as large as the SDK this plugin was built to avoid.', 'sitecarry' ); ?>
			</p>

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

				<p class="description">
					<strong><?php esc_html_e( 'If Test connection fails:', 'sitecarry' ); ?></strong>
					<?php esc_html_e( 'A login that succeeds and then hangs is passive mode — turn it on. A refused connection is usually the port: 21 is plain FTP and FTP over TLS, while 22 is SFTP, which this is not. If TLS is refused outright the server does not offer it; ask your host to enable it before you settle for sending the password in clear.', 'sitecarry' ); ?>
				</p>
			</details>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="scy-ftp-host"><?php esc_html_e( 'Host', 'sitecarry' ); ?></label></th>
					<td>
						<input type="text" name="ftp_host" id="scy-ftp-host" class="regular-text" value="<?php echo esc_attr( (string) $settings['ftp_host'] ); ?>">
						<label for="scy-ftp-port"><?php esc_html_e( 'Port', 'sitecarry' ); ?></label>
						<input type="number" name="ftp_port" id="scy-ftp-port" class="small-text" min="1" max="65535" value="<?php echo esc_attr( (string) $settings['ftp_port'] ); ?>">
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="scy-ftp-user"><?php esc_html_e( 'Username', 'sitecarry' ); ?></label></th>
					<td><input type="text" name="ftp_user" id="scy-ftp-user" class="regular-text" autocomplete="off" value="<?php echo esc_attr( (string) $settings['ftp_user'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="scy-ftp-password"><?php esc_html_e( 'Password', 'sitecarry' ); ?></label></th>
					<td>
						<input type="password" name="ftp_password" id="scy-ftp-password" class="regular-text" autocomplete="off"
							placeholder="<?php echo $settings['ftp_password'] ? esc_attr__( 'unchanged', 'sitecarry' ) : ''; ?>">
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="scy-ftp-path"><?php esc_html_e( 'Folder', 'sitecarry' ); ?></label></th>
					<td>
						<input type="text" name="ftp_path" id="scy-ftp-path" class="regular-text" value="<?php echo esc_attr( (string) $settings['ftp_path'] ); ?>" placeholder="backups/example.com">
						<p class="description"><?php esc_html_e( 'Created if it does not exist.', 'sitecarry' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Connection', 'sitecarry' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="ftp_ssl" value="1" <?php checked( ! empty( $settings['ftp_ssl'] ) ); ?>>
							<?php esc_html_e( 'Use FTP over TLS', 'sitecarry' ); ?>
						</label>
						<p class="description">
							<strong><?php esc_html_e( 'Leave this on if the server allows it.', 'sitecarry' ); ?></strong>
							<?php esc_html_e( 'Without it, the password and the entire backup — your database included — cross the network in clear.', 'sitecarry' ); ?>
						</p>
						<label>
							<input type="checkbox" name="ftp_passive" value="1" <?php checked( ! empty( $settings['ftp_passive'] ) ); ?>>
							<?php esc_html_e( 'Passive mode', 'sitecarry' ); ?>
						</label>
						<p class="description">
							<?php esc_html_e( 'Nearly always required. Without it a connection logs in happily and then hangs on the first transfer.', 'sitecarry' ); ?>
						</p>
					</td>
				</tr>
			</table>
		</div>

		<div class="sitecarry-destination sitecarry-card" data-destination="drive"<?php echo esc_attr( $hidden( 'drive' ) ); ?>>
			<h3><?php esc_html_e( 'Google Drive', 'sitecarry' ); ?></h3>
			<p class="description">
				<?php esc_html_e( 'Drive has no static keys, so connecting needs a Google app. Either borrow ours and be done in a click, or make your own in about ten minutes and keep every part of this between you and Google.', 'sitecarry' ); ?>
			</p>

			<?php if ( ! $connected ) : ?>
				<div class="sitecarry-connect-choice">
					<p>
						<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sitecarry_drive_quick' ), 'sitecarry_drive_quick' ) ); ?>">
							<?php esc_html_e( 'Connect with Google', 'sitecarry' ); ?>
						</a>
					</p>
					<p class="description">
						<?php esc_html_e( 'The quick way: you approve it at Google, and dotance.com hands the permission back to this site. Your backups still go straight from here to your Drive — what passes through dotance.com is the approval, and a token refresh once an hour. Nothing else, and never a backup.', 'sitecarry' ); ?>
					</p>
					<p class="description">
						<?php esc_html_e( 'Prefer nothing of yours touching anyone else? Use your own Google app below instead.', 'sitecarry' ); ?>
					</p>
				</div>
			<?php endif; ?>
			<details class="sitecarry-guide">
				<summary><?php esc_html_e( 'Use my own Google app instead (about 10 minutes, once)', 'sitecarry' ); ?></summary>

				<p class="description">
					<?php esc_html_e( 'Everything happens at console.cloud.google.com, signed in as the Google account whose Drive you want the backups in.', 'sitecarry' ); ?>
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
					<strong><?php esc_html_e( 'Want the backups in a particular folder?', 'sitecarry' ); ?></strong>
					<?php esc_html_e( 'Open that folder in Drive and copy the last part of the address — everything after /folders/ — into Folder id below. Leave it empty and packages go to the root of your Drive.', 'sitecarry' ); ?>
				</p>

				<p class="description">
					<strong><?php esc_html_e( 'If something goes wrong:', 'sitecarry' ); ?></strong>
					<?php esc_html_e( '"Access blocked" means step 3 was skipped. "redirect_uri_mismatch" means the address in step 4 does not match character for character. And if you added yourself as a Test user instead of publishing, it will work for about a week and then stop — Google expires those tokens after seven days. Publish the app instead.', 'sitecarry' ); ?>
				</p>

				<p class="description">
					<?php esc_html_e( 'Storage is your own Drive quota. A free account has 15 GB shared with Gmail and Photos, so check the size of a package against what you have left before relying on it.', 'sitecarry' ); ?>
				</p>
			</details>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="scy-drive-id"><?php esc_html_e( 'Client id', 'sitecarry' ); ?></label></th>
					<td><input type="text" name="drive_client_id" id="scy-drive-id" class="large-text" autocomplete="off" value="<?php echo esc_attr( (string) $settings['drive_client_id'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="scy-drive-secret"><?php esc_html_e( 'Client secret', 'sitecarry' ); ?></label></th>
					<td>
						<input type="password" name="drive_client_secret" id="scy-drive-secret" class="regular-text" autocomplete="off"
							placeholder="<?php echo $settings['drive_client_secret'] ? esc_attr__( 'unchanged', 'sitecarry' ) : ''; ?>">
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="scy-drive-folder"><?php esc_html_e( 'Folder id', 'sitecarry' ); ?></label></th>
					<td>
						<input type="text" name="drive_folder" id="scy-drive-folder" class="regular-text" value="<?php echo esc_attr( (string) $settings['drive_folder'] ); ?>">
						<p class="description">
							<?php esc_html_e( 'Optional. The id from a Drive folder\'s address. Leave empty to upload to the root.', 'sitecarry' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Connection', 'sitecarry' ); ?></th>
					<td>
						<?php if ( $connected ) : ?>
							<p><strong class="sitecarry-connected">
								<?php
								echo esc_html(
									'quick' === (string) $settings['drive_mode']
										? __( 'Connected to Google Drive, using the app dotance.com lends.', 'sitecarry' )
										: __( 'Connected to Google Drive, using your own Google app.', 'sitecarry' )
								);
								?>
							</strong></p>
							<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sitecarry_drive_disconnect' ), 'sitecarry_drive_disconnect' ) ); ?>">
								<?php esc_html_e( 'Disconnect', 'sitecarry' ); ?>
							</a>
						<?php else : ?>
							<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sitecarry_drive_connect' ), 'sitecarry_drive_connect' ) ); ?>">
								<?php esc_html_e( 'Connect Google Drive', 'sitecarry' ); ?>
							</a>
						<?php endif; ?>
						<p class="description">
							<?php esc_html_e( 'Sitecarry asks for the narrowest scope Google offers: it can only ever see files it created itself, never the rest of your Drive.', 'sitecarry' ); ?>
						</p>
						<p class="description">
							<strong><?php esc_html_e( 'One limitation to know about:', 'sitecarry' ); ?></strong>
							<?php esc_html_e( 'a restore cannot pull archives back from Drive. Sitecarry will not put a Google token into an installer that can end up at a public URL. Download the archives from Drive in a browser and upload them beside the installer instead.', 'sitecarry' ); ?>
						</p>
					</td>
				</tr>
			</table>
		</div>

		<div class="sitecarry-destination sitecarry-card sitecarry-section" data-destination="s3 ftp drive"<?php echo esc_attr( $hidden( 's3 ftp drive' ) ); ?>>
			<div class="sitecarry-section-intro">
				<h2><?php esc_html_e( 'Keys and a test', 'sitecarry' ); ?></h2>
				<p><?php esc_html_e( 'Where the secrets are safest, and the one button that proves the whole thing works.', 'sitecarry' ); ?></p>
			</div>
			<div class="sitecarry-section-body">
		<table class="form-table" role="presentation">
			<?php if ( Storage::uses_constants() ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Credentials', 'sitecarry' ); ?></th>
					<td>
						<p class="description">
							<?php esc_html_e( 'Taken from wp-config.php, and not stored in the database. Good — leave it that way.', 'sitecarry' ); ?>
						</p>
					</td>
				</tr>
			<?php else : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Where secrets live', 'sitecarry' ); ?></th>
					<td>
						<p class="description">
							<?php esc_html_e( 'Anything saved here lives in the database — and the database goes into every package. So each backup would contain the keys to the storage holding your backups. Define SITECARRY_S3_KEY and SITECARRY_S3_SECRET, SITECARRY_FTP_PASSWORD, or SITECARRY_DRIVE_SECRET in wp-config.php instead, or use credentials restricted to this one destination.', 'sitecarry' ); ?>
						</p>
					</td>
				</tr>
			<?php endif; ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Check it works', 'sitecarry' ); ?></th>
				<td>
					<button type="button" class="button" id="sitecarry-test-storage">
						<?php esc_html_e( 'Test connection', 'sitecarry' ); ?>
					</button>
					<span id="sitecarry-test-result" class="sitecarry-test-result"></span>
					<p class="description">
						<?php esc_html_e( 'Writes a small file and deletes it again, using the saved settings — so save first. This proves upload and delete permissions, which listing alone would not.', 'sitecarry' ); ?>
					</p>
				</td>
			</tr>
		</table>
			</div>
		</div>

		<div class="sitecarry-save"><?php submit_button( __( 'Save settings', 'sitecarry' ) ); ?></div>
	</form>
</div>
