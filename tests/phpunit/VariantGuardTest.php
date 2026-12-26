<?php
/**
 * A variant not sent yet needs both the timeline's right and Outbound's capability: an Editor (who may edit every
 * timeline entry) cannot read, change, publish or delete it without Outbound's capability, through WordPress's rights,
 * core's REST routes or the list screen; someone given Outbound's capability whose role may not edit that entry cannot
 * either; with both it works; a sent variant is a timeline entry like any other; the queue, which runs without a user,
 * still sends.
 *
 * @package Flaghoist\Outbound
 */

require_once __DIR__ . '/includes/class-sending-testcase.php';

use Flaghoist\Log\Post_Type;
use Flaghoist\Outbound\Access;
use Flaghoist\Outbound\Scheduler;
use Flaghoist\Outbound\Sender;
use Flaghoist\Outbound\Variant_Guard;
use Flaghoist\Outbound\Variants;

/**
 * @covers \Flaghoist\Outbound\Variant_Guard
 */
class VariantGuardTest extends Sending_TestCase {

	public function set_up(): void {
		parent::set_up();
		// A fresh server, so core's routes are registered for this test.
		$GLOBALS['wp_rest_server'] = null;
	}

	/**
	 * A variant with a status (set as the plugin does, without asking for rights).
	 *
	 * @param string $status Status.
	 * @return int
	 */
	private function variant_in( string $status ): int {
		$id = $this->variant( $this->broadcast( 'Not out yet' ), $this->account( array( 'label' => 'Account ' . wp_generate_password( 6, false ) ) ) );
		if ( 'draft' !== $status ) {
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => $status,
				)
			);
		}
		$this->assertSame( $status, get_post_status( $id ) );
		return $id;
	}

	/**
	 * A request to core's route of the timeline's post type.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path after the collection ('' for the collection).
	 * @param array<string, mixed> $params Parameters.
	 * @return WP_REST_Response
	 */
	private function core( string $method, string $path = '', array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/wp/v2/' . Post_Type::NAME . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}
		return rest_do_request( $request );
	}

	/**
	 * Ids in a collection answer.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return int[]
	 */
	private function ids( WP_REST_Response $response ): array {
		$this->assertSame( 200, $response->get_status() );
		return array_map( static fn( array $item ): int => (int) $item['id'], $response->get_data() );
	}

	/**
	 * Every status a variant has before it is sent.
	 *
	 * @return array<string, array{string}>
	 */
	public static function unsent_statuses(): array {
		$sets = array();
		foreach ( Variants::UNSENT as $status ) {
			$sets[ $status ] = array( $status );
		}
		return $sets;
	}

	/**
	 * @dataProvider unsent_statuses
	 */
	public function test_an_editor_has_no_rights_on_an_unsent_variant( string $status ): void {
		$id = $this->variant_in( $status );
		$this->user( 'editor' );

		$this->assertTrue( current_user_can( 'edit_others_posts' ), 'An Editor may edit the wall’s entries.' );
		foreach ( array( 'read_post', 'edit_post', 'delete_post', 'publish_post' ) as $right ) {
			$this->assertFalse( current_user_can( $right, $id ), $right );
		}
		$this->assertFalse( current_user_can( 'edit_post_meta', $id, Variants::META_FIRST_COMMENT ), 'Its fields follow.' );
		$this->assertFalse( current_user_can( 'edit_post', get_post( $id ) ), 'Asked with the post instead of its id.' );
	}

	/**
	 * @dataProvider unsent_statuses
	 */
	public function test_someone_who_may_use_outbound_keeps_every_right( string $status ): void {
		$id = $this->variant_in( $status );
		$this->user( 'administrator' );

		foreach ( array( 'read_post', 'edit_post', 'delete_post', 'publish_post' ) as $right ) {
			$this->assertTrue( current_user_can( $right, $id ), $right );
		}
	}

	public function test_the_capability_asked_for_is_outbounds_own(): void {
		$id     = $this->variant_in( Variants::SCHEDULED );
		$editor = $this->user( 'editor' );
		$admin  = $this->user( 'administrator', false );
		$other  = static fn(): string => 'edit_others_posts';
		add_filter( 'flaghoist_outbound_capability', $other );

		$this->assertTrue( current_user_can( 'edit_post', $id ), 'The site owner gave Outbound to Editors.' );
		$this->assertTrue( user_can( $admin, 'edit_post', $id ) );
		remove_filter( 'flaghoist_outbound_capability', $other );
		$this->assertFalse( user_can( $editor, 'edit_post', $id ) );
	}

	/**
	 * @dataProvider unsent_statuses
	 */
	public function test_outbounds_capability_alone_gives_no_right_on_an_unsent_variant( string $status ): void {
		$id = $this->variant_in( $status );
		$this->outbound_user( 'subscriber' );

		$this->assertTrue( Access::can_use(), 'The site owner gave this person Outbound.' );
		$this->assertFalse( current_user_can( 'edit_posts' ), 'A Subscriber may not edit the wall’s entries.' );
		foreach ( array( 'read_post', 'edit_post', 'delete_post', 'publish_post' ) as $right ) {
			$this->assertFalse( current_user_can( $right, $id ), $right );
		}
		$this->assertFalse( current_user_can( 'edit_post_meta', $id, Variants::META_FIRST_COMMENT ), 'Its fields follow.' );
	}

	/**
	 * @dataProvider unsent_statuses
	 */
	public function test_the_walls_right_and_outbounds_capability_together_give_every_right( string $status ): void {
		$id = $this->variant_in( $status );
		$this->outbound_user( 'editor' );

		foreach ( array( 'read_post', 'edit_post', 'delete_post', 'publish_post' ) as $right ) {
			$this->assertTrue( current_user_can( $right, $id ), $right );
		}
	}

	public function test_an_author_with_outbound_has_an_authors_rights_on_unsent_variants(): void {
		$others = $this->variant_in( 'draft' );
		$author = $this->outbound_user( 'author' );
		$own    = $this->variant_in( 'draft' );
		$this->assertSame( $author, (int) get_post_field( 'post_author', $own ) );

		foreach ( array( 'read_post', 'edit_post', 'delete_post', 'publish_post' ) as $right ) {
			$this->assertTrue( current_user_can( $right, $own ), $right . ' on their own' );
		}
		foreach ( array( 'read_post', 'edit_post', 'delete_post' ) as $right ) {
			$this->assertFalse( current_user_can( $right, $others ), $right . ' on someone else’s' );
		}
	}

	/**
	 * Every status past draft.
	 *
	 * @return array<string, array{string}>
	 */
	public static function statuses_past_draft(): array {
		$sets = self::unsent_statuses();
		unset( $sets['draft'] );
		return $sets;
	}

	/**
	 * @dataProvider statuses_past_draft
	 */
	public function test_past_draft_a_contributor_can_no_longer_change_or_delete_their_post( string $status ): void {
		$contributor = $this->outbound_user( 'contributor' );
		$draft       = $this->variant_in( 'draft' );
		$approved    = $this->variant_in( $status );
		$this->assertSame( $contributor, (int) get_post_field( 'post_author', $approved ) );

		foreach ( array( 'read_post', 'edit_post', 'delete_post' ) as $right ) {
			$this->assertTrue( current_user_can( $right, $draft ), $right . ' on their draft' );
		}
		$this->assertTrue( current_user_can( 'read_post', $approved ), 'They still read it.' );
		$this->assertFalse( current_user_can( 'edit_post', $approved ), 'Someone with the right to publish sent it on its way.' );
		$this->assertFalse( current_user_can( 'delete_post', $approved ) );
		$this->assertFalse( current_user_can( 'edit_post_meta', $approved, Variants::META_FIRST_COMMENT ), 'Its fields follow.' );

		$this->outbound_user( 'author' );
		$own = $this->variant_in( $status );
		$this->assertTrue( current_user_can( 'edit_post', $own ), 'An Author may publish: their own stays theirs.' );
		$this->assertTrue( current_user_can( 'delete_post', $own ) );
	}

	public function test_core_rest_refuses_a_contributor_on_their_scheduled_post(): void {
		$this->outbound_user( 'contributor' );
		$id = $this->variant_in( Variants::SCHEDULED );

		$this->assertSame( 403, $this->core( 'POST', '/' . $id, array( 'content' => 'Rewritten after it was approved' ) )->get_status() );
		$this->assertSame( 403, $this->core( 'DELETE', '/' . $id )->get_status() );
		$this->assertSame( Variants::SCHEDULED, get_post_status( $id ) );
		$this->assertSame( 'Not out yet', Variants::text( $id ) );

		wp_trash_post( $id );
		$this->assertFalse( current_user_can( 'delete_post', $id ), 'In the trash it is still the approved post.' );
	}

	public function test_core_rest_refuses_outbounds_capability_without_the_walls_right(): void {
		$id = $this->variant_in( Variants::SCHEDULED );
		$this->outbound_user( 'subscriber' );

		$this->assertSame( 403, $this->core( 'GET', '/' . $id, array( 'context' => 'edit' ) )->get_status() );
		$this->assertSame( 403, $this->core( 'GET', '/' . $id )->get_status() );
		$this->assertSame( 403, $this->core( 'POST', '/' . $id, array( 'content' => 'Rewritten before it goes out' ) )->get_status() );
		$this->assertSame( 403, $this->core( 'POST', '/' . $id, array( 'status' => 'publish' ) )->get_status() );
		$this->assertSame( 403, $this->core( 'DELETE', '/' . $id )->get_status() );

		$post = get_post( $id );
		$this->assertSame( Variants::SCHEDULED, $post->post_status );
		$this->assertSame( 'Not out yet', Variants::text( $id ) );

		$this->outbound_user( 'editor' );
		$this->assertSame( 200, $this->core( 'GET', '/' . $id, array( 'context' => 'edit' ) )->get_status(), 'With both it opens.' );
	}

	public function test_a_sent_variant_is_no_different_for_someone_with_outbounds_capability_only(): void {
		$published = $this->variant_in( 'publish' );
		$private   = $this->variant_in( 'private' );
		$this->outbound_user( 'subscriber' );

		$this->assertTrue( current_user_can( 'read_post', $published ), 'Anyone reads a published entry.' );
		$this->assertFalse( current_user_can( 'edit_post', $published ), 'Outbound’s capability gives nothing on a sent entry.' );
		$this->assertFalse( current_user_can( 'read_post', $private ) );
		$this->assertSame( 200, $this->core( 'GET', '/' . $published )->get_status() );
		$this->assertSame( 403, $this->core( 'POST', '/' . $published, array( 'title' => 'A new title' ) )->get_status() );
	}

	public function test_a_sent_variant_follows_the_walls_rules(): void {
		$published = $this->variant_in( 'publish' );
		$private   = $this->variant_in( 'private' );
		$this->user( 'editor' );

		foreach ( array( $published, $private ) as $id ) {
			$this->assertFalse( Variant_Guard::covers( $id ) );
			foreach ( array( 'read_post', 'edit_post', 'delete_post', 'publish_post' ) as $right ) {
				$this->assertTrue( current_user_can( $right, $id ), $right . ' ' . get_post_status( $id ) );
			}
		}
		$this->user( 'subscriber' );
		$this->assertTrue( current_user_can( 'read_post', $published ) );
		$this->assertFalse( current_user_can( 'edit_post', $published ) );
	}

	public function test_an_entry_outbound_did_not_make_follows_the_walls_rules(): void {
		$entry = self::factory()->post->create(
			array(
				'post_type'   => Post_Type::NAME,
				'post_status' => 'draft',
			)
		);
		$this->user( 'editor' );

		$this->assertFalse( Variant_Guard::covers( $entry ) );
		$this->assertTrue( current_user_can( 'edit_post', $entry ) );
		$this->assertTrue( current_user_can( 'delete_post', $entry ) );
	}

	public function test_in_the_trash_it_depends_on_whether_it_was_sent(): void {
		$unsent = $this->variant_in( Variants::REVIEW );
		$sent   = $this->variant_in( 'publish' );
		wp_trash_post( $unsent );
		wp_trash_post( $sent );
		$this->user( 'editor' );

		$this->assertFalse( current_user_can( 'delete_post', $unsent ), 'An Editor cannot restore or delete an unsent variant from the trash.' );
		$this->assertFalse( current_user_can( 'edit_post', $unsent ) );
		$this->assertTrue( current_user_can( 'delete_post', $sent ) );
	}

	public function test_a_sent_post_restored_from_the_trash_is_still_a_wall_entry(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->status_answer( '301' ) );
		$this->assertSame( 'sent', Scheduler::process_one( $id ) );
		$this->assertSame( 'publish', get_post_status( $id ) );

		wp_trash_post( $id );
		wp_untrash_post( $id );
		$this->assertSame( 'draft', get_post_status( $id ), 'WordPress restores a post from the trash as a draft.' );

		$this->user( 'editor' );
		$this->assertFalse( Variant_Guard::covers( $id ) );
		foreach ( array( 'read_post', 'edit_post', 'delete_post', 'publish_post' ) as $right ) {
			$this->assertTrue( current_user_can( $right, $id ), $right );
		}
		$this->assertContains( $id, $this->ids( $this->core( 'GET', '', array( 'status' => 'draft' ) ) ), 'It stays in the Editor’s list.' );
		$this->assertSame( 1, (int) wp_count_posts( Post_Type::NAME, 'readable' )->draft );
		$this->assertSame( 200, $this->core( 'POST', '/' . $id, array( 'status' => 'publish' ) )->get_status(), 'The Editor can publish it again.' );

		// "Switch to draft" in the block editor: the same.
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'draft',
			)
		);
		$this->assertTrue( current_user_can( 'edit_post', $id ) );
	}

	public function test_a_sent_post_back_in_draft_never_goes_out_again(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->status_answer( '302' ), 1 );
		$this->assertSame( 'sent', Scheduler::process_one( $id ) );
		wp_trash_post( $id );
		wp_untrash_post( $id );
		$this->assertSame( 'draft', get_post_status( $id ) );

		$this->assertTrue( Variants::is_sent( $id ), 'The time it went out is still on it.' );
		$this->assertWPError( Scheduler::schedule_variant( $id, null ) );
		$this->assertWPError( Variants::update( $id, array( 'text' => 'Once more' ) ) );
		$this->assertWPError( Sender::finalize( $id, array( 'remote_id' => 'again' ) ) );
		$this->assertCount( 1, $this->requests_to( 'POST', 'https://social.example/api/v1/statuses' ), 'Nothing was sent a second time.' );

		$unsent = $this->variant_in( 'draft' );
		$this->assertFalse( Variants::is_sent( $unsent ), 'A draft that never went out is still one.' );
	}

	public function test_core_rest_refuses_an_editor_on_an_unsent_variant(): void {
		$id = $this->variant_in( Variants::SCHEDULED );
		$this->user( 'editor' );

		$this->assertSame( 403, $this->core( 'GET', '/' . $id, array( 'context' => 'edit' ) )->get_status() );
		$this->assertSame( 403, $this->core( 'GET', '/' . $id )->get_status() );
		$this->assertSame( 403, $this->core( 'POST', '/' . $id, array( 'content' => 'Rewritten before it goes out' ) )->get_status() );
		$this->assertSame( 403, $this->core( 'POST', '/' . $id, array( 'status' => 'publish' ) )->get_status() );
		$this->assertSame( 403, $this->core( 'DELETE', '/' . $id )->get_status() );

		$post = get_post( $id );
		$this->assertSame( Variants::SCHEDULED, $post->post_status );
		$this->assertSame( 'Not out yet', Variants::text( $id ) );
	}

	public function test_core_rest_serves_an_administrator_and_a_sent_variant_as_before(): void {
		$unsent = $this->variant_in( Variants::SCHEDULED );
		$sent   = $this->variant_in( 'publish' );
		$this->user( 'administrator' );
		$this->assertSame( 200, $this->core( 'GET', '/' . $unsent, array( 'context' => 'edit' ) )->get_status() );

		$this->user( 'editor' );
		$this->assertSame( 200, $this->core( 'GET', '/' . $sent, array( 'context' => 'edit' ) )->get_status() );
		$this->assertSame( 200, $this->core( 'POST', '/' . $sent, array( 'title' => 'A new title' ) )->get_status() );
	}

	public function test_lists_leave_unsent_variants_out_for_an_editor(): void {
		$draft     = $this->variant_in( 'draft' );
		$scheduled = $this->variant_in( Variants::SCHEDULED );
		$sent      = $this->variant_in( 'publish' );
		$trashed   = $this->variant_in( Variants::FAILED );
		$was_sent  = $this->variant_in( 'publish' );
		wp_trash_post( $trashed );
		wp_trash_post( $was_sent );
		$entry = self::factory()->post->create(
			array(
				'post_type'   => Post_Type::NAME,
				'post_status' => 'draft',
			)
		);
		$list  = static function ( array $args = array() ): array {
			$query = new WP_Query(
				array_merge(
					array(
						'post_type'      => Post_Type::NAME,
						'post_status'    => array_merge( Variants::UNSENT, array( 'publish', 'private', 'trash' ) ),
						'posts_per_page' => -1,
						'fields'         => 'ids',
					),
					$args
				)
			);
			return array_map( 'intval', $query->posts );
		};

		$this->user( 'editor' );
		$this->assertEqualsCanonicalizing( array( $sent, $was_sent, $entry ), $list() );
		$this->assertEqualsCanonicalizing( array( $sent, $was_sent, $entry ), $list( array( 'post_type' => 'any' ) ) );
		$this->assertEqualsCanonicalizing( array( $sent, $entry ), $this->ids( $this->core( 'GET', '', array( 'status' => 'any' ) ) ) );
		$this->assertEqualsCanonicalizing( array( $entry ), $this->ids( $this->core( 'GET', '', array( 'status' => 'draft' ) ) ) );
		$counts = wp_count_posts( Post_Type::NAME, 'readable' );
		$this->assertSame( 1, (int) $counts->draft, 'The list screen’s counts leave them out too.' );
		$this->assertSame( 1, (int) $counts->trash );
		$this->assertSame( 1, (int) $counts->publish );

		$this->user( 'administrator' );
		$this->assertEqualsCanonicalizing( array( $draft, $scheduled, $sent, $trashed, $was_sent, $entry ), $list() );
		$this->assertContains( $draft, $this->ids( $this->core( 'GET', '', array( 'status' => 'draft' ) ) ) );
		$counts = wp_count_posts( Post_Type::NAME, 'readable' );
		$this->assertSame( 2, (int) $counts->draft );
		$this->assertSame( 2, (int) $counts->trash );
	}

	public function test_lists_of_other_post_types_are_left_alone(): void {
		$this->variant_in( 'draft' );
		$this->user( 'editor' );

		$query = new WP_Query(
			array(
				'post_type'   => 'page',
				'post_status' => 'any',
			)
		);
		$this->assertStringNotContainsString( Variants::META_BROADCAST, $query->request );
	}

	public function test_the_queue_sends_without_a_user(): void {
		$id = $this->scheduled( $this->fedi_account() );
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->status_answer( '201' ) );
		wp_set_current_user( 0 );

		Scheduler::run_queue();

		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( array( $id ), $this->sent_actions );
	}
}
