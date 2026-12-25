<?php
/**
 * The plugin's one table: contacts' handles, one row per handle (a contact may have several on one network). Searched on
 * every @ typed in the composer, so it is a table with indexes rather than post meta.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates and upgrades the handles table.
 */
final class Schema {

	/** Schema version: raise it with any change below. */
	public const VERSION = 1;

	/** Option holding the installed schema version (per site). */
	public const VERSION_OPTION = 'flaghoist_outbound_db_version';

	/** The table's name, after the site's prefix. */
	private const HANDLES = 'flaghoist_outbound_handles';

	/**
	 * The handles table name for the current site.
	 *
	 * @return string
	 */
	public static function handles_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::HANDLES;
	}

	/**
	 * `wpmu_drop_tables`: a site deleted from its network takes its handles table with it (WordPress only knows its own
	 * tables). Runs when this plugin is loaded in the request that deletes the site.
	 *
	 * @param mixed $tables  The tables WordPress is about to drop.
	 * @param mixed $site_id The site being deleted.
	 * @return mixed
	 */
	public static function drop_with_site( $tables, $site_id = 0 ) {
		global $wpdb;
		if ( is_array( $tables ) && is_numeric( $site_id ) && (int) $site_id > 0 ) {
			$tables[] = $wpdb->get_blog_prefix( (int) $site_id ) . self::HANDLES;
		}
		return $tables;
	}

	/**
	 * Creates or upgrades the table when the version is behind (cheap check, run on every load).
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) < self::VERSION ) {
			self::install();
		}
	}

	/**
	 * Creates the table (dbDelta) and records the version.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::handles_table();
		$charset = $wpdb->get_charset_collate();
		// network_id: Flaghoist Log's network term id. handle: without the leading @. profile_url: an address given by hand
		// (when the network cannot build one from the handle).
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				contact_id bigint(20) unsigned NOT NULL,
				network_id bigint(20) unsigned NOT NULL,
				handle varchar(255) NOT NULL DEFAULT '',
				profile_url varchar(2048) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY contact_id (contact_id),
				KEY network_handle (network_id,handle(191))
			) {$charset};"
		);
		update_option( self::VERSION_OPTION, self::VERSION, false );
	}

	/**
	 * Drops the table (uninstall with data removal only).
	 *
	 * @return void
	 */
	public static function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::handles_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own table, removed on uninstall only when asked.
		delete_option( self::VERSION_OPTION );
	}
}
