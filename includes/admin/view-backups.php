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
 */

use Dotance\Sitecarry\Plugin;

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

/*
 * One mark, meaning the same thing everywhere on the screen: good, needs
 * attention, or failed. The ledger, the package tags and the activity timeline
 * all use it, so a reader learns it once.
 */
$dot = '<span class="sitecarry-dot" aria-hidden="true"></span>';

?>
<div class="wrap sitecarry-wrap">
	<header class="sitecarry-head">
		<div>
			<h1><?php esc_html_e( 'Backups', 'sitecarry' ); ?></h1>
			<p class="sitecarry-lede"><?php esc_html_e( 'Every package this site has, and whether it can be trusted.', 'sitecarry' ); ?></p>
		</div>
		<span class="sitecarry-version"><?php echo esc_html( 'Sitecarry ' . SITECARRY_VERSION ); ?></span>
	</header>

	<?php
	/*
	 * The question this screen exists to answer, before anything else: is this
	 * site protected right now? Five facts, each with its state marked.
	 */
	$proven = $status['rehearsal'] && ! empty( $status['rehearsal']['passed'] );
	?>
	<dl class="sitecarry-status">
		<div class="sitecarry-status-item <?php echo $status['last'] ? 'is-good' : 'is-warn'; ?>">
			<dt class="sitecarry-status-label"><?php echo $dot; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup declared above. ?><?php esc_html_e( 'Last backup', 'sitecarry' ); ?></dt>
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
			</strong></dd>
		</div>
		<div class="sitecarry-status-item <?php echo $status['next'] ? 'is-good' : 'is-warn'; ?>">
			<dt class="sitecarry-status-label"><?php echo $dot; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup declared above. ?><?php esc_html_e( 'Next scheduled', 'sitecarry' ); ?></dt>
			<dd><strong class="<?php echo $status['next'] ? '' : 'sitecarry-warn'; ?>">
				<?php echo esc_html( $status['next'] ? wp_date( $brief, $status['next'] ) : __( 'Not scheduled', 'sitecarry' ) ); ?>
			</strong></dd>
		</div>
		<div class="sitecarry-status-item <?php echo 'none' === $settings['destination'] ? 'is-warn' : 'is-good'; ?>">
			<dt class="sitecarry-status-label"><?php echo $dot; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup declared above. ?><?php esc_html_e( 'Stored', 'sitecarry' ); ?></dt>
			<dd><strong><?php echo esc_html( $status['destination'] ); ?></strong></dd>
		</div>
		<div class="sitecarry-status-item <?php echo 'never' === $settings['notify'] ? 'is-warn' : 'is-good'; ?>">
			<dt class="sitecarry-status-label"><?php echo $dot; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup declared above. ?><?php esc_html_e( 'Alerts', 'sitecarry' ); ?></dt>
			<dd><strong><?php echo esc_html( $status['notify'] ); ?></strong></dd>
		</div>
		<div class="sitecarry-status-item <?php echo $proven ? 'is-good' : ( $status['rehearsal'] ? 'is-bad' : 'is-warn' ); ?>">
			<dt class="sitecarry-status-label"><?php echo $dot; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup declared above. ?><?php esc_html_e( 'Last proven', 'sitecarry' ); ?></dt>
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
			</strong></dd>
		</div>
	</dl>

	<section class="sitecarry-card sitecarry-run">
		<div class="sitecarry-run-row">
			<button type="button" class="button button-primary button-hero" id="sitecarry-start"<?php disabled( '' !== $database_problem ); ?>>
				<?php esc_html_e( 'Create backup', 'sitecarry' ); ?>
			</button>
			<p class="sitecarry-run-note">
				<?php
				echo '' === $database_problem
					? esc_html__( 'Every file plus the whole database, in one archive. It keeps going if you close this tab.', 'sitecarry' )
					: esc_html( $database_problem );
				?>
			</p>
		</div>

		<?php
		// The whole progress block only exists while a backup is running, so the
		// stop button appears exactly when it could be wanted and never otherwise.
		?>
		<div class="sitecarry-progress" id="sitecarry-progress" hidden>
			<div class="sitecarry-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"
				aria-label="<?php esc_attr_e( 'Backup progress', 'sitecarry' ); ?>"><span id="sitecarry-fill"></span></div>
			<p class="sitecarry-status-line" id="sitecarry-status" role="status" aria-live="polite"></p>
			<p class="description sitecarry-mode" id="sitecarry-mode"></p>

			<p class="sitecarry-stop-row">
				<button type="button" class="button button-link-delete" id="sitecarry-stop">
					<?php esc_html_e( 'Stop backup', 'sitecarry' ); ?>
				</button>
				<span class="description sitecarry-stop-hint" id="sitecarry-stop-hint" hidden>
					<?php esc_html_e( 'This one is not making progress.', 'sitecarry' ); ?>
				</span>
			</p>
		</div>

		<div class="notice notice-error inline sitecarry-error" id="sitecarry-error" hidden>
			<p id="sitecarry-error-text"></p>
		</div>
	</section>

	<section class="sitecarry-card">
		<header class="sitecarry-card-head">
			<h2>
				<?php esc_html_e( 'Packages', 'sitecarry' ); ?>
				<?php if ( $packages ) : ?>
					<span class="sitecarry-count"><?php echo esc_html( number_format_i18n( count( $packages ) ) ); ?></span>
				<?php endif; ?>
			</h2>
			<?php if ( $packages ) : ?>
				<span class="sitecarry-card-meta"><?php esc_html_e( 'Newest first. Restore puts this site back; the installer is for moving it somewhere else.', 'sitecarry' ); ?></span>
			<?php endif; ?>
		</header>

		<?php if ( ! $packages ) : ?>
			<div class="sitecarry-empty">
				<strong><?php esc_html_e( 'No backups yet.', 'sitecarry' ); ?></strong>
				<p>
					<?php esc_html_e( 'Press Create backup above. It packages every file of this site plus a complete database export into one archive, and it can be left to run — closing this tab does not stop it.', 'sitecarry' ); ?>
				</p>
				<p>
					<?php esc_html_e( 'Two things worth doing next: set a schedule in Settings so it keeps happening, and pick somewhere in Storage to send the packages. A backup that only exists on the server it protects is not really a backup.', 'sitecarry' ); ?>
				</p>
			</div>
		<?php endif; ?>

		<?php if ( $packages ) : ?>
			<details class="sitecarry-why sitecarry-restore-help">
				<summary><?php esc_html_e( 'How to restore a backup', 'sitecarry' ); ?></summary>
				<div>
					<p>
						<?php esc_html_e( 'A restore replaces every file of a site, including the ones WordPress is running from — so it happens outside WordPress, from a small installer that does the work on its own.', 'sitecarry' ); ?>
					</p>
					<ol>
						<li><?php esc_html_e( 'Press Get installer on the package you want, and Download archive beside it.', 'sitecarry' ); ?></li>
						<li><?php esc_html_e( 'Upload both files, over FTP or your host\'s file manager, into the folder of the site you are restoring — the folder that holds wp-admin.', 'sitecarry' ); ?></li>
						<li><?php esc_html_e( 'Open installer.php in a browser, enter the restore passphrase shown beside the package, and follow the three steps.', 'sitecarry' ); ?></li>
					</ol>
					<p>
						<?php esc_html_e( 'You can point the restore at a different address and a different database, which is what makes this a migration tool as well. The installer deletes itself and the uploaded archive when it finishes.', 'sitecarry' ); ?>
					</p>
					<p>
						<?php esc_html_e( 'One file is deliberately not in the package: wp-config.php. It holds this site\'s database password and login keys, and those never leave the server. Restoring onto an existing WordPress keeps that site\'s own wp-config.php; restoring into an empty folder writes a fresh one from what you type into the installer.', 'sitecarry' ); ?>
					</p>
				</div>
			</details>
		<?php endif; ?>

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

			$warnings = array();

			if ( $rehearsal && ! empty( $rehearsal['passed'] ) ) {
				$warnings[] = __( 'This is a backup that has been proven to restore.', 'sitecarry' );
			}

			if ( empty( $manifest['remote']['key'] ) ) {
				$warnings[] = __( 'It exists only on this server — deleting it leaves no copy anywhere else.', 'sitecarry' );
			}
			?>
			<li class="sitecarry-package" data-id="<?php echo esc_attr( $package_id ); ?>">
				<div class="sitecarry-package-when">
					<?php echo esc_html( $stamp ? wp_date( $format, $stamp ) : $package_id ); ?>
				</div>

				<div class="sitecarry-package-tags">
					<?php if ( 'incremental' === $package_type ) : ?>
						<span class="sitecarry-tag sitecarry-tag-part is-warn">
							<?php echo $dot; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup declared above. ?>
							<?php
							printf(
								/* translators: %d: number of archives needed to restore this package. */
								esc_html__( 'Changes only · needs %d archives', 'sitecarry' ),
								(int) ( isset( $manifest['chain']['position'] ) ? $manifest['chain']['position'] : 1 )
							);
							?>
						</span>
					<?php elseif ( '' !== $package_type ) : ?>
						<span class="sitecarry-tag">
							<?php echo $dot; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup declared above. ?>
							<?php esc_html_e( 'Full backup', 'sitecarry' ); ?>
						</span>
					<?php endif; ?>

					<?php if ( $rehearsal ) : ?>
						<span class="sitecarry-tag <?php echo empty( $rehearsal['passed'] ) ? 'sitecarry-tag-bad is-bad' : 'sitecarry-tag-good is-good'; ?>">
							<?php echo $dot; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup declared above. ?>
							<?php
							echo esc_html(
								empty( $rehearsal['passed'] )
									? __( 'Rehearsal failed', 'sitecarry' )
									: __( 'Proven to restore', 'sitecarry' )
							);
							?>
						</span>
					<?php else : ?>
						<span class="sitecarry-tag is-warn">
							<?php echo $dot; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup declared above. ?>
							<?php esc_html_e( 'Not yet rehearsed', 'sitecarry' ); ?>
						</span>
					<?php endif; ?>

					<?php if ( ! empty( $manifest['remote']['key'] ) ) : ?>
						<span class="sitecarry-tag is-good">
							<?php echo $dot; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup declared above. ?>
							<?php esc_html_e( 'Copy off-site', 'sitecarry' ); ?>
						</span>
					<?php else : ?>
						<span class="sitecarry-tag is-warn">
							<?php echo $dot; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup declared above. ?>
							<?php esc_html_e( 'This server only', 'sitecarry' ); ?>
						</span>
					<?php endif; ?>
				</div>

				<div class="sitecarry-package-facts">
					<b><?php echo esc_html( $files ); ?></b> <?php esc_html_e( 'files', 'sitecarry' ); ?>
					&middot; <b><?php echo esc_html( $size ); ?></b>
					&middot; <?php echo esc_html( isset( $manifest['site']['home_url'] ) ? $manifest['site']['home_url'] : '' ); ?>
				</div>

				<?php if ( $secret ) : ?>
					<?php
					/*
					 * A column of its own, next to the installer: the passphrase is
					 * what the installer asks for first. It also fills the middle of a
					 * row that was otherwise a long empty gap.
					 */
					?>
					<div class="sitecarry-package-key">
						<span class="sitecarry-secret-label"><?php esc_html_e( 'Restore passphrase', 'sitecarry' ); ?></span>
						<code class="sitecarry-secret"><?php echo esc_html( $secret ); ?></code>
					</div>
				<?php endif; ?>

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
						<button type="button" class="button button-primary sitecarry-restore" data-id="<?php echo esc_attr( $package_id ); ?>"
							data-when="<?php echo esc_attr( $stamp ? wp_date( $format, $stamp ) : $package_id ); ?>">
							<?php esc_html_e( 'Restore this site', 'sitecarry' ); ?>
						</button>
						<?php endif; ?>

						<a class="button<?php echo 'incremental' === $package_type ? ' button-primary' : ''; ?>" href="<?php echo esc_url( $installer ); ?>">
							<?php esc_html_e( 'Get installer', 'sitecarry' ); ?>
						</a>

						<details class="sitecarry-more">
							<summary class="button" aria-label="<?php esc_attr_e( 'More actions for this backup', 'sitecarry' ); ?>">
								<?php esc_html_e( 'More', 'sitecarry' ); ?>
							</summary>
							<div class="sitecarry-more-menu">
								<a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Download archive', 'sitecarry' ); ?></a>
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
			</li>
		<?php endforeach; ?>
		</ul>

		<?php
		// A restore replaces the site under the reader's feet, so it gets a panel of
		// its own rather than the small line a verify writes into.
		?>
		<div class="sitecarry-restore-panel" id="sitecarry-restore-panel" hidden>
			<p class="sitecarry-restore-step" id="sitecarry-restore-step" role="status" aria-live="polite"></p>
			<ul class="sitecarry-restore-log" id="sitecarry-restore-log"></ul>
		</div>
	</section>

	<?php
	/*
	 * Everything above describes what exists right now. A package pruned by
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
		<section class="sitecarry-card sitecarry-history">
			<header class="sitecarry-card-head">
				<h2><?php esc_html_e( 'Recent activity', 'sitecarry' ); ?></h2>
				<span class="sitecarry-card-meta">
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
				</span>
				<button type="button" class="button-link sitecarry-forget" id="sitecarry-forget">
					<?php esc_html_e( 'Clear history', 'sitecarry' ); ?>
				</button>
			</header>

			<ol class="sitecarry-timeline sitecarry-log">
				<?php
				foreach ( $history as $entry ) :
					$kinds = array(
						'backup'    => $entry['ok'] ? __( 'Backup', 'sitecarry' ) : __( 'Backup failed', 'sitecarry' ),
						'rehearsal' => $entry['ok'] ? __( 'Rehearsed', 'sitecarry' ) : __( 'Rehearsal failed', 'sitecarry' ),
						'deleted'   => __( 'Deleted', 'sitecarry' ),
					);

					$kind  = isset( $kinds[ $entry['kind'] ] ) ? $kinds[ $entry['kind'] ] : $entry['kind'];
					$state = empty( $entry['ok'] ) ? 'is-bad' : ( 'deleted' === $entry['kind'] ? '' : 'is-good' );
					?>
					<li class="<?php echo esc_attr( $state ); ?>">
						<?php echo $dot; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup declared above. ?>
						<span class="sitecarry-log-when">
							<?php echo esc_html( wp_date( $format, (int) $entry['at'] ) ); ?>
						</span>
						<span class="sitecarry-log-line">
							<span class="sitecarry-log-kind"><?php echo esc_html( $kind ); ?></span>
							<span class="sitecarry-log-detail"><?php echo esc_html( (string) $entry['detail'] ); ?></span>
						</span>
					</li>
				<?php endforeach; ?>
			</ol>

			<p class="sitecarry-fine">
				<?php esc_html_e( 'Kept whether or not the package still exists, so a backup pruned last month can still account for itself.', 'sitecarry' ); ?>
			</p>
		</section>
	<?php endif; ?>

	<section class="sitecarry-card sitecarry-help">
		<details>
			<summary><?php esc_html_e( 'Restoring onto this site', 'sitecarry' ); ?></summary>
			<p>
				<?php esc_html_e( 'The same three steps as any other server: download the installer and the archive, upload both into this site\'s folder over FTP, and open installer.php in a browser. WordPress cannot overwrite the files it is running from, so the restore has to run outside it. Have the package passphrase and this site\'s database password ready.', 'sitecarry' ); ?>
			</p>
			<p>
				<?php esc_html_e( 'This site\'s own wp-config.php stays where it is — the installer updates it rather than replacing it, because a package never carries one.', 'sitecarry' ); ?>
			</p>
		</details>

		<details>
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

		<details>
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
</div>
