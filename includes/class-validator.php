<?php
/**
 * The last check before a variant goes out, run after the queue claimed it (a variant can wait a long time between
 * scheduling and sending): its account still there and active, every @mention still resolving to a handle (a contact
 * that never had one on the network is written as a name; only a handle deleted since stops it), the text within the
 * account's limit (grapheme clusters), a video variant with a valid address, an automated account with everything it
 * needs.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pre-send checks.
 */
final class Validator {

	/**
	 * Checks a variant.
	 *
	 * @param int $id Variant id.
	 * @return list<string> What is wrong, in plain words (empty: it may go).
	 */
	public static function check( int $id ): array {
		if ( ! Variants::exists( $id ) ) {
			return array( __( 'That variant no longer exists.', 'flaghoist-outbound' ) );
		}
		$account_id = Log::account_of( $id );
		$account    = Log::account( $account_id );
		if ( ! $account ) {
			return array( __( 'Its account no longer exists.', 'flaghoist-outbound' ) );
		}
		if ( ! empty( $account['retired'] ) ) {
			return array( __( 'Its account is retired.', 'flaghoist-outbound' ) );
		}
		$network = Log::network( (int) $account['network_id'] );
		if ( ! $network ) {
			return array( __( 'Its network no longer exists.', 'flaghoist-outbound' ) );
		}

		$failures = array();
		$resolved = Sender::resolve( $id, (int) $network['id'], Variants::text( $id ) );

		$lost = Mentions::lost_handles( $id, $resolved['missing'] );
		if ( $lost ) {
			$failures[] = sprintf(
				/* translators: 1: list of contact names, separated by commas, 2: network name. */
				__( 'These mentions no longer have a handle on %2$s: %1$s.', 'flaghoist-outbound' ),
				implode( ', ', array_map( array( __CLASS__, 'contact_label' ), $lost ) ),
				(string) $network['label']
			);
		}

		$style = Log::content_style( $network );
		if ( ! empty( $style['video_url'] ) ) {
			$video  = (string) get_post_meta( $id, Log::meta_key( 'video_url' ), true );
			$scheme = strtolower( (string) wp_parse_url( $video, PHP_URL_SCHEME ) );
			if ( '' === $video || ! in_array( $scheme, array( 'http', 'https' ), true ) || ! wp_parse_url( $video, PHP_URL_HOST ) ) {
				$failures[] = __( 'This post needs a valid video address.', 'flaghoist-outbound' );
			}
		}

		if ( ! empty( $style['char_limit'] ) ) {
			$limit = Publishing::char_limit( $account_id );
			$count = Graphemes::count( $resolved['text'] );
			if ( $limit > 0 && $count > $limit ) {
				$failures[] = sprintf(
					/* translators: 1: number of characters, 2: the account's limit. */
					__( 'The text is %1$d characters long, over this account\'s limit of %2$d.', 'flaghoist-outbound' ),
					$count,
					$limit
				);
			}
		}

		if ( self::is_automated_account( $account_id ) ) {
			$failures = array_merge( $failures, self::connection_failures( $account_id ) );
		}

		if ( ! $failures ) {
			update_post_meta( $id, Variants::META_VALIDATED_AT, gmdate( 'Y-m-d H:i:s' ) );
		}
		return $failures;
	}

	/**
	 * Whether an account was set to be sent by a publisher (complete or not).
	 *
	 * @param int $account_id Account id.
	 * @return bool
	 */
	public static function is_automated_account( int $account_id ): bool {
		return 'automated' === Publishing::account( $account_id )['connection'];
	}

	/**
	 * Why an automated account cannot send right now.
	 *
	 * @param int $account_id Account id.
	 * @return list<string>
	 */
	private static function connection_failures( int $account_id ): array {
		if ( ! Publishers::for_account( $account_id ) ) {
			return array( __( 'This account is set to be sent automatically, but its network has no publisher. Set its protocol in Flaghoist Log, or make the account manual.', 'flaghoist-outbound' ) );
		}
		$missing = Publishing::missing_fields( $account_id );
		if ( $missing || ! Publishing::is_automated( $account_id ) ) {
			return array(
				sprintf(
					/* translators: %s: list of missing fields, separated by commas. */
					__( 'This account is missing what it needs to send: %s.', 'flaghoist-outbound' ),
					$missing ? implode( ', ', $missing ) : __( 'its connection details', 'flaghoist-outbound' )
				),
			);
		}
		if ( 'auth_failed' === Publishing::account( $account_id )['status'] ) {
			return array( __( 'The platform refused this account\'s credentials at the last test. Enter them again and test the connection.', 'flaghoist-outbound' ) );
		}
		return array();
	}

	/**
	 * A contact's name for a message (its id when it is gone).
	 *
	 * @param int $contact_id Contact id.
	 * @return string
	 */
	private static function contact_label( int $contact_id ): string {
		$name = Contacts::name( $contact_id );
		return '' !== $name ? $name : '#' . $contact_id;
	}
}
