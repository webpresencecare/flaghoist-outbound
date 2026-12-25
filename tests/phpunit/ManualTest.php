<?php
/**
 * Manual accounts: never sent by a publisher; a reminder within the hour, the ready-to-copy e-mail when due, then
 * "Mark as posted".
 *
 * @package Flaghoist\Outbound
 */

require_once __DIR__ . '/includes/class-sending-testcase.php';

use Flaghoist\Outbound\Log;
use Flaghoist\Outbound\Manual;
use Flaghoist\Outbound\Scheduler;
use Flaghoist\Outbound\Settings;
use Flaghoist\Outbound\Variants;

/**
 * @covers \Flaghoist\Outbound\Manual
 */
class ManualTest extends Sending_TestCase {

	public function test_a_due_manual_post_sends_the_ready_to_copy_mail_once(): void {
		Settings::update_site( array( 'notify' => 'me@example.org' ) );
		$network = $this->network(
			array(
				'network_key'  => 'byhand',
				'label'        => 'By Hand',
				'publisher'    => '',
				'handle_style' => 'simple',
				'url_template' => 'https://byhand.example/{handle}',
			)
		);
		$contact = $this->contact( 'Ada Lovelace', array( array( $network, 'ada' ) ) );
		$picture = $this->picture( 'Yellow flowers' );
		$id      = $this->scheduled(
			$this->manual_account(),
			'Thanks {{contact:' . $contact . '}}',
			array(
				'media_ids'     => array( $picture ),
				'first_comment' => 'The link: https://example.com/',
			)
		);

		$this->assertSame( array( 'manual' => 1 ), Scheduler::process_queue() );
		$this->assertSame( Variants::MANUAL, get_post_status( $id ) );
		$this->assertSame( array(), $this->requests );
		$this->assertCount( 1, $this->mails );
		$mail = $this->mails[0];
		$this->assertSame( 'me@example.org', $mail['to'] );
		$this->assertStringContainsString( 'Ready to post by hand on By Hand', (string) $mail['subject'] );
		$this->assertStringContainsString( 'Thanks @ada', (string) $mail['message'] );
		$this->assertStringContainsString( 'The link: https://example.com/', (string) $mail['message'] );
		$this->assertStringContainsString( 'Yellow flowers', (string) $mail['message'] );
		$this->assertCount( 1, (array) $mail['attachments'] );
		// The text keeps its tokens until it is marked as posted.
		$this->assertStringContainsString( '{{contact:', (string) get_post_field( 'post_content', $id ) );

		$this->assertSame( 'skipped', Scheduler::process_one( $id ) );
		$this->assertCount( 1, $this->mails );
	}

	public function test_a_reminder_goes_once_within_the_hour(): void {
		$id = $this->variant( $this->broadcast( 'Soon' ), $this->manual_account() );
		$this->assertTrue( Scheduler::schedule_variant( $id, gmdate( 'Y-m-d H:i:s', time() + 30 * MINUTE_IN_SECONDS ) ) );
		$later = $this->variant( $this->broadcast( 'Later' ), $this->manual_account() );
		$this->assertTrue( Scheduler::schedule_variant( $later, gmdate( 'Y-m-d H:i:s', time() + 3 * HOUR_IN_SECONDS ) ) );

		$this->assertSame( array(), Scheduler::process_queue() );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'Soon:', (string) $this->mails[0]['subject'] );
		$this->assertSame( '1', get_post_meta( $id, Variants::META_REMINDED, true ) );
		$this->assertSame( Variants::SCHEDULED, get_post_status( $id ) );

		Scheduler::process_queue();
		$this->assertCount( 1, $this->mails );
	}

	public function test_an_automated_account_gets_no_reminder(): void {
		$id = $this->variant( $this->broadcast( 'Soon' ), $this->fedi_account() );
		$this->assertTrue( Scheduler::schedule_variant( $id, gmdate( 'Y-m-d H:i:s', time() + 30 * MINUTE_IN_SECONDS ) ) );
		$this->assertSame( 0, Manual::remind_soon() );
		$this->assertSame( array(), $this->mails );
	}

	public function test_a_manual_post_that_fails_the_check_goes_to_review(): void {
		$network = $this->network(
			array(
				'network_key' => 'byhand',
				'label'       => 'By Hand',
				'publisher'   => '',
			),
			array( 'char_limit' => 5 )
		);
		$account = $this->account(
			array(
				'label'      => 'Short',
				'network_id' => $network,
			)
		);
		$id      = $this->scheduled( $account, 'Far too long for five' );
		$this->assertSame( 'review', Scheduler::process_one( $id ) );
		$this->assertSame( Variants::REVIEW, get_post_status( $id ) );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'needs review', (string) $this->mails[0]['subject'] );
	}

	public function test_mark_posted_makes_it_a_wall_entry(): void {
		$network = $this->network(
			array(
				'network_key'  => 'byhand',
				'label'        => 'By Hand',
				'publisher'    => '',
				'handle_style' => 'simple',
				'url_template' => 'https://byhand.example/{handle}',
			)
		);
		$contact = $this->contact( 'Ada Lovelace', array( array( $network, 'ada' ) ) );
		$id      = $this->scheduled( $this->manual_account(), 'Thanks {{contact:' . $contact . '}}' );
		Scheduler::process_queue();
		$this->assertSame( Variants::MANUAL, get_post_status( $id ) );

		$this->assertTrue( Manual::mark_posted( $id, 'https://byhand.example/posts/9' ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( 'https://byhand.example/posts/9', get_post_meta( $id, Log::meta_key( 'remote_url' ), true ) );
		$this->assertSame( '', get_post_meta( $id, Log::meta_key( 'remote_id' ), true ) );
		$this->assertSame( Log::ORIGIN, get_post_meta( $id, Log::meta_key( 'origin' ), true ) );
		$this->assertStringContainsString( '<a class="mention" href="https://byhand.example/ada">@ada</a>', (string) get_post_field( 'post_content', $id ) );
		$this->assertSame( array( $id ), $this->sent_actions );

		$this->assertWPError( Manual::mark_posted( $id, 'https://byhand.example/posts/10' ) );
	}

	public function test_mark_posted_checks_the_status_and_the_address(): void {
		$id = $this->scheduled( $this->manual_account() );
		$this->assertSame( 'flaghoist_outbound_not_markable', Manual::mark_posted( $id, 'https://byhand.example/posts/1' )->get_error_code(), 'Scheduled: nothing was posted yet.' );
		$this->assertTrue( Scheduler::claim( $id, Variants::MANUAL ) );
		foreach ( array( '', 'javascript:alert(1)', 'my post', 'https://' ) as $url ) {
			$error = Manual::mark_posted( $id, $url );
			$this->assertWPError( $error, $url );
			$this->assertSame( 'flaghoist_outbound_posted_url', $error->get_error_code(), $url );
		}
		$this->assertSame( Variants::MANUAL, get_post_status( $id ) );
		$this->assertTrue( Manual::mark_posted( $id, 'https://byhand.example/posts/2' ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertFalse( wp_next_scheduled( Scheduler::RETRY_HOOK, array( $id ) ) );
	}

	public function test_mark_posted_after_an_unknown_outcome(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
		$this->assertSame( 'review', Scheduler::process_one( $id ) );
		$this->assertTrue( Manual::mark_posted( $id, 'https://social.example/@me/1' ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_mark_posted_refuses_a_variant_being_sent(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->assertTrue( Scheduler::claim( $id, Variants::SENDING ) );
		$this->assertWPError( Manual::mark_posted( $id, 'https://social.example/@me/1' ) );
		$this->assertSame( Variants::SENDING, get_post_status( $id ) );
	}
}
