<?php
/**
 * Settings, for every way the plugin can run:
 *
 * - On a single site, or activated on some sites of a network: each site has its own settings (its Settings menu),
 *   kept in the site option OPTION.
 * - Activated for a whole network: the network's option NETWORK_OPTION (Network Admin, Settings) says whether
 *   uninstalling deletes the data on every site.
 *
 * Site settings: delete this site's data on uninstall; the address for reminders (manual accounts) and review notices.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads, checks and saves the settings.
 *
 * @phpstan-type Values array{delete_data: bool, notify: string}
 * @phpstan-type NetworkValues array{delete_data: bool}
 */
final class Settings {

	/** Whether the plugin is network-only (true) or activated site by site (false). Matches the `Network:` header. */
	public const NETWORK_ONLY = false;

	/** Each site's option. */
	public const OPTION = 'flaghoist_outbound_settings';

	/** The network's option (network-wide only). */
	public const NETWORK_OPTION = 'flaghoist_outbound_network';

	/**
	 * Whether the plugin is network-only (NETWORK_ONLY, as a function so checks do not take it for a fixed value).
	 *
	 * @return bool
	 */
	public static function network_only(): bool {
		return self::NETWORK_ONLY;
	}

	/**
	 * Whether the network decides: network-only, or activated for the whole network.
	 *
	 * @return bool
	 */
	public static function network_wide(): bool {
		if ( ! is_multisite() ) {
			return false;
		}
		if ( self::network_only() ) {
			return true;
		}
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active_for_network( plugin_basename( FLAGHOIST_OUTBOUND_FILE ) );
	}

	/**
	 * The network's settings.
	 *
	 * @return NetworkValues
	 */
	public static function network_values(): array {
		$stored = get_site_option( self::NETWORK_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'delete_data' => self::flag( $stored, 'delete_data', false ),
		);
	}

	/**
	 * The current site's own settings.
	 *
	 * @return Values
	 */
	public static function site_values(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'delete_data' => self::flag( $stored, 'delete_data', false ),
			'notify'      => self::clean_email( $stored['notify'] ?? '' ),
		);
	}

	/**
	 * Where reminders for manual accounts and review notices go: the address chosen, else the site's.
	 *
	 * @return string
	 */
	public static function notify_email(): string {
		$own = self::site_values()['notify'];
		return '' !== $own ? $own : get_bloginfo( 'admin_email' );
	}

	/**
	 * Whether this site's data goes when the plugin is deleted.
	 *
	 * @return bool
	 */
	public static function delete_data(): bool {
		return self::site_values()['delete_data'] || ( self::network_wide() && self::network_values()['delete_data'] );
	}

	/**
	 * Saves the network's settings (unknown keys are ignored).
	 *
	 * @param array<string, mixed> $changes New values.
	 * @return NetworkValues The saved values.
	 */
	public static function update_network( array $changes ): array {
		$values = self::network_values();
		$values = array(
			'delete_data' => self::flag( $changes, 'delete_data', $values['delete_data'] ),
		);
		update_site_option( self::NETWORK_OPTION, $values );
		return $values;
	}

	/**
	 * Saves the current site's settings (unknown keys are ignored).
	 *
	 * @param array<string, mixed> $changes New values.
	 * @return Values The saved values.
	 */
	public static function update_site( array $changes ): array {
		$values = self::site_values();
		$values = array(
			'delete_data' => self::flag( $changes, 'delete_data', $values['delete_data'] ),
			'notify'      => array_key_exists( 'notify', $changes ) ? self::clean_email( $changes['notify'] ) : $values['notify'],
		);
		update_option( self::OPTION, $values, false );
		return $values;
	}

	/**
	 * An e-mail address as stored ('' when not one).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function clean_email( $value ): string {
		$email = is_string( $value ) ? sanitize_email( $value ) : '';
		return is_email( $email ) ? $email : '';
	}

	/**
	 * A yes or no value from an array.
	 *
	 * @param array<mixed> $values   Values.
	 * @param string       $key      Key.
	 * @param bool         $fallback Value when the key is missing.
	 * @return bool
	 */
	private static function flag( array $values, string $key, bool $fallback ): bool {
		return array_key_exists( $key, $values ) ? (bool) filter_var( $values[ $key ], FILTER_VALIDATE_BOOLEAN ) : $fallback;
	}
}
