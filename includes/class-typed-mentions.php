<?php
/**
 * Typed @handles: an @handle written straight into a text (not picked from the contact search, so not a
 * `{{contact:ID}}` token). When the text is saved, a handle no contact holds yet on the network it goes to becomes a
 * contact (or joins the one contact already named after it).
 *
 * Which handles count for a network depends only on their shape, so one text sent to several networks never files a
 * handle under the wrong one:
 * - `@name@server.example` is a Fediverse address: only for networks whose handle style is `fediverse`;
 * - `@name.bsky.social` (a dot, no second @) is an AT Protocol handle: only for networks whose protocol is `bluesky`;
 * - `@name` (no dot) is for the other networks that take mentions (LinkedIn, Facebook...).
 * An @ glued to a word, a slash or a dot (an e-mail address, a profile link such as https://server/@user) is not a
 * mention. Only networks whose publishing settings say they take mentions are looked at.
 *
 * The texts are plain text (tokens kept), never HTML: the regular expression reads plain text only.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds typed handles in a text and files the unknown ones as contacts.
 */
final class Typed_Mentions {

	/** An @handle, optionally followed by @server (Fediverse). Group 1: the name part; group 2: the server. */
	public const PATTERN = '/(?<![\p{L}\p{N}_@\/.:+-])@([A-Za-z0-9_](?:[A-Za-z0-9_.-]*[A-Za-z0-9_])?)(?:@([A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)+))?/u';

	/**
	 * The typed handles of a text that fit a network, without the leading @, each once (first spelling kept).
	 *
	 * @param string               $text    Plain text (tokens hold no @ and are ignored).
	 * @param array<string, mixed> $network Log network.
	 * @return string[]
	 */
	public static function find( string $text, array $network ): array {
		if ( ! Publishing::network( (int) $network['id'] )['mentions'] || ! preg_match_all( self::PATTERN, $text, $matches, PREG_SET_ORDER ) ) {
			return array();
		}
		$fediverse = 'fediverse' === ( $network['handle_style'] ?? '' );
		$at        = 'bluesky' === ( $network['publisher'] ?? '' );
		$found     = array();
		foreach ( $matches as $match ) {
			$name   = $match[1];
			$server = $match[2] ?? '';
			if ( '' !== $server ) {
				$handle = $fediverse ? $name . '@' . $server : '';
			} elseif ( str_contains( $name, '.' ) ) {
				$handle = $at ? $name : '';
			} else {
				$handle = ( $fediverse || $at ) ? '' : $name;
			}
			$key = mb_strtolower( $handle );
			if ( '' !== $handle && ! isset( $found[ $key ] ) ) {
				$found[ $key ] = $handle;
			}
		}
		return array_values( $found );
	}

	/**
	 * The typed handles of a text that no contact holds on the network yet, and that are not one of this site's own
	 * accounts there: what saving would add.
	 *
	 * @param string               $text    Plain text.
	 * @param array<string, mixed> $network Log network.
	 * @return string[]
	 */
	public static function find_unknown( string $text, array $network ): array {
		$found = self::find( $text, $network );
		if ( ! $found ) {
			return array();
		}
		$own = array_flip( array_map( 'mb_strtolower', self::own_handles( (int) $network['id'] ) ) );
		return array_values(
			array_filter(
				$found,
				static fn( string $handle ): bool => ! isset( $own[ mb_strtolower( $handle ) ] ) && 0 === Contacts::find_by_handle( (int) $network['id'], $handle )
			)
		);
	}

	/**
	 * Files the unknown typed handles of a text. A handle goes to the one contact already named after it (its name, an
	 * alternative name, or a handle on another network: the same handle on Bluesky and the Fediverse); otherwise it
	 * becomes a new contact named after the handle, for the person to rename.
	 *
	 * @param string               $text    Plain text.
	 * @param array<string, mixed> $network Log network.
	 * @return array<int, array{contact_id: int, handle: string, network_id: int, new: bool}>
	 */
	public static function add_unknown( string $text, array $network ): array {
		$added = array();
		foreach ( self::find_unknown( $text, $network ) as $handle ) {
			$contact_id = self::contact_named( $handle );
			$is_new     = 0 === $contact_id;
			if ( $is_new ) {
				$created = Contacts::create( $handle );
				if ( is_wp_error( $created ) ) {
					continue;
				}
				$contact_id = $created;
				update_post_meta( $contact_id, Contacts::META_FROM_TEXT, current_time( 'mysql', true ) );
			}
			if ( Contacts::add_handle( $contact_id, (int) $network['id'], $handle ) > 0 ) {
				$added[] = array(
					'contact_id' => $contact_id,
					'handle'     => $handle,
					'network_id' => (int) $network['id'],
					'new'        => $is_new,
				);
			}
		}
		return $added;
	}

	/**
	 * The one contact whose name, alternative name or handle (any network) is exactly this handle (any case), or 0
	 * (none, or more than one: the person sorts it out).
	 *
	 * @param string $handle Handle, without @.
	 * @return int
	 */
	public static function contact_named( string $handle ): int {
		global $wpdb;
		$value = mb_strtolower( $handle );
		$table = Schema::handles_table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core tables and the plugin's own; values prepared; only when a typed handle is new.
		$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND LOWER( post_title ) = %s", Contacts::TYPE, Broadcasts::escape( $value ) ) ); // Titles are stored escaped.
		$ids  = array_merge( $ids, $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT h.contact_id FROM {$table} h INNER JOIN {$wpdb->posts} p ON p.ID = h.contact_id AND p.post_type = %s AND p.post_status = 'publish' WHERE LOWER( h.handle ) = %s", Contacts::TYPE, $value ) ) );
		$like = $wpdb->get_results( $wpdb->prepare( "SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = %s AND p.post_status = 'publish' WHERE m.meta_key = %s AND m.meta_value LIKE %s", Contacts::TYPE, Contacts::META_ALIASES, '%' . $wpdb->esc_like( $handle ) . '%' ), ARRAY_A );
		// phpcs:enable
		foreach ( is_array( $like ) ? $like : array() as $row ) {
			foreach ( explode( ',', (string) $row['meta_value'] ) as $alias ) {
				if ( mb_strtolower( trim( $alias ) ) === $value ) {
					$ids[] = $row['post_id'];
				}
			}
		}
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		return 1 === count( $ids ) ? $ids[0] : 0;
	}

	/**
	 * This site's own account handles on a network, retired ones included (never filed as contacts).
	 *
	 * @param int $network_id Network id.
	 * @return string[]
	 */
	private static function own_handles( int $network_id ): array {
		$handles = array();
		foreach ( Log::accounts( array( 'network_id' => $network_id ) ) as $account ) {
			$handle = Contacts::clean_handle( (string) ( $account['handle'] ?? '' ) );
			if ( '' !== $handle ) {
				$handles[] = $handle;
			}
		}
		return $handles;
	}
}
