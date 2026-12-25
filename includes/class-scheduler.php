<?php
/**
 * The queue. A recurring cron event (every five minutes) sends the scheduled variants that are due, and each variant
 * also gets a single event at its own time, so a server cron running `wp cron event run --due-now` every minute sends
 * it on time.
 *
 * A variant's life: draft → scheduled → (claimed) sending → publish. Claiming is one UPDATE from scheduled to sending,
 * so two overlapping runs never send the same variant twice. After the claim the Validator checks it (a failure: review,
 * and an e-mail). A refusal is retried later (the platform's Retry-After on a rate limit, else 30 s doubling up to an
 * hour); after five tries it is failed. When the outcome is unknown (a timeout on the final request, a variant left in
 * sending for 15 minutes) it goes to review and is never retried: it may be live. Manual accounts never reach a
 * publisher (Manual).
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
 * Cron queue.
 */
final class Scheduler {

	/** Recurring event: run the queue. */
	public const HOOK = 'flaghoist_outbound_queue';

	/** Single event (argument: variant id): send one variant at its time, or retry it. */
	public const RETRY_HOOK = 'flaghoist_outbound_retry';

	/** The queue's cron schedule. */
	public const INTERVAL = 'flaghoist_outbound_five_minutes';

	/** Most variants one run takes. */
	public const BATCH = 50;

	/** Seconds between two sends of one run (filter `flaghoist_outbound_queue_pause`). */
	public const PAUSE = 2;

	/** A variant in sending for this long was interrupted. */
	public const STUCK_AFTER = 15 * MINUTE_IN_SECONDS;

	/** Tries before a variant is failed. */
	public const MAX_TRIES = 5;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- five minutes, on purpose.
		add_action( self::HOOK, array( __CLASS__, 'run_queue' ) );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'run_one' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/**
	 * The five-minute schedule.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules Schedules.
	 * @return array<string, array{interval: int, display: string}>
	 */
	public static function cron_schedules( $schedules ): array {
		$schedules                   = is_array( $schedules ) ? $schedules : array();
		$schedules[ self::INTERVAL ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 minutes (Flaghoist Outbound)', 'flaghoist-outbound' ),
		);
		return $schedules;
	}

	/**
	 * Puts the queue back on its schedule when it is missing (a site of a network the plugin was activated on as a
	 * whole, an event lost). On `init`: the schedule's label is translated.
	 *
	 * @return void
	 */
	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			self::schedule();
		}
	}

	/**
	 * Adds the recurring event if missing.
	 *
	 * @return void
	 */
	public static function schedule(): void {
		// Also during activation, before init() ran.
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- five minutes, on purpose.
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time(), self::INTERVAL, self::HOOK );
		}
	}

	/**
	 * Removes the recurring event and every single event (deactivation). Scheduled variants keep their time: the queue
	 * sends them after reactivation.
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_unschedule_hook( self::RETRY_HOOK );
	}

	// What the screens call.

	/**
	 * Schedules a variant.
	 *
	 * @param int         $id  Variant id.
	 * @param string|null $gmt When (UTC, `Y-m-d H:i:s` or ISO 8601), or null for as soon as possible.
	 * @return true|WP_Error
	 */
	public static function schedule_variant( int $id, ?string $gmt ) {
		$check = self::changeable( $id );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$account = Log::account( Log::account_of( $id ) );
		if ( ! $account ) {
			return new WP_Error( 'flaghoist_outbound_no_account', __( 'Its account no longer exists.', 'flaghoist-outbound' ) );
		}
		if ( ! empty( $account['retired'] ) ) {
			return new WP_Error( 'flaghoist_outbound_retired', __( 'Its account is retired: nothing more goes to it.', 'flaghoist-outbound' ) );
		}
		$now  = time();
		$time = $now;
		if ( null !== $gmt && '' !== trim( $gmt ) ) {
			$parsed = rest_parse_date( trim( $gmt ), true );
			if ( false === $parsed ) {
				return new WP_Error( 'flaghoist_outbound_bad_date', __( 'That date is not one the queue understands.', 'flaghoist-outbound' ) );
			}
			$time = max( $now, (int) $parsed );
		}
		$done = self::set_status( $id, Variants::SCHEDULED, $time, Variants::EDITABLE );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		self::forget_tries( $id );
		Variants::set_error( $id, '' );
		self::plan( $id, $time );
		return true;
	}

	/**
	 * Takes a variant back to draft (out of the queue).
	 *
	 * @param int $id Variant id.
	 * @return true|WP_Error
	 */
	public static function to_draft( int $id ) {
		$check = self::changeable( $id );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$done = self::take_out( $id );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		self::forget_tries( $id );
		return true;
	}

	/**
	 * Forgets how often a variant was tried and that its reminder went out: it starts again.
	 *
	 * @param int $id Variant id.
	 * @return void
	 */
	private static function forget_tries( int $id ): void {
		if ( $id < 1 ) {
			return;
		}
		delete_post_meta( $id, Variants::META_RETRIES );
		delete_post_meta( $id, Variants::META_REMINDED );
	}

	/**
	 * Takes a variant out of the queue (to draft) in one conditional UPDATE, before its text is saved or it is deleted:
	 * a save that writes the whole post back can then never undo a claim, and a claim can never send a half-saved
	 * variant. Refused (409) when the variant is being sent, was sent, or is in the trash.
	 *
	 * @param int $id Variant id.
	 * @return true|WP_Error
	 */
	public static function take_out( int $id ) {
		$done = self::set_status( $id, 'draft', null, Variants::EDITABLE );
		if ( true === $done ) {
			wp_clear_scheduled_hook( self::RETRY_HOOK, array( $id ) );
		}
		return $done;
	}

	/**
	 * Tries a variant in review or failed again, now, with a fresh count of tries.
	 *
	 * @param int $id Variant id.
	 * @return true|WP_Error
	 */
	public static function retry( int $id ) {
		if ( ! Variants::exists( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_no_variant', __( 'That variant no longer exists.', 'flaghoist-outbound' ) );
		}
		if ( ! in_array( get_post_status( $id ), array( Variants::REVIEW, Variants::FAILED ), true ) ) {
			return new WP_Error( 'flaghoist_outbound_not_stopped', __( 'Only a variant that needs review or failed can be tried again.', 'flaghoist-outbound' ) );
		}
		return self::schedule_variant( $id, null );
	}

	/**
	 * Whether a variant may change status here.
	 *
	 * @param int $id Variant id.
	 * @return true|WP_Error
	 */
	private static function changeable( int $id ) {
		if ( ! Variants::exists( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_no_variant', __( 'That variant no longer exists.', 'flaghoist-outbound' ) );
		}
		if ( Variants::is_sent( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_sent', __( 'This variant was sent: it can no longer change here.', 'flaghoist-outbound' ) );
		}
		if ( Variants::SENDING === get_post_status( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_sending', __( 'This variant is being sent right now.', 'flaghoist-outbound' ) );
		}
		if ( 'trash' === get_post_status( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_trashed', __( 'This variant is in the trash.', 'flaghoist-outbound' ) );
		}
		return true;
	}

	// The queue.

	/**
	 * One run: interrupted sends to review, reminders for manual posts due within the hour, then the due variants (at
	 * most BATCH, a pause between sends, within the time budget).
	 *
	 * @return array<string, int> Outcome => count (sent, manual, review, retry, failed, skipped).
	 */
	public static function process_queue(): array {
		self::recover_stuck();
		Manual::remind_soon();

		$budget = self::time_budget();
		/**
		 * Filters the pause between two sends of one queue run, in seconds (several posts due at once do not go out as
		 * one burst).
		 *
		 * @param int $seconds Default 2.
		 */
		$pause   = max( 0, (int) apply_filters( 'flaghoist_outbound_queue_pause', self::PAUSE ) );
		$started = microtime( true );
		$counts  = array();
		$sent    = false;
		foreach ( self::due() as $id ) {
			if ( microtime( true ) - $started > $budget ) {
				break;
			}
			$automated = Validator::is_automated_account( Log::account_of( $id ) );
			if ( $automated && $sent && $pause > 0 ) {
				sleep( $pause );
			}
			$outcome            = self::process_one( $id );
			$sent               = $sent || ( $automated && 'skipped' !== $outcome );
			$counts[ $outcome ] = ( $counts[ $outcome ] ?? 0 ) + 1;
		}
		return $counts;
	}

	/**
	 * The recurring event's callback.
	 *
	 * @return void
	 */
	public static function run_queue(): void {
		self::process_queue();
	}

	/**
	 * The single event's callback.
	 *
	 * @param int|string $id Variant id.
	 * @return void
	 */
	public static function run_one( $id ): void {
		self::process_one( (int) $id );
	}

	/**
	 * Claims, checks and sends one variant (a manual account's: its reminder). Does nothing when the variant is not
	 * scheduled and due, or another run claimed it first.
	 *
	 * @param int $id Variant id.
	 * @return string sent, manual, review, retry, failed or skipped.
	 */
	public static function process_one( int $id ): string {
		if ( ! Variants::exists( $id ) ) {
			return 'skipped';
		}
		if ( ! Validator::is_automated_account( Log::account_of( $id ) ) ) {
			return Manual::process( $id );
		}
		if ( ! self::claim( $id, Variants::SENDING ) ) {
			return 'skipped';
		}
		wp_clear_scheduled_hook( self::RETRY_HOOK, array( $id ) );

		$failures = Validator::check( $id );
		if ( $failures ) {
			self::to_review( $id, implode( ' ', $failures ) );
			return 'review';
		}
		try {
			$sent = Sender::send( $id );
		} catch ( \Throwable $e ) {
			$sent = new WP_Error( 'flaghoist_outbound_crash', $e->getMessage(), array( 'outcome_unknown' => true ) );
		}
		return true === $sent ? 'sent' : self::failed( $id, $sent );
	}

	/**
	 * The atomic claim: moves a variant from scheduled (and due) to another status in one UPDATE, which also stamps the
	 * claim's time (`post_modified_gmt`, read by recover_stuck()). Only the run that changed the row goes on.
	 *
	 * @param int    $id Variant id.
	 * @param string $to Status (sending, or manual).
	 * @return bool Whether this run claimed it.
	 */
	public static function claim( int $id, string $to ): bool {
		global $wpdb;
		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the claim must be one conditional UPDATE; the cache is cleaned below.
		$rows = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->posts} SET post_status = %s, post_modified = %s, post_modified_gmt = %s WHERE ID = %d AND post_status = %s AND post_date_gmt <= %s",
				$to,
				wp_date( 'Y-m-d H:i:s', $now ),
				gmdate( 'Y-m-d H:i:s', $now ),
				$id,
				Variants::SCHEDULED,
				gmdate( 'Y-m-d H:i:s', $now )
			)
		);
		clean_post_cache( $id );
		return 1 === $rows;
	}

	/**
	 * After a failed send: review (outcome unknown, or nothing a retry can fix), a retry later, or failed after
	 * MAX_TRIES.
	 *
	 * @param int      $id    Variant id.
	 * @param WP_Error $error What went wrong.
	 * @return string review, retry, failed or skipped.
	 */
	private static function failed( int $id, WP_Error $error ): string {
		if ( Variants::is_sent( $id ) ) {
			return 'skipped';
		}
		$data    = $error->get_error_data();
		$data    = is_array( $data ) ? $data : array();
		$message = $error->get_error_message();
		if ( ! empty( $data['outcome_unknown'] ) ) {
			self::to_review(
				$id,
				sprintf(
					/* translators: %s: the error. */
					__( 'The send did not finish cleanly (%s), so the post may or may not be live. It was not tried again, so it is never posted twice: check the network, then mark it as posted or schedule it again.', 'flaghoist-outbound' ),
					$message
				)
			);
			return 'review';
		}
		if ( ! empty( $data['review'] ) ) {
			self::to_review( $id, $message );
			return 'review';
		}

		$tries = (int) get_post_meta( $id, Variants::META_RETRIES, true ) + 1;
		update_post_meta( $id, Variants::META_RETRIES, (string) $tries );
		Variants::set_error( $id, $message );
		Log::log(
			'Send failed',
			array(
				'variant'      => $id,
				'message'      => $message,
				'rate_limited' => ! empty( $data['rate_limited'] ),
				'tries'        => $tries,
			)
		);

		if ( $tries >= self::MAX_TRIES ) {
			if ( true !== self::set_status( $id, Variants::FAILED, null, array( Variants::SENDING ) ) ) {
				return 'skipped';
			}
			self::notify(
				$id,
				__( 'A post failed', 'flaghoist-outbound' ),
				sprintf(
					/* translators: 1: number of tries, 2: the last error. */
					__( 'The platform refused it %1$d times; it will not be tried again by itself. Last answer: %2$s', 'flaghoist-outbound' ),
					$tries,
					$message
				)
			);
			return 'failed';
		}

		$at = time() + self::retry_delay( $tries, ! empty( $data['rate_limited'] ), isset( $data['retry_after'] ) ? (int) $data['retry_after'] : null );
		if ( true !== self::set_status( $id, Variants::SCHEDULED, $at, array( Variants::SENDING ) ) ) {
			return 'skipped';
		}
		self::plan( $id, $at );
		return 'retry';
	}

	/**
	 * How long to wait before the next try.
	 *
	 * @param int      $tries        Tries so far (1 after the first failure).
	 * @param bool     $rate_limited Whether the platform limited the rate.
	 * @param int|null $retry_after  The wait the platform asked for, in seconds.
	 * @return int Seconds.
	 */
	public static function retry_delay( int $tries, bool $rate_limited, ?int $retry_after = null ): int {
		$tries = max( 1, $tries );
		if ( $rate_limited ) {
			return null !== $retry_after && $retry_after > 0 ? $retry_after : MINUTE_IN_SECONDS * $tries;
		}
		return (int) min( 30 * ( 2 ** $tries ), HOUR_IN_SECONDS );
	}

	/**
	 * Moves variants claimed STUCK_AFTER ago and still in sending (the process died mid-send) to review: never retried,
	 * the post may be live. The claim stamped `post_modified_gmt`; each move is conditional on both, so a send that
	 * finishes meanwhile is never touched.
	 *
	 * @return int How many.
	 */
	public static function recover_stuck(): int {
		global $wpdb;
		$before = gmdate( 'Y-m-d H:i:s', time() - self::STUCK_AFTER );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the queue's own state, read fresh on every run.
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s AND post_modified_gmt < %s ORDER BY ID ASC LIMIT %d", Log::post_type(), Variants::SENDING, $before, self::BATCH ) );
		$moved = 0;
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( true !== self::set_status( $id, Variants::REVIEW, null, array( Variants::SENDING ), $before ) ) {
				continue;
			}
			self::reviewed( $id, __( 'The send was interrupted before it finished, so the post may or may not be live. It was not tried again, so it is never posted twice: check the network, then mark it as posted or schedule it again.', 'flaghoist-outbound' ) );
			++$moved;
		}
		return $moved;
	}

	/**
	 * Puts a variant this run holds (sending, or ready to post by hand) in review, with the reason on it, and e-mails
	 * it. Does nothing when the variant left those statuses meanwhile (sent, or taken back by a person).
	 *
	 * @param int    $id     Variant id.
	 * @param string $reason Plain text.
	 * @return void
	 */
	public static function to_review( int $id, string $reason ): void {
		if ( true === self::set_status( $id, Variants::REVIEW, null, array( Variants::SENDING, Variants::MANUAL ) ) ) {
			self::reviewed( $id, $reason );
		}
	}

	/**
	 * What follows a move to review: no event left, the reason on the variant, an e-mail, a log line.
	 *
	 * @param int    $id     Variant id.
	 * @param string $reason Plain text.
	 * @return void
	 */
	private static function reviewed( int $id, string $reason ): void {
		wp_clear_scheduled_hook( self::RETRY_HOOK, array( $id ) );
		Variants::set_error( $id, $reason );
		self::notify( $id, __( 'A post needs review', 'flaghoist-outbound' ), $reason );
		Log::log(
			'Needs review',
			array(
				'variant' => $id,
				'reason'  => $reason,
			)
		);
	}

	/**
	 * E-mails the address of the settings about a variant.
	 *
	 * @param int                $id          Variant id.
	 * @param string             $subject     Subject (the site's name is added).
	 * @param string             $message     Plain text.
	 * @param array<int, string> $attachments Files.
	 * @return bool Whether the mail went.
	 */
	public static function notify( int $id, string $subject, string $message, array $attachments = array() ): bool {
		$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$title = wp_specialchars_decode( (string) get_post_field( 'post_title', $id ), ENT_QUOTES );
		$lines = array(
			sprintf(
				/* translators: %s: the post's title. */
				__( 'Post: %s', 'flaghoist-outbound' ),
				$title
			),
			$message,
			sprintf(
				/* translators: %s: web address. */
				__( 'Open it: %s', 'flaghoist-outbound' ),
				Admin::composer_url( Variants::broadcast_of( $id ), $id )
			),
		);
		return wp_mail(
			Settings::notify_email(),
			sprintf(
				/* translators: 1: site name, 2: subject. */
				__( '[%1$s] %2$s', 'flaghoist-outbound' ),
				$site,
				$subject
			),
			implode( "\n\n", $lines ),
			array(),
			$attachments
		);
	}

	/**
	 * Changes a variant's status (and date) without saving its text again, then tells WordPress the status changed. The
	 * UPDATE is conditional on the status read just before (and, given, on the statuses it may leave and the time of the
	 * last change), so it never undoes what another process did meanwhile: a claim, a send, a person's action.
	 *
	 * @param int         $id              Variant id.
	 * @param string      $status          Status.
	 * @param int|null    $time            New date (Unix time), or null to keep it.
	 * @param string[]    $from            Statuses it may leave ([]: any).
	 * @param string|null $modified_before Only when its last change was before this GMT time (`Y-m-d H:i:s`).
	 * @return true|WP_Error 409 when the variant was not in a status it may leave, or changed meanwhile.
	 */
	public static function set_status( int $id, string $status, ?int $time = null, array $from = array(), ?string $modified_before = null ) {
		global $wpdb;
		clean_post_cache( $id );
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return new WP_Error( 'flaghoist_outbound_no_variant', __( 'That variant no longer exists.', 'flaghoist-outbound' ), array( 'status' => 404 ) );
		}
		if ( $from && ! in_array( $post->post_status, $from, true ) ) {
			return self::conflict( $post->post_status );
		}
		$now  = time();
		$sets = array(
			'post_status'       => $status,
			'post_modified'     => wp_date( 'Y-m-d H:i:s', $now ),
			'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', $now ),
		);
		if ( null !== $time ) {
			$sets['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $time );
			$sets['post_date']     = get_date_from_gmt( $sets['post_date_gmt'] );
		}
		$sql    = array();
		$values = array();
		foreach ( $sets as $column => $value ) {
			$sql[]    = "{$column} = %s";
			$values[] = $value;
		}
		$where    = 'ID = %d AND post_status = %s' . ( null !== $modified_before ? ' AND post_modified_gmt < %s' : '' );
		$values[] = $id;
		$values[] = $post->post_status;
		if ( null !== $modified_before ) {
			$values[] = $modified_before;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one conditional UPDATE of fixed column names ("<column> = %s"), every value prepared; the cache is cleaned below.
		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET " . implode( ', ', $sql ) . " WHERE {$where}", $values ) );
		// phpcs:enable
		clean_post_cache( $id );
		if ( false === $done ) {
			return new WP_Error( 'flaghoist_outbound_db', __( 'The variant could not be saved.', 'flaghoist-outbound' ), array( 'status' => 500 ) );
		}
		if ( 0 === $done ) {
			// MySQL counts changed rows only: no change can also mean "already like that" (the same status, the same second).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read fresh, after the UPDATE.
			$current = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $id ) );
			if ( $current !== $post->post_status || $current !== $status || null !== $modified_before ) {
				return self::conflict( $current );
			}
			return true;
		}
		$updated = get_post( $id );
		if ( $updated instanceof \WP_Post && $post->post_status !== $status ) {
			wp_transition_post_status( $status, $post->post_status, $updated );
		}
		return true;
	}

	/**
	 * The error when a variant changed under a status change.
	 *
	 * @param string $status Its status now.
	 * @return WP_Error
	 */
	private static function conflict( string $status ): WP_Error {
		$message = match ( true ) {
			Variants::SENDING === $status                         => __( 'This variant is being sent right now.', 'flaghoist-outbound' ),
			in_array( $status, array( 'publish', 'private' ), true ) => __( 'This variant was sent: it can no longer change here.', 'flaghoist-outbound' ),
			'trash' === $status                                   => __( 'This variant is in the trash.', 'flaghoist-outbound' ),
			default                                               => __( 'This variant changed meanwhile. Reload it and try again.', 'flaghoist-outbound' ),
		};
		return new WP_Error( 'flaghoist_outbound_conflict', $message, array( 'status' => 409 ) );
	}

	/**
	 * Plans a variant's single event (replacing any it had).
	 *
	 * @param int $id   Variant id.
	 * @param int $time Unix time.
	 * @return void
	 */
	private static function plan( int $id, int $time ): void {
		wp_clear_scheduled_hook( self::RETRY_HOOK, array( $id ) );
		wp_schedule_single_event( $time, self::RETRY_HOOK, array( $id ) );
	}

	/**
	 * Scheduled variants that are due, oldest first.
	 *
	 * @return int[]
	 */
	public static function due(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the queue's own state, read fresh on every run (type_status_date index).
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s AND post_date_gmt <= %s ORDER BY post_date_gmt ASC, ID ASC LIMIT %d", Log::post_type(), Variants::SCHEDULED, gmdate( 'Y-m-d H:i:s' ), self::BATCH ) );
		return array_map( 'intval', $ids );
	}

	/**
	 * Seconds one run may spend picking up sends: half of PHP's time limit (at least 10), 120 without a limit.
	 *
	 * @return int
	 */
	private static function time_budget(): int {
		$limit = (int) ini_get( 'max_execution_time' );
		/**
		 * Filters how long one queue run keeps picking up new sends, in seconds (it stops well before PHP's time limit,
		 * so a long queue is finished by the next run instead of dying mid-send).
		 *
		 * @param int $seconds Default: half of max_execution_time (at least 10), or 120 without a limit.
		 */
		return max( 1, (int) apply_filters( 'flaghoist_outbound_queue_time_budget', $limit > 0 ? max( 10, (int) floor( $limit / 2 ) ) : 120 ) );
	}
}
