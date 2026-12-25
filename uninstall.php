<?php
/**
 * Uninstall: the queue's events and the saved application passwords always go; the data only where the owner opted in
 * (Settings, "Delete data on uninstall"; see includes/class-uninstall.php). WordPress runs this file without loading
 * the plugin, so it loads the plugin's classes itself.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! defined( 'FLAGHOIST_OUTBOUND_FILE' ) ) {
	define( 'FLAGHOIST_OUTBOUND_FILE', __DIR__ . '/flaghoist-outbound.php' );
}
if ( ! defined( 'FLAGHOIST_OUTBOUND_DIR' ) ) {
	define( 'FLAGHOIST_OUTBOUND_DIR', __DIR__ );
}

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Flaghoist\\Outbound\\';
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

Flaghoist\Outbound\Uninstall::run();
