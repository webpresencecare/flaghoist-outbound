<?php
/**
 * The admin menu. Outbound's screens sit in the Flaghoist menu, shared with Flaghoist Log and the other Flaghoist
 * plugins (each makes it when it is missing): Write, Outbound posts (tabs: List, Calendar) and Contacts among the daily
 * screens, then Outbound settings (tabs: Accounts, Other timelines, Settings) after Log settings. Each screen is a
 * React app (built in build/admin/<screen>.js from src/admin/<screen>/) drawn into a root element and talking to the
 * plugin's REST routes. Network admins get a Network Admin screen only when the plugin is active for the whole network.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Menu, pages and scripts.
 */
final class Admin {

	/** The Flaghoist menu, shared by the Flaghoist plugins (same slug and title in each). */
	public const MENU = 'flaghoist';

	/** The composer's page. */
	public const PAGE = 'flaghoist-outbound';

	/** Outbound posts (tabs: List, Calendar). */
	public const PAGE_POSTS = 'flaghoist-outbound-variants';

	/** Contacts. */
	public const PAGE_CONTACTS = 'flaghoist-outbound-contacts';

	/** Outbound settings (tabs: Accounts, Other timelines, Settings). */
	public const PAGE_SETTINGS = 'flaghoist-outbound-settings';

	/** Screen key => its page and tab ('' for a page without tabs). */
	public const SCREENS = array(
		'composer' => array( self::PAGE, '' ),
		'variants' => array( self::PAGE_POSTS, 'list' ),
		'calendar' => array( self::PAGE_POSTS, 'calendar' ),
		'contacts' => array( self::PAGE_CONTACTS, '' ),
		'accounts' => array( self::PAGE_SETTINGS, 'accounts' ),
		'walls'    => array( self::PAGE_SETTINGS, 'walls' ),
		'settings' => array( self::PAGE_SETTINGS, 'settings' ),
	);

	/** The network screen (network-wide activation only). */
	public const NETWORK_PAGE = 'flaghoist-outbound-network';

	/**
	 * Page hook suffix => page slug.
	 *
	 * @var array<string, string>
	 */
	private static array $hooks = array();

	/**
	 * Hooks. Priorities place Outbound's entries in the shared menu: after All log posts (10) and Import (11), before
	 * Log settings (20).
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register_icon' ) );
		add_action( 'admin_menu', array( __CLASS__, 'flaghoist_menu' ), 9 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 12 );
		add_action( 'admin_menu', array( __CLASS__, 'settings_menu' ), 21 );
		add_action( 'admin_menu', array( __CLASS__, 'tidy_menu' ), 999 );
		add_action( 'network_admin_menu', array( __CLASS__, 'network_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FLAGHOIST_OUTBOUND_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Address of a screen.
	 *
	 * @param string               $screen Screen key.
	 * @param array<string, mixed> $args   Query arguments.
	 * @return string
	 */
	public static function url( string $screen = 'composer', array $args = array() ): string {
		list( $page, $tab ) = self::SCREENS[ $screen ] ?? self::SCREENS['composer'];
		$query              = array( 'page' => $page );
		if ( '' !== $tab ) {
			$query['tab'] = $tab;
		}
		return add_query_arg( array_merge( $query, $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Address of the composer for a broadcast (and one of its variants), or a new one.
	 *
	 * @param int $broadcast_id Broadcast id, 0 for a new one.
	 * @param int $variant_id   Variant to open, 0 for the broadcast.
	 * @return string
	 */
	public static function composer_url( int $broadcast_id = 0, int $variant_id = 0 ): string {
		$args = array();
		if ( $broadcast_id ) {
			$args['broadcast'] = $broadcast_id;
		}
		if ( $variant_id ) {
			$args['variant'] = $variant_id;
		}
		return self::url( 'composer', $args );
	}

	/**
	 * The pages: page title, menu title.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function titles(): array {
		return array(
			self::PAGE          => array( __( 'Write', 'flaghoist-outbound' ), __( 'Write', 'flaghoist-outbound' ) ),
			self::PAGE_POSTS    => array( __( 'Outbound posts', 'flaghoist-outbound' ), __( 'Outbound posts', 'flaghoist-outbound' ) ),
			self::PAGE_CONTACTS => array( __( 'Contacts', 'flaghoist-outbound' ), __( 'Contacts', 'flaghoist-outbound' ) ),
			self::PAGE_SETTINGS => array( __( 'Outbound settings', 'flaghoist-outbound' ), __( 'Outbound settings', 'flaghoist-outbound' ) ),
		);
	}

	/**
	 * Tabs of the tabbed pages: page => ( tab => label ).
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function tabs(): array {
		return array(
			self::PAGE_POSTS    => array(
				'list'     => __( 'List', 'flaghoist-outbound' ),
				'calendar' => __( 'Calendar', 'flaghoist-outbound' ),
			),
			self::PAGE_SETTINGS => array(
				'accounts' => __( 'Accounts', 'flaghoist-outbound' ),
				'walls'    => __( 'Other timelines', 'flaghoist-outbound' ),
				'settings' => __( 'Settings', 'flaghoist-outbound' ),
			),
		);
	}

	/**
	 * The Flaghoist menu, when no other Flaghoist plugin made it yet (Flaghoist Log, which Outbound needs, normally has).
	 *
	 * @return void
	 */
	public static function flaghoist_menu(): void {
		if ( empty( $GLOBALS['admin_page_hooks'][ self::MENU ] ) ) {
			// The family's name is not translated.
			add_menu_page( 'Flaghoist', 'Flaghoist', 'edit_posts', self::MENU, '__return_empty_string', 'flaghoist/flag', 26 );
		}
	}

	/**
	 * The Flaghoist icon (a private collection: the menu uses it, the editor's icon picker does not list it), unless
	 * another Flaghoist plugin registered it first.
	 *
	 * @return void
	 */
	public static function register_icon(): void {
		if ( ! \WP_Icon_Collections_Registry::get_instance()->is_registered( 'flaghoist' ) ) {
			wp_register_icon_collection(
				'flaghoist',
				array(
					'label'  => 'Flaghoist',
					'public' => false,
				)
			);
		}
		if ( ! \WP_Icons_Registry::get_instance()->is_registered( 'flaghoist/flag' ) ) {
			wp_register_icon(
				'flaghoist/flag',
				array(
					'label'     => __( 'Signal flags on a halyard', 'flaghoist-outbound' ),
					'file_path' => FLAGHOIST_OUTBOUND_DIR . '/assets/icons/flag.svg',
				)
			);
		}
	}

	/**
	 * The daily screens: Write, Outbound posts, Contacts.
	 *
	 * @return void
	 */
	public static function menu(): void {
		foreach ( array( self::PAGE, self::PAGE_POSTS, self::PAGE_CONTACTS ) as $page ) {
			self::add( $page );
		}
	}

	/**
	 * Outbound settings, after Log settings.
	 *
	 * @return void
	 */
	public static function settings_menu(): void {
		self::add( self::PAGE_SETTINGS );
	}

	/**
	 * Adds one page to the Flaghoist menu.
	 *
	 * @param string $page Page slug.
	 * @return void
	 * @phpstan-param non-falsy-string $page
	 */
	private static function add( string $page ): void {
		$titles = self::titles();
		$hook   = add_submenu_page( self::MENU, $titles[ $page ][0], $titles[ $page ][1], Access::capability(), $page, array( __CLASS__, 'render' ) );
		if ( $hook ) {
			self::$hooks[ $hook ] = $page;
		}
	}

	/**
	 * Without the entry WordPress adds by itself (the menu's own page, first).
	 *
	 * @return void
	 */
	public static function tidy_menu(): void {
		remove_submenu_page( self::MENU, self::MENU );
	}

	/**
	 * The network menu (only when active for the whole network).
	 *
	 * @return void
	 */
	public static function network_menu(): void {
		if ( ! Settings::network_wide() ) {
			return;
		}
		$hook = add_submenu_page( 'settings.php', __( 'Flaghoist Outbound', 'flaghoist-outbound' ), __( 'Flaghoist Outbound', 'flaghoist-outbound' ), 'manage_network_options', self::NETWORK_PAGE, array( __CLASS__, 'render' ) );
		if ( $hook ) {
			self::$hooks[ $hook ] = self::NETWORK_PAGE;
		}
	}

	/**
	 * A Settings link on the Plugins screen.
	 *
	 * @param mixed $links Links.
	 * @return array<int|string, string>
	 */
	public static function action_links( $links ): array {
		$links = is_array( $links ) ? $links : array();
		if ( Access::can_use() ) {
			array_unshift( $links, sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::url( 'settings' ) ), esc_html__( 'Settings', 'flaghoist-outbound' ) ) );
		}
		return $links;
	}

	/**
	 * The tab asked for on a tabbed page (its first tab when none or unknown).
	 *
	 * @param string $page Page slug.
	 * @return string '' for a page without tabs.
	 */
	private static function current_tab( string $page ): string {
		$tabs = self::tabs()[ $page ] ?? array();
		if ( ! $tabs ) {
			return '';
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which tab to show.
		return isset( $tabs[ $tab ] ) ? $tab : (string) array_key_first( $tabs );
	}

	/**
	 * The screen a page shows (its tab's screen on a tabbed page).
	 *
	 * @param string $page Page slug.
	 * @return string Screen key.
	 */
	private static function screen_of( string $page ): string {
		if ( self::NETWORK_PAGE === $page ) {
			return 'settings';
		}
		$tab = self::current_tab( $page );
		foreach ( self::SCREENS as $screen => $place ) {
			if ( $place[0] === $page && $place[1] === $tab ) {
				return $screen;
			}
		}
		return 'composer';
	}

	/**
	 * A page: its heading, its tabs (core's nav tabs, the current one marked) and the root its React screen fills.
	 *
	 * @return void
	 */
	public static function render(): void {
		$page   = self::$hooks[ (string) ( $GLOBALS['hook_suffix'] ?? '' ) ] ?? self::PAGE;
		$screen = self::screen_of( $page );
		echo '<div class="wrap flaghoist-outbound-wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1>';
		$tabs = self::NETWORK_PAGE === $page ? array() : ( self::tabs()[ $page ] ?? array() );
		if ( $tabs ) {
			$current = self::current_tab( $page );
			echo '<nav class="nav-tab-wrapper flaghoist-outbound-nav" aria-label="' . esc_attr( get_admin_page_title() ) . '">';
			foreach ( $tabs as $tab => $label ) {
				$is = $tab === $current;
				printf(
					'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
					esc_url( add_query_arg( 'tab', $tab, admin_url( 'admin.php?page=' . $page ) ) ),
					$is ? ' nav-tab-active' : '',
					$is ? ' aria-current="page"' : '',
					esc_html( $label )
				);
			}
			echo '</nav>';
		}
		echo '<div id="' . esc_attr( 'flaghoist-outbound-' . $screen ) . '" class="flaghoist-outbound-screen"><noscript><p>' . esc_html__( 'This screen needs JavaScript.', 'flaghoist-outbound' ) . '</p></noscript></div></div>';
	}

	/**
	 * Loads a screen's script and styles on its page only, with what it needs to start.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function enqueue( $hook_suffix ): void {
		$page = self::$hooks[ (string) $hook_suffix ] ?? '';
		if ( '' === $page ) {
			return;
		}
		$screen = self::screen_of( $page );
		$handle = 'flaghoist-outbound-' . $screen;
		$asset  = self::asset( $screen );
		wp_enqueue_script( $handle, plugins_url( 'build/admin/' . $screen . '.js', FLAGHOIST_OUTBOUND_FILE ), $asset['dependencies'], $asset['version'], array( 'in_footer' => true ) );
		wp_set_script_translations( $handle, 'flaghoist-outbound', FLAGHOIST_OUTBOUND_DIR . '/languages' );
		wp_add_inline_script( $handle, 'window.flaghoistOutbound = ' . wp_json_encode( self::boot_data( $screen ) ) . ';', 'before' );
		if ( is_readable( FLAGHOIST_OUTBOUND_DIR . '/build/admin/' . $screen . '.css' ) ) {
			wp_enqueue_style( $handle, plugins_url( 'build/admin/' . $screen . '.css', FLAGHOIST_OUTBOUND_FILE ), array( 'wp-components' ), $asset['version'] );
			wp_style_add_data( $handle, 'rtl', 'replace' );
		}
		if ( 'composer' === $screen ) {
			wp_enqueue_media();
		}
	}

	/**
	 * What every screen starts with (everything else comes from REST).
	 *
	 * @param string $screen Screen key.
	 * @return array<string, mixed>
	 */
	public static function boot_data( string $screen ): array {
		$urls = array();
		foreach ( array_keys( self::SCREENS ) as $key ) {
			$urls[ $key ] = self::url( $key );
		}
		return array(
			'screen'       => $screen,
			'rest'         => Rest::REST_NAMESPACE,
			'urls'         => $urls,
			'wallAccounts' => Log::accounts_screen_url(),
			'scope'        => is_network_admin() ? 'network' : 'site',
			'statuses'     => Statuses::labels(),
			'timezone'     => wp_timezone_string(),
		);
	}

	/**
	 * Dependencies and version of a built admin script (build/admin/<name>.asset.php).
	 *
	 * @param string $name Entry name.
	 * @return array{dependencies: array<int, non-falsy-string>, version: string}
	 */
	public static function asset( string $name ): array {
		$file  = FLAGHOIST_OUTBOUND_DIR . '/build/admin/' . $name . '.asset.php';
		$asset = is_readable( $file ) ? require $file : array();
		return array(
			'dependencies' => is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? array_values( array_filter( array_map( 'strval', $asset['dependencies'] ) ) ) : array(),
			'version'      => is_array( $asset ) && isset( $asset['version'] ) ? (string) $asset['version'] : FLAGHOIST_OUTBOUND_VERSION,
		);
	}
}
