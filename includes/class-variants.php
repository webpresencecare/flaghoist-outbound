<?php
/**
 * Variants: one per account a broadcast goes to. A variant is an entry of Flaghoist Log's timeline (Log's post type),
 * on its account, holding its own text (mention tokens kept until it is sent), pictures, link card, video and first
 * comment. Until sent it has one of Outbound's private statuses (or `draft`); once sent it is `publish`, its text is
 * the final HTML, and it shows in the timeline's feed like any other entry, linked to the broadcast's other variants
 * ("Also posted to", Log's cross-post group).
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The variant model and its statuses.
 */
final class Variants {

	/** Status: waiting for its time (the queue sends it). */
	public const SCHEDULED = 'flaghoist_ob_sched';

	/** Status: claimed by one queue run, being sent. */
	public const SENDING = 'flaghoist_ob_sending';

	/** Status: stopped before or during sending; a person decides. */
	public const REVIEW = 'flaghoist_ob_review';

	/** Status: refused by the platform after every retry. */
	public const FAILED = 'flaghoist_ob_failed';

	/** Status: a manual account's variant, ready to post by hand. */
	public const MANUAL = 'flaghoist_ob_manual';

	/** Every status a variant may have before it is sent (core's draft included). */
	public const UNSENT = array( 'draft', self::SCHEDULED, self::SENDING, self::REVIEW, self::FAILED, self::MANUAL );

	/** Statuses a person may change (save, schedule, take back, delete): not while it is being sent, nor once sent. */
	public const EDITABLE = array( 'draft', self::SCHEDULED, self::REVIEW, self::FAILED, self::MANUAL );

	/** Statuses that still mean "will go out" (an account with such variants cannot be retired). */
	public const PENDING = array( self::SCHEDULED, self::SENDING, self::REVIEW, self::MANUAL );

	/** Meta: the broadcast. */
	public const META_BROADCAST = '_flaghoist_outbound_broadcast';

	/** Meta: the first comment (tokens kept until sent). */
	public const META_FIRST_COMMENT = '_flaghoist_outbound_first_comment';

	/** Meta: where the first comment went, its platform id, when. */
	public const META_FIRST_COMMENT_URL     = '_flaghoist_outbound_first_comment_url';
	public const META_FIRST_COMMENT_ID      = '_flaghoist_outbound_first_comment_id';
	public const META_FIRST_COMMENT_SENT_AT = '_flaghoist_outbound_first_comment_sent_at';

	/** Meta: long-form title (WordPress sites). */
	public const META_TITLE = '_flaghoist_outbound_title';

	/** Meta: the text came from an AI suggestion or translation. */
	public const META_AI = '_flaghoist_outbound_ai_generated';

	/** Meta: send bookkeeping. */
	public const META_RETRIES      = '_flaghoist_outbound_retry_count';
	public const META_VALIDATED_AT = '_flaghoist_outbound_validated_at';
	public const META_REMINDED     = '_flaghoist_outbound_reminder_sent';
	public const META_LAST_ERROR   = '_flaghoist_outbound_last_error';

	/** Meta: pictures already uploaded to a WordPress site by an earlier try, JSON { site, media: { local id: { id, url } } }. */
	public const META_REMOTE_MEDIA = '_flaghoist_outbound_remote_media';

	/**
	 * Meta: the other timelines this variant went to, JSON { wall id: { post_id, url, error, at, tries, media } }
	 * (Walls).
	 */
	public const META_WALLS = '_flaghoist_outbound_walls';

	/**
	 * Creates a variant (a draft entry on the account).
	 *
	 * @param int                  $broadcast_id Broadcast id.
	 * @param int                  $account_id   Account id.
	 * @param array<string, mixed> $fields       text, title, media_ids (int[]), link (url, title, description, image_id),
	 *                                           video_url, first_comment, ai_generated (bool).
	 * @return int|WP_Error Variant id.
	 */
	public static function create( int $broadcast_id, int $account_id, array $fields = array() ) {
		$broadcast = Broadcasts::get( $broadcast_id );
		if ( ! $broadcast ) {
			return new WP_Error( 'flaghoist_outbound_no_broadcast', __( 'That broadcast no longer exists.', 'flaghoist-outbound' ) );
		}
		$account = Log::account( $account_id );
		$network = $account ? Log::network( (int) $account['network_id'] ) : null;
		if ( ! $account || ! $network ) {
			return new WP_Error( 'flaghoist_outbound_no_account', __( 'That account (or its network) no longer exists.', 'flaghoist-outbound' ) );
		}
		$text = Broadcasts::clean_text( $fields['text'] ?? $broadcast['text'] );
		$id   = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => Log::post_type(),
					'post_status'  => 'draft',
					'post_title'   => Log::make_title( $network, Mentions::display( $text ), Broadcasts::clean_line( $fields['title'] ?? '' ) ),
					'post_name'    => Log::make_slug( (string) $network['network_key'], gmdate( 'Y-m-d H:i:s' ) ),
					'post_content' => Broadcasts::escape( $text ),
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_post_meta( $id, self::META_BROADCAST, $broadcast_id );
		update_post_meta( $id, Log::meta_key( 'group' ), self::group( $broadcast_id ) );
		Log::set_account( $id, $account_id );
		Log::stamp_network_key( $id, (string) $network['network_key'] );
		self::write( $id, $fields );
		Log::assign_terms( $id, null, '' !== $broadcast['language'] ? $broadcast['language'] : null );
		Mentions::remember_handled( $id );
		return $id;
	}

	/**
	 * Changes a variant not sent yet (fields given only).
	 *
	 * @param int                  $id     Variant id.
	 * @param array<string, mixed> $fields text, title, media_ids, link, video_url, first_comment, ai_generated, choices.
	 * @return true|WP_Error
	 */
	public static function update( int $id, array $fields ) {
		if ( ! self::exists( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_no_variant', __( 'That variant no longer exists.', 'flaghoist-outbound' ) );
		}
		if ( self::is_sent( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_sent', __( 'This variant was sent: it can no longer change here.', 'flaghoist-outbound' ), array( 'status' => 409 ) );
		}
		if ( self::SENDING === get_post_status( $id ) ) {
			// A save writes the whole post back, its status included: it would undo the queue's claim.
			return new WP_Error( 'flaghoist_outbound_sending', __( 'This variant is being sent right now.', 'flaghoist-outbound' ), array( 'status' => 409 ) );
		}
		$network = Log::network( (int) ( Log::account( Log::account_of( $id ) )['network_id'] ?? 0 ) );
		$post    = array( 'ID' => $id );
		$text    = array_key_exists( 'text', $fields ) ? Broadcasts::clean_text( $fields['text'] ) : null;
		if ( null !== $text ) {
			$post['post_content'] = Broadcasts::escape( $text );
		}
		if ( null !== $text || array_key_exists( 'title', $fields ) ) {
			$title              = array_key_exists( 'title', $fields ) ? Broadcasts::clean_line( $fields['title'] ) : (string) get_post_meta( $id, self::META_TITLE, true );
			$post['post_title'] = Log::make_title( $network, Mentions::display( $text ?? self::text( $id ) ), $title );
		}
		if ( count( $post ) > 1 ) {
			$done = wp_update_post( wp_slash( $post ), true );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		}
		self::write( $id, $fields );
		Mentions::remember_handled( $id );
		return true;
	}

	/**
	 * Writes the fields given.
	 *
	 * @param int                  $id     Variant id.
	 * @param array<string, mixed> $fields Fields.
	 * @return void
	 */
	private static function write( int $id, array $fields ): void {
		if ( array_key_exists( 'title', $fields ) ) {
			self::meta( $id, self::META_TITLE, Broadcasts::clean_line( $fields['title'] ) );
		}
		if ( array_key_exists( 'media_ids', $fields ) && is_array( $fields['media_ids'] ) ) {
			$ids = array_values( array_unique( array_filter( array_map( 'intval', $fields['media_ids'] ), static fn( int $media ): bool => $media > 0 && 'attachment' === get_post_type( $media ) ) ) );
			self::meta( $id, Log::meta_key( 'media_ids' ), $ids ? (string) wp_json_encode( $ids ) : '' );
			Log::ensure_alt( $id );
		}
		if ( array_key_exists( 'link', $fields ) && is_array( $fields['link'] ) ) {
			Log::write_link( $id, $fields['link'] );
		}
		if ( array_key_exists( 'video_url', $fields ) ) {
			$url = Log::clean_url( $fields['video_url'] );
			self::meta( $id, Log::meta_key( 'video_url' ), $url );
		}
		if ( array_key_exists( 'first_comment', $fields ) ) {
			self::meta( $id, self::META_FIRST_COMMENT, Broadcasts::clean_text( $fields['first_comment'] ) );
		}
		if ( array_key_exists( 'ai_generated', $fields ) ) {
			self::meta( $id, self::META_AI, empty( $fields['ai_generated'] ) ? '' : '1' );
		}
		if ( array_key_exists( 'choices', $fields ) && is_array( $fields['choices'] ) ) {
			$choices = array();
			foreach ( $fields['choices'] as $contact_id => $handle_id ) {
				$choices[ (int) $contact_id ] = (int) $handle_id;
			}
			Mentions::set_choices( $id, $choices );
		}
	}

	/**
	 * Sets or deletes (empty value) one meta value.
	 *
	 * @param int    $id    Post id.
	 * @param string $key   Meta key.
	 * @param string $value Value.
	 * @return void
	 */
	private static function meta( int $id, string $key, string $value ): void {
		if ( $id < 1 ) {
			return;
		}
		if ( '' === $value ) {
			delete_post_meta( $id, $key );
		} else {
			update_post_meta( $id, $key, $value );
		}
	}

	/**
	 * The cross-post group value for a broadcast (Log links entries of one group with "Also posted to").
	 *
	 * @param int $broadcast_id Broadcast id.
	 * @return string
	 */
	public static function group( int $broadcast_id ): string {
		return 'outbound-' . $broadcast_id;
	}

	/**
	 * Whether an id is a variant (an entry Outbound made).
	 *
	 * @param int $id Post id.
	 * @return bool
	 * @phpstan-assert-if-true positive-int $id
	 */
	public static function exists( int $id ): bool {
		return $id > 0 && Log::post_type() === get_post_type( $id ) && self::broadcast_of( $id ) > 0;
	}

	/**
	 * A variant's broadcast.
	 *
	 * @param int $id Variant id.
	 * @return int 0 for an entry Outbound did not make.
	 */
	public static function broadcast_of( int $id ): int {
		return (int) get_post_meta( $id, self::META_BROADCAST, true );
	}

	/**
	 * Whether a variant was sent: on the timeline, published or kept private, or with the time it went out (Sender
	 * writes it on every send). The time still tells after the status changed: WordPress restores a post from the trash
	 * as a draft, and the block editor has "Switch to draft"; such a post never goes out a second time.
	 *
	 * @param int $id Variant id.
	 * @return bool
	 */
	public static function is_sent( int $id ): bool {
		return in_array( get_post_status( $id ), array( 'publish', 'private' ), true )
			|| '' !== (string) get_post_meta( $id, Log::meta_key( 'sent_at' ), true );
	}

	/**
	 * A variant's text not sent yet, as typed (tokens kept; `post_content` keeps it escaped: Broadcasts::escape()).
	 *
	 * @param int $id Variant id.
	 * @return string
	 */
	public static function text( int $id ): string {
		return Sender::plain( (string) get_post_field( 'post_content', $id ) );
	}

	/**
	 * A variant's first comment (tokens kept until sent).
	 *
	 * @param int $id Variant id.
	 * @return string
	 */
	public static function first_comment( int $id ): string {
		return (string) get_post_meta( $id, self::META_FIRST_COMMENT, true );
	}

	/**
	 * A broadcast's variants, oldest first.
	 *
	 * @param int $broadcast_id Broadcast id.
	 * @return int[]
	 */
	public static function of_broadcast( int $broadcast_id ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => Log::post_type(),
					'post_status'    => array_merge( self::UNSENT, array( 'publish', 'private', 'trash' ) ),
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'no_found_rows'  => true,
					'meta_key'       => self::META_BROADCAST, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one broadcast's variants, a handful.
					'meta_value'     => (string) $broadcast_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
				)
			)
		);
	}

	/**
	 * How many variants of an account will still go out.
	 *
	 * @param int $account_id Account id.
	 * @return int
	 */
	public static function count_pending( int $account_id ): int {
		$ids = get_posts(
			array(
				'post_type'      => Log::post_type(),
				'post_status'    => self::PENDING,
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- only when an account is retired.
					array(
						'taxonomy' => Log::taxonomy( 'account' ),
						'terms'    => array( $account_id ),
					),
				),
			)
		);
		return count( $ids );
	}

	/**
	 * Records an error for the person (shown on the variant), or clears it.
	 *
	 * @param int    $id      Variant id.
	 * @param string $message Message ('' clears).
	 * @return void
	 */
	public static function set_error( int $id, string $message ): void {
		self::meta( $id, self::META_LAST_ERROR, sanitize_text_field( $message ) );
	}
}
