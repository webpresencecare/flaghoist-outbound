<?php
/**
 * The queue: cron events, scheduling, the atomic claim, retries and back-off, review when the outcome is unknown,
 * interrupted sends.
 *
 * @package Flaghoist\Outbound
 */

require_once __DIR__ . '/includes/class-sending-testcase.php';

use Flaghoist\Outbound\Contacts;
use Flaghoist\Outbound\Scheduler;
use Flaghoist\Outbound\Sender;
use Flaghoist\Outbound\Variants;

/**
 * @covers \Flaghoist\Outbound\Scheduler
 */
class SchedulerTest extends Sending_TestCase {

	public function test_schedule_adds_the_recurring_event_on_five_minutes(): void {
		Scheduler::unschedule();
		$this->assertFalse( wp_next_scheduled( Scheduler::HOOK ) );
		Scheduler::schedule();
		$this->assertNotFalse( wp_next_scheduled( Scheduler::HOOK ) );
		$this->assertSame( Scheduler::INTERVAL, wp_get_schedule( Scheduler::HOOK ) );
		$this->assertSame( 300, wp_get_schedules()[ Scheduler::INTERVAL ]['interval'] );
		Scheduler::schedule();
		$this->assertCount( 1, array_filter( _get_cron_array(), static fn( $hooks ): bool => isset( $hooks[ Scheduler::HOOK ] ) ) );
	}

	public function test_unschedule_removes_the_queue_and_single_events(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->assertNotFalse( wp_next_scheduled( Scheduler::RETRY_HOOK, array( $id ) ) );
		Scheduler::unschedule();
		$this->assertFalse( wp_next_scheduled( Scheduler::HOOK ) );
		$this->assertFalse( wp_next_scheduled( Scheduler::RETRY_HOOK, array( $id ) ) );
		Scheduler::schedule();
	}

	public function test_schedule_variant_at_a_time_sets_the_date_and_a_single_event(): void {
		$id   = $this->variant( $this->broadcast(), $this->fedi_account() );
		$time = time() + DAY_IN_SECONDS;
		$gmt  = gmdate( 'Y-m-d H:i:s', $time );
		$this->assertTrue( Scheduler::schedule_variant( $id, $gmt ) );
		$this->assertSame( Variants::SCHEDULED, get_post_status( $id ) );
		$this->assertSame( $gmt, get_post_field( 'post_date_gmt', $id ) );
		$this->assertSame( get_date_from_gmt( $gmt ), get_post_field( 'post_date', $id ) );
		$this->assertSame( $time, wp_next_scheduled( Scheduler::RETRY_HOOK, array( $id ) ) );
	}

	public function test_schedule_variant_accepts_iso_dates_and_refuses_nonsense(): void {
		$id = $this->variant( $this->broadcast(), $this->fedi_account() );
		$this->assertTrue( Scheduler::schedule_variant( $id, '2099-01-02T03:04:05Z' ) );
		$this->assertSame( '2099-01-02 03:04:05', get_post_field( 'post_date_gmt', $id ) );
		$error = Scheduler::schedule_variant( $id, 'next blue moon' );
		$this->assertWPError( $error );
		$this->assertSame( 'flaghoist_outbound_bad_date', $error->get_error_code() );
	}

	public function test_schedule_variant_now_plans_a_run_now(): void {
		$id = $this->variant( $this->broadcast(), $this->fedi_account() );
		$this->assertTrue( Scheduler::schedule_variant( $id, null ) );
		$next = wp_next_scheduled( Scheduler::RETRY_HOOK, array( $id ) );
		$this->assertNotFalse( $next );
		$this->assertLessThanOrEqual( time(), $next );
		$this->assertLessThanOrEqual( gmdate( 'Y-m-d H:i:s' ), get_post_field( 'post_date_gmt', $id ) );
	}

	public function test_schedule_variant_refuses_a_retired_account(): void {
		$account = $this->fedi_account();
		$id      = $this->variant( $this->broadcast(), $account );
		$this->assertTrue( \Flaghoist\Log\Accounts::set_retired( $account, true ) );
		$error = Scheduler::schedule_variant( $id, null );
		$this->assertWPError( $error );
		$this->assertSame( 'flaghoist_outbound_retired', $error->get_error_code() );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	public function test_schedule_variant_refuses_a_sent_variant(): void {
		$id = $this->variant( $this->broadcast(), $this->fedi_account() );
		$this->assertTrue( Sender::finalize( $id, array( 'remote_url' => 'https://social.example/@me/1' ) ) );
		$error = Scheduler::schedule_variant( $id, null );
		$this->assertWPError( $error );
		$this->assertSame( 'flaghoist_outbound_sent', $error->get_error_code() );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_to_draft_takes_it_out_of_the_queue(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->assertTrue( Scheduler::to_draft( $id ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertFalse( wp_next_scheduled( Scheduler::RETRY_HOOK, array( $id ) ) );
		$this->assertSame( 'skipped', Scheduler::process_one( $id ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_to_draft_refuses_a_variant_being_sent(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->assertTrue( Scheduler::claim( $id, Variants::SENDING ) );
		$this->assertWPError( Scheduler::to_draft( $id ) );
		$this->assertSame( Variants::SENDING, get_post_status( $id ) );
	}

	public function test_retry_puts_review_and_failed_back_in_the_queue_with_a_fresh_count(): void {
		$id = $this->variant( $this->broadcast(), $this->fedi_account() );
		$this->assertWPError( Scheduler::retry( $id ) ); // A draft is not stopped.
		foreach ( array( Variants::REVIEW, Variants::FAILED ) as $status ) {
			$this->assertTrue( Scheduler::set_status( $id, $status ) );
			update_post_meta( $id, Variants::META_RETRIES, '4' );
			$this->assertTrue( Scheduler::retry( $id ) );
			$this->assertSame( Variants::SCHEDULED, get_post_status( $id ) );
			$this->assertSame( '', get_post_meta( $id, Variants::META_RETRIES, true ) );
		}
	}

	public function test_claim_is_atomic_two_runs_send_once(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->route(
			'POST',
			'https://social.example/api/v1/statuses',
			function () use ( $id ) {
				// A second run starting while the first is sending: it must not claim the variant.
				$this->assertSame( 'skipped', Scheduler::process_one( $id ) );
				return $this->status_answer();
			}
		);
		$this->assertSame( 'sent', Scheduler::process_one( $id ) );
		$this->assertSame( 'skipped', Scheduler::process_one( $id ) );
		$this->assertCount( 1, $this->requests_to( 'POST', 'https://social.example/api/v1/statuses' ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( array( $id ), $this->sent_actions );
	}

	public function test_a_variant_not_due_is_not_claimed(): void {
		$id = $this->variant( $this->broadcast(), $this->fedi_account() );
		$this->assertTrue( Scheduler::schedule_variant( $id, gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ) );
		$this->assertFalse( Scheduler::claim( $id, Variants::SENDING ) );
		$this->assertSame( 'skipped', Scheduler::process_one( $id ) );
		$this->assertSame( Variants::SCHEDULED, get_post_status( $id ) );
		$this->assertSame( array(), Scheduler::process_queue() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_process_queue_sends_what_is_due(): void {
		$account = $this->fedi_account();
		$due     = $this->scheduled( $account, 'First' );
		$later   = $this->variant( $this->broadcast( 'Later' ), $account );
		Scheduler::schedule_variant( $later, gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->status_answer() );
		$this->assertSame( array( 'sent' => 1 ), Scheduler::process_queue() );
		$this->assertSame( 'publish', get_post_status( $due ) );
		$this->assertSame( Variants::SCHEDULED, get_post_status( $later ) );
	}

	public function test_retry_delay_backs_off_and_follows_retry_after(): void {
		$this->assertSame( 60, Scheduler::retry_delay( 1, false ) );
		$this->assertSame( 120, Scheduler::retry_delay( 2, false ) );
		$this->assertSame( 240, Scheduler::retry_delay( 3, false ) );
		$this->assertSame( HOUR_IN_SECONDS, Scheduler::retry_delay( 7, false ) );
		$this->assertSame( 90, Scheduler::retry_delay( 1, true, 90 ) );
		$this->assertSame( 180, Scheduler::retry_delay( 3, true, null ) );
	}

	public function test_a_refusal_is_retried_later_with_back_off(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->answer( 500, array( 'error' => 'Internal error' ) ) );
		$before = time();
		$this->assertSame( 'retry', Scheduler::process_one( $id ) );
		$this->assertSame( Variants::SCHEDULED, get_post_status( $id ) );
		$this->assertSame( '1', get_post_meta( $id, Variants::META_RETRIES, true ) );
		$this->assertStringContainsString( 'HTTP 500', (string) get_post_meta( $id, Variants::META_LAST_ERROR, true ) );
		$at = (int) strtotime( get_post_field( 'post_date_gmt', $id ) . ' UTC' );
		$this->assertGreaterThanOrEqual( $before + 60, $at );
		$this->assertLessThanOrEqual( time() + 60, $at );
		$this->assertSame( $at, wp_next_scheduled( Scheduler::RETRY_HOOK, array( $id ) ) );
		$this->assertSame( array(), $this->mails );
		// Not due yet: the next run leaves it alone.
		$this->assertSame( 'skipped', Scheduler::process_one( $id ) );
	}

	public function test_a_rate_limit_waits_as_long_as_the_platform_asks(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->answer( 429, array( 'error' => 'Too many requests' ), array( 'retry-after' => '900' ) ) );
		$before = time();
		$this->assertSame( 'retry', Scheduler::process_one( $id ) );
		$at = (int) strtotime( get_post_field( 'post_date_gmt', $id ) . ' UTC' );
		$this->assertGreaterThanOrEqual( $before + 900, $at );
		$this->assertLessThanOrEqual( time() + 900, $at );
	}

	public function test_the_fifth_refusal_fails_it_and_says_so(): void {
		$id = $this->scheduled( $this->fedi_account() );
		update_post_meta( $id, Variants::META_RETRIES, '4' );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->answer( 500, array( 'error' => 'Internal error' ) ) );
		$this->assertSame( 'failed', Scheduler::process_one( $id ) );
		$this->assertSame( Variants::FAILED, get_post_status( $id ) );
		$this->assertFalse( wp_next_scheduled( Scheduler::RETRY_HOOK, array( $id ) ) );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'failed', (string) $this->mails[0]['subject'] );
	}

	public function test_a_refusal_no_retry_can_change_goes_to_review_at_once(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->answer( 422, array( 'error' => 'Validation failed' ) ) );
		$this->assertSame( 'review', Scheduler::process_one( $id ) );
		$this->assertSame( Variants::REVIEW, get_post_status( $id ) );
		$this->assertSame( '', get_post_meta( $id, Variants::META_RETRIES, true ), 'Not retried five times.' );
		$this->assertFalse( wp_next_scheduled( Scheduler::RETRY_HOOK, array( $id ) ) );
	}

	public function test_a_connection_reset_after_the_create_request_goes_to_review(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', new WP_Error( 'http_request_failed', 'cURL error 56: Recv failure: Connection reset by peer' ) );
		$this->assertSame( 'review', Scheduler::process_one( $id ), 'The platform may have saved the post before the reset.' );
		$this->assertSame( '', get_post_meta( $id, Variants::META_RETRIES, true ) );
	}

	public function test_a_picture_missing_from_the_media_library_goes_to_review(): void {
		$picture = $this->picture();
		$id      = $this->scheduled( $this->fedi_account(), 'With a picture', array( 'media_ids' => array( $picture ) ) );
		wp_delete_file( (string) get_attached_file( $picture ) );
		$this->assertSame( 'review', Scheduler::process_one( $id ) );
		$this->assertStringContainsString( 'missing from the media library', (string) get_post_meta( $id, Variants::META_LAST_ERROR, true ) );
		$this->assertSame( array(), $this->requests_to( 'POST', 'https://social.example/api/v1/statuses' ) );
	}

	public function test_a_timeout_on_the_final_request_goes_to_review_never_retried(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 30001 milliseconds' ) );
		$this->assertSame( 'review', Scheduler::process_one( $id ) );
		$this->assertSame( Variants::REVIEW, get_post_status( $id ) );
		$this->assertSame( '', get_post_meta( $id, Variants::META_RETRIES, true ) );
		$this->assertFalse( wp_next_scheduled( Scheduler::RETRY_HOOK, array( $id ) ) );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'may or may not be live', (string) $this->mails[0]['message'] );
		$this->assertSame( array(), $this->sent_actions );
	}

	public function test_an_accepted_post_without_its_address_goes_to_review(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->answer( 200, array( 'ok' => true ) ) );
		$this->assertSame( 'review', Scheduler::process_one( $id ) );
		$this->assertSame( Variants::REVIEW, get_post_status( $id ) );
	}

	public function test_a_variant_stuck_in_sending_goes_to_review(): void {
		$account = $this->fedi_account();
		$stuck   = $this->scheduled( $account, 'Stuck' );
		$fresh   = $this->scheduled( $account, 'Fresh' );
		$this->assertTrue( Scheduler::claim( $stuck, Variants::SENDING ) );
		$this->assertTrue( Scheduler::claim( $fresh, Variants::SENDING ) );
		$this->assertSame( 0, Scheduler::recover_stuck(), 'The claim stamps its time in the same UPDATE: never taken for stuck.' );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() - 16 * MINUTE_IN_SECONDS ) ), array( 'ID' => $stuck ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a claim made 16 minutes ago.
		clean_post_cache( $stuck );
		$this->assertSame( 1, Scheduler::recover_stuck() );
		$this->assertSame( Variants::REVIEW, get_post_status( $stuck ) );
		$this->assertSame( Variants::SENDING, get_post_status( $fresh ) );
		$this->assertStringContainsString( 'interrupted', (string) get_post_meta( $stuck, Variants::META_LAST_ERROR, true ) );
	}

	public function test_a_lost_handle_stops_it_for_review_before_any_request(): void {
		$network = $this->network();
		$contact = $this->contact( 'Ada Lovelace', array( array( $network, 'ada@social.example' ) ) );
		$id      = $this->scheduled( $this->fedi_account(), 'Thanks {{contact:' . $contact . '}}!' );
		Contacts::save_handles( $contact, array() );
		$this->assertSame( 'review', Scheduler::process_one( $id ) );
		$this->assertSame( Variants::REVIEW, get_post_status( $id ) );
		$this->assertSame( array(), $this->requests );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'Ada Lovelace', (string) $this->mails[0]['message'] );
	}

	public function test_text_over_the_limit_stops_it_for_review(): void {
		$id = $this->scheduled( $this->fedi_account( array( 'char_limit' => 10 ) ), 'This text is far too long' );
		$this->assertSame( 'review', Scheduler::process_one( $id ) );
		$this->assertStringContainsString( '10', (string) get_post_meta( $id, Variants::META_LAST_ERROR, true ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_a_post_without_a_publisher_goes_to_review(): void {
		$network = $this->network(
			array(
				'network_key' => 'nopub',
				'label'       => 'No Publisher',
				'publisher'   => '',
			)
		);
		$account = $this->account(
			array(
				'label'      => 'Nopub',
				'network_id' => $network,
			),
			array( 'connection' => 'automated' )
		);
		$id      = $this->scheduled( $account );
		$this->assertSame( 'review', Scheduler::process_one( $id ) );
		$this->assertSame( array(), $this->requests );
	}
}
