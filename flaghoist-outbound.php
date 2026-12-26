<?php
/**
 * Plugin Name:       Flaghoist Outbound - Social Media Publisher
 * Plugin URI:        https://www.webpresencecare.com/plugins
 * Description:       Write once, then publish or schedule to your social networks and sites, with private contacts for mentions. Everything sent goes on Flaghoist Log.
 * Version:           0.1.10
 * Requires at least: 7.2
 * Requires PHP:      8.4
 * Requires Plugins:  flaghoist-log
 * Author:            Patricia BT
 * Author URI:        https://patriciabt.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       flaghoist-outbound
 * Domain Path:       /languages
 * Update URI:        https://github.com/webpresencecare/flaghoist-outbound
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FLAGHOIST_OUTBOUND_VERSION', '0.1.10' );
define( 'FLAGHOIST_OUTBOUND_FILE', __FILE__ );
define( 'FLAGHOIST_OUTBOUND_DIR', __DIR__ );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = __NAMESPACE__ . '\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}
		$name = substr( $class_name, strlen( $prefix ) );
		$file = __DIR__ . '/includes/class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';
		if ( ! str_contains( $name, '\\' ) && is_readable( $file ) ) {
			require_once $file;
		}
	}
);

add_action( 'plugins_loaded', array( Plugin::class, 'boot' ) );
register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Plugin::class, 'deactivate' ) );
