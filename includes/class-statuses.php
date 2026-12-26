<?php
/**
 * Outbound's place on Flaghoist Log's timeline: the private statuses of variants not sent yet, and the answers to Log's
 * hooks (variants are edited in the composer, not the block editor; an account with variants still to go out cannot be
 * retired).
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Statuses and Log hooks.
 */
final class Statuses {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register' ), 20 );
		add_filter( 'flaghoist_log_entry_editor_applies', array( __CLASS__, 'entry_editor_applies' ), 10, 2 );
		add_filter( 'flaghoist_log_can_retire_account', array( __CLASS__, 'can_retire_account' ), 10, 2 );
		add_filter( 'get_edit_post_link', array( __CLASS__, 'edit_link' ), 10, 2 );
	}

	/**
	 * Labels of the statuses (also for the screens).
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'draft'             => __( 'Draft', 'flaghoist-outbound' ),
			Variants::SCHEDULED => __( 'Scheduled', 'flaghoist-outbound' ),
			Variants::SENDING   => __( 'Sending', 'flaghoist-outbound' ),
			Variants::REVIEW    => __( 'Needs review', 'flaghoist-outbound' ),
			Variants::MANUAL    => __( 'Ready to post by hand', 'flaghoist-outbound' ),
			Variants::FAILED    => __( 'Failed', 'flaghoist-outbound' ),
			'publish'           => __( 'Sent', 'flaghoist-outbound' ),
			'private'           => __( 'Sent (private on the timeline)', 'flaghoist-outbound' ),
		);
	}

	/**
	 * Registers the private statuses (after Log's post type, on init).
	 *
	 * @return void
	 */
	public static function register(): void {
		$labels = self::labels();
		foreach ( array( Variants::SCHEDULED, Variants::SENDING, Variants::REVIEW, Variants::MANUAL, Variants::FAILED ) as $status ) {
			register_post_status(
				$status,
				array(
					'label'                     => $labels[ $status ],
					'public'                    => false,
					'internal'                  => false,
					'private'                   => true,
					'protected'                 => true,
					'exclude_from_search'       => true,
					'show_in_admin_all_list'    => false,
					'show_in_admin_status_list' => false,
					'date_floating'             => false,
				)
			);
		}
	}

	/**
	 * Log's sidebar panels never edit a variant not sent yet: it is edited in the composer.
	 *
	 * @param bool          $applies Whether they do.
	 * @param \WP_Post|null $post    Entry.
	 * @return bool
	 */
	public static function entry_editor_applies( $applies, $post ): bool {
		if ( $post instanceof \WP_Post && Variants::exists( $post->ID ) && ! Variants::is_sent( $post->ID ) ) {
			return false;
		}
		return (bool) $applies;
	}

	/**
	 * An account with variants still to go out stays active: Log refuses to retire it, with the reason.
	 *
	 * @param true|\WP_Error $allowed    True, or a reason already given.
	 * @param int            $account_id Account id.
	 * @return true|\WP_Error
	 */
	public static function can_retire_account( $allowed, $account_id ) {
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$pending = Variants::count_pending( (int) $account_id );
		if ( $pending > 0 ) {
			return new \WP_Error(
				'flaghoist_outbound_pending_variants',
				sprintf(
					/* translators: %d: number of posts. */
					_n( 'This account still has %d post waiting to go out in Flaghoist Outbound. Send it, or move it back to draft, first.', 'This account still has %d posts waiting to go out in Flaghoist Outbound. Send them, or move them back to draft, first.', $pending, 'flaghoist-outbound' ),
					$pending
				)
			);
		}
		return true;
	}

	/**
	 * A variant not sent yet opens in the composer, wherever WordPress links to its edit screen.
	 *
	 * @param string $link    Edit link.
	 * @param int    $post_id Post id.
	 * @return string
	 */
	public static function edit_link( $link, $post_id ): string {
		$post_id = (int) $post_id;
		if ( Log::post_type() === get_post_type( $post_id ) && Variants::exists( $post_id ) && ! Variants::is_sent( $post_id ) ) {
			return Admin::composer_url( Variants::broadcast_of( $post_id ), $post_id );
		}
		return (string) $link;
	}
}
