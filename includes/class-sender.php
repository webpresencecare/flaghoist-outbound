<?php
/**
 * Sends one variant (after the queue claimed and checked it) and turns it into an ordinary timeline entry: the text as
 * sent, in paragraph blocks with its links, hashtags and the @handles linked to their profiles; the platform's address
 * and id; the send time. Then the first comment, then `flaghoist_outbound_sent`.
 *
 * The text a platform gets is plain text: mention tokens resolved for the network. Stored texts keep `&`, `<` and `>` as
 * entities (Broadcasts::escape(), so KSES never reads them as tags); Variants::text() and Contacts::name() decode them.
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
 * Sends and finalizes variants.
 *
 * @phpstan-import-type Post from Publisher
 * @phpstan-type Resolved array{text: string, missing: int[], mentions: array<int, array{handle: string, profile_url: string}>}
 */
final class Sender {

	/** Attachment meta holding a picture's alt text (core's). */
	private const ALT_META = '_wp_attachment_image_alt';

	/**
	 * Sends a variant now. The caller (the queue) has claimed it and run the Validator.
	 *
	 * @param int $id Variant id.
	 * @return true|WP_Error Error data: rate_limited, retry_after (seconds), outcome_unknown (never retry), review (a
	 *                       person must act; retrying cannot help).
	 */
	public static function send( int $id ) {
		if ( ! Variants::exists( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_no_variant', __( 'That variant no longer exists.', 'flaghoist-outbound' ), array( 'review' => true ) );
		}
		if ( Variants::is_sent( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_sent', __( 'This variant was already sent.', 'flaghoist-outbound' ), array( 'review' => true ) );
		}
		$account_id = Log::account_of( $id );
		$account    = Log::account( $account_id );
		$network    = $account ? Log::network( (int) $account['network_id'] ) : null;
		if ( ! $network ) {
			return new WP_Error( 'flaghoist_outbound_no_account', __( 'Its account (or its network) no longer exists.', 'flaghoist-outbound' ), array( 'review' => true ) );
		}
		$publisher = Publishers::for_account( $account_id );
		if ( ! $publisher ) {
			return new WP_Error(
				'flaghoist_outbound_no_publisher',
				sprintf(
					/* translators: %s: network name. */
					__( 'The network %s has no publisher. Set its protocol in Flaghoist Log, or make the account manual.', 'flaghoist-outbound' ),
					(string) $network['label']
				),
				array( 'review' => true )
			);
		}

		$resolved    = self::resolve( $id, (int) $network['id'], Variants::text( $id ) );
		$credentials = Publishing::credentials( $account_id );
		Log::ensure_alt( $id );
		try {
			$result = $publisher->publish( $credentials, self::payload( $id, $resolved['text'] ) );
		} catch ( Publish_Exception $e ) {
			return self::error( $e );
		} catch ( \Throwable $e ) {
			// Anything else (a PHP error, an answer of an unexpected shape) may come after the platform took the post.
			$unknown                  = Publish_Exception::because( $e->getMessage() );
			$unknown->outcome_unknown = true;
			return self::error( $unknown );
		}
		Log::log(
			'Sent',
			array(
				'variant' => $id,
				'url'     => $result['remote_url'] ?? '',
			)
		);

		$done = self::finalize( $id, $result, $resolved );
		if ( is_wp_error( $done ) ) {
			return new WP_Error(
				'flaghoist_outbound_not_saved',
				sprintf(
					/* translators: 1: the post's address on the platform, 2: the error. */
					__( 'The post went out (%1$s), but saving it here failed: %2$s', 'flaghoist-outbound' ),
					(string) ( $result['remote_url'] ?? '' ),
					$done->get_error_message()
				),
				array( 'outcome_unknown' => true )
			);
		}
		self::first_comment( $id, $publisher, $credentials, $result, (int) $network['id'] );
		self::forget_mentions( $id );

		/**
		 * Fires after a variant was sent and became a timeline entry (also after "Mark as posted").
		 *
		 * @param int $variant_id Variant id.
		 */
		do_action( 'flaghoist_outbound_sent', $id );
		return true;
	}

	/**
	 * Makes a variant a sent timeline entry: final HTML, title, status `publish` dated now, the platform's address and
	 * ids, the send time and origin; its platform id in Log's duplicate index; its terms (hashtags of the final text).
	 * Used after a send and by Manual::mark_posted() (no platform id there).
	 *
	 * @param int                   $id       Variant id.
	 * @param array<string, string> $result   remote_url, remote_id, remote_local_id (each optional).
	 * @param Resolved|null         $resolved The text as sent, when the caller has it.
	 * @return true|WP_Error
	 */
	public static function finalize( int $id, array $result, ?array $resolved = null ) {
		if ( ! Variants::exists( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_no_variant', __( 'That variant no longer exists.', 'flaghoist-outbound' ) );
		}
		if ( Variants::is_sent( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_sent', __( 'This variant was already sent.', 'flaghoist-outbound' ) );
		}
		$account  = Log::account( Log::account_of( $id ) );
		$network  = $account ? Log::network( (int) $account['network_id'] ) : null;
		$resolved = $resolved ?? self::resolve( $id, $network ? (int) $network['id'] : 0, Variants::text( $id ) );
		$sent_at  = gmdate( 'Y-m-d H:i:s' );
		$key      = $network ? (string) $network['network_key'] : '';

		$title = Log::make_title(
			$network,
			esc_html( $resolved['text'] ),
			(string) get_post_meta( $id, Variants::META_TITLE, true ),
			(string) get_post_meta( $id, Log::meta_key( 'video_url' ), true )
		);
		if ( '' === $title ) {
			// A post of pictures only: WordPress refuses an entry with no title and no text.
			$title = esc_html(
				sprintf(
					/* translators: %s: network name. */
					__( 'Post on %s', 'flaghoist-outbound' ),
					$network ? (string) $network['label'] : ''
				)
			);
		}
		$post = array(
			'ID'            => $id,
			'post_content'  => self::final_html( $resolved['text'], $resolved['mentions'] ),
			'post_title'    => $title,
			'post_status'   => 'publish',
			'post_date'     => get_date_from_gmt( $sent_at ),
			'post_date_gmt' => $sent_at,
			'edit_date'     => true,
		);
		if ( '' !== $key ) {
			$post['post_name'] = Log::make_slug( $key, $sent_at );
		}
		$done = wp_update_post( wp_slash( $post ), true );
		if ( is_wp_error( $done ) ) {
			return $done;
		}

		$remote_url = esc_url_raw( (string) ( $result['remote_url'] ?? '' ) );
		$remote_id  = (string) ( $result['remote_id'] ?? '' );
		self::meta( $id, Log::meta_key( 'remote_url' ), $remote_url );
		self::meta( $id, Log::meta_key( 'remote_id' ), $remote_id );
		self::meta( $id, Log::meta_key( 'remote_local_id' ), (string) ( $result['remote_local_id'] ?? '' ) );
		self::meta( $id, Log::meta_key( 'sent_at' ), $sent_at );
		self::meta( $id, Log::meta_key( 'origin' ), Log::ORIGIN );
		delete_post_meta( $id, Variants::META_RETRIES );
		Variants::set_error( $id, '' );

		if ( '' !== $remote_id && '' !== $key ) {
			$holder = Log::register_remote_id( $id, $key, $remote_id );
			if ( $holder > 0 && $holder !== $id ) {
				Log::log(
					'Platform id already held by another entry',
					array(
						'variant' => $id,
						'entry'   => $holder,
					)
				);
			}
		}
		// The broadcast's language now: it may have changed since the variant was made.
		$broadcast = Broadcasts::get( Variants::broadcast_of( $id ) );
		$language  = $broadcast ? $broadcast['language'] : '';
		Log::assign_terms( $id, null, '' !== $language ? $language : null );
		Log::changed();
		return true;
	}

	/**
	 * Drops a sent variant's mention records (which contacts had a handle, the handle chosen for each): only texts not
	 * sent yet use them, and merges read them all. After the first comment, which still needs them.
	 *
	 * @param int $id Variant id.
	 * @return void
	 */
	public static function forget_mentions( int $id ): void {
		if ( $id < 1 ) {
			return;
		}
		delete_post_meta( $id, Mentions::HANDLED_META );
		delete_post_meta( $id, Mentions::CHOICES_META );
	}

	/**
	 * A text as it goes to a network: tokens resolved with the variant's handle choices.
	 *
	 * @param int    $id         Variant id.
	 * @param int    $network_id Network id.
	 * @param string $text       Plain text with tokens (Variants::text(), Variants::first_comment()).
	 * @return Resolved
	 */
	public static function resolve( int $id, int $network_id, string $text ): array {
		return Mentions::for_network( $text, $network_id, Mentions::choices( $id ) );
	}

	/**
	 * Stored text as plain text (entities decoded: Broadcasts::escape() the other way).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function plain( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * The sent text as the timeline keeps it: Flaghoist Log's paragraph blocks (links and line breaks), each
	 * sent @handle linked to its profile. Handles are swapped for markers in the plain text before Log builds the HTML
	 * (so its link maker never reads `@user@server` as an e-mail address), then the markers for the links, which are
	 * built from escaped parts: no expression ever reads the HTML.
	 *
	 * @param string                                                 $text     Plain text as sent.
	 * @param array<int, array{handle: string, profile_url: string}> $mentions Handles used and their profiles.
	 * @return string Block markup.
	 */
	public static function final_html( string $text, array $mentions ): string {
		$text = str_replace( array( "\u{1}", "\u{2}" ), '', $text );
		$urls = array();
		foreach ( $mentions as $mention ) {
			$handle = (string) ( $mention['handle'] ?? '' );
			$url    = esc_url_raw( (string) ( $mention['profile_url'] ?? '' ) );
			if ( '' !== $handle && '' !== $url && ! isset( $urls[ $handle ] ) ) {
				$urls[ $handle ] = $url;
			}
		}
		$links = array();
		if ( $urls ) {
			$handles = array_keys( $urls );
			usort( $handles, static fn( $a, $b ): int => strlen( (string) $b ) <=> strlen( (string) $a ) );
			$alternatives = implode( '|', array_map( static fn( $handle ): string => preg_quote( (string) $handle, '/' ), $handles ) );
			// Plain text only: an @handle not inside a word, an address or a longer handle.
			$pattern = '/(?<![\p{L}\p{N}_@\/.:+-])@(' . $alternatives . ')(?![\p{L}\p{N}_@-]|\.[\p{L}\p{N}])/u';
			$text    = (string) preg_replace_callback(
				$pattern,
				static function ( array $m ) use ( $urls, &$links ): string {
					$marker           = "\u{1}" . count( $links ) . "\u{2}";
					$links[ $marker ] = '<a class="mention" href="' . esc_url( $urls[ $m[1] ] ) . '">' . esc_html( '@' . $m[1] ) . '</a>';
					return $marker;
				},
				$text
			);
		}
		$html = Log::text_to_blocks( $text );
		return $links ? strtr( $html, $links ) : $html;
	}

	/**
	 * What a publisher gets.
	 *
	 * @param int    $id   Variant id.
	 * @param string $text The text as sent.
	 * @return Post
	 */
	public static function payload( int $id, string $text ): array {
		$media = array();
		foreach ( Log::media_ids( $id ) as $media_id ) {
			if ( 'attachment' !== get_post_type( $media_id ) ) {
				continue;
			}
			$media[] = array(
				'id'  => (int) $media_id,
				'alt' => trim( wp_strip_all_tags( (string) get_post_meta( (int) $media_id, self::ALT_META, true ) ) ),
			);
		}
		$link_url = (string) get_post_meta( $id, Log::meta_key( 'link_url' ), true );
		$link     = null;
		if ( '' !== $link_url ) {
			$link = array(
				'url'         => $link_url,
				'title'       => self::plain( (string) get_post_meta( $id, Log::meta_key( 'link_title' ), true ) ),
				'description' => self::plain( (string) get_post_meta( $id, Log::meta_key( 'link_description' ), true ) ),
				'image_id'    => (int) get_post_meta( $id, Log::meta_key( 'link_image_id' ), true ),
			);
		}
		$broadcast = Broadcasts::get( Variants::broadcast_of( $id ) );
		return array(
			'text'       => $text,
			'title'      => self::plain( (string) get_post_meta( $id, Variants::META_TITLE, true ) ),
			'media'      => $media,
			'link'       => $link,
			'video_url'  => (string) get_post_meta( $id, Log::meta_key( 'video_url' ), true ),
			'language'   => $broadcast ? $broadcast['language'] : '',
			'key'        => self::key( $id ),
			'variant_id' => $id,
		);
	}

	/**
	 * A stable id of a variant on this site, for platforms that refuse a repeated request with the same key.
	 *
	 * @param int $id Variant id.
	 * @return string
	 */
	public static function key( int $id ): string {
		return 'flaghoist-outbound-' . md5( home_url( '/' ) . '|' . $id );
	}

	/**
	 * Posts the first comment, resolved like the text. A mention that lost its handle skips the comment (never the post);
	 * a failure is logged and e-mailed, never retried (the post already went out).
	 *
	 * @param int                   $id          Variant id.
	 * @param Publisher             $publisher   Publisher.
	 * @param array<string, string> $credentials Credentials.
	 * @param array<string, string> $result      What publish() returned.
	 * @param int                   $network_id  Network id.
	 * @return void
	 */
	private static function first_comment( int $id, Publisher $publisher, array $credentials, array $result, int $network_id ): void {
		$source = Variants::first_comment( $id );
		if ( '' === trim( $source ) ) {
			return;
		}
		$resolved = self::resolve( $id, $network_id, $source );
		if ( Mentions::lost_handles( $id, $resolved['missing'] ) ) {
			Log::log( 'First comment skipped: a mention no longer has a handle on this network', array( 'variant' => $id ) );
			return;
		}
		if ( ! $publisher->supports_reply() ) {
			Log::log( 'First comment skipped: this network takes none', array( 'variant' => $id ) );
			return;
		}
		try {
			$reply = $publisher->reply( $credentials, $result, $resolved['text'] );
		} catch ( \Throwable $e ) {
			Log::log(
				'First comment failed (the post went out)',
				array(
					'variant' => $id,
					'message' => $e->getMessage(),
				)
			);
			Scheduler::notify(
				$id,
				__( 'A first comment was not posted', 'flaghoist-outbound' ),
				sprintf(
					/* translators: %s: the error. */
					__( 'The post went out, but its first comment did not: %s Post it by hand if you still want it.', 'flaghoist-outbound' ),
					$e->getMessage()
				)
			);
			return;
		}
		self::meta( $id, Variants::META_FIRST_COMMENT, $resolved['text'] );
		self::meta( $id, Variants::META_FIRST_COMMENT_URL, esc_url_raw( (string) ( $reply['remote_url'] ?? '' ) ) );
		self::meta( $id, Variants::META_FIRST_COMMENT_ID, (string) ( $reply['remote_id'] ?? '' ) );
		self::meta( $id, Variants::META_FIRST_COMMENT_SENT_AT, gmdate( 'Y-m-d H:i:s' ) );
	}

	/**
	 * A publisher's failure as the queue reads it.
	 *
	 * @param Publish_Exception $e Failure.
	 * @return WP_Error
	 */
	private static function error( Publish_Exception $e ): WP_Error {
		return new WP_Error(
			'flaghoist_outbound_send_failed',
			$e->getMessage(),
			array(
				'rate_limited'    => $e->rate_limited,
				'retry_after'     => $e->retry_after,
				'outcome_unknown' => $e->outcome_unknown,
				'review'          => $e->review,
			)
		);
	}

	/**
	 * Sets or deletes (empty) one meta value.
	 *
	 * @param int    $id    Post id.
	 * @param string $key   Key.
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
			update_post_meta( $id, $key, wp_slash( $value ) );
		}
	}
}
