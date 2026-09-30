<?php
/**
 * Plugin Name:       Sitecarry
 * Plugin URI:        https://dotance.com/plugins/sitecarry/
 * Description:       Backup, clone and migrate any WordPress site — files and database in one restorable package.
 * Version:           1.36.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Dotance
 * Author URI:        https://dotance.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sitecarry
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SITECARRY_VERSION', '1.36.0' );
define( 'SITECARRY_PLUGIN_FILE', __FILE__ );
define( 'SITECARRY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SITECARRY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Maps Dotance\Sitecarry\Sub\Class_Name to includes/sub/class-class-name.php.
 */
spl_autoload_register(
	static function ( $class ) {
		$prefix = 'Dotance\\Sitecarry\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}

		$parts = explode( '\\', substr( $class, strlen( $prefix ) ) );
		$name  = array_pop( $parts );
		$dir   = $parts ? strtolower( implode( '/', $parts ) ) . '/' : '';
		$file  = SITECARRY_PLUGIN_DIR . 'includes/' . $dir . 'class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

/**
 * Boots the plugin once WordPress and its pluggable APIs are available.
 */
function sitecarry() {
	static $plugin = null;

	if ( null === $plugin ) {
		$plugin = new Dotance\Sitecarry\Plugin();
	}

	return $plugin;
}

add_action( 'plugins_loaded', 'sitecarry' );

register_activation_hook(
	__FILE__,
	static function () {
		Dotance\Sitecarry\Paths::ensure_storage();
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		Dotance\Sitecarry\Background::unschedule();
		Dotance\Sitecarry\Schedule::unschedule();
		Dotance\Sitecarry\Rehearsal_Schedule::unschedule();
		delete_transient( 'sitecarry_loopback' );
	}
);
