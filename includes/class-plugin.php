<?php
/**
 * Start-up: hooks every part, once Flaghoist Log is there.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boots the plugin.
 */
final class Plugin {

	/**
	 * Hooks everything (on plugins_loaded, after Flaghoist Log's priority 5). Without Flaghoist Log only a notice runs:
	 * WordPress's `Requires Plugins` normally prevents that, but a must-use copy or a broken update could cause it.
	 *
	 * @return void
	 */
	public static function boot(): void {
		Updater::init();
		// Before the check for Flaghoist Log: the table is there with or without it.
		add_filter( 'wpmu_drop_tables', array( Schema::class, 'drop_with_site' ), 10, 2 );
		if ( ! Log::available() ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_log_notice' ) );
			return;
		}
		Schema::maybe_upgrade();
		Contacts::init();
		Broadcasts::init();
		Statuses::init();
		Variant_Guard::init();
		Scheduler::init();
		Walls::init();
		Rest::init();
		Privacy::init();
		Cli::init();
		if ( is_admin() ) {
			Admin::init();
		}
	}

	/**
	 * Activation: the table, the queue's recurring event, and the timeline pushes still waiting (deactivation dropped
	 * their events; Flaghoist Log must be there to read them).
	 *
	 * @return void
	 */
	public static function activate(): void {
		Schema::install();
		Scheduler::schedule();
		if ( Log::available() ) {
			Walls::reschedule_pending();
		}
	}

	/**
	 * Deactivation: the queue stops (no data is deleted). Deactivated for a whole network: on every site (each got its
	 * events on `init`), and the network's "delete data" setting goes, so a later uninstall run site by site follows
	 * each site's own choice.
	 *
	 * @param bool $network_wide Whether it was deactivated for the whole network.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( ! is_multisite() || ! $network_wide ) {
			Uninstall::clear_events();
			return;
		}
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			switch_to_blog( (int) $site_id );
			Uninstall::clear_events();
			restore_current_blog();
		}
		delete_site_option( Settings::NETWORK_OPTION );
	}

	/**
	 * The User-Agent of every request Outbound sends: its name and version, never the site's address (WordPress's
	 * default carries it), so a private Outbound site stays out of the networks' and other sites' logs.
	 *
	 * @return string
	 */
	public static function user_agent(): string {
		return 'Flaghoist Outbound/' . FLAGHOIST_OUTBOUND_VERSION;
	}

	/**
	 * Runs a WordPress lookup (oEmbed) with Outbound's User-Agent instead of WordPress's.
	 *
	 * @template T
	 * @param callable(): T $lookup The lookup.
	 * @return T
	 */
	public static function with_own_agent( callable $lookup ) {
		$agent = static fn(): string => self::user_agent();
		add_filter( 'http_headers_useragent', $agent, 99 );
		try {
			return $lookup();
		} finally {
			remove_filter( 'http_headers_useragent', $agent, 99 );
		}
	}

	/**
	 * Says why nothing happens, to the people who could fix it.
	 *
	 * @return void
	 */
	public static function missing_log_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		wp_admin_notice(
			esc_html(
				sprintf(
					/* translators: %s: version number. */
					__( 'Flaghoist Outbound needs Flaghoist Log %s or later, active on this site: what you send is kept on its timeline.', 'flaghoist-outbound' ),
					Log::MIN_LOG_VERSION
				)
			),
			array( 'type' => 'warning' )
		);
	}
}
