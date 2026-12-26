<?php
/**
 * Manual accounts (no publisher, or set to manual): nothing is sent for them. An hour before a post is due, a reminder;
 * when it is due, an e-mail with the text ready to copy (mentions resolved for the network), the first comment, the link
 * and the pictures attached, and the variant waits as "Ready to post by hand" until someone marks it as posted (with its
 * address), which makes it a timeline entry like a sent one.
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
 * The manual flow.
 */
final class Manual {

	/** Reminder this long before the time. */
	public const REMIND_BEFORE = HOUR_IN_SECONDS;

	/**
	 * Statuses a variant may be marked as posted from: a manual account's post made by hand, or a stopped one that
	 * turned out to be live. Never a draft or a scheduled one: nothing was posted yet.
	 */
	public const MARKABLE = array( Variants::MANUAL, Variants::REVIEW, Variants::FAILED );

	/**
	 * A due manual variant: claimed (scheduled → ready to post by hand, one UPDATE, so one e-mail only), checked, then
	 * the ready-to-copy e-mail.
	 *
	 * @param int $id Variant id.
	 * @return string manual, review or skipped.
	 */
	public static function process( int $id ): string {
		if ( ! Scheduler::claim( $id, Variants::MANUAL ) ) {
			return 'skipped';
		}
		wp_clear_scheduled_hook( Scheduler::RETRY_HOOK, array( $id ) );
		$failures = Validator::check( $id );
		if ( $failures ) {
			Scheduler::to_review( $id, implode( ' ', $failures ) );
			return 'review';
		}
		self::send_ready( $id );
		Log::log( 'Ready to post by hand', array( 'variant' => $id ) );
		return 'manual';
	}

	/**
	 * Marks a variant as posted by hand: it becomes a timeline entry like a sent one. The one set of rules for every
	 * screen: only from MARKABLE, and only with the post's full http(s) address.
	 *
	 * @param int    $id  Variant id.
	 * @param string $url The post's address on the platform.
	 * @return true|WP_Error
	 */
	public static function mark_posted( int $id, string $url ) {
		if ( ! Variants::exists( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_no_variant', __( 'That variant no longer exists.', 'flaghoist-outbound' ), array( 'status' => 404 ) );
		}
		if ( Variants::is_sent( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_sent', __( 'This variant was already sent.', 'flaghoist-outbound' ), array( 'status' => 409 ) );
		}
		if ( ! in_array( get_post_status( $id ), self::MARKABLE, true ) ) {
			return new WP_Error( 'flaghoist_outbound_not_markable', __( 'Only a variant ready to post by hand, needing review, or failed can be marked as posted.', 'flaghoist-outbound' ), array( 'status' => 409 ) );
		}
		// Typed by a person: the scheme is checked before cleaning (WordPress would turn "my post" into http://my%20post).
		$scheme = strtolower( (string) wp_parse_url( trim( $url ), PHP_URL_SCHEME ) );
		$clean  = in_array( $scheme, array( 'http', 'https' ), true ) ? Log::clean_url( $url ) : '';
		if ( '' === $clean || ! wp_parse_url( $clean, PHP_URL_HOST ) ) {
			return new WP_Error( 'flaghoist_outbound_posted_url', __( 'Give the address of the post you made, starting with https://.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		$done = Sender::finalize(
			$id,
			array(
				'remote_url' => $clean,
				'remote_id'  => '',
			)
		);
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		wp_clear_scheduled_hook( Scheduler::RETRY_HOOK, array( $id ) );
		delete_post_meta( $id, Variants::META_REMINDED );
		Sender::forget_mentions( $id );
		Log::log( 'Marked as posted', array( 'variant' => $id ) );

		/** This action is documented in includes/class-sender.php */
		do_action( 'flaghoist_outbound_sent', $id );
		return true;
	}

	/**
	 * Reminders for manual variants due within the hour that had none.
	 *
	 * @return int How many went.
	 */
	public static function remind_soon(): int {
		global $wpdb;
		$now  = time();
		$soon = gmdate( 'Y-m-d H:i:s', $now + self::REMIND_BEFORE );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the queue's own state, read fresh on every run.
		$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s AND post_date_gmt > %s AND post_date_gmt <= %s ORDER BY post_date_gmt ASC LIMIT %d", Log::post_type(), Variants::SCHEDULED, gmdate( 'Y-m-d H:i:s', $now ), $soon, Scheduler::BATCH ) );
		$sent = 0;
		foreach ( array_map( 'intval', $ids ) as $id ) {
			if ( ! Variants::exists( $id ) || '' !== (string) get_post_meta( $id, Variants::META_REMINDED, true ) || Validator::is_automated_account( Log::account_of( $id ) ) ) {
				continue;
			}
			update_post_meta( $id, Variants::META_REMINDED, '1' );
			self::send_reminder( $id );
			++$sent;
		}
		return $sent;
	}

	/**
	 * The reminder: what is due, where, when.
	 *
	 * @param int $id Variant id.
	 * @return void
	 */
	private static function send_reminder( int $id ): void {
		[ $network, $account, $text ] = self::context( $id );
		$when                         = (int) get_post_time( 'U', true, $id );
		Scheduler::notify(
			$id,
			sprintf(
				/* translators: %s: network name. */
				__( 'Soon: a post to make by hand on %s', 'flaghoist-outbound' ),
				$network
			),
			implode(
				"\n\n",
				array(
					sprintf(
						/* translators: 1: date and time, 2: network name, 3: account name. */
						__( 'At %1$s, this is due on %2$s, as %3$s:', 'flaghoist-outbound' ),
						wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $when ),
						$network,
						$account
					),
					$text,
				)
			)
		);
	}

	/**
	 * The ready-to-copy e-mail, the pictures attached.
	 *
	 * @param int $id Variant id.
	 * @return void
	 */
	private static function send_ready( int $id ): void {
		[ $network, $account, $text, $network_id ] = self::context( $id );

		$lines = array(
			sprintf(
				/* translators: 1: network name, 2: account name. */
				__( 'Ready to post by hand on %1$s, as %2$s. Copy the text below.', 'flaghoist-outbound' ),
				$network,
				$account
			),
		);
		$title = Sender::plain( (string) get_post_meta( $id, Variants::META_TITLE, true ) );
		if ( '' !== $title ) {
			$lines[] = sprintf(
				/* translators: %s: title. */
				__( 'Title: %s', 'flaghoist-outbound' ),
				$title
			);
		}
		$lines[] = $text;
		$video   = (string) get_post_meta( $id, Log::meta_key( 'video_url' ), true );
		if ( '' !== $video ) {
			$lines[] = sprintf(
				/* translators: %s: web address. */
				__( 'Video: %s', 'flaghoist-outbound' ),
				$video
			);
		}
		$link = (string) get_post_meta( $id, Log::meta_key( 'link_url' ), true );
		if ( '' !== $link && ! str_contains( $text, $link ) ) {
			$lines[] = sprintf(
				/* translators: %s: web address. */
				__( 'Link: %s', 'flaghoist-outbound' ),
				$link
			);
		}
		$comment = Variants::first_comment( $id );
		if ( '' !== trim( $comment ) ) {
			$resolved = Sender::resolve( $id, $network_id, $comment );
			if ( ! Mentions::lost_handles( $id, $resolved['missing'] ) ) {
				$lines[] = __( 'First comment:', 'flaghoist-outbound' ) . "\n" . $resolved['text'];
			}
		}
		$files   = array();
		$payload = Sender::payload( $id, $text );
		foreach ( $payload['media'] as $index => $picture ) {
			$path = get_attached_file( $picture['id'] );
			if ( is_string( $path ) && is_readable( $path ) ) {
				$files[] = $path;
				$lines[] = sprintf(
					/* translators: 1: picture number, 2: its alt text. */
					__( 'Picture %1$d, alt text: %2$s', 'flaghoist-outbound' ),
					$index + 1,
					$picture['alt']
				);
			}
		}
		$lines[] = __( 'Once it is posted, choose "Mark as posted" on the variant and give its address.', 'flaghoist-outbound' );

		Scheduler::notify(
			$id,
			sprintf(
				/* translators: %s: network name. */
				__( 'Ready to post by hand on %s', 'flaghoist-outbound' ),
				$network
			),
			implode( "\n\n", $lines ),
			$files
		);
	}

	/**
	 * Network name, account name, the text as it goes there, network id.
	 *
	 * @param int $id Variant id.
	 * @return array{0: string, 1: string, 2: string, 3: int}
	 */
	private static function context( int $id ): array {
		$account    = Log::account( Log::account_of( $id ) );
		$network    = $account ? Log::network( (int) $account['network_id'] ) : null;
		$network_id = $network ? (int) $network['id'] : 0;
		$resolved   = Sender::resolve( $id, $network_id, Variants::text( $id ) );
		return array(
			$network ? (string) $network['label'] : __( 'an unknown network', 'flaghoist-outbound' ),
			$account ? Log::account_name( $account ) : __( 'an unknown account', 'flaghoist-outbound' ),
			$resolved['text'],
			$network_id,
		);
	}
}
