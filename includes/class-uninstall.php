<?php
/**
 * Uninstall (called by uninstall.php, when the plugin is deleted from the Plugins screen).
 *
 * Always, on every site: the queue's scheduled events go, the cached release check, and the other timelines'
 * encrypted application passwords (Secrets): a credential never outlives the plugin that used it. The timelines
 * themselves stay with the other data; after a new installation each one asks for its password again.
 *
 * Only where "Delete data on uninstall" is on (the network's setting, when the plugin ran network-wide, covers every
 * site; otherwise each site's own setting covers that site): contacts and their handles table, broadcasts and their
 * tags, the variants never sent, Outbound's meta on the sent ones and on Flaghoist Log's networks and accounts, the
 * remote timelines, the options and transients.
 *
 * What stays: the sent variants, which are Flaghoist Log's timeline entries now (with Log's cross-post group, so "Also
 * posted to" keeps working), and the accounts' connection details, which are Log's.
 *
 * Flaghoist Log may already be gone when this runs: nothing here needs it.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Removes the plugin's data where its owner opted in.
 */
final class Uninstall {

	/** The timeline's post type when Flaghoist Log is not loaded (Log::post_type() otherwise). */
	public const WALL_POST_TYPE = 'flaghoist_log_post';

	/** The timeline's "sent at" field when Flaghoist Log is not loaded (Log::meta_key( 'sent_at' ) otherwise). */
	public const SENT_AT_META = '_flaghoist_log_sent_at';

	/** The queue's events (Scheduler) and the pushes to other timelines (Walls). */
	public const CRON_HOOKS = array( Scheduler::HOOK, Scheduler::RETRY_HOOK, Walls::PUSH_HOOK );

	/** Prefix of every option, meta key and transient of the plugin. */
	private const PREFIX = 'flaghoist_outbound_';

	/**
	 * Runs on every site.
	 *
	 * @return void
	 */
	public static function run(): void {
		$everywhere = is_multisite() && Settings::network_values()['delete_data'];
		$sites      = is_multisite() ? array_map(
			'intval',
			get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			)
		) : array( get_current_blog_id() );
		foreach ( $sites as $site_id ) {
			if ( is_multisite() ) {
				switch_to_blog( $site_id );
			}
			self::clear_events();
			self::delete_secrets();
			if ( $everywhere || Settings::site_values()['delete_data'] ) {
				self::site();
			}
			if ( is_multisite() ) {
				restore_current_blog();
			}
		}
		if ( $everywhere ) {
			delete_site_option( Settings::NETWORK_OPTION );
		}
		delete_site_transient( Updater::CACHE );
	}

	/**
	 * Removes the queue's scheduled events on the current site (always, even when the data stays).
	 *
	 * @return void
	 */
	public static function clear_events(): void {
		foreach ( self::CRON_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/**
	 * Deletes the current site's secrets (always, even when the data stays): the other timelines' application
	 * passwords.
	 *
	 * @return void
	 */
	public static function delete_secrets(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall, once: the names of the plugin's own options; the value prepared.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( Secrets::OPTION_PREFIX ) . '%' ) );
		foreach ( $names as $name ) {
			delete_option( (string) $name );
		}
	}

	/**
	 * Deletes the current site's data.
	 *
	 * @return void
	 */
	public static function site(): void {
		// The post types, tags and statuses, so core's functions handle them (the plugin is not loaded here).
		Broadcasts::register();
		Contacts::register();
		Statuses::register();

		self::delete_posts( Contacts::TYPE );
		self::delete_posts( Broadcasts::TYPE );
		self::delete_unsent_variants();
		self::delete_tags();
		Schema::drop();
		self::delete_meta( 'post' );
		self::delete_meta( 'term' );
		self::delete_walls();
		self::delete_options();
	}

	/**
	 * Deletes every post of a type, whatever its status (trash and auto-drafts included). Stops when a pass deletes
	 * nothing (another plugin refusing a deletion would otherwise bring the same posts back forever).
	 *
	 * @param string $type Post type.
	 * @return void
	 */
	private static function delete_posts( string $type ): void {
		do {
			$deleted = 0;
			$ids     = get_posts(
				array(
					'post_type'      => $type,
					'post_status'    => array_keys( get_post_stati() ),
					'posts_per_page' => 100,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);
			foreach ( $ids as $id ) {
				if ( wp_delete_post( (int) $id, true ) ) {
					++$deleted;
				}
			}
		} while ( $deleted > 0 );
	}

	/**
	 * Deletes the variants never sent (sent ones are the timeline's entries: they stay, also in the trash, and when
	 * they were restored from it or switched back to draft: the time they went out is still on them).
	 *
	 * @return void
	 */
	private static function delete_unsent_variants(): void {
		$ids = get_posts(
			array(
				'post_type'      => self::wall_post_type(),
				'post_status'    => array_merge( Variants::UNSENT, array( 'auto-draft', 'trash' ) ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- uninstall, once: EXISTS on one indexed meta_key.
					array(
						'key'     => Variants::META_BROADCAST,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		$sent_at = Log::available() ? Log::meta_key( 'sent_at' ) : self::SENT_AT_META;
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( '' !== (string) get_post_meta( $id, $sent_at, true ) ) {
				continue;
			}
			if ( 'trash' === get_post_status( $id ) && in_array( get_post_meta( $id, '_wp_trash_meta_status', true ), array( 'publish', 'private' ), true ) ) {
				continue;
			}
			wp_delete_post( $id, true );
		}
	}

	/**
	 * Deletes the broadcasts' tags.
	 *
	 * @return void
	 */
	private static function delete_tags(): void {
		$terms = get_terms(
			array(
				'taxonomy'   => Broadcasts::TAG,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term_id ) {
			wp_delete_term( (int) $term_id, Broadcasts::TAG );
		}
	}

	/**
	 * Deletes the plugin's meta keys from every post (sent variants keep their timeline fields) or every term (Log's
	 * networks and accounts keep everything else).
	 *
	 * @param string $type post or term.
	 * @return void
	 */
	private static function delete_meta( string $type ): void {
		global $wpdb;
		$table = 'post' === $type ? $wpdb->postmeta : $wpdb->termmeta;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- uninstall, once: the names of the plugin's own meta keys; the table is a core one, the value prepared.
		$keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$table} WHERE meta_key LIKE %s", $wpdb->esc_like( '_' . self::PREFIX ) . '%' ) );
		foreach ( $keys as $key ) {
			delete_metadata( $type, 0, (string) $key, '', true );
		}
	}

	/**
	 * Deletes the remote timelines with their application passwords (Walls::delete_all(), which needs Flaghoist Log);
	 * when Log is gone, delete_options() removes the timelines and passwords with the other options.
	 *
	 * @return void
	 */
	private static function delete_walls(): void {
		if ( Log::available() ) {
			Walls::delete_all();
		}
	}

	/**
	 * Deletes the site's options and transients of the plugin (every name starts with its prefix).
	 *
	 * @return void
	 */
	private static function delete_options(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall, once: the names of the plugin's own options; values prepared.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( self::PREFIX ) . '%',
				$wpdb->esc_like( '_transient_' . self::PREFIX ) . '%'
			)
		);
		foreach ( $names as $name ) {
			$name = (string) $name;
			if ( str_starts_with( $name, '_transient_' ) ) {
				delete_transient( substr( $name, strlen( '_transient_' ) ) );
			} else {
				delete_option( $name );
			}
		}
	}

	/**
	 * The timeline's post type.
	 *
	 * @return string
	 */
	private static function wall_post_type(): string {
		return Log::available() ? Log::post_type() : self::WALL_POST_TYPE;
	}
}
