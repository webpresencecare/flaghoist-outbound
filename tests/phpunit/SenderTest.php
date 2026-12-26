<?php
/**
 * Sending one variant: what the platform gets, and the timeline entry it becomes (final HTML with linked handles,
 * escaped text, platform address and ids, duplicate index, hashtags), the first comment, the sent action.
 *
 * @package Flaghoist\Outbound
 */

require_once __DIR__ . '/includes/class-sending-testcase.php';

use Flaghoist\Log\Taxonomies;
use Flaghoist\Outbound\Broadcasts;
use Flaghoist\Outbound\Contacts;
use Flaghoist\Outbound\Mentions;
use Flaghoist\Outbound\Log;
use Flaghoist\Outbound\Scheduler;
use Flaghoist\Outbound\Sender;
use Flaghoist\Outbound\Variants;

/**
 * @covers \Flaghoist\Outbound\Sender
 */
class SenderTest extends Sending_TestCase {

	public function test_sending_makes_a_wall_entry_with_linked_handles_and_escaped_text(): void {
		$network = $this->network();
		$contact = $this->contact( 'Ada Lovelace', array( array( $network, 'ada@social.example' ) ) );
		$id      = $this->scheduled( $this->fedi_account(), "Thanks {{contact:{$contact}}} & you <3\n\nMore at https://example.com/page #Sailing" );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->status_answer( '109' ) );

		$this->assertSame( 'sent', Scheduler::process_one( $id ) );

		$requests = $this->requests_to( 'POST', 'https://social.example/api/v1/statuses' );
		$this->assertCount( 1, $requests );
		$body = $requests[0]['args']['body'];
		$this->assertSame( "Thanks @ada@social.example & you <3\n\nMore at https://example.com/page #Sailing", $body['status'] );
		$this->assertSame( 'Bearer secret-token', $requests[0]['args']['headers']['Authorization'] );
		$this->assertSame( Sender::key( $id ), $requests[0]['args']['headers']['Idempotency-Key'] );
		$this->assertSame( 0, $requests[0]['args']['redirection'] );
		// Only the plugin's name and version: never the site's address (a private Outbound site stays out of logs).
		$this->assertSame( 'Flaghoist Outbound/' . FLAGHOIST_OUTBOUND_VERSION, $requests[0]['args']['user-agent'] );
		$this->assertStringNotContainsString( (string) wp_parse_url( home_url(), PHP_URL_HOST ), $requests[0]['args']['user-agent'] );

		$post = get_post( $id );
		$this->assertSame( 'publish', $post->post_status );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $post->post_content );
		$this->assertStringContainsString( '<a class="mention" href="https://social.example/@ada">@ada@social.example</a>', $post->post_content );
		$this->assertStringContainsString( '&amp; you &lt;3', $post->post_content );
		$this->assertStringContainsString( 'href="https://example.com/page"', $post->post_content );
		$this->assertStringNotContainsString( 'mailto:', $post->post_content );
		$this->assertStringNotContainsString( '{{contact:', $post->post_content );
		$this->assertNotSame( '', $post->post_title );

		$this->assertSame( 'https://social.example/@me/109', get_post_meta( $id, Log::meta_key( 'remote_url' ), true ) );
		$this->assertSame( 'https://social.example/users/me/statuses/109', get_post_meta( $id, Log::meta_key( 'remote_id' ), true ) );
		$this->assertSame( '109', get_post_meta( $id, Log::meta_key( 'remote_local_id' ), true ) );
		$this->assertSame( Log::ORIGIN, get_post_meta( $id, Log::meta_key( 'origin' ), true ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) get_post_meta( $id, Log::meta_key( 'sent_at' ), true ) );
		$this->assertSame( '', get_post_meta( $id, Variants::META_LAST_ERROR, true ) );
		$this->assertFalse( metadata_exists( 'post', $id, Mentions::HANDLED_META ), 'Mention records go once sent: merges read only unsent ones.' );
		$this->assertFalse( metadata_exists( 'post', $id, Mentions::CHOICES_META ) );
		$this->assertSame( array( $id ), $this->sent_actions );
	}

	public function test_the_platform_id_goes_in_the_duplicate_index(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->status_answer( '555' ) );
		$this->assertSame( 'sent', Scheduler::process_one( $id ) );
		$network = Log::network_by_key( 'fedi' );
		$this->assertIsArray( $network );
		$this->assertSame( $id, Log::find_remote( (string) $network['network_key'], 'https://social.example/users/me/statuses/555' ) );
	}

	public function test_hashtags_of_the_final_text_become_terms(): void {
		$id = $this->scheduled( $this->fedi_account(), 'Out now #Sailing #Flaghoist' );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->status_answer() );
		$this->assertSame( 'sent', Scheduler::process_one( $id ) );
		$names = wp_get_object_terms( $id, Log::taxonomy( 'hashtag' ), array( 'fields' => 'names' ) );
		$this->assertIsArray( $names );
		$this->assertEqualsCanonicalizing( array( 'Sailing', 'Flaghoist' ), $names );
	}

	public function test_final_html_links_only_whole_handles_and_escapes_everything(): void {
		$html = Sender::final_html(
			"<script>alert(1)</script> @bob and @bobby, (@bob) mail bob@bob.example\n\nSee https://site.example/@bob",
			array(
				array(
					'handle'      => 'bob',
					'profile_url' => 'https://bsky.app/profile/bob',
				),
			)
		);
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		$this->assertSame( 2, substr_count( $html, '<a class="mention" href="https://bsky.app/profile/bob">@bob</a>' ) );
		$this->assertStringContainsString( '@bobby', $html );
		$this->assertStringNotContainsString( "\u{1}", $html );
		$this->assertSame( 2, substr_count( $html, '<!-- wp:paragraph -->' ) );
	}

	public function test_final_html_leaves_a_handle_without_profile_as_text(): void {
		$html = Sender::final_html(
			'Hi @nobody',
			array(
				array(
					'handle'      => 'nobody',
					'profile_url' => '',
				),
			)
		);
		$this->assertStringNotContainsString( '<a ', $html );
		$this->assertStringContainsString( 'Hi @nobody', $html );
	}

	public function test_stored_entities_go_out_as_plain_text(): void {
		$id = $this->scheduled( $this->fedi_account(), 'Tom' );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => 'Tom &amp; Jerry &lt;3' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- stored text as an older save left it.
		clean_post_cache( $id );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->status_answer() );
		$this->assertSame( 'sent', Scheduler::process_one( $id ) );
		$this->assertSame( 'Tom & Jerry <3', $this->requests_to( 'POST', 'https://social.example/api/v1/statuses' )[0]['args']['body']['status'] );
	}

	public function test_the_broadcast_language_goes_along(): void {
		$account = $this->fedi_account();
		$id      = $this->variant( $this->broadcast( 'Bonjour', array( 'language' => 'fr' ) ), $account );
		$this->assertTrue( Scheduler::schedule_variant( $id, null ) );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->status_answer() );
		$this->assertSame( 'sent', Scheduler::process_one( $id ) );
		$this->assertSame( 'fr', $this->requests_to( 'POST', 'https://social.example/api/v1/statuses' )[0]['args']['body']['language'] );
	}

	public function test_a_language_changed_after_the_variant_was_made_reaches_the_wall(): void {
		$broadcast = $this->broadcast( 'Bonjour', array( 'language' => 'en' ) );
		$id        = $this->variant( $broadcast, $this->fedi_account() );
		$this->assertSame( 'en', Taxonomies::get_language( $id ) );
		Broadcasts::update( $broadcast, array( 'language' => 'fr' ) );
		$this->assertTrue( Scheduler::schedule_variant( $id, null ) );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->status_answer() );
		$this->assertSame( 'sent', Scheduler::process_one( $id ) );
		$this->assertSame( 'fr', Taxonomies::get_language( $id ), 'The wall says what the platform got.' );
	}

	public function test_pictures_are_uploaded_with_their_alt_text_first(): void {
		$picture = $this->picture( 'Yellow flowers' );
		$id      = $this->scheduled( $this->fedi_account(), 'Spring', array( 'media_ids' => array( $picture ) ) );
		$this->route( 'POST', 'https://social.example/api/v1/media', $this->answer( 200, array( 'id' => 'm1' ) ) );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->status_answer() );
		$this->assertSame( 'sent', Scheduler::process_one( $id ) );
		$uploads = $this->requests_to( 'POST', 'https://social.example/api/v1/media' );
		$this->assertCount( 1, $uploads );
		$this->assertStringContainsString( 'multipart/form-data; boundary=', $uploads[0]['args']['headers']['Content-Type'] );
		$this->assertStringContainsString( "name=\"description\"\r\n\r\nYellow flowers", $uploads[0]['args']['body'] );
		$this->assertSame( array( 'm1' ), $this->requests_to( 'POST', 'https://social.example/api/v1/statuses' )[0]['args']['body']['media_ids'] );
	}

	public function test_the_first_comment_is_posted_as_a_reply_and_recorded(): void {
		$network = $this->network();
		$contact = $this->contact( 'Grace Hopper', array( array( $network, 'grace@social.example' ) ) );
		$id      = $this->scheduled( $this->fedi_account(), 'Main post', array( 'first_comment' => 'Thanks {{contact:' . $contact . '}}' ) );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->status_answer( '109' ), 1 );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->status_answer( '110' ), 1 );
		$this->assertSame( 'sent', Scheduler::process_one( $id ) );
		$posts = $this->requests_to( 'POST', 'https://social.example/api/v1/statuses' );
		$this->assertCount( 2, $posts );
		$this->assertSame( '109', $posts[1]['args']['body']['in_reply_to_id'] );
		$this->assertSame( 'Thanks @grace@social.example', $posts[1]['args']['body']['status'] );
		$this->assertSame( 'https://social.example/@me/110', get_post_meta( $id, Variants::META_FIRST_COMMENT_URL, true ) );
		$this->assertSame( 'https://social.example/users/me/statuses/110', get_post_meta( $id, Variants::META_FIRST_COMMENT_ID, true ) );
		$this->assertNotSame( '', get_post_meta( $id, Variants::META_FIRST_COMMENT_SENT_AT, true ) );
		$this->assertSame( 'Thanks @grace@social.example', Variants::first_comment( $id ) );
	}

	public function test_a_lost_handle_in_the_first_comment_skips_the_comment_not_the_post(): void {
		$network = $this->network();
		$contact = $this->contact( 'Grace Hopper', array( array( $network, 'grace@social.example' ) ) );
		$id      = $this->scheduled( $this->fedi_account(), 'Main post', array( 'first_comment' => 'Thanks {{contact:' . $contact . '}}' ) );
		Contacts::save_handles( $contact, array() );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->status_answer( '109' ) );
		$this->assertSame( 'sent', Scheduler::process_one( $id ) );
		$this->assertCount( 1, $this->requests_to( 'POST', 'https://social.example/api/v1/statuses' ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( '', get_post_meta( $id, Variants::META_FIRST_COMMENT_URL, true ) );
	}

	public function test_a_failed_first_comment_is_reported_and_the_post_stays_sent(): void {
		$id = $this->scheduled( $this->fedi_account(), 'Main post', array( 'first_comment' => 'Link in the comment' ) );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->status_answer( '109' ), 1 );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->answer( 500, 'Oops' ), 1 );
		$this->assertSame( 'sent', Scheduler::process_one( $id ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'first comment', (string) $this->mails[0]['message'] );
		$this->assertSame( array( $id ), $this->sent_actions );
	}

	public function test_finalize_refuses_a_sent_variant(): void {
		$id = $this->variant( $this->broadcast(), $this->fedi_account() );
		$this->assertTrue( Sender::finalize( $id, array( 'remote_url' => 'https://social.example/@me/1' ) ) );
		$this->assertWPError( Sender::finalize( $id, array( 'remote_url' => 'https://social.example/@me/2' ) ) );
		$this->assertSame( 'https://social.example/@me/1', get_post_meta( $id, Log::meta_key( 'remote_url' ), true ) );
	}

	public function test_a_picture_only_post_still_gets_a_title(): void {
		global $wpdb;
		$id = $this->variant( $this->broadcast( 'Soon only pictures' ), $this->fedi_account() );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a variant of pictures only.
			$wpdb->posts,
			array(
				'post_content' => '',
				'post_title'   => '',
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		$this->assertTrue( Sender::finalize( $id, array( 'remote_url' => 'https://social.example/@me/1' ) ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertNotSame( '', get_post_field( 'post_title', $id ) );
	}
}
