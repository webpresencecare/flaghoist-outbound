<?php
/**
 * Files that WordPress itself writes with PHP: uploads, temporary files, the plugin's own files.
 *
 * Through core's Filesystem API, always its direct method: WordPress writes uploads and temporary files with PHP on
 * every host, also where it needs FTP details to update plugins, so these files never need them. Not for files of
 * WordPress's installation (wp-config.php, plugins, themes): those depend on the host's method.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads files through core's direct Filesystem API.
 */
final class Files {

	/**
	 * The direct filesystem, made once.
	 *
	 * @var \WP_Filesystem_Direct|null
	 */
	private static ?\WP_Filesystem_Direct $direct = null;

	/**
	 * Core's direct filesystem.
	 *
	 * @return \WP_Filesystem_Direct
	 */
	public static function direct(): \WP_Filesystem_Direct {
		if ( null === self::$direct ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			self::$direct = new \WP_Filesystem_Direct( null );
		}
		return self::$direct;
	}

	/**
	 * Content of a file.
	 *
	 * @param string $file File.
	 * @return string|null Null when it is not a readable file.
	 */
	public static function read( string $file ): ?string {
		$filesystem = self::direct();
		if ( ! $filesystem->is_file( $file ) || ! $filesystem->is_readable( $file ) ) {
			return null;
		}
		$contents = $filesystem->get_contents( $file );
		return is_string( $contents ) ? $contents : null;
	}
}
