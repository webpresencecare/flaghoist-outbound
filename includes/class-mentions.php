<?php
/**
 * Mentions. A text names a contact with the token `{{contact:ID}}` (or `{{contact:ID|first}}`: where the name is written,
 * only its first word). Tokens stay in a broadcast's text and in a variant's text until the variant is sent; then each
 * becomes the contact's @handle on the variant's network, or the name in plain text when there is none.
 *
 * Tokens are plain text, never HTML: the regular expressions here read the token syntax only.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parses and resolves mention tokens.
 */
final class Mentions {

	/** A token: contact id, and `|first` for the first word of the name. */
	public const TOKEN_PATTERN = '/\{\{contact:(\d+)(\|first)?\}\}/';

	/**
	 * Variant meta: the mentioned contacts that had a handle on the variant's network when its text or account last
	 * changed. At send time only those whose handle has gone since stop the variant for review; a contact that never had a
	 * handle there is written as their name.
	 */
	public const HANDLED_META = '_flaghoist_outbound_mentions_handled';

	/** Variant meta: JSON { contact id: handle id } for contacts with several handles on the network. */
	public const CHOICES_META = '_flaghoist_outbound_mention_handles';

	/**
	 * The distinct contact ids a text mentions.
	 *
	 * @param string $text Text.
	 * @return int[]
	 */
	public static function contact_ids( string $text ): array {
		if ( ! preg_match_all( self::TOKEN_PATTERN, $text, $matches ) ) {
			return array();
		}
		return array_values( array_unique( array_map( 'intval', $matches[1] ) ) );
	}

	/**
	 * The name a token writes when it is not a handle.
	 *
	 * @param int  $contact_id Contact id.
	 * @param bool $first      Only the first word.
	 * @return string
	 */
	public static function contact_name( int $contact_id, bool $first = false ): string {
		$name = Contacts::name( $contact_id );
		if ( $first && '' !== $name ) {
			$words = preg_split( '/\s+/u', $name );
			$name  = is_array( $words ) ? (string) $words[0] : $name;
		}
		return $name;
	}

	/**
	 * Every token as the contact's name (the neutral text: a broadcast, a calendar title).
	 *
	 * @param string $text Text with tokens.
	 * @return string
	 */
	public static function display( string $text ): string {
		return (string) preg_replace_callback(
			self::TOKEN_PATTERN,
			static fn( array $m ): string => self::contact_name( (int) $m[1], ! empty( $m[2] ) ),
			$text
		);
	}

	/**
	 * The handle a contact is mentioned with on a network: the variant's choice, else the oldest.
	 *
	 * @param int             $contact_id Contact id.
	 * @param int             $network_id Network id.
	 * @param array<int, int> $choices    Contact id => handle id.
	 * @return array{id: int, contact_id: int, network_id: int, handle: string, profile_url: string}|null
	 */
	public static function pick_handle( int $contact_id, int $network_id, array $choices = array() ): ?array {
		$rows = Contacts::handles_on( $contact_id, $network_id );
		if ( ! $rows ) {
			return null;
		}
		if ( isset( $choices[ $contact_id ] ) ) {
			foreach ( $rows as $row ) {
				if ( $row['id'] === (int) $choices[ $contact_id ] ) {
					return $row;
				}
			}
		}
		return $rows[0];
	}

	/**
	 * A text as it is sent on a network: tokens become @handles, or names when there is none.
	 *
	 * @param string          $text       Text with tokens.
	 * @param int             $network_id Network id.
	 * @param array<int, int> $choices    Contact id => handle id.
	 * @return array{text: string, missing: int[], mentions: array<int, array{handle: string, profile_url: string}>}
	 *         missing: contacts written as names; mentions: the handles used (for linking them on the timeline).
	 */
	public static function for_network( string $text, int $network_id, array $choices = array() ): array {
		$missing  = array();
		$mentions = array();
		$resolved = (string) preg_replace_callback(
			self::TOKEN_PATTERN,
			static function ( array $m ) use ( $network_id, $choices, &$missing, &$mentions ): string {
				$contact_id = (int) $m[1];
				$row        = self::pick_handle( $contact_id, $network_id, $choices );
				if ( ! $row ) {
					$missing[] = $contact_id;
					return self::contact_name( $contact_id, ! empty( $m[2] ) );
				}
				$mentions[ $row['id'] ] = array(
					'handle'      => $row['handle'],
					'profile_url' => Contacts::profile_url( $row ),
				);
				return '@' . $row['handle'];
			},
			$text
		);
		return array(
			'text'     => $resolved,
			'missing'  => array_values( array_unique( $missing ) ),
			'mentions' => array_values( $mentions ),
		);
	}

	/**
	 * A text cut into parts for a preview: plain text, a mention sent as a handle, a mention written as a name (no
	 * handle there), an @handle typed by hand that saving adds to the contacts. The screen draws them; nothing here is HTML.
	 *
	 * @param string          $text        Text with tokens.
	 * @param int             $network_id  Network id.
	 * @param array<int, int> $choices     Contact id => handle id.
	 * @param string[]        $new_handles Typed handles not in the contacts yet.
	 * @return array<int, array{type: string, text: string, name?: string}> type: text, mention, missing, new.
	 */
	public static function preview_parts( string $text, int $network_id, array $choices = array(), array $new_handles = array() ): array {
		$parts = array();
		$at    = 0;
		if ( preg_match_all( self::TOKEN_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$offset = (int) $m[0][1];
				if ( $offset > $at ) {
					array_push( $parts, ...self::typed_parts( substr( $text, $at, $offset - $at ), $new_handles ) );
				}
				$contact_id = (int) $m[1][0];
				$first      = isset( $m[2] ); // The last group: absent when it did not match.
				$row        = self::pick_handle( $contact_id, $network_id, $choices );
				$parts[]    = $row
					? array(
						'type' => 'mention',
						'text' => '@' . $row['handle'],
						'name' => Contacts::name( $contact_id ),
					)
					: array(
						'type' => 'missing',
						'text' => self::contact_name( $contact_id, $first ),
						'name' => Contacts::name( $contact_id ),
					);
				$at         = $offset + strlen( $m[0][0] );
			}
		}
		if ( $at < strlen( $text ) ) {
			array_push( $parts, ...self::typed_parts( substr( $text, $at ), $new_handles ) );
		}
		return $parts;
	}

	/**
	 * Plain text cut around typed handles that are new.
	 *
	 * @param string   $text        Plain text.
	 * @param string[] $new_handles Handles (without @).
	 * @return array<int, array{type: string, text: string}>
	 */
	private static function typed_parts( string $text, array $new_handles ): array {
		if ( ! $new_handles ) {
			return array(
				array(
					'type' => 'text',
					'text' => $text,
				),
			);
		}
		$alternatives = implode( '|', array_map( static fn( string $h ): string => preg_quote( '@' . $h, '/' ), $new_handles ) );
		$pieces       = preg_split( '/((?<![\p{L}\p{N}_@\/.:+-])(?:' . $alternatives . ')(?![A-Za-z0-9_@-]|\.[A-Za-z0-9]))/iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$out          = array();
		foreach ( is_array( $pieces ) ? $pieces : array( $text ) as $i => $piece ) {
			$out[] = array(
				'type' => 1 === $i % 2 ? 'new' : 'text',
				'text' => $piece,
			);
		}
		return $out;
	}

	// A variant's records.

	/**
	 * A variant's handle choices.
	 *
	 * @param int $variant_id Variant id.
	 * @return array<int, int> Contact id => handle id.
	 */
	public static function choices( int $variant_id ): array {
		return self::decode_choices( (string) get_post_meta( $variant_id, self::CHOICES_META, true ) );
	}

	/**
	 * Handle choices from their stored JSON.
	 *
	 * @param string $raw Stored value.
	 * @return array<int, int> Contact id => handle id.
	 */
	private static function decode_choices( string $raw ): array {
		$decoded = '' !== $raw ? json_decode( $raw, true ) : null;
		$out     = array();
		foreach ( is_array( $decoded ) ? $decoded : array() as $contact_id => $handle_id ) {
			$out[ (int) $contact_id ] = (int) $handle_id;
		}
		return $out;
	}

	/**
	 * Saves a variant's handle choices.
	 *
	 * @param int             $variant_id Variant id.
	 * @param array<int, int> $choices    Contact id => handle id.
	 * @return void
	 */
	public static function set_choices( int $variant_id, array $choices ): void {
		if ( $variant_id < 1 ) {
			return;
		}
		$choices = array_filter( $choices, static fn( $handle_id ): bool => (int) $handle_id > 0 );
		if ( $choices ) {
			update_post_meta( $variant_id, self::CHOICES_META, (string) wp_json_encode( $choices ) );
		} else {
			delete_post_meta( $variant_id, self::CHOICES_META );
		}
	}

	/**
	 * Records which mentioned contacts have a handle on a variant's network now (call after its text, first comment or
	 * account changed, before it is sent).
	 *
	 * @param int $variant_id Variant id.
	 * @return void
	 */
	public static function remember_handled( int $variant_id ): void {
		$account = Log::account( Log::account_of( $variant_id ) );
		if ( ! $account ) {
			return;
		}
		$text    = Variants::text( $variant_id ) . ' ' . Variants::first_comment( $variant_id );
		$handled = array();
		foreach ( self::contact_ids( $text ) as $contact_id ) {
			if ( Contacts::handles_on( $contact_id, (int) $account['network_id'] ) ) {
				$handled[] = $contact_id;
			}
		}
		update_post_meta( $variant_id, self::HANDLED_META, $handled );
	}

	/**
	 * Of the contacts written as names at send time, those that had a handle when the variant was saved (their handle
	 * went since: the variant stops for review). Without a record, every one counts (the strict rule).
	 *
	 * @param int   $variant_id Variant id.
	 * @param int[] $missing    Contacts without a handle now.
	 * @return int[]
	 */
	public static function lost_handles( int $variant_id, array $missing ): array {
		$missing = array_values( array_unique( array_map( 'intval', $missing ) ) );
		if ( ! metadata_exists( 'post', $variant_id, self::HANDLED_META ) ) {
			return $missing;
		}
		$handled = array_map( 'intval', (array) get_post_meta( $variant_id, self::HANDLED_META, true ) );
		return array_values( array_intersect( $missing, $handled ) );
	}

	// Merging and splitting contacts.

	/**
	 * Makes every mention of one contact point at another: tokens in broadcasts and unsent variants, the handled records
	 * and the handle choices (the kept contact's own choice wins; a choice of a handle the merge dropped as a duplicate
	 * becomes the kept contact's same handle).
	 *
	 * @param int             $from    Contact that goes.
	 * @param int             $to      Contact that stays.
	 * @param array<int, int> $handles Handle id dropped by the merge => the kept handle id that replaces it.
	 * @return int How many texts changed.
	 */
	public static function repoint( int $from, int $to, array $handles = array() ): int {
		$changed = self::replace_tokens(
			$from,
			array(
				'}}'       => '{{contact:' . $to . '}}',
				'|first}}' => '{{contact:' . $to . '|first}}',
			)
		);
		foreach ( self::unsent_meta( self::HANDLED_META ) as $variant_id => $raw ) {
			$handled = array_map( 'intval', (array) maybe_unserialize( $raw ) );
			if ( in_array( $from, $handled, true ) ) {
				update_post_meta( $variant_id, self::HANDLED_META, array_values( array_unique( array_merge( array_diff( $handled, array( $from ) ), array( $to ) ) ) ) );
			}
		}
		foreach ( self::unsent_meta( self::CHOICES_META ) as $variant_id => $raw ) {
			$choices = self::decode_choices( $raw );
			if ( isset( $choices[ $from ] ) ) {
				$choice         = $handles[ $choices[ $from ] ] ?? $choices[ $from ];
				$choices[ $to ] = $choices[ $to ] ?? $choice;
				unset( $choices[ $from ] );
				self::set_choices( $variant_id, $choices );
			}
		}
		return $changed;
	}

	/**
	 * Writes a contact's name in place of its mentions (before the contact is deleted), so texts not sent yet keep the word.
	 *
	 * @param int $contact_id Contact id.
	 * @return int How many texts changed.
	 */
	public static function unmention( int $contact_id ): int {
		return self::replace_tokens(
			$contact_id,
			array(
				'}}'       => self::contact_name( $contact_id ),
				'|first}}' => self::contact_name( $contact_id, true ),
			)
		);
	}

	/**
	 * Replaces a contact's tokens in the texts not sent yet: broadcasts, unsent variants and their first comments (sent
	 * entries hold final HTML, never a token, so the timeline is not read). A direct replace, so no revision or hook
	 * runs for it; caches are cleaned.
	 *
	 * @param int                   $contact_id Contact id.
	 * @param array<string, string> $by_tail    Token ending ('}}', '|first}}') => plain replacement.
	 * @return int How many texts changed.
	 */
	private static function replace_tokens( int $contact_id, array $by_tail ): int {
		global $wpdb;
		$touched  = array();
		$statuses = implode( ', ', array_fill( 0, count( Variants::UNSENT ), '%s' ) );
		foreach ( $by_tail as $tail => $replacement ) {
			$old  = '{{contact:' . $contact_id . $tail;
			$like = '%' . $wpdb->esc_like( $old ) . '%';
			// Broadcasts in any status, timeline entries only unsent: the type_status_date index reads just those rows.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a one-off scan when contacts are merged or deleted; placeholders only in $statuses, values prepared.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ( post_type = %s OR ( post_type = %s AND post_status IN ( {$statuses} ) ) ) AND post_content LIKE %s", Broadcasts::TYPE, Log::post_type(), ...array_merge( Variants::UNSENT, array( $like ) ) ) );
			foreach ( $ids as $id ) {
				// Texts keep `&`, `<` and `>` escaped (Broadcasts::escape()), so a name put in their place is escaped too.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see above; the cache is cleaned next.
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_content = REPLACE( post_content, %s, %s ) WHERE ID = %d", $old, Broadcasts::escape( $replacement ), (int) $id ) );
				clean_post_cache( (int) $id );
				$touched[ 'p' . (int) $id ] = true;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- first comments holding the token; values prepared.
			$metas = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s", Variants::META_FIRST_COMMENT, $like ), ARRAY_A );
			foreach ( is_array( $metas ) ? $metas : array() as $meta ) {
				update_post_meta( (int) $meta['post_id'], Variants::META_FIRST_COMMENT, str_replace( $old, $replacement, (string) $meta['meta_value'] ) );
				$touched[ 'p' . (int) $meta['post_id'] ] = true;
			}
		}
		return count( $touched );
	}

	/**
	 * Drops variants' choices of handles that moved to another contact.
	 *
	 * @param int   $contact_id The contact the handles left.
	 * @param int[] $handle_ids Handles that moved.
	 * @return void
	 */
	public static function drop_choices( int $contact_id, array $handle_ids ): void {
		foreach ( self::unsent_meta( self::CHOICES_META ) as $variant_id => $raw ) {
			$choices = self::decode_choices( $raw );
			if ( isset( $choices[ $contact_id ] ) && in_array( $choices[ $contact_id ], $handle_ids, true ) ) {
				unset( $choices[ $contact_id ] );
				self::set_choices( $variant_id, $choices );
			}
		}
	}

	/**
	 * One meta key of the variants not sent yet, read in one query (sent ones lose these keys: Sender::forget_mentions()).
	 *
	 * @param string $key Meta key.
	 * @return array<int, string> Variant id => raw meta value.
	 */
	private static function unsent_meta( string $key ): array {
		global $wpdb;
		$statuses = implode( ', ', array_fill( 0, count( Variants::UNSENT ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one indexed meta_key lookup joined to posts; placeholders only in $statuses, values prepared.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type = %s AND p.post_status IN ( {$statuses} )", $key, Log::post_type(), ...Variants::UNSENT ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['post_id'] ] = (string) $row['meta_value'];
		}
		return $out;
	}
}
