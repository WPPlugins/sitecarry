<?php
/**
 * Settings screen: when backups run, and what goes into them.
 *
 * @package Sitecarry
 *
 * @var array $settings Stored settings.
 * @var int   $next_run UTC timestamp of the next scheduled backup, or null.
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
			<h1><?php esc_html_e( 'Settings', 'sitecarry' ); ?></h1>
			<p class="sitecarry-lede"><?php esc_html_e( 'When backups run, how many are kept, and what goes into them.', 'sitecarry' ); ?></p>
		</div>
		<span class="sitecarry-version"><?php echo esc_html( 'Sitecarry ' . SITECARRY_VERSION ); ?></span>
	</header>

	<?php if ( $saved ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'sitecarry' ); ?></p></div>
	<?php endif; ?>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="sitecarry_settings">
		<input type="hidden" name="screen" value="sitecarry-settings">
		<?php wp_nonce_field( 'sitecarry_settings' ); ?>

		<section class="sitecarry-card sitecarry-section">
			<div class="sitecarry-section-intro">
				<h2><?php esc_html_e( 'Schedule', 'sitecarry' ); ?></h2>
				<p><?php esc_html_e( 'When a backup starts on its own, on the site clock, not the server clock.', 'sitecarry' ); ?></p>
			</div>
			<div class="sitecarry-section-body">
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="scy-frequency"><?php esc_html_e( 'Run a backup', 'sitecarry' ); ?></label></th>
				<td>
					<?php
					$labels = array(
						'off'        => __( 'Never — only when I press Create Backup', 'sitecarry' ),
						'hourly'     => __( 'Every hour', 'sitecarry' ),
						'twicedaily' => __( 'Twice a day', 'sitecarry' ),
						'daily'      => __( 'Every day', 'sitecarry' ),
						'weekly'     => __( 'Every week', 'sitecarry' ),
					);
					?>
					<select name="frequency" id="scy-frequency">
						<?php foreach ( $labels as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings['frequency'], $value ); ?>>
								<?php echo esc_html( $label ); ?>
							</option>
						<?php endforeach; ?>
					</select>

					<?php if ( $next_run ) : ?>
						<p class="description">
							<?php
							printf(
								/* translators: %s: date and time of the next scheduled backup. */
								esc_html__( 'Next backup: %s', 'sitecarry' ),
								esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next_run ) )
							);
							?>
						</p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="scy-hour"><?php esc_html_e( 'At', 'sitecarry' ); ?></label></th>
				<td>
					<select name="hour" id="scy-hour">
						<?php for ( $hour = 0; $hour < 24; $hour++ ) : ?>
							<option value="<?php echo esc_attr( (string) $hour ); ?>" <?php selected( (int) $settings['hour'], $hour ); ?>>
								<?php echo esc_html( sprintf( '%02d:00', $hour ) ); ?>
							</option>
						<?php endfor; ?>
					</select>

					<?php global $wp_locale; ?>
					<select name="day" id="scy-day">
						<?php for ( $day = 0; $day < 7; $day++ ) : ?>
							<option value="<?php echo esc_attr( (string) $day ); ?>" <?php selected( (int) $settings['day'], $day ); ?>>
								<?php echo esc_html( $wp_locale ? $wp_locale->get_weekday( $day ) : (string) $day ); ?>
							</option>
						<?php endfor; ?>
					</select>

					<p class="description">
						<?php esc_html_e( 'Site time. The day applies to weekly backups only, and the hour is ignored for hourly ones.', 'sitecarry' ); ?>
					</p>
				</td>
			</tr>
		</table>
			</div>
		</section>

		<section class="sitecarry-card sitecarry-section">
			<div class="sitecarry-section-intro">
				<h2><?php esc_html_e( 'How much to keep', 'sitecarry' ); ?></h2>
				<p><?php esc_html_e( 'Older packages are deleted as newer ones arrive. Incremental sets are kept whole.', 'sitecarry' ); ?></p>
			</div>
			<div class="sitecarry-section-body">
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Incremental', 'sitecarry' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="incremental" value="1" <?php checked( ! empty( $settings['incremental'] ) ); ?>>
						<?php esc_html_e( 'Only package files that changed since the last backup', 'sitecarry' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'The database is always exported in full; only files are incremental. Much smaller and faster on sites with large uploads folders.', 'sitecarry' ); ?>
					</p>
					<details class="sitecarry-why">
						<summary><?php esc_html_e( 'What it costs', 'sitecarry' ); ?></summary>
						<p class="description">
							<?php esc_html_e( 'An incremental package is a difference, not a backup on its own. Restoring one needs every archive back to the last full package, so a restore on another server means uploading all of them. Sitecarry keeps them together and never deletes half a set.', 'sitecarry' ); ?>
						</p>
					</details>

					<label for="scy-full-every">
						<?php esc_html_e( 'Take a full backup every', 'sitecarry' ); ?>
						<input type="number" name="full_every" id="scy-full-every" min="2" max="30" class="small-text"
							value="<?php echo esc_attr( (string) $settings['full_every'] ); ?>">
						<?php esc_html_e( 'backups', 'sitecarry' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'Caps how many archives a restore has to replay, and stops one damaged increment from spoiling months of history.', 'sitecarry' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="scy-retain"><?php esc_html_e( 'Keep', 'sitecarry' ); ?></label></th>
				<td>
					<input type="number" name="retain" id="scy-retain" min="0" max="100" class="small-text"
						value="<?php echo esc_attr( (string) $settings['retain'] ); ?>">
					<?php echo empty( $settings['incremental'] ) ? esc_html__( 'packages', 'sitecarry' ) : esc_html__( 'sets', 'sitecarry' ); ?>
					<p class="description">
						<?php esc_html_e( 'Older packages are deleted once this many exist. Use 0 to keep everything — but a full disk takes the site down, so only do that if something else prunes them.', 'sitecarry' ); ?>
					</p>
					<?php if ( ! empty( $settings['incremental'] ) ) : ?>
						<details class="sitecarry-why">
							<summary><?php esc_html_e( 'Why sets, not packages', 'sitecarry' ); ?></summary>
							<p class="description">
								<?php esc_html_e( 'With incremental on this counts complete sets, not individual packages — a set is deleted whole or not at all, since removing its full backup would leave the rest unrestorable.', 'sitecarry' ); ?>
							</p>
						</details>
					<?php endif; ?>
				</td>
			</tr>
		</table>
			</div>
		</section>

		<section class="sitecarry-card sitecarry-section">
			<div class="sitecarry-section-intro">
				<h2><?php esc_html_e( 'Proving they work', 'sitecarry' ); ?></h2>
				<p><?php esc_html_e( 'A backup nobody has tested is a hope, not a backup.', 'sitecarry' ); ?></p>
			</div>
			<div class="sitecarry-section-body">
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Rehearse', 'sitecarry' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="rehearse" value="weekly" <?php checked( 'weekly', $settings['rehearse'] ); ?>>
						<?php
						printf(
							/* translators: %s: time of day, already formatted. */
							esc_html__( 'Rehearse the newest full backup every week, on Sunday at %s', 'sitecarry' ),
							esc_html(
								date_i18n(
									(string) get_option( 'time_format' ),
									mktime( \Dotance\Sitecarry\Rehearsal_Schedule::hour(), 0, 0 )
								)
							)
						);
						?>
					</label>
					<p class="description">
						<?php esc_html_e( 'You only hear from it when it fails. The scratch tables are dropped either way, and nothing on this site is touched.', 'sitecarry' ); ?>
					</p>
					<details class="sitecarry-why">
						<summary><?php esc_html_e( 'What it checks', 'sitecarry' ); ?></summary>
						<p class="description">
							<?php esc_html_e( 'The same six checks the Rehearse button runs: the archive opens, every file decompresses, the database imports into scratch tables, the row count matches, serialized data survives a domain change, and what comes out is a WordPress that would work.', 'sitecarry' ); ?>
						</p>
						<p class="description">
							<?php esc_html_e( 'The hour follows the backup hour, so a rehearsal never lands on top of a backup. It also stands aside if one is running.', 'sitecarry' ); ?>
						</p>
					</details>
				</td>
			</tr>
		</table>
			</div>
		</section>

		<section class="sitecarry-card sitecarry-section">
			<div class="sitecarry-section-intro">
				<h2><?php esc_html_e( 'What goes in', 'sitecarry' ); ?></h2>
				<p><?php esc_html_e( 'What the export includes, how hard it is squeezed, and what to leave out.', 'sitecarry' ); ?></p>
			</div>
			<div class="sitecarry-section-body">
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Database', 'sitecarry' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="skip_transients" value="1" <?php checked( ! empty( $settings['skip_transients'] ) ); ?>>
						<?php esc_html_e( 'Skip transients', 'sitecarry' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'Transients are a cache: they regenerate on their own, and on a neglected site they are often the largest thing in the database.', 'sitecarry' ); ?>
					</p>

					<label>
						<input type="checkbox" name="all_tables" value="1" <?php checked( ! empty( $settings['all_tables'] ) ); ?>>
						<?php esc_html_e( 'Include tables that do not belong to this site', 'sitecarry' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'Only needed when another application shares this database.', 'sitecarry' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="scy-compression"><?php esc_html_e( 'Compression', 'sitecarry' ); ?></label></th>
				<td>
					<?php
					$levels = array(
						'none'   => __( 'None — fastest, largest package', 'sitecarry' ),
						'fast'   => __( 'Light — most of the saving, little of the cost', 'sitecarry' ),
						'normal' => __( 'Normal — recommended', 'sitecarry' ),
						'best'   => __( 'Maximum — slowest, and rarely much smaller', 'sitecarry' ),
					);
					?>
					<select name="compression" id="scy-compression">
						<?php foreach ( $levels as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings['compression'], $value ); ?>>
								<?php echo esc_html( $label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<details class="sitecarry-why">
						<summary><?php esc_html_e( 'Why Normal costs less than it sounds', 'sitecarry' ); ?></summary>
						<p class="description">
							<?php esc_html_e( 'Images, video, audio, fonts and archives are stored as they are whatever you choose here — they are already compressed, so squeezing them again burns processor time for nothing. On most sites that is the bulk of the uploads folder. The database export is always compressed; it is where compression genuinely pays.', 'sitecarry' ); ?>
						</p>
						<p class="description">
							<?php esc_html_e( 'Choose None if the server is slow but disk and bandwidth are cheap, or if packages go straight to storage that charges by request rather than by gigabyte.', 'sitecarry' ); ?>
						</p>
					</details>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="scy-exclude"><?php esc_html_e( 'Exclude files', 'sitecarry' ); ?></label></th>
				<td>
					<textarea name="exclude" id="scy-exclude" rows="4" class="large-text code"
						placeholder="wp-content/uploads/large-videos"><?php echo esc_textarea( implode( "\n", (array) $settings['exclude'] ) ); ?></textarea>
					<p class="description">
						<?php esc_html_e( 'One path per line, relative to the WordPress folder. Caches, .git, node_modules and other backup plugins are already skipped.', 'sitecarry' ); ?>
					</p>
				</td>
			</tr>
		</table>
			</div>
		</section>

		<div class="sitecarry-save"><?php submit_button( __( 'Save settings', 'sitecarry' ) ); ?></div>
	</form>
</div>
