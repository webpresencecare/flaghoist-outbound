<?php
/**
 * WP-CLI: `wp flaghoist-outbound queue` (run the queue now), `wp flaghoist-outbound send <variant-id>` (send one now,
 * claimed like the queue claims it), `wp flaghoist-outbound status` (variants by status). With `--url=<site>` on a
 * network.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

use WP_CLI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The commands.
 */
final class Cli {

	/**
	 * Registers the commands when WP-CLI runs.
	 *
	 * @return void
	 */
	public static function init(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( WP_CLI::class ) ) {
			WP_CLI::add_command( 'flaghoist-outbound queue', array( __CLASS__, 'queue' ) );
			WP_CLI::add_command( 'flaghoist-outbound send', array( __CLASS__, 'send' ) );
			WP_CLI::add_command( 'flaghoist-outbound status', array( __CLASS__, 'status' ) );
		}
	}

	/**
	 * Runs the queue now: sends what is due (as the five-minute cron event does).
	 *
	 * ## EXAMPLES
	 *
	 *     wp flaghoist-outbound queue --url=https://example.com/
	 *
	 * @param array<int, string>   $args  Positional arguments (none).
	 * @param array<string, mixed> $assoc Options (none).
	 * @return void
	 */
	public static function queue( array $args, array $assoc ): void {
		unset( $args, $assoc );
		$counts = Scheduler::process_queue();
		if ( ! $counts ) {
			WP_CLI::success( 'Nothing was due.' );
			return;
		}
		$parts = array();
		foreach ( $counts as $outcome => $count ) {
			$parts[] = $outcome . ': ' . $count;
		}
		WP_CLI::success( implode( ', ', $parts ) );
	}

	/**
	 * Sends one variant now (a manual account's: its ready-to-copy e-mail). A draft, a variant in review or failed, or
	 * one scheduled later, is scheduled for now first.
	 *
	 * ## OPTIONS
	 *
	 * <variant-id>
	 * : The variant.
	 *
	 * ## EXAMPLES
	 *
	 *     wp flaghoist-outbound send 123
	 *
	 * @param array<int, string>   $args  The variant id.
	 * @param array<string, mixed> $assoc Options (none).
	 * @return void
	 */
	public static function send( array $args, array $assoc ): void {
		unset( $assoc );
		$id = (int) ( $args[0] ?? 0 );
		if ( ! Variants::exists( $id ) ) {
			WP_CLI::error( 'That is not a variant.' );
		}
		$scheduled = Scheduler::schedule_variant( $id, null );
		if ( is_wp_error( $scheduled ) ) {
			WP_CLI::error( $scheduled->get_error_message() );
		}
		$outcome = Scheduler::process_one( $id );
		$error   = (string) get_post_meta( $id, Variants::META_LAST_ERROR, true );
		switch ( $outcome ) {
			case 'sent':
				WP_CLI::success( 'Sent: ' . (string) get_post_meta( $id, Log::meta_key( 'remote_url' ), true ) );
				break;
			case 'manual':
				WP_CLI::success( 'Manual account: the ready-to-copy e-mail went to ' . Settings::notify_email() . '.' );
				break;
			case 'retry':
				WP_CLI::warning( 'Refused; it will be tried again later. ' . $error );
				break;
			case 'skipped':
				WP_CLI::warning( 'Another run took it first.' );
				break;
			default:
				WP_CLI::error( ucfirst( $outcome ) . '. ' . $error );
		}
	}

	/**
	 * Counts variants by status, and says when the queue runs next.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp flaghoist-outbound status
	 *
	 * @param array<int, string>   $args  Positional arguments (none).
	 * @param array<string, mixed> $assoc Options.
	 * @return void
	 */
	public static function status( array $args, array $assoc ): void {
		global $wpdb;
		unset( $args );
		$counts = (array) wp_count_posts( Log::post_type() );
		$labels = Statuses::labels();
		$rows   = array();
		foreach ( Variants::UNSENT as $status ) {
			$rows[] = array(
				'status' => $status,
				'label'  => $labels[ $status ] ?? $status,
				'count'  => (int) ( $counts[ $status ] ?? 0 ),
			);
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one count for a command line.
		$sent   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_status IN ( 'publish', 'private' )", Log::meta_key( 'origin' ), Log::ORIGIN ) );
		$rows[] = array(
			'status' => 'publish',
			'label'  => $labels['publish'] ?? 'publish',
			'count'  => $sent,
		);
		$format = isset( $assoc['format'] ) && is_string( $assoc['format'] ) ? $assoc['format'] : 'table';
		WP_CLI\Utils\format_items( $format, $rows, array( 'status', 'label', 'count' ) );
		if ( 'table' === $format ) {
			$next = wp_next_scheduled( Scheduler::HOOK );
			WP_CLI::line( false !== $next ? 'Next queue run: ' . gmdate( 'Y-m-d H:i:s', $next ) . ' UTC' : 'The queue is not scheduled.' );
		}
	}
}
