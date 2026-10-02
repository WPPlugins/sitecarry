<?php
/**
 * The bar every Sitecarry screen opens with: brand, tabs, and whether the site is
 * protected right now.
 *
 * @package Sitecarry
 *
 * @var string $screen Menu slug of the screen being drawn.
 * @var array  $pill   label and tone from Protection::pill().
 */

use Dotance\Sitecarry\Admin\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- a local of the render method that includes this file.

$tabs = array(
	'sitecarry'               => __( 'Backups', 'sitecarry' ),
	'sitecarry-restore'       => __( 'Restore', 'sitecarry' ),
	'sitecarry-storage'       => __( 'Storage', 'sitecarry' ),
	'sitecarry-settings'      => __( 'Settings', 'sitecarry' ),
	'sitecarry-notifications' => __( 'Notifications', 'sitecarry' ),
);

// Screens an add-on has added come after the free ones.
foreach ( \Dotance\Sitecarry\Admin\Admin::addon_screens() as $addon_slug => $addon_screen ) {
	$tabs[ $addon_slug ] = $addon_screen['label'];
}

?>
<header class="sitecarry-app">
	<div class="sitecarry-brand">
		<span class="sitecarry-brand-mark"><?php Icons::render( 'archive', 17, 2.2 ); ?></span>
		<span class="sitecarry-brand-name"><?php esc_html_e( 'Sitecarry', 'sitecarry' ); ?></span>
		<span class="sitecarry-brand-version"><?php echo esc_html( SITECARRY_VERSION ); ?></span>
	</div>
	<nav class="sitecarry-tabs" aria-label="<?php esc_attr_e( 'Sitecarry', 'sitecarry' ); ?>">
		<?php foreach ( $tabs as $slug => $label ) : ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $slug ) ); ?>"<?php echo $slug === $screen ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
		<?php endforeach; ?>
	</nav>
	<div class="sitecarry-app-end">
		<span class="sitecarry-state is-<?php echo esc_attr( $pill['tone'] ); ?>"><?php echo esc_html( $pill['label'] ); ?></span>
		<a class="sitecarry-help-link" href="https://dotance.com/plugins/sitecarry/" target="_blank" rel="noopener"><?php esc_html_e( 'Help', 'sitecarry' ); ?></a>
	</div>
</header>
<?php // WordPress puts its own notices after this marker, so they land under the bar rather than inside it. ?>
<hr class="wp-header-end" style="display:none">
