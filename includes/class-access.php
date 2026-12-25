<?php
/**
 * Who may use Outbound: one capability for everything (writing, contacts, accounts, settings), `manage_options` by
 * default. Contacts are private data about real people and accounts hold publishing rights, so it is never lower than
 * what the site owner chooses.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The capability check.
 */
final class Access {

	/**
	 * The capability that opens Outbound.
	 *
	 * @return string
	 */
	public static function capability(): string {
		/**
		 * Filters the capability needed to use Flaghoist Outbound (every screen, route and command).
		 *
		 * @param string $capability Default `manage_options`.
		 */
		$capability = apply_filters( 'flaghoist_outbound_capability', 'manage_options' );
		return is_string( $capability ) && '' !== $capability ? $capability : 'manage_options';
	}

	/**
	 * Whether the current user may use Outbound.
	 *
	 * @return bool
	 */
	public static function can_use(): bool {
		return current_user_can( self::capability() );
	}

	/**
	 * Capabilities of Outbound's own post types (broadcasts, contacts): all of them the one capability.
	 *
	 * @return array<string, string>
	 */
	public static function post_type_capabilities(): array {
		$capability = self::capability();
		$keys       = array( 'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'delete_posts', 'publish_posts', 'read_private_posts', 'read', 'delete_private_posts', 'delete_published_posts', 'delete_others_posts', 'edit_private_posts', 'edit_published_posts', 'create_posts' );
		return array_fill_keys( $keys, $capability );
	}
}
