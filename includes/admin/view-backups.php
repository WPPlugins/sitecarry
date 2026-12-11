<?php
/**
 * Backups screen.
 *
 * @package Sitecarry
 *
 * @var array  $packages Job id => manifest, newest first.
 * @var array  $secrets  Job id => restore passphrase.
 * @var array  $settings Stored settings.
 * @var int    $next_run UTC timestamp of the next scheduled backup, or null.
 * @var array  $status   Summary for the strip at the top.
 * @var string $database_problem Why backups are unavailable here, or an empty string.
 * @var string $protect  One of the Protection constants.
 * @var array  $pill     label and tone for the header.
 * @var bool   $review_due Whether the review request is worth showing.
 */

use Dotance\Sitecarry\Admin\Icons;
use Dotance\Sitecarry\Paths;
use Dotance\Sitecarry\Plugin;
use Dotance\Sitecarry\Protection;
use Dotance\Sitecarry\Review;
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

$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

/*
 * The strip has five boxes across one row, so a value long enough to wrap leaves
 * that box taller than its neighbours. The site's full date format is usually too
 * long for it — "September 9, 2026 3:00 am" broke after the hour — and the day and
 * month are the part anyone reads at a glance.
 */
$brief = 'j M, ' . get_option( 'time_format' );

$proven = $status['rehearsal'] && ! empty( $status['rehearsal']['passed'] );

$bytes_total = 0;

foreach ( $packages as $manifest ) {
	$bytes_total += isset( $manifest['archive']['bytes'] ) ? (int) $manifest['archive']['bytes'] : 0;
}

$frequencies = array(
	'off'        => __( 'Manual only', 'sitecarry' ),
	'hourly'     => __( 'Every hour', 'sitecarry' ),
	'twicedaily' => __( 'Twice a day', 'sitecarry' ),
	'daily'      => __( 'Daily, site time', 'sitecarry' ),
	'weekly'     => __( 'Weekly, site time', 'sitecarry' ),
);

// What the hero says, by state. The wording is what makes the header pill believable.
$ago = $status['last'] ? human_time_diff( $status['last'] ) : '';

switch ( $protect ) {
	case Protection::OK:
		$hero_title = __( 'Your site is protected', 'sitecarry' );
		$hero_text  = $proven
			? sprintf(
				/* translators: 1: how long ago the last backup was, 2: where copies go, 3: how long ago a restore was last proven. */
				__( 'Backed up %1$s ago, copied to %2$s, and proven to restore %3$s ago.', 'sitecarry' ),
				$ago,
				$status['destination'],
				human_time_diff( $status['rehearsal']['when'] )
			)
			: sprintf(
				/* translators: 1: how long ago the last backup was, 2: where copies go. */
				__( 'Backed up %1$s ago and copied to %2$s. No restore has been rehearsed yet.', 'sitecarry' ),
				$ago,
				$status['destination']
			);
		break;
	case Protection::STALE:
		$hero_title = __( 'Your newest backup is out of date', 'sitecarry' );
		$hero_text  = sprintf(
			/* translators: %s: how long ago the last backup was. */
			__( 'The last one was taken %s ago, which is longer than the schedule says it should be. Check that scheduled tasks are running.', 'sitecarry' ),
			$ago
		);
		break;
	case Protection::LOCAL:
		$hero_title = __( 'Your backups only exist on this server', 'sitecarry' );
		$hero_text  = __( 'If the server is lost, so are they. Choose somewhere to send copies under Storage.', 'sitecarry' );
		break;
	default:
		$hero_title = __( 'Your site is not protected yet', 'sitecarry' );
		$hero_text  = __( 'No backup has been taken. Press Create backup to take the first one.', 'sitecarry' );
}

$rehearsal_when = '';

if ( $status['rehearsal'] && isset( $packages[ $status['rehearsal']['id'] ]['created_at'] ) ) {
	$rehearsal_when = wp_date( 'j M', strtotime( (string) $packages[ $status['rehearsal']['id'] ]['created_at'] ) );
}

$email_to = '' !== trim( (string) $settings['notify_email'] ) ? (string) $settings['notify_email'] : (string) get_option( 'admin_email' );

?>
<div class="wrap sitecarry-wrap">
	<?php require SITECARRY_PLUGIN_DIR . 'includes/admin/partial-header.php'; ?>

	<div class="sitecarry-main">
		<div class="sitecarry-title">
			<div>
				<h1><?php esc_html_e( 'Backups', 'sitecarry' ); ?></h1>
				<p class="sitecarry-lede"><?php esc_html_e( 'Every package this site has, and whether it can be trusted.', 'sitecarry' ); ?></p>
			</div>
			<div class="sitecarry-title-actions">
				<button type="button" class="sitecarry-btn sitecarry-btn-primary sitecarry-btn-big" id="sitecarry-start"<?php disabled( '' !== $database_problem ); ?>>
					<?php Icons::render( 'plus', 17, 2.4 ); ?>
					<?php esc_html_e( 'Create backup', 'sitecarry' ); ?>
				</button>
			</div>
		</div>

		<?php if ( '' !== $database_problem ) : ?>
			<div class="sitecarry-callout is-warn"><?php Icons::render( 'alert', 19, 2.2 ); ?><span><?php echo esc_html( $database_problem ); ?></span></div>
		<?php endif; ?>

		<?php if ( \Dotance\Sitecarry\Litespeed::has_problem() ) : ?>
			<div class="sitecarry-callout is-warn"><?php Icons::render( 'alert', 19, 2.2 ); ?><span><?php esc_html_e( 'This server runs LiteSpeed, which stops a backup working in the background unless .htaccess allows it, and Sitecarry could not write to .htaccess. Keep this tab open while a backup runs, or add the line RewriteRule .* - [E=noabort:1] near the top of .htaccess.', 'sitecarry' ); ?></span></div>
		<?php endif; ?>

		<?php
		// The whole progress block only exists while a backup is running, so the
		// stop button appears exactly when it could be wanted and never otherwise.
		?>
		<section class="sitecarry-card sitecarry-run sitecarry-progress" id="sitecarry-progress" hidden>
			<div class="sitecarry-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"
				aria-label="<?php esc_attr_e( 'Backup progress', 'sitecarry' ); ?>"><span id="sitecarry-fill"></span></div>
			<p class="sitecarry-status-line" id="sitecarry-status" role="status" aria-live="polite"></p>
			<p class="sitecarry-mode" id="sitecarry-mode"></p>

			<p class="sitecarry-stop-row">
				<button type="button" class="sitecarry-btn sitecarry-btn-sm" id="sitecarry-stop">
					<?php esc_html_e( 'Stop backup', 'sitecarry' ); ?>
				</button>
				<span class="sitecarry-stop-hint" id="sitecarry-stop-hint" hidden>
					<?php esc_html_e( 'This one is not making progress.', 'sitecarry' ); ?>
				</span>
			</p>
		</section>

		<div class="sitecarry-error" id="sitecarry-error" role="alert" hidden>
			<p id="sitecarry-error-text"></p>
		</div>

		<?php if ( $review_due ) : ?>
			<section class="sitecarry-card sitecarry-review" id="sitecarry-review">
				<span class="sitecarry-hero-icon"><?php Icons::render( 'star', 24, 2 ); ?></span>
				<div class="sitecarry-review-text">
					<strong><?php esc_html_e( 'Enjoying Sitecarry?', 'sitecarry' ); ?></strong>
					<span><?php esc_html_e( 'A short review on WordPress.org helps other people find it. It takes a minute, and nothing here depends on it.', 'sitecarry' ); ?></span>
				</div>
				<div class="sitecarry-review-actions">
					<a class="sitecarry-btn sitecarry-btn-primary sitecarry-btn-sm" href="<?php echo esc_url( Review::URL ); ?>" target="_blank" rel="noopener" data-review="done"><?php esc_html_e( 'Leave a review', 'sitecarry' ); ?></a>
					<button type="button" class="sitecarry-btn sitecarry-btn-sm" data-review="later"><?php esc_html_e( 'Maybe later', 'sitecarry' ); ?></button>
					<button type="button" class="sitecarry-link-button" data-review="done"><?php esc_html_e( 'I already did', 'sitecarry' ); ?></button>
				</div>
			</section>
		<?php endif; ?>

		<div class="sitecarry-browse" id="sitecarry-browse">

		<?php if ( ! $packages ) : ?>

			<section class="sitecarry-card sitecarry-first">
				<div class="sitecarry-first-art" aria-hidden="true"><span class="a"></span><span class="b"></span><span class="c"><?php Icons::brand( 112 ); ?></span></div>
				<div class="sitecarry-first-body">
					<span class="sitecarry-pill is-warn"><?php esc_html_e( 'No backup yet', 'sitecarry' ); ?></span>
					<h2><?php esc_html_e( 'Take the first backup. It packages the whole site into one file.', 'sitecarry' ); ?></h2>
					<p>
						<?php esc_html_e( 'Press Create backup above. It packages every file of this site plus a complete database export into one archive, and it can be left to run — closing this tab does not stop it.', 'sitecarry' ); ?>
					</p>
				</div>
			</section>

			<div class="sitecarry-steps">
				<section class="sitecarry-card sitecarry-step">
					<div class="sitecarry-step-head"><span class="sitecarry-step-n">1</span><?php esc_html_e( 'Create a backup', 'sitecarry' ); ?></div>
					<p><?php esc_html_e( 'A full package of this site, with a restore passphrase that stays on your server.', 'sitecarry' ); ?></p>
				</section>
				<section class="sitecarry-card sitecarry-step">
					<div class="sitecarry-step-head"><span class="sitecarry-step-n">2</span><?php esc_html_e( 'Send copies somewhere else', 'sitecarry' ); ?></div>
					<p><?php esc_html_e( 'A backup that only exists on the server it protects is not really a backup. Google Drive connects in one click.', 'sitecarry' ); ?></p>
					<div><a class="sitecarry-btn sitecarry-btn-sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sitecarry-storage' ) ); ?>"><?php Icons::render( 'cloud', 15 ); ?><?php esc_html_e( 'Choose storage', 'sitecarry' ); ?></a></div>
				</section>
				<section class="sitecarry-card sitecarry-step">
					<div class="sitecarry-step-head"><span class="sitecarry-step-n">3</span><?php esc_html_e( 'Set a schedule', 'sitecarry' ); ?></div>
					<p><?php esc_html_e( 'Two things worth doing next: set a schedule in Settings so it keeps happening, and pick somewhere in Storage to send the packages. A backup that only exists on the server it protects is not really a backup.', 'sitecarry' ); ?></p>
					<div><a class="sitecarry-btn sitecarry-btn-sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sitecarry-settings' ) ); ?>"><?php Icons::render( 'clock', 15 ); ?><?php esc_html_e( 'Open settings', 'sitecarry' ); ?></a></div>
				</section>
			</div>

			<div class="sitecarry-note"><?php Icons::render( 'info', 18 ); ?><span><?php esc_html_e( 'Restore puts this site back from any package with one button. The downloadable installer is for moving a site to a different server.', 'sitecarry' ); ?></span></div>

		<?php else : ?>

			<?php
			/*
			 * The question this screen exists to answer, before anything else: is this
			 * site protected right now? One sentence, then five facts.
			 */

			// Storage that stopped working outranks everything below it: every backup
			// from now on stays on this server until it is fixed.
			$storage_problem = \Dotance\Sitecarry\Health::storage_problem();

			if ( $storage_problem ) :
				?>
				<div class="sitecarry-callout is-bad sitecarry-problem" role="alert">
					<?php Icons::render( 'cloud', 20 ); ?>
					<div>
						<strong><?php echo esc_html( \Dotance\Sitecarry\Health::storage_headline( (string) $storage_problem['kind'], (string) $storage_problem['label'] ) ); ?></strong>
						<?php
						echo esc_html(
							\Dotance\Sitecarry\Health::AUTH === $storage_problem['kind']
								? __( 'New backups stay on this server until you connect again. Afterwards, send them from their menu.', 'sitecarry' )
								: __( 'That copy was not counted. The backup here is fine; send it again from its menu.', 'sitecarry' )
						);
						?>
					</div>
					<a class="sitecarry-btn sitecarry-btn-primary sitecarry-btn-sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sitecarry-storage' ) ); ?>">
						<?php echo esc_html( 'drive' === Storage::destination() ? __( 'Reconnect Google Drive', 'sitecarry' ) : __( 'Open Storage', 'sitecarry' ) ); ?>
					</a>
				</div>
			<?php endif; ?>
			<section class="sitecarry-card sitecarry-hero <?php echo Protection::OK === $protect ? 'is-ok' : 'is-warn'; ?>">
				<div class="sitecarry-hero-state">
					<span class="sitecarry-hero-icon"><?php Icons::render( Protection::OK === $protect ? 'shield' : 'alert', 28, 2 ); ?></span>
					<div><strong><?php echo esc_html( $hero_title ); ?></strong><span><?php echo esc_html( $hero_text ); ?></span></div>
				</div>
				<dl class="sitecarry-status">
					<div class="sitecarry-status-item <?php echo $status['last'] ? 'is-good' : 'is-warn'; ?>">
						<dt class="sitecarry-status-label"><?php esc_html_e( 'Last backup', 'sitecarry' ); ?></dt>
						<dd><strong class="<?php echo $status['last'] ? '' : 'sitecarry-warn'; ?>">
							<?php
							echo esc_html(
								$status['last']
									? sprintf(
										/* translators: %s: human-readable time difference, e.g. "2 hours". */
										__( '%s ago', 'sitecarry' ),
										human_time_diff( $status['last'] )
									)
									: __( 'Never', 'sitecarry' )
							);
							?>
						</strong><span class="sitecarry-status-sub"><?php echo esc_html( $status['last'] ? wp_date( $brief, $status['last'] ) : '' ); ?></span></dd>
					</div>
					<div class="sitecarry-status-item <?php echo $status['next'] ? 'is-good' : 'is-warn'; ?>">
						<dt class="sitecarry-status-label"><?php esc_html_e( 'Next scheduled', 'sitecarry' ); ?></dt>
						<dd><strong class="<?php echo $status['next'] ? '' : 'sitecarry-warn'; ?>">
							<?php echo esc_html( $status['next'] ? wp_date( $brief, $status['next'] ) : __( 'Not scheduled', 'sitecarry' ) ); ?>
						</strong><span class="sitecarry-status-sub"><?php echo esc_html( isset( $frequencies[ $settings['frequency'] ] ) ? $frequencies[ $settings['frequency'] ] : '' ); ?></span></dd>
					</div>
					<div class="sitecarry-status-item <?php echo 'none' === $settings['destination'] ? 'is-warn' : 'is-good'; ?>">
						<dt class="sitecarry-status-label"><?php esc_html_e( 'Stored', 'sitecarry' ); ?></dt>
						<dd><strong><?php echo esc_html( $status['destination'] ); ?></strong><span class="sitecarry-status-sub">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: number of packages, 2: their total size. */
									_n( '%1$s package · %2$s', '%1$s packages · %2$s', count( $packages ), 'sitecarry' ),
									number_format_i18n( count( $packages ) ),
									Plugin::format_bytes( $bytes_total )
								)
							);
							?>
						</span></dd>
					</div>
					<div class="sitecarry-status-item <?php echo $proven ? 'is-good' : ( $status['rehearsal'] ? 'is-bad' : 'is-warn' ); ?>">
						<dt class="sitecarry-status-label"><?php esc_html_e( 'Last proven', 'sitecarry' ); ?></dt>
						<dd><strong class="<?php echo $proven ? '' : 'sitecarry-warn'; ?>">
							<?php
							if ( ! $status['rehearsal'] ) {
								// Not a failure, but not a claim either. A backup nobody has
								// tested is exactly the thing this plugin argues against.
								esc_html_e( 'Never rehearsed', 'sitecarry' );
							} else {
								echo esc_html(
									sprintf(
										$status['rehearsal']['passed']
											/* translators: %s: human-readable time difference, e.g. "2 hours". */
											? __( 'Restored %s ago', 'sitecarry' )
											/* translators: %s: human-readable time difference, e.g. "2 hours". */
											: __( 'Failed %s ago', 'sitecarry' ),
										human_time_diff( $status['rehearsal']['when'] )
									)
								);
							}
							?>
						</strong><span class="sitecarry-status-sub">
							<?php
							echo esc_html(
								$rehearsal_when
									/* translators: %s: the day a package was taken. */
									? sprintf( __( 'Package of %s', 'sitecarry' ), $rehearsal_when )
									: ''
							);
							?>
						</span></dd>
					</div>
					<div class="sitecarry-status-item <?php echo 'never' === $settings['notify'] ? 'is-warn' : 'is-good'; ?>">
						<dt class="sitecarry-status-label"><?php esc_html_e( 'Alerts', 'sitecarry' ); ?></dt>
						<dd><strong><?php echo esc_html( $status['notify'] ); ?></strong><span class="sitecarry-status-sub is-truncate" title="<?php echo esc_attr( 'never' === $settings['notify'] ? '' : $email_to ); ?>"><?php echo esc_html( 'never' === $settings['notify'] ? '' : $email_to ); ?></span></dd>
					</div>
				</dl>
			</section>

			<?php
			// Where a package goes besides this server, when storage is set up: the name
			// the dialog and the "Send to" menu item use.
			$send_to = Storage::enabled() ? (string) Storage::client()->label() : '';
			?>
			<div class="sitecarry-layout">
			<section class="sitecarry-card sitecarry-packages-card">
				<header class="sitecarry-card-head">
					<h2>
						<?php esc_html_e( 'Packages', 'sitecarry' ); ?>
						<span class="sitecarry-count"><?php echo esc_html( number_format_i18n( count( $packages ) ) ); ?></span>
					</h2>
					<span class="sitecarry-card-meta"><?php esc_html_e( 'Newest first. Restore puts this site back; the installer is for moving it somewhere else.', 'sitecarry' ); ?></span>
				</header>

				<details class="sitecarry-why sitecarry-restore-help">
					<summary><?php esc_html_e( 'How to restore a backup', 'sitecarry' ); ?></summary>
					<div>
						<p>
							<?php esc_html_e( 'To put this site back, press Restore this site on the package you want and confirm. Sitecarry offers to back the site up as it is now, rebuilds the package\'s database in tables of its own, swaps them in, and puts the files back. Nothing is replaced until the new database is complete.', 'sitecarry' ); ?>
						</p>
						<p>
							<?php esc_html_e( 'To move the site to a different server, where there is no WordPress yet to press a button in, use the installer:', 'sitecarry' ); ?>
						</p>
						<ol>
							<li><?php esc_html_e( 'Press Get installer on the package you want, and Download archive beside it.', 'sitecarry' ); ?></li>
							<li><?php esc_html_e( 'Upload both files, over FTP or your host\'s file manager, into the folder of the site you are restoring — the folder that holds wp-admin.', 'sitecarry' ); ?></li>
							<li><?php esc_html_e( 'Open installer.php in a browser, enter the restore passphrase shown beside the package, and follow the three steps.', 'sitecarry' ); ?></li>
						</ol>
						<p>
							<?php esc_html_e( 'You can point the installer at a different address and a different database, which is what makes this a migration tool as well. The installer deletes itself and the uploaded archive when it finishes.', 'sitecarry' ); ?>
						</p>
						<p>
							<?php esc_html_e( 'One file is deliberately not in the package: wp-config.php. It holds this site\'s database password and login keys, and those never leave the server. Restoring onto an existing WordPress keeps that site\'s own wp-config.php; restoring into an empty folder writes a fresh one from what you type into the installer.', 'sitecarry' ); ?>
						</p>
					</div>
				</details>

				<ul class="sitecarry-packages" id="sitecarry-table">
				<?php foreach ( $packages as $package_id => $manifest ) : ?>
					<?php
					$created      = isset( $manifest['created_at'] ) ? (string) $manifest['created_at'] : '';
					$stamp        = $created ? strtotime( $created ) : false;
					$secret       = isset( $secrets[ $package_id ] ) ? (string) $secrets[ $package_id ] : '';
					$package_type = isset( $manifest['chain']['type'] ) ? (string) $manifest['chain']['type'] : '';
					$size         = Plugin::format_bytes( isset( $manifest['archive']['bytes'] ) ? $manifest['archive']['bytes'] : 0 );
					$files        = number_format_i18n( isset( $manifest['files']['count'] ) ? (int) $manifest['files']['count'] : 0 );
					$rehearsal    = \Dotance\Sitecarry\Rehearsal::report( $package_id );
					$local        = Paths::job_file( $package_id, 'archive.zip' );
					$on_server    = ! is_wp_error( $local ) && is_readable( $local );
					$url          = wp_nonce_url(
						admin_url( 'admin-post.php?action=sitecarry_download&id=' . rawurlencode( $package_id ) ),
						'sitecarry_download_' . $package_id
					);
					$installer    = wp_nonce_url(
						admin_url( 'admin-post.php?action=sitecarry_installer&id=' . rawurlencode( $package_id ) ),
						'sitecarry_installer_' . $package_id
					);

					/*
					 * What the delete confirmation will say. Built here rather than in the
					 * script because only this side knows whether the package was ever
					 * proven, and whether a copy of it exists anywhere but this server.
					 */
					$describe = sprintf(
						/* translators: 1: when the backup was taken, 2: its size. */
						__( 'Taken %1$s · %2$s', 'sitecarry' ),
						$stamp ? wp_date( $format, $stamp ) : $package_id,
						$size
					);

					// Files the backup could not hold: too big for one request, or one that
					// kept stopping the job. Said on the card, because a backup that is
					// quietly missing a file is worse than one that says so.
					// What the package report lists. Symlinks and files deleted while the
					// backup ran are by design, not something to worry about; the rest are.
					$skip_words = array(
						'too-large'         => __( 'larger than the size limit', 'sitecarry' ),
						'failed-repeatedly' => __( 'stopped the backup twice', 'sitecarry' ),
						'unreadable-dir'    => __( 'folder could not be read', 'sitecarry' ),
						'unreadable-file'   => __( 'could not be read', 'sitecarry' ),
						'unsupported-name'  => __( 'a name a zip cannot hold', 'sitecarry' ),
						'vanished'          => __( 'deleted while the backup ran', 'sitecarry' ),
						'symlink'           => __( 'a link, not a file', 'sitecarry' ),
					);
					$benign     = array( 'vanished', 'symlink' );
					$problems   = array();
					$skipped_ok = 0;

					foreach ( (array) ( $manifest['files']['skipped'] ?? array() ) as $skipped ) {
						$reason = (string) ( $skipped['reason'] ?? '' );

						if ( in_array( $reason, $benign, true ) ) {
							++$skipped_ok;
							continue;
						}

						$problems[] = (string) ( $skipped['path'] ?? '' ) . ' — ' . ( $skip_words[ $reason ] ?? $reason ) . ( ! empty( $skipped['bytes'] ) ? ' · ' . Plugin::format_bytes( (int) $skipped['bytes'] ) : '' );
					}

					$checked    = isset( $manifest['remote']['checked'] ) ? (array) $manifest['remote']['checked'] : array();
					$dest_name  = Storage::label_for( (string) ( $manifest['remote']['provider'] ?? '' ), isset( $manifest['remote']['endpoint'] ) ? (string) $manifest['remote']['endpoint'] : null );
					$excluded   = count( (array) ( $manifest['options']['exclude'] ?? array() ) );
					$db_tables  = count( (array) ( $manifest['database']['tables'] ?? array() ) );
					$db_bytes   = (int) ( $manifest['database']['bytes'] ?? 0 );
					$sha        = (string) ( $manifest['archive']['sha256'] ?? '' );

					$warnings = array();

					if ( $rehearsal && ! empty( $rehearsal['passed'] ) ) {
						$warnings[] = __( 'This is a backup that has been proven to restore.', 'sitecarry' );
					}

					if ( empty( $manifest['remote']['key'] ) ) {
						$warnings[] = __( 'It exists only on this server — deleting it leaves no copy anywhere else.', 'sitecarry' );
					}
					?>
					<li class="sitecarry-package" data-id="<?php echo esc_attr( $package_id ); ?>">
						<span class="sitecarry-package-icon"><?php Icons::brand( 44 ); ?></span>

						<div class="sitecarry-package-body">
							<div class="sitecarry-package-when">
								<?php echo esc_html( $stamp ? wp_date( $format, $stamp ) : $package_id ); ?>
								<?php if ( 'incremental' === $package_type ) : ?>
									<span class="sitecarry-tag sitecarry-tag-part is-warn">
										<?php
										printf(
											/* translators: %d: number of archives needed to restore this package. */
											esc_html__( 'Changes only · needs %d archives', 'sitecarry' ),
											(int) ( isset( $manifest['chain']['position'] ) ? $manifest['chain']['position'] : 1 )
										);
										?>
									</span>
								<?php elseif ( '' !== $package_type ) : ?>
									<span class="sitecarry-tag"><?php esc_html_e( 'Full backup', 'sitecarry' ); ?></span>
								<?php endif; ?>
							</div>

							<div class="sitecarry-package-facts">
								<b><?php echo esc_html( $files ); ?></b> <?php esc_html_e( 'files', 'sitecarry' ); ?>
								&middot; <b><?php echo esc_html( $size ); ?></b>
								&middot; <?php echo esc_html( isset( $manifest['site']['home_url'] ) ? $manifest['site']['home_url'] : '' ); ?>
							</div>

							<div class="sitecarry-package-tags">
								<?php if ( $problems ) : ?>
									<span class="sitecarry-tag is-warn-strong">
										<?php Icons::render( 'alert', 12, 2.4 ); ?>
										<?php
										/* translators: %d: number of warnings. */
										echo esc_html( sprintf( _n( 'Done, with %d warning', 'Done, with %d warnings', count( $problems ), 'sitecarry' ), count( $problems ) ) );
										?>
									</span>
								<?php endif; ?>
								<?php if ( $rehearsal ) : ?>
									<span class="sitecarry-tag <?php echo empty( $rehearsal['passed'] ) ? 'sitecarry-tag-bad is-bad' : 'sitecarry-tag-good is-good'; ?>">
										<?php Icons::render( empty( $rehearsal['passed'] ) ? 'alert' : 'check', 12, 2.6 ); ?>
										<?php
										echo esc_html(
											empty( $rehearsal['passed'] )
												? __( 'Rehearsal failed', 'sitecarry' )
												: __( 'Proven to restore', 'sitecarry' )
										);
										?>
									</span>
								<?php else : ?>
									<span class="sitecarry-tag"><?php esc_html_e( 'Not yet rehearsed', 'sitecarry' ); ?></span>
								<?php endif; ?>

								<?php if ( ! empty( $manifest['remote']['key'] ) ) : ?>
									<?php if ( $on_server && in_array( (string) ( $checked['state'] ?? '' ), array( 'match', 'size' ), true ) ) : ?>
										<?php
										$checked_title = 'match' === $checked['state']
											/* translators: 1: destination name, 2: date. */
											? sprintf( __( 'Size and checksum of the copy on %1$s matched this package (%2$s).', 'sitecarry' ), $dest_name, wp_date( $format, (int) strtotime( (string) ( $checked['at'] ?? '' ) ) ) )
											/* translators: 1: destination name, 2: date. */
											: sprintf( __( 'The size of the copy on %1$s matched this package (%2$s). This destination reports no checksum.', 'sitecarry' ), $dest_name, wp_date( $format, (int) strtotime( (string) ( $checked['at'] ?? '' ) ) ) );
										?>
										<span class="sitecarry-tag is-good" title="<?php echo esc_attr( $checked_title ); ?>"><?php Icons::render( 'cloud', 12, 2.4 ); ?>
											<?php
											/* translators: %s: destination name. */
											echo esc_html( sprintf( __( 'Checked on %s', 'sitecarry' ), $dest_name ) );
											?>
										</span>
									<?php elseif ( $on_server ) : ?>
										<span class="sitecarry-tag is-good"><?php Icons::render( 'cloud', 12, 2.4 ); ?><?php esc_html_e( 'Copy off-site', 'sitecarry' ); ?></span>
									<?php else : ?>
										<span class="sitecarry-tag is-warn" title="<?php esc_attr_e( 'The archive is no longer on this server. Restore downloads it from storage first.', 'sitecarry' ); ?>"><?php Icons::render( 'cloud', 12, 2.4 ); ?><?php esc_html_e( 'Off-site only', 'sitecarry' ); ?></span>
									<?php endif; ?>
								<?php else : ?>
									<span class="sitecarry-tag is-warn"><?php Icons::render( 'server', 12, 2.4 ); ?><?php esc_html_e( 'This server only', 'sitecarry' ); ?></span>
									<?php if ( ! empty( $manifest['options']['local_only'] ) ) : ?>
										<span class="sitecarry-tag"><?php esc_html_e( 'Not sent: chosen when it was made', 'sitecarry' ); ?></span>
									<?php endif; ?>
								<?php endif; ?>

								<?php if ( $secret ) : ?>
									<?php
									/*
									 * The passphrase is what the installer asks for first, so it
									 * sits with the package it belongs to.
									 */
									?>
									<span class="sitecarry-package-key" title="<?php esc_attr_e( 'Restore passphrase', 'sitecarry' ); ?>">
										<?php Icons::render( 'key', 13 ); ?>
										<code class="sitecarry-secret"><?php echo esc_html( $secret ); ?></code>
									</span>
								<?php endif; ?>
							</div>
						</div>

						<?php
						/*
						 * One primary action, the rest folded away. Six buttons of equal
						 * weight made the row a wall, and the destructive one has no
						 * business sitting beside the one used every day.
						 *
						 * A <details> rather than a scripted menu: Archive and Installer are
						 * plain links, and hiding a working link behind JavaScript would
						 * break downloading on any page where the script did not run. This
						 * opens with no script at all.
						 */
						?>
						<div class="sitecarry-package-actions">
							<div class="sitecarry-actions">
								<?php
								// Restoring onto this site happens here; moving to another server
								// still needs the installer, which is one step further in.
								if ( 'incremental' !== $package_type ) :
									?>
								<button type="button" class="sitecarry-btn sitecarry-btn-primary sitecarry-btn-sm sitecarry-restore" data-id="<?php echo esc_attr( $package_id ); ?>"
									data-when="<?php echo esc_attr( $stamp ? wp_date( $format, $stamp ) : $package_id ); ?>">
									<?php Icons::render( 'rotate', 15, 2.2 ); ?>
									<?php esc_html_e( 'Restore this site', 'sitecarry' ); ?>
								</button>
								<?php endif; ?>

								<a class="sitecarry-btn sitecarry-btn-sm<?php echo 'incremental' === $package_type ? ' sitecarry-btn-primary' : ''; ?>" href="<?php echo esc_url( $installer ); ?>">
									<?php esc_html_e( 'Get installer', 'sitecarry' ); ?>
								</a>

								<details class="sitecarry-more">
									<summary class="sitecarry-btn sitecarry-btn-sm sitecarry-btn-icon" aria-label="<?php esc_attr_e( 'More actions for this backup', 'sitecarry' ); ?>">
										<?php Icons::render( 'more', 18 ); ?>
									</summary>
									<div class="sitecarry-more-menu">
										<?php if ( $on_server && '' !== $send_to && empty( $manifest['remote']['key'] ) ) : ?>
											<button type="button" class="sitecarry-send" data-id="<?php echo esc_attr( $package_id ); ?>" data-to="<?php echo esc_attr( $send_to ); ?>">
												<?php Icons::render( 'upload', 15, 2.2 ); ?>
												<?php
												/* translators: %s: storage name, e.g. Google Drive. */
												echo esc_html( sprintf( __( 'Send to %s', 'sitecarry' ), $send_to ) );
												?>
											</button>
										<?php endif; ?>
										<?php if ( $on_server ) : ?>
											<a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Download archive', 'sitecarry' ); ?></a>
										<?php endif; ?>
										<button type="button" class="sitecarry-verify" data-id="<?php echo esc_attr( $package_id ); ?>">
											<?php esc_html_e( 'Verify', 'sitecarry' ); ?>
										</button>
										<?php
										// Rehearsal replays the whole database, so it only makes
										// sense on a package that stands on its own. An
										// incremental one would need its entire chain, which is
										// deliberately out of scope.
										if ( 'incremental' !== $package_type ) :
											?>
										<button type="button" class="sitecarry-rehearse" data-id="<?php echo esc_attr( $package_id ); ?>"
											title="<?php esc_attr_e( 'Imports this package into scratch tables to prove it restores, then throws them away.', 'sitecarry' ); ?>">
											<?php esc_html_e( 'Rehearse', 'sitecarry' ); ?>
										</button>
										<?php endif; ?>
										<?php if ( 'incremental' !== $package_type && $on_server ) : ?>
										<button type="button" class="sitecarry-pull-create" data-id="<?php echo esc_attr( $package_id ); ?>"
											data-when="<?php echo esc_attr( $stamp ? wp_date( $format, $stamp ) : $package_id ); ?>"
											title="<?php esc_attr_e( 'Lets another site pull this package straight from here, with no download and upload by hand.', 'sitecarry' ); ?>">
											<?php esc_html_e( 'Create migration link', 'sitecarry' ); ?>
										</button>
										<?php endif; ?>
										<button type="button" class="sitecarry-danger sitecarry-delete"
											data-id="<?php echo esc_attr( $package_id ); ?>"
											data-describe="<?php echo esc_attr( $describe ); ?>"
											data-warning="<?php echo esc_attr( implode( ' ', $warnings ) ); ?>">
											<?php esc_html_e( 'Delete backup', 'sitecarry' ); ?>
										</button>
									</div>
								</details>
							</div>
						</div>

						<p class="sitecarry-verify-result" role="status" aria-live="polite" hidden></p>

						<details class="sitecarry-report"<?php echo $problems ? ' open' : ''; ?>>
							<summary><?php esc_html_e( 'What is inside this package', 'sitecarry' ); ?></summary>
							<dl class="sitecarry-report-grid">
								<div>
									<dt><?php esc_html_e( 'Database', 'sitecarry' ); ?></dt>
									<dd>
										<?php
										/* translators: %s: number of tables. */
										echo esc_html( sprintf( _n( '%s table', '%s tables', $db_tables, 'sitecarry' ), number_format_i18n( $db_tables ) ) . ( $db_bytes > 0 ? ' · ' . Plugin::format_bytes( $db_bytes ) : '' ) );
										?>
										<small><?php echo esc_html( (string) ( $manifest['database']['prefix'] ?? '' ) . ' · ' . (string) ( $manifest['database']['charset'] ?? '' ) ); ?></small>
									</dd>
								</div>
								<div>
									<dt><?php esc_html_e( 'Files', 'sitecarry' ); ?></dt>
									<dd>
										<?php
										echo esc_html(
											'incremental' === $package_type
												/* translators: 1: changed files, 2: their size. */
												? sprintf( __( '%1$s changed · %2$s', 'sitecarry' ), number_format_i18n( (int) ( $manifest['files']['archived'] ?? 0 ) ), Plugin::format_bytes( (int) ( $manifest['files']['archived_bytes'] ?? 0 ) ) )
												/* translators: 1: number of files, 2: their size. */
												: sprintf( __( '%1$s files · %2$s', 'sitecarry' ), $files, Plugin::format_bytes( (int) ( $manifest['files']['bytes'] ?? 0 ) ) )
										);
										?>
										<small><?php esc_html_e( 'wp-config.php kept out, as always', 'sitecarry' ); ?></small>
									</dd>
								</div>
								<div>
									<dt><?php esc_html_e( 'Left out', 'sitecarry' ); ?></dt>
									<dd>
										<?php
										/* translators: %d: number of excluded paths. */
										echo esc_html( sprintf( _n( '%d path on the exclude list', '%d paths on the exclude list', $excluded, 'sitecarry' ), $excluded ) );
										?>
										<small>
											<?php
											echo esc_html(
												$skipped_ok > 0
													/* translators: %d: number of files. */
													? sprintf( _n( 'and %d link or file deleted while it ran', 'and %d links or files deleted while it ran', $skipped_ok, 'sitecarry' ), $skipped_ok )
													: __( 'cache, other backup plugins, your own lines', 'sitecarry' )
											);
											?>
										</small>
									</dd>
								</div>
								<div>
									<dt><?php esc_html_e( 'Checksum', 'sitecarry' ); ?></dt>
									<dd>
										SHA-256
										<small><?php echo esc_html( '' !== $sha ? substr( $sha, 0, 8 ) . ' … ' . substr( $sha, -8 ) : __( 'too large to hash in one request', 'sitecarry' ) ); ?></small>
									</dd>
								</div>
							</dl>
							<?php if ( $problems ) : ?>
								<div class="sitecarry-report-warn">
									<strong>
										<?php
										/* translators: %d: number of files. */
										echo esc_html( sprintf( _n( '%d file is not in this package:', '%d files are not in this package:', count( $problems ), 'sitecarry' ), count( $problems ) ) );
										?>
									</strong>
									<?php esc_html_e( 'Everything else is. A file over the size limit can be let in by raising the limit under Settings.', 'sitecarry' ); ?>
									<ul>
										<?php foreach ( array_slice( $problems, 0, 10 ) as $problem ) : ?>
											<li><?php echo esc_html( $problem ); ?></li>
										<?php endforeach; ?>
										<?php if ( count( $problems ) > 10 ) : ?>
											<li>
												<?php
												/* translators: %d: number of further files. */
												echo esc_html( sprintf( __( '… and %d more', 'sitecarry' ), count( $problems ) - 10 ) );
												?>
											</li>
										<?php endif; ?>
									</ul>
								</div>
							<?php endif; ?>
						</details>
					</li>
				<?php endforeach; ?>
				</ul>
			</section>

			<?php
			/*
			 * Everything to the left describes what exists right now. A package pruned by
			 * retention takes its whole story with it — the run that built it, the
			 * rehearsal that proved it — so on a site that keeps five backups, nothing
			 * older than five days has ever been visible. This is the only record that
			 * outlives what it describes.
			 */
			$history = \Dotance\Sitecarry\History::all( 20 );
			$recent  = \Dotance\Sitecarry\History::summary( 30 );
			?>

			<?php if ( $history ) : ?>
				<?php
				/**
				 * The "(2 failed)" half. Kept apart from the noun so each caller can hand
				 * _n() a pair of literal strings — a variable there is invisible to the
				 * tools that collect strings for translation.
				 *
				 * @param int $failed How many went wrong.
				 * @return string
				 */
				$failures = static function ( $failed ) {
					return 0 === $failed
						? __( '(all passed)', 'sitecarry' )
						/* translators: %s: number that failed. */
						: sprintf( __( '(%s failed)', 'sitecarry' ), number_format_i18n( $failed ) );
				};

				$backups = sprintf(
					/* translators: %s: number of backups. */
					_n( '%s backup', '%s backups', $recent['backups'], 'sitecarry' ),
					number_format_i18n( $recent['backups'] )
				);

				$rehearsals = sprintf(
					/* translators: %s: number of rehearsals. */
					_n( '%s rehearsal', '%s rehearsals', $recent['rehearsals'], 'sitecarry' ),
					number_format_i18n( $recent['rehearsals'] )
				);

				if ( $recent['backups'] > 0 ) {
					$backups .= ' ' . $failures( $recent['failures'] );
				}

				if ( $recent['rehearsals'] > 0 ) {
					$rehearsals .= ' ' . $failures( $recent['rehearsal_failures'] );
				}
				?>
				<div class="sitecarry-side">
				<?php
				$space = \Dotance\Sitecarry\Health::space( $packages );
				// The free part is drawn at most four times the used parts, so a large disk
				// cannot shrink them to nothing; with no real free space, only they are drawn.
				$used  = $space['packages'] + $space['site'];
				$scale = max( 1, $used + min( (int) $space['free'], 4 * max( 1, $used ) ) );
				?>
				<section class="sitecarry-card sitecarry-space">
					<header class="sitecarry-card-head">
						<h2><?php esc_html_e( 'Space on this server', 'sitecarry' ); ?></h2>
						<a class="sitecarry-card-meta sitecarry-push" href="<?php echo esc_url( admin_url( 'admin.php?page=sitecarry-settings' ) ); ?>"><?php esc_html_e( 'Limits', 'sitecarry' ); ?></a>
					</header>
					<div class="sitecarry-space-total">
						<strong><?php echo esc_html( Plugin::format_bytes( $space['packages'] ) ); ?></strong>
						<span>
							<?php
							echo esc_html(
								$space['limit'] > 0
									/* translators: 1: number of packages, 2: size limit. */
									? sprintf( _n( 'used by %1$d package, of a %2$s limit', 'used by %1$d packages, of a %2$s limit', $space['count'], 'sitecarry' ), $space['count'], Plugin::format_bytes( $space['limit'] ) )
									/* translators: %d: number of packages. */
									: sprintf( _n( 'used by %d package', 'used by %d packages', $space['count'], 'sitecarry' ), $space['count'] )
							);
							?>
						</span>
					</div>
					<?php if ( $used > 0 ) : ?>
						<div class="sitecarry-space-bar" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: 1: packages, 2: site. */ __( 'Packages %1$s, the site itself %2$s', 'sitecarry' ), Plugin::format_bytes( $space['packages'] ), Plugin::format_bytes( $space['site'] ) ) ); ?>">
							<i class="is-packages" style="width: <?php echo esc_attr( (string) max( 0.5, round( 100 * $space['packages'] / $scale, 1 ) ) ); ?>%"></i>
							<i class="is-site" style="width: <?php echo esc_attr( (string) round( 100 * $space['site'] / $scale, 1 ) ); ?>%"></i>
						</div>
					<?php endif; ?>
					<ul class="sitecarry-space-rows">
						<li><span class="sitecarry-swatch is-packages"></span><?php esc_html_e( 'Backup packages', 'sitecarry' ); ?><b><?php echo esc_html( Plugin::format_bytes( $space['packages'] ) ); ?></b></li>
						<li><span class="sitecarry-swatch is-site"></span><?php esc_html_e( 'The site itself', 'sitecarry' ); ?><b><?php echo esc_html( Plugin::format_bytes( $space['site'] ) ); ?></b></li>
						<li><span class="sitecarry-swatch is-free"></span><?php esc_html_e( 'Free for this site', 'sitecarry' ); ?><b>
							<?php
							if ( null !== $space['free'] ) {
								echo esc_html( Plugin::format_bytes( (int) $space['free'] ) );
							} else {
								echo esc_html( $space['shared'] ? __( 'not reported', 'sitecarry' ) : __( 'host does not say', 'sitecarry' ) );
							}
							?>
						</b></li>
					</ul>
					<p class="sitecarry-space-note">
						<?php
						if ( $space['next'] > 0 && null !== $space['free'] ) {
							echo esc_html(
								\Dotance\Sitecarry\Health::fits( $space['next'], $space['free'] )
									/* translators: %s: estimated size. */
									? sprintf( __( 'The next backup needs about %s: there is room.', 'sitecarry' ), Plugin::format_bytes( $space['next'] ) )
									/* translators: %s: estimated size. */
									: sprintf( __( 'The next backup needs about %s, which would leave less than 1 GB free.', 'sitecarry' ), Plugin::format_bytes( $space['next'] ) )
							);
							echo ' ';
						}

						// Shared hosting reports the whole server's disk, not what the plan allows.
						if ( $space['shared'] ) {
							echo esc_html(
								$space['limit'] > 0
									/* translators: %s: the size limit. */
									? sprintf( __( 'This host reports its whole shared disk, not the space your plan has left, so Sitecarry goes by your %s limit. Your plan\'s space is shown in your hosting panel.', 'sitecarry' ), Plugin::format_bytes( $space['limit'] ) )
									: __( 'This host reports its whole shared disk, not the space your plan has left. Set a size limit under Settings to keep backups from filling your plan; its space is shown in your hosting panel.', 'sitecarry' )
							);
							echo ' ';
						}

						if ( $space['cleaned'] ) {
							echo esc_html(
								sprintf(
									/* translators: 1: size freed, 2: date. */
									__( 'Leftovers from stopped backups are cleared on their own; the last clean-up freed %1$s on %2$s.', 'sitecarry' ),
									Plugin::format_bytes( (int) $space['cleaned']['bytes'] ),
									wp_date( 'j M', (int) $space['cleaned']['at'] )
								)
							);
						} else {
							esc_html_e( 'Leftovers from stopped backups are cleared on their own.', 'sitecarry' );
						}
						?>
					</p>
				</section>
				<section class="sitecarry-card sitecarry-history">
					<header class="sitecarry-card-head">
						<h2><?php esc_html_e( 'Recent activity', 'sitecarry' ); ?></h2>
						<button type="button" class="sitecarry-link-button sitecarry-forget sitecarry-push" id="sitecarry-forget">
							<?php esc_html_e( 'Clear history', 'sitecarry' ); ?>
						</button>
					</header>
					<p class="sitecarry-card-sub">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: backups phrase, 2: rehearsals phrase. */
								__( 'Last 30 days: %1$s · %2$s', 'sitecarry' ),
								$backups,
								$rehearsals
							)
						);
						?>
					</p>

					<ol class="sitecarry-timeline sitecarry-log">
						<?php
						foreach ( array_slice( $history, 0, 8 ) as $entry ) :
							$kinds = array(
								'backup'    => $entry['ok'] ? __( 'Backup', 'sitecarry' ) : __( 'Backup failed', 'sitecarry' ),
								'rehearsal' => $entry['ok'] ? __( 'Rehearsed', 'sitecarry' ) : __( 'Rehearsal failed', 'sitecarry' ),
								'deleted'   => __( 'Deleted', 'sitecarry' ),
								'sent'      => __( 'Sent to storage', 'sitecarry' ),
								'restore'   => $entry['ok'] ? __( 'Site restored', 'sitecarry' ) : __( 'Restore failed', 'sitecarry' ),
								'storage'   => $entry['ok'] ? __( 'Storage working again', 'sitecarry' ) : __( 'Storage stopped working', 'sitecarry' ),
								'checked'   => $entry['ok'] ? __( 'Copy checked', 'sitecarry' ) : __( 'Copy did not match', 'sitecarry' ),
								'late'      => __( 'Backup is late', 'sitecarry' ),
								'cleaned'   => __( 'Cleaned up', 'sitecarry' ),
								'space'     => __( 'Backup not started', 'sitecarry' ),
							);

							$kind  = isset( $kinds[ $entry['kind'] ] ) ? $kinds[ $entry['kind'] ] : $entry['kind'];
							$state = empty( $entry['ok'] ) ? 'is-bad' : ( 'deleted' === $entry['kind'] ? '' : 'is-good' );
							?>
							<li class="<?php echo esc_attr( $state ); ?>">
								<span class="sitecarry-log-line">
									<span class="sitecarry-log-kind"><?php echo esc_html( $kind ); ?></span>
									<span class="sitecarry-log-detail"><?php echo esc_html( (string) $entry['detail'] ); ?></span>
								</span>
								<span class="sitecarry-log-when">
									<?php echo esc_html( wp_date( $format, (int) $entry['at'] ) ); ?>
								</span>
							</li>
						<?php endforeach; ?>
					</ol>

					<p class="sitecarry-fine">
						<?php esc_html_e( 'Kept whether or not the package still exists, so a backup pruned last month can still account for itself.', 'sitecarry' ); ?>
					</p>
				</section>
				</div>
			<?php endif; ?>
			</div>

			<?php if ( $pull_links ) : ?>
				<section class="sitecarry-card sitecarry-pull-links" id="sitecarry-pull-links">
					<header class="sitecarry-card-head">
						<h2><?php esc_html_e( 'Migration links', 'sitecarry' ); ?></h2>
						<span class="sitecarry-count"><?php echo esc_html( number_format_i18n( count( $pull_links ) ) ); ?></span>
						<span class="sitecarry-card-meta"><?php esc_html_e( 'Let another site pull a package straight from this server, so nothing has to be downloaded and uploaded by hand.', 'sitecarry' ); ?></span>
					</header>
					<ul class="sitecarry-pull-list">
						<?php
						foreach ( $pull_links as $link ) :
							$taken = isset( $packages[ $link['id'] ]['created_at'] ) ? strtotime( (string) $packages[ $link['id'] ]['created_at'] ) : 0;

							switch ( $link['state'] ) {
								case 'progress':
									$tone  = 'is-good';
									$label = __( 'Being downloaded', 'sitecarry' );
									$when  = sprintf(
										/* translators: %s: when the link stops working. */
										__( 'Expires %s', 'sitecarry' ),
										wp_date( $format, (int) $link['expires'] )
									);
									break;
								case 'used':
									$tone  = '';
									$label = __( 'Used', 'sitecarry' );
									$when  = sprintf(
										/* translators: %s: when the package was downloaded. */
										__( 'Downloaded %s, now closed', 'sitecarry' ),
										wp_date( $format, (int) $link['used_at'] )
									);
									break;
								case 'revoked':
									$tone  = 'is-bad';
									$label = __( 'Revoked', 'sitecarry' );
									$when  = sprintf(
										/* translators: %s: when the link was revoked. */
										__( 'Revoked %s', 'sitecarry' ),
										wp_date( $format, (int) $link['revoked'] )
									);
									break;
								case 'expired':
									$tone  = '';
									$label = __( 'Expired', 'sitecarry' );
									$when  = sprintf(
										/* translators: %s: when the link stopped working. */
										__( 'Expired %s', 'sitecarry' ),
										wp_date( $format, (int) $link['expires'] )
									);
									break;
								default:
									$tone  = 'is-warn';
									$label = __( 'Waiting', 'sitecarry' );
									$when  = sprintf(
										/* translators: %s: when the link stops working. */
										__( 'Not used yet. Expires %s', 'sitecarry' ),
										wp_date( $format, (int) $link['expires'] )
									);
							}

							$open = in_array( $link['state'], array( 'waiting', 'progress' ), true );
							?>
							<li>
								<span class="sitecarry-package-icon"><?php Icons::render( 'link', 17, 2.2 ); ?></span>
								<div class="sitecarry-pull-text">
									<strong>
										<?php
										echo esc_html(
											$taken
												/* translators: %s: when the package was taken. */
												? sprintf( __( 'Package of %s', 'sitecarry' ), wp_date( $format, $taken ) )
												: $link['id']
										);
										?>
									</strong>
									<span><?php echo esc_html( $when ); ?></span>
								</div>
								<span class="sitecarry-pill <?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $label ); ?></span>
								<?php if ( $open ) : ?>
									<button type="button" class="sitecarry-btn sitecarry-btn-sm sitecarry-pull-revoke" data-hash="<?php echo esc_attr( $link['hash'] ); ?>"><?php esc_html_e( 'Revoke', 'sitecarry' ); ?></button>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				</section>
			<?php endif; ?>

			<section class="sitecarry-card sitecarry-help">
				<details class="sitecarry-why">
					<summary><?php esc_html_e( 'Restoring on another server', 'sitecarry' ); ?></summary>
					<ol>
						<li><?php esc_html_e( 'Download the Installer, and the Archive of every package the row says it needs.', 'sitecarry' ); ?></li>
						<li><?php esc_html_e( 'Upload them into the target folder on the other server — the folder WordPress should live in.', 'sitecarry' ); ?></li>
						<li><?php esc_html_e( 'Create an empty database there, and have its name, user and password ready.', 'sitecarry' ); ?></li>
						<li><?php esc_html_e( 'Open installer.php in a browser and enter the restore passphrase from the list above.', 'sitecarry' ); ?></li>
					</ol>
					<p>
						<strong><?php esc_html_e( 'Keep the passphrase.', 'sitecarry' ); ?></strong>
						<?php esc_html_e( 'It is stored only on this site and is not inside the archive. Without it the installer will refuse to run — which is what stops anyone else who finds the file from overwriting the target site.', 'sitecarry' ); ?>
					</p>
					<p>
						<?php esc_html_e( 'The installer deletes itself and the archives when it finishes. If a restore is abandoned partway, remove them by hand — an archive contains a full copy of the database.', 'sitecarry' ); ?>
					</p>
				</details>

				<details class="sitecarry-why">
					<summary><?php esc_html_e( 'What is inside an archive', 'sitecarry' ); ?></summary>
					<p>
						<?php esc_html_e( 'You never have to open one — the installer reads it as it is — but if you do, this is the shape of it:', 'sitecarry' ); ?>
					</p>
					<pre class="sitecarry-code">archive.zip
├── www/           <?php esc_html_e( 'every file of the site, exactly as it sits on the server', 'sitecarry' ); ?>

├── database.sql   <?php esc_html_e( 'the whole database, as one export', 'sitecarry' ); ?>

└── manifest.json  <?php esc_html_e( 'what was backed up, and the checksum Verify reads', 'sitecarry' ); ?>
</pre>
					<p>
						<strong><?php esc_html_e( 'The database sits beside the www folder, not inside it.', 'sitecarry' ); ?></strong>
						<?php esc_html_e( 'Looking for it among the site files is the usual reason people conclude it is missing.', 'sitecarry' ); ?>
					</p>
				</details>
			</section>

		<?php endif; ?>
		</div>

		<?php
		/*
		 * A restore replaces the site under the reader's feet, so it takes over the
		 * screen rather than writing a line into a row. Nothing here is drawn until a
		 * restore starts.
		 */
		?>
		<div class="sitecarry-restore-panel" id="sitecarry-restore-panel" hidden>
			<section class="sitecarry-restore-main">
				<div class="sitecarry-restore-head">
					<span class="sitecarry-dialog-icon"><?php Icons::render( 'rotate', 22, 2.2 ); ?></span>
					<div>
						<h2 id="sitecarry-restore-heading"><?php echo esc_html( sprintf( /* translators: %s: site name. */ __( 'Restoring %s', 'sitecarry' ), get_bloginfo( 'name' ) ) ); ?></h2>
						<p id="sitecarry-restore-from"></p>
					</div>
					<span class="sitecarry-state is-warn" id="sitecarry-restore-badge"><?php esc_html_e( 'Leave this tab open', 'sitecarry' ); ?></span>
				</div>

				<ol class="sitecarry-stepper" id="sitecarry-stepper">
					<li data-step="download"><i>1</i><span><?php esc_html_e( 'Download', 'sitecarry' ); ?></span></li>
					<li data-step="safety"><i>2</i><span><?php esc_html_e( 'Safety backup', 'sitecarry' ); ?></span></li>
					<li data-step="database"><i>3</i><span><?php esc_html_e( 'Import database', 'sitecarry' ); ?></span></li>
					<li data-step="swap"><i>4</i><span><?php esc_html_e( 'Swap tables', 'sitecarry' ); ?></span></li>
					<li data-step="files"><i>5</i><span><?php esc_html_e( 'Put files back', 'sitecarry' ); ?></span></li>
					<li data-step="finish"><i>6</i><span><?php esc_html_e( 'Finish', 'sitecarry' ); ?></span></li>
				</ol>

				<div class="sitecarry-restore-now">
					<div class="sitecarry-restore-step">
						<span id="sitecarry-restore-step" role="status" aria-live="polite"></span>
						<span class="sitecarry-restore-bytes" id="sitecarry-restore-bytes"></span>
					</div>
					<div class="sitecarry-bar is-indeterminate" id="sitecarry-restore-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-label="<?php esc_attr_e( 'Restore progress', 'sitecarry' ); ?>"><span id="sitecarry-restore-fill"></span></div>
				</div>

				<div class="sitecarry-callout is-bad" id="sitecarry-restore-fail" role="alert" hidden>
					<?php Icons::render( 'alert', 19, 2.2 ); ?><span id="sitecarry-restore-fail-text"></span>
				</div>
				<div><button type="button" class="sitecarry-btn" id="sitecarry-restore-reload" hidden><?php esc_html_e( 'Back to Backups', 'sitecarry' ); ?></button></div>

				<ul class="sitecarry-restore-log" id="sitecarry-restore-log"></ul>
			</section>

			<aside class="sitecarry-restore-side">
				<section class="sitecarry-card">
					<div class="sitecarry-before-swap">
						<h2><?php esc_html_e( 'Your site is untouched', 'sitecarry' ); ?></h2>
						<p><?php esc_html_e( 'Nothing has been replaced yet. The package is downloaded and proven first; if anything fails before the swap, the site carries on exactly as it was.', 'sitecarry' ); ?></p>
					</div>
					<div class="sitecarry-after-swap" hidden>
						<h2><?php esc_html_e( 'The database is now the package\'s', 'sitecarry' ); ?></h2>
						<p><?php esc_html_e( 'The tables were swapped in. The ones they replaced are kept for two days. The files are being put back, so the site is part old, part new until this finishes.', 'sitecarry' ); ?></p>
					</div>
				</section>
				<section class="sitecarry-card">
					<h2><?php esc_html_e( 'While it runs', 'sitecarry' ); ?></h2>
					<ul>
						<li><b><?php esc_html_e( 'Visitors', 'sitecarry' ); ?></b> <?php esc_html_e( 'see a short "being restored" page once the swap starts.', 'sitecarry' ); ?></li>
						<li><b><?php esc_html_e( 'wp-admin', 'sitecarry' ); ?></b> <?php esc_html_e( 'stays open for you.', 'sitecarry' ); ?></li>
						<li><b><?php esc_html_e( 'Closed the tab?', 'sitecarry' ); ?></b> <?php esc_html_e( 'Reopen Backups and it picks up where it stopped.', 'sitecarry' ); ?></li>
					</ul>
				</section>
			</aside>
		</div>
	</div>

	<?php $dest_name = Storage::enabled() ? (string) Storage::client()->label() : ''; ?>
	<?php if ( '' !== $dest_name ) : ?>
	<dialog class="sitecarry-dialog sitecarry-dest-dialog" id="sitecarry-dest-dialog" aria-labelledby="sitecarry-dest-title">
		<div class="sitecarry-dialog-head">
			<h2 id="sitecarry-dest-title"><?php esc_html_e( 'Where should this backup go?', 'sitecarry' ); ?></h2>
		</div>
		<div class="sitecarry-dialog-body">
			<p><?php esc_html_e( 'A package of the whole site is built on this server either way.', 'sitecarry' ); ?></p>
			<div class="sitecarry-dest-options" role="radiogroup" aria-labelledby="sitecarry-dest-title">
				<label class="sitecarry-dest-option">
					<input type="radio" name="sitecarry-dest" value="remote" checked>
					<span class="sitecarry-dest-text">
						<strong><?php Icons::render( 'cloud', 17, 2.2 ); ?>
						<?php
						/* translators: %s: storage name, e.g. Google Drive. */
						echo esc_html( sprintf( __( 'This server and %s', 'sitecarry' ), $dest_name ) );
						?>
						</strong>
						<span>
						<?php
						/* translators: %s: storage name, e.g. Google Drive. */
						echo esc_html( sprintf( __( 'Sent to %s as soon as it is built. What your Storage settings say.', 'sitecarry' ), $dest_name ) );
						?>
						</span>
					</span>
					<span class="sitecarry-dest-usual"><?php esc_html_e( 'Usual', 'sitecarry' ); ?></span>
				</label>
				<label class="sitecarry-dest-option">
					<input type="radio" name="sitecarry-dest" value="local">
					<span class="sitecarry-dest-text">
						<strong><?php Icons::render( 'server', 17, 2.2 ); ?> <?php esc_html_e( 'This server only', 'sitecarry' ); ?></strong>
						<span>
						<?php
						/* translators: %s: storage name, e.g. Google Drive. */
						echo esc_html( sprintf( __( 'Nothing is uploaded. Quicker, for a backup you want before a change. You can still send it to %s later.', 'sitecarry' ), $dest_name ) );
						?>
						</span>
					</span>
				</label>
			</div>
		</div>
		<div class="sitecarry-dialog-foot">
			<span><?php esc_html_e( 'Scheduled backups always follow your Storage settings.', 'sitecarry' ); ?></span>
			<div>
				<button type="button" class="sitecarry-btn" id="sitecarry-dest-cancel"><?php esc_html_e( 'Cancel', 'sitecarry' ); ?></button>
				<button type="button" class="sitecarry-btn sitecarry-btn-primary" id="sitecarry-dest-go"><?php esc_html_e( 'Create backup', 'sitecarry' ); ?></button>
			</div>
		</div>
	</dialog>
	<?php endif; ?>

	<dialog class="sitecarry-dialog" id="sitecarry-restore-dialog" aria-labelledby="sitecarry-dialog-title">
		<div class="sitecarry-dialog-head">
			<span class="sitecarry-dialog-icon"><?php Icons::render( 'rotate', 20, 2.2 ); ?></span>
			<h2 id="sitecarry-dialog-title"></h2>
		</div>
		<div class="sitecarry-dialog-body">
			<p><?php esc_html_e( 'Every file and the whole database are replaced by what that package holds.', 'sitecarry' ); ?></p>
			<div class="sitecarry-callout is-warn"><?php Icons::render( 'alert', 19, 2.2 ); ?><span id="sitecarry-dialog-loss"></span></div>
			<div class="sitecarry-callout" id="sitecarry-dialog-fetch" hidden><?php Icons::render( 'cloud', 19, 2 ); ?><span></span></div>
			<label class="sitecarry-check-card">
				<input type="checkbox" id="sitecarry-restore-safety" checked>
				<span><strong><?php esc_html_e( 'Take a backup of the site as it is now first', 'sitecarry' ); ?></strong>
				<span><?php esc_html_e( 'Recommended. It is the way back if the restore is not what you wanted.', 'sitecarry' ); ?></span></span>
			</label>
			<div class="sitecarry-checks-title"><?php esc_html_e( 'Checked before anything changes', 'sitecarry' ); ?></div>
			<ul class="sitecarry-checks">
				<li><span><b><?php esc_html_e( 'Package verified.', 'sitecarry' ); ?></b> <?php esc_html_e( 'Its size and checksum match.', 'sitecarry' ); ?></span></li>
				<li><span><b><?php esc_html_e( 'Enough disk space', 'sitecarry' ); ?></b> <?php esc_html_e( 'for the files that come out.', 'sitecarry' ); ?></span></li>
				<li><span><b><?php esc_html_e( 'The database can rename tables,', 'sitecarry' ); ?></b> <?php esc_html_e( 'so the swap is one atomic step.', 'sitecarry' ); ?></span></li>
				<li><span><b><?php esc_html_e( 'Left exactly as they are:', 'sitecarry' ); ?></b> <?php esc_html_e( 'wp-config.php, your backups and Sitecarry itself.', 'sitecarry' ); ?></span></li>
			</ul>
		</div>
		<div class="sitecarry-dialog-foot">
			<span><?php esc_html_e( 'The tables it replaces are kept for two days.', 'sitecarry' ); ?></span>
			<div>
				<button type="button" class="sitecarry-btn" id="sitecarry-restore-cancel"><?php esc_html_e( 'Cancel', 'sitecarry' ); ?></button>
				<button type="button" class="sitecarry-btn sitecarry-btn-primary" id="sitecarry-restore-go"><?php Icons::render( 'rotate', 16, 2.2 ); ?><?php esc_html_e( 'Restore this site', 'sitecarry' ); ?></button>
			</div>
		</div>
	</dialog>

	<dialog class="sitecarry-dialog" id="sitecarry-pull-dialog" aria-labelledby="sitecarry-pull-title">
		<div class="sitecarry-dialog-head">
			<span class="sitecarry-dialog-icon"><?php Icons::render( 'link', 20, 2.2 ); ?></span>
			<h2 id="sitecarry-pull-title"></h2>
		</div>

		<div class="sitecarry-dialog-body" id="sitecarry-pull-form">
			<p><?php esc_html_e( 'Give the link and the key to whoever is setting up the other site. The installer there downloads this package straight from here. Nothing passes through anyone\'s computer.', 'sitecarry' ); ?></p>
			<div class="sitecarry-row">
				<div class="sitecarry-row-text">
					<strong id="sitecarry-pull-life-label"><?php esc_html_e( 'Valid for', 'sitecarry' ); ?></strong>
					<span><?php esc_html_e( 'It works for one download, and stops working after this long.', 'sitecarry' ); ?></span>
				</div>
				<div class="sitecarry-seg" role="radiogroup" aria-labelledby="sitecarry-pull-life-label">
					<label><input class="sitecarry-visually-hidden" type="radio" name="sitecarry-pull-life" value="1h"><span><?php esc_html_e( '1 hour', 'sitecarry' ); ?></span></label>
					<label><input class="sitecarry-visually-hidden" type="radio" name="sitecarry-pull-life" value="24h" checked><span><?php esc_html_e( '24 hours', 'sitecarry' ); ?></span></label>
					<label><input class="sitecarry-visually-hidden" type="radio" name="sitecarry-pull-life" value="7d"><span><?php esc_html_e( '7 days', 'sitecarry' ); ?></span></label>
				</div>
			</div>
			<div class="sitecarry-callout is-bad" id="sitecarry-pull-error" role="alert" hidden><?php Icons::render( 'alert', 19, 2.2 ); ?><span></span></div>
		</div>

		<div class="sitecarry-dialog-body" id="sitecarry-pull-result" hidden>
			<label class="sitecarry-field"><span><?php esc_html_e( 'Link', 'sitecarry' ); ?></span>
				<span class="sitecarry-copyrow"><input type="text" id="sitecarry-pull-url" readonly><button type="button" class="sitecarry-btn" data-copy="sitecarry-pull-url"><?php esc_html_e( 'Copy', 'sitecarry' ); ?></button></span>
				<span class="sitecarry-hint" id="sitecarry-pull-expires"></span>
			</label>
			<label class="sitecarry-field"><span><?php esc_html_e( 'Key', 'sitecarry' ); ?></span>
				<span class="sitecarry-copyrow"><input type="text" id="sitecarry-pull-key" readonly><button type="button" class="sitecarry-btn" data-copy="sitecarry-pull-key"><?php esc_html_e( 'Copy', 'sitecarry' ); ?></button></span>
				<span class="sitecarry-hint"><?php esc_html_e( 'The restore passphrase of this package. Without it the link downloads nothing, and it is never sent over the internet: the installer proves it knows it.', 'sitecarry' ); ?></span>
			</label>
			<div class="sitecarry-callout is-warn"><?php Icons::render( 'lock', 19, 2.2 ); ?><span><strong><?php esc_html_e( 'Send the link and the key by different routes,', 'sitecarry' ); ?></strong> <?php esc_html_e( 'for example the link by email and the key by chat. A package holds your whole database.', 'sitecarry' ); ?></span></div>
		</div>

		<div class="sitecarry-dialog-foot">
			<span><?php esc_html_e( 'You can revoke it any time from Migration links.', 'sitecarry' ); ?></span>
			<div>
				<button type="button" class="sitecarry-btn" id="sitecarry-pull-cancel"><?php esc_html_e( 'Cancel', 'sitecarry' ); ?></button>
				<button type="button" class="sitecarry-btn" id="sitecarry-pull-revoke" hidden><?php esc_html_e( 'Revoke link', 'sitecarry' ); ?></button>
				<button type="button" class="sitecarry-btn sitecarry-btn-primary" id="sitecarry-pull-go"><?php Icons::render( 'link', 16, 2.2 ); ?><?php esc_html_e( 'Create link', 'sitecarry' ); ?></button>
				<button type="button" class="sitecarry-btn sitecarry-btn-primary" id="sitecarry-pull-done" hidden><?php esc_html_e( 'Done', 'sitecarry' ); ?></button>
			</div>
		</div>
	</dialog>
</div>