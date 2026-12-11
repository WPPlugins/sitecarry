<?php
/**
 * Settings screen: when backups run, and what goes into them.
 *
 * @package Sitecarry
 *
 * @var array  $settings Stored settings.
 * @var int    $next_run UTC timestamp of the next scheduled backup, or null.
 * @var bool   $saved    Whether settings were just saved.
 * @var string $screen   Menu slug.
 * @var array  $pill     Header pill.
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

global $wp_locale;

$frequencies = array(
	'off'        => __( 'Off', 'sitecarry' ),
	'hourly'     => __( 'Hourly', 'sitecarry' ),
	'twicedaily' => __( 'Twice a day', 'sitecarry' ),
	'daily'      => __( 'Daily', 'sitecarry' ),
	'weekly'     => __( 'Weekly', 'sitecarry' ),
);

$levels = array(
	'none'   => __( 'None', 'sitecarry' ),
	'fast'   => __( 'Light', 'sitecarry' ),
	'normal' => __( 'Normal', 'sitecarry' ),
	'best'   => __( 'Maximum', 'sitecarry' ),
);

$rehearse_time = date_i18n(
	(string) get_option( 'time_format' ),
	mktime( \Dotance\Sitecarry\Rehearsal_Schedule::hour(), 0, 0 )
);

?>
<div class="wrap sitecarry-wrap">
	<?php require SITECARRY_PLUGIN_DIR . 'includes/admin/partial-header.php'; ?>

	<form class="sitecarry-main" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="sitecarry_settings">
		<input type="hidden" name="screen" value="sitecarry-settings">
		<?php wp_nonce_field( 'sitecarry_settings' ); ?>

		<div class="sitecarry-title">
			<div>
				<h1><?php esc_html_e( 'Settings', 'sitecarry' ); ?></h1>
				<p class="sitecarry-lede"><?php esc_html_e( 'When backups run, how many are kept, and what goes into them.', 'sitecarry' ); ?></p>
			</div>
		</div>

		<?php if ( $saved ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'sitecarry' ); ?></p></div>
		<?php endif; ?>

		<div class="sitecarry-cols">
			<div class="sitecarry-col">

				<section class="sitecarry-card">
					<div>
						<h2><?php esc_html_e( 'Schedule', 'sitecarry' ); ?></h2>
						<p class="sitecarry-card-sub"><?php esc_html_e( 'When a backup starts on its own, on the site clock, not the server clock.', 'sitecarry' ); ?></p>
					</div>
					<div class="sitecarry-row">
						<div class="sitecarry-row-text">
							<strong id="scy-frequency-label"><?php esc_html_e( 'Run a backup', 'sitecarry' ); ?></strong>
							<span><?php esc_html_e( 'Off means only when you press Create backup.', 'sitecarry' ); ?></span>
						</div>
						<div class="sitecarry-seg" role="radiogroup" aria-labelledby="scy-frequency-label">
							<?php foreach ( $frequencies as $value => $label ) : ?>
								<label><input class="sitecarry-visually-hidden" type="radio" name="frequency" value="<?php echo esc_attr( $value ); ?>" <?php checked( $settings['frequency'], $value ); ?>><span><?php echo esc_html( $label ); ?></span></label>
							<?php endforeach; ?>
						</div>
					</div>
					<div class="sitecarry-row">
						<div class="sitecarry-row-text">
							<strong><label for="scy-hour"><?php esc_html_e( 'At', 'sitecarry' ); ?></label></strong>
							<span><?php esc_html_e( 'Site time. The day applies to weekly backups only, and the hour is ignored for hourly ones.', 'sitecarry' ); ?></span>
						</div>
						<div class="sitecarry-row-control">
							<select name="hour" id="scy-hour">
								<?php for ( $hour = 0; $hour < 24; $hour++ ) : ?>
									<option value="<?php echo esc_attr( (string) $hour ); ?>" <?php selected( (int) $settings['hour'], $hour ); ?>>
										<?php echo esc_html( sprintf( '%02d:00', $hour ) ); ?>
									</option>
								<?php endfor; ?>
							</select>
							<select name="day" id="scy-day" aria-label="<?php esc_attr_e( 'Day of the week', 'sitecarry' ); ?>">
								<?php for ( $day = 0; $day < 7; $day++ ) : ?>
									<option value="<?php echo esc_attr( (string) $day ); ?>" <?php selected( (int) $settings['day'], $day ); ?>>
										<?php echo esc_html( $wp_locale ? $wp_locale->get_weekday( $day ) : (string) $day ); ?>
									</option>
								<?php endfor; ?>
							</select>
						</div>
					</div>
				</section>

				<section class="sitecarry-card">
					<h2><?php esc_html_e( 'How much to keep', 'sitecarry' ); ?></h2>
					<div class="sitecarry-row">
						<div class="sitecarry-row-text">
							<strong><label for="scy-retain"><?php esc_html_e( 'Keep', 'sitecarry' ); ?></label></strong>
							<span><?php esc_html_e( 'Older packages are deleted once this many exist. Use 0 to keep everything — but a full disk takes the site down, so only do that if something else prunes them.', 'sitecarry' ); ?></span>
						</div>
						<div class="sitecarry-row-control">
							<input type="number" name="retain" id="scy-retain" min="0" max="100" value="<?php echo esc_attr( (string) $settings['retain'] ); ?>">
							<span><?php echo empty( $settings['incremental'] ) ? esc_html__( 'packages', 'sitecarry' ) : esc_html__( 'sets', 'sitecarry' ); ?></span>
						</div>
					</div>
					<div class="sitecarry-row">
						<div class="sitecarry-row-text">
							<strong><label for="scy-retain-gb"><?php esc_html_e( 'And at most', 'sitecarry' ); ?></label></strong>
							<span><?php esc_html_e( 'Whichever limit is reached first wins: the oldest packages go until both fit. The newest is never deleted, even if it alone is larger. Use 0 for no size limit.', 'sitecarry' ); ?></span>
						</div>
						<div class="sitecarry-row-control">
							<input type="number" name="retain_gb" id="scy-retain-gb" min="0" max="10000" value="<?php echo esc_attr( (string) $settings['retain_gb'] ); ?>">
							<span><?php esc_html_e( 'GB on this server', 'sitecarry' ); ?></span>
						</div>
					</div>
					<div class="sitecarry-row">
						<div class="sitecarry-row-text">
							<strong><label for="scy-space-guard"><?php esc_html_e( 'Warn me before the server runs out of space', 'sitecarry' ); ?></label></strong>
							<span><?php esc_html_e( 'Before each backup Sitecarry estimates its size from the last one. If less than 1 GB would be left free, the backup does not start and you are told instead of the disk filling up. On shared hosting, which does not report the space a plan has left, it checks the backup against the size limit above instead.', 'sitecarry' ); ?></span>
						</div>
						<input class="sitecarry-toggle" type="checkbox" name="space_guard" id="scy-space-guard" value="1" <?php checked( ! empty( $settings['space_guard'] ) ); ?>>
					</div>
					<p class="sitecarry-hint"><?php esc_html_e( 'When a backup stops halfway, the half-written files it leaves behind are deleted a day later, and the Backups screen says how much space that freed.', 'sitecarry' ); ?></p>
					<?php if ( ! empty( $settings['incremental'] ) ) : ?>
						<details class="sitecarry-why">
							<summary><?php esc_html_e( 'Why sets, not packages', 'sitecarry' ); ?></summary>
							<p><?php esc_html_e( 'With incremental on this counts complete sets, not individual packages — a set is deleted whole or not at all, since removing its full backup would leave the rest unrestorable.', 'sitecarry' ); ?></p>
						</details>
					<?php endif; ?>
					<div class="sitecarry-row">
						<div class="sitecarry-row-text">
							<strong><label for="scy-incremental"><?php esc_html_e( 'Incremental', 'sitecarry' ); ?></label></strong>
							<span><?php esc_html_e( 'Only package files that changed since the last backup. The database is always exported in full; only files are incremental. Much smaller and faster on sites with large uploads folders.', 'sitecarry' ); ?></span>
						</div>
						<input class="sitecarry-toggle" type="checkbox" name="incremental" id="scy-incremental" value="1" <?php checked( ! empty( $settings['incremental'] ) ); ?>>
					</div>
					<div class="sitecarry-row">
						<div class="sitecarry-row-text">
							<strong><label for="scy-full-every"><?php esc_html_e( 'Take a full backup every', 'sitecarry' ); ?></label></strong>
							<span><?php esc_html_e( 'Caps how many archives a restore has to replay, and stops one damaged increment from spoiling months of history.', 'sitecarry' ); ?></span>
						</div>
						<div class="sitecarry-row-control">
							<input type="number" name="full_every" id="scy-full-every" min="2" max="30" value="<?php echo esc_attr( (string) $settings['full_every'] ); ?>">
							<span><?php esc_html_e( 'backups', 'sitecarry' ); ?></span>
						</div>
					</div>
					<details class="sitecarry-why">
						<summary><?php esc_html_e( 'What it costs', 'sitecarry' ); ?></summary>
						<p><?php esc_html_e( 'An incremental package is a difference, not a backup on its own. Restoring one needs every archive back to the last full package, so a restore on another server means uploading all of them. Sitecarry keeps them together and never deletes half a set.', 'sitecarry' ); ?></p>
					</details>
				</section>

				<section class="sitecarry-card">
					<div>
						<h2><?php esc_html_e( 'Proving they work', 'sitecarry' ); ?></h2>
						<p class="sitecarry-card-sub"><?php esc_html_e( 'A backup nobody has tested is a hope, not a backup.', 'sitecarry' ); ?></p>
					</div>
					<div class="sitecarry-row">
						<div class="sitecarry-row-text">
							<strong><label for="scy-rehearse"><?php esc_html_e( 'Rehearse', 'sitecarry' ); ?></label></strong>
							<span>
								<?php
								printf(
									/* translators: %s: time of day, already formatted. */
									esc_html__( 'Rehearse the newest full backup every week, on Sunday at %s. You only hear from it when it fails. The scratch tables are dropped either way, and nothing on this site is touched.', 'sitecarry' ),
									esc_html( $rehearse_time )
								);
								?>
							</span>
						</div>
						<input class="sitecarry-toggle" type="checkbox" name="rehearse" id="scy-rehearse" value="weekly" <?php checked( 'weekly', $settings['rehearse'] ); ?>>
					</div>
					<details class="sitecarry-why">
						<summary><?php esc_html_e( 'What it checks', 'sitecarry' ); ?></summary>
						<p><?php esc_html_e( 'The same six checks the Rehearse button runs: the archive opens, every file decompresses, the database imports into scratch tables, the row count matches, serialized data survives a domain change, and what comes out is a WordPress that would work.', 'sitecarry' ); ?></p>
						<p><?php esc_html_e( 'The hour follows the backup hour, so a rehearsal never lands on top of a backup. It also stands aside if one is running.', 'sitecarry' ); ?></p>
					</details>
				</section>
			</div>

			<div class="sitecarry-col">
				<section class="sitecarry-card">
					<div>
						<h2><?php esc_html_e( 'What goes in', 'sitecarry' ); ?></h2>
						<p class="sitecarry-card-sub"><?php esc_html_e( 'What the export includes, how hard it is squeezed, and what to leave out.', 'sitecarry' ); ?></p>
					</div>
					<div class="sitecarry-row">
						<div class="sitecarry-row-text">
							<strong><label for="scy-transients"><?php esc_html_e( 'Skip transients', 'sitecarry' ); ?></label></strong>
							<span><?php esc_html_e( 'Transients are a cache: they regenerate on their own, and on a neglected site they are often the largest thing in the database.', 'sitecarry' ); ?></span>
						</div>
						<input class="sitecarry-toggle" type="checkbox" name="skip_transients" id="scy-transients" value="1" <?php checked( ! empty( $settings['skip_transients'] ) ); ?>>
					</div>
					<div class="sitecarry-row">
						<div class="sitecarry-row-text">
							<strong><label for="scy-alltables"><?php esc_html_e( 'Include tables that do not belong to this site', 'sitecarry' ); ?></label></strong>
							<span><?php esc_html_e( 'Only needed when another application shares this database.', 'sitecarry' ); ?></span>
						</div>
						<input class="sitecarry-toggle" type="checkbox" name="all_tables" id="scy-alltables" value="1" <?php checked( ! empty( $settings['all_tables'] ) ); ?>>
					</div>
					<div class="sitecarry-row">
						<div class="sitecarry-row-text">
							<strong id="scy-compression-label"><?php esc_html_e( 'Compression', 'sitecarry' ); ?></strong>
							<span><?php esc_html_e( 'Images, video, audio, fonts and archives are stored as they are whatever you pick.', 'sitecarry' ); ?></span>
						</div>
						<div class="sitecarry-seg" role="radiogroup" aria-labelledby="scy-compression-label">
							<?php foreach ( $levels as $value => $label ) : ?>
								<label><input class="sitecarry-visually-hidden" type="radio" name="compression" value="<?php echo esc_attr( $value ); ?>" <?php checked( $settings['compression'], $value ); ?>><span><?php echo esc_html( $label ); ?></span></label>
							<?php endforeach; ?>
						</div>
					</div>
					<details class="sitecarry-why">
						<summary><?php esc_html_e( 'Why Normal costs less than it sounds', 'sitecarry' ); ?></summary>
						<p><?php esc_html_e( 'Images, video, audio, fonts and archives are stored as they are whatever you choose here — they are already compressed, so squeezing them again burns processor time for nothing. On most sites that is the bulk of the uploads folder. The database export is always compressed; it is where compression genuinely pays.', 'sitecarry' ); ?></p>
						<p><?php esc_html_e( 'Choose None if the server is slow but disk and bandwidth are cheap, or if packages go straight to storage that charges by request rather than by gigabyte.', 'sitecarry' ); ?></p>
					</details>
					<label class="sitecarry-field">
						<span><?php esc_html_e( 'Exclude files', 'sitecarry' ); ?></span>
						<textarea name="exclude" id="scy-exclude" rows="4"
							placeholder="wp-content/uploads/large-videos"><?php echo esc_textarea( implode( "\n", (array) $settings['exclude'] ) ); ?></textarea>
						<span class="sitecarry-hint"><?php esc_html_e( 'One path per line, relative to the WordPress folder; a * at the end matches any ending. The folders other backup plugins keep their archives in are listed here so you can see them: delete a line to back that folder up. Caches, .git and node_modules are always skipped.', 'sitecarry' ); ?></span>
					</label>
					<label class="sitecarry-field">
						<span><?php esc_html_e( 'Leave out files larger than (MB)', 'sitecarry' ); ?></span>
						<input type="number" name="max_file_mb" id="scy-max-file" min="0" step="1" value="<?php echo esc_attr( (string) (int) $settings['max_file_mb'] ); ?>">
						<span class="sitecarry-hint"><?php esc_html_e( 'A single file this size or more is not put in the package, and the package says which ones were left out. One file that large is more than a server can write in one go, and a backup stalls on it. 0 puts every file in.', 'sitecarry' ); ?></span>
					</label>
				</section>

				<section class="sitecarry-card sitecarry-summary">
					<h2><?php esc_html_e( 'What this means', 'sitecarry' ); ?></h2>
					<p>
						<?php
						if ( $next_run ) {
							printf(
								/* translators: %s: date and time of the next scheduled backup. */
								esc_html__( 'Next backup %s.', 'sitecarry' ),
								'<b>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next_run ) ) . '</b>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped on this line.
							);
						} else {
							esc_html_e( 'No backup is scheduled. They run only when you press Create backup.', 'sitecarry' );
						}
						?>
						<br>
						<?php
						printf(
							/* translators: %s: how many packages are kept. */
							esc_html__( 'Keeps the newest %s.', 'sitecarry' ),
							'<b>' . ( 0 === (int) $settings['retain'] ? esc_html__( 'all of them', 'sitecarry' ) : esc_html( number_format_i18n( (int) $settings['retain'] ) ) ) . '</b>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both branches are escaped on this line.
						);
						?>
						<br>
						<?php
						echo 'weekly' === $settings['rehearse']
							? esc_html__( 'Rehearses a restore every Sunday.', 'sitecarry' )
							: esc_html__( 'No scheduled rehearsal.', 'sitecarry' );
						?>
					</p>
				</section>
			</div>
		</div>

		<div class="sitecarry-savebar">
			<span class="sitecarry-savebar-note"><?php esc_html_e( 'Changes apply when you save.', 'sitecarry' ); ?></span>
			<button type="submit" class="sitecarry-btn sitecarry-btn-primary"><?php esc_html_e( 'Save settings', 'sitecarry' ); ?></button>
		</div>
	</form>
</div>
