<?php
/**
 * Outbound's own routes ask for both rights on a variant: Outbound's capability (every route) and the timeline's own
 * right on that post. Someone with Outbound's capability whose role may not edit the timeline's posts reads, changes
 * and makes nothing; an Editor without Outbound's capability is refused as before; with both everything works; an
 * Author has an Author's rights (their own variants), a Contributor writes drafts and sends nothing.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Outbound\Broadcasts;
use Flaghoist\Outbound\Rest;
use Flaghoist\Outbound\Variants;

/**
 * @covers \Flaghoist\Outbound\Rest_Variants
 * @covers \Flaghoist\Outbound\Rest_Composer
 * @covers \Flaghoist\Outbound\Variant_Guard
 */
class VariantRightsTest extends Outbound_TestCase {

	public function set_up(): void {
		parent::set_up();
		// A fresh server, so the routes are registered for this test.
		$GLOBALS['wp_rest_server'] = null;
	}

	/**
	 * Sends a request to one of the plugin's routes.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route, without the namespace.
	 * @param array<string, mixed> $params Query parameters (GET) or JSON body.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . Rest::REST_NAMESPACE . '/' . ltrim( $route, '/' ) );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} elseif ( $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		return rest_do_request( $request );
	}

	/**
	 * The error code of a response.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return string
	 */
	private function code( WP_REST_Response $response ): string {
		$data = $response->get_data();
		return is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
	}

	/**
	 * A variant scheduled for tomorrow, made by an administrator.
	 *
	 * @param int $broadcast Broadcast id.
	 * @param int $account   Account id.
	 * @return int
	 */
	private function scheduled_variant( int $broadcast, int $account ): int {
		$id = $this->variant( $broadcast, $account );
		wp_update_post(
			array(
				'ID'            => $id,
				'post_status'   => Variants::SCHEDULED,
				'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				'edit_date'     => true,
			)
		);
		$this->assertSame( Variants::SCHEDULED, get_post_status( $id ) );
		return $id;
	}

	/**
	 * The calendar's range around now.
	 *
	 * @return array{start: string, end: string}
	 */
	private function this_month(): array {
		return array(
			'start' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 10 * DAY_IN_SECONDS ),
			'end'   => gmdate( 'Y-m-d\TH:i:s\Z', time() + 10 * DAY_IN_SECONDS ),
		);
	}

	public function test_outbounds_capability_without_the_timelines_right_reads_and_changes_no_variant(): void {
		$this->user();
		$account   = $this->account();
		$other     = $this->account( array( 'label' => 'Second account' ) );
		$broadcast = $this->broadcast( 'Not out yet' );
		$variant   = $this->scheduled_variant( $broadcast, $account );
		$this->outbound_user( 'subscriber' );

		// Reading.
		$list = $this->call( 'GET', 'variants' );
		$this->assertSame( 200, $list->get_status(), 'The route itself is theirs: they may use Outbound.' );
		$this->assertSame( array(), $list->get_data()['items'], 'The list leaves out what they may not read.' );
		$this->assertSame( array(), $this->call( 'GET', 'calendar', $this->this_month() )->get_data() );
		foreach ( array( 'variants/' . $variant, 'composer/variants/' . $variant ) as $route ) {
			$response = $this->call( 'GET', $route );
			$this->assertSame( 403, $response->get_status(), $route );
			$this->assertSame( 'flaghoist_outbound_forbidden', $this->code( $response ), $route );
		}
		$read = $this->call( 'GET', 'broadcasts/' . $broadcast );
		$this->assertSame( 200, $read->get_status(), 'The broadcast is Outbound’s own.' );
		$this->assertSame( array(), $read->get_data()['broadcast']['variants'], 'Its variants are the timeline’s too.' );
		$preview = $this->call(
			'POST',
			'preview',
			array(
				'text'       => 'Hello',
				'variant_id' => $variant,
			)
		);
		$this->assertSame( array(), $preview->get_data()['previews'], 'A variant they may not read counts as none.' );

		// Changing.
		$calls = array(
			array( 'POST', 'composer/variants/' . $variant, array( 'text' => 'Rewritten before it goes out' ) ),
			array( 'POST', 'variants/' . $variant . '/to-draft', array() ),
			array( 'POST', 'variants/' . $variant . '/send-now', array() ),
			array( 'DELETE', 'variants/' . $variant, array() ),
		);
		foreach ( $calls as list( $method, $route, $params ) ) {
			$response = $this->call( $method, $route, $params );
			$this->assertSame( 403, $response->get_status(), "{$method} {$route}" );
			$this->assertSame( 'flaghoist_outbound_forbidden', $this->code( $response ), "{$method} {$route}" );
		}
		$this->assertSame( Variants::SCHEDULED, get_post_status( $variant ) );
		$this->assertSame( 'Not out yet', Variants::text( $variant ) );

		// Making.
		$before = Variants::of_broadcast( $broadcast );
		$calls  = array(
			array(
				'broadcasts',
				array(
					'text'        => 'A new one',
					'account_ids' => array( $account ),
				),
			),
			array( 'broadcasts/' . $broadcast . '/variants', array( 'account_ids' => array( $other ) ) ),
			array( 'broadcasts/' . $broadcast . '/translations', array( 'language' => 'fr' ) ),
		);
		foreach ( $calls as list( $route, $params ) ) {
			$this->assertSame( 403, $this->call( 'POST', $route, $params )->get_status(), $route );
		}
		$this->assertSame( $before, Variants::of_broadcast( $broadcast ) );
		$this->assertCount( 1, get_posts( array( 'post_type' => Broadcasts::TYPE, 'post_status' => 'any' ) ), 'No broadcast was made.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- two short arguments.
	}

	public function test_an_editor_without_outbounds_capability_is_refused_by_every_variant_route(): void {
		$this->user();
		$variant = $this->scheduled_variant( $this->broadcast( 'Not out yet' ), $this->account() );
		$this->user( 'editor' );

		$this->assertTrue( current_user_can( 'edit_others_posts' ), 'An Editor may edit the timeline’s posts.' );
		$calls = array(
			array( 'GET', 'variants', array() ),
			array( 'GET', 'variants/' . $variant, array() ),
			array( 'GET', 'composer/variants/' . $variant, array() ),
			array( 'POST', 'composer/variants/' . $variant, array( 'text' => 'Rewritten' ) ),
			array( 'POST', 'variants/' . $variant . '/to-draft', array() ),
			array( 'DELETE', 'variants/' . $variant, array() ),
		);
		foreach ( $calls as list( $method, $route, $params ) ) {
			$response = $this->call( $method, $route, $params );
			$this->assertSame( 403, $response->get_status(), "{$method} {$route}" );
			$this->assertSame( 'rest_forbidden', $this->code( $response ), "{$method} {$route}" );
		}
		$this->assertSame( Variants::SCHEDULED, get_post_status( $variant ) );
	}

	/**
	 * People with both rights: an administrator, and an Editor given Outbound's capability.
	 *
	 * @return array<string, array{string}>
	 */
	public static function people_with_both(): array {
		return array(
			'administrator'        => array( 'administrator' ),
			'editor with outbound' => array( 'editor' ),
		);
	}

	/**
	 * @dataProvider people_with_both
	 */
	public function test_both_rights_open_every_variant_route( string $role ): void {
		$this->user();
		$account   = $this->account();
		$broadcast = $this->broadcast( 'Not out yet' );
		$variant   = $this->scheduled_variant( $broadcast, $account );
		if ( 'administrator' === $role ) {
			$this->user();
		} else {
			$this->outbound_user( $role );
		}

		$list = $this->call( 'GET', 'variants' );
		$this->assertSame( array( $variant ), array_column( $list->get_data()['items'], 'id' ) );
		$this->assertTrue( $list->get_data()['items'][0]['can']['to_draft'] );
		$this->assertTrue( $list->get_data()['items'][0]['can']['delete'] );
		$this->assertSame( array( $variant ), array_column( $this->call( 'GET', 'calendar', $this->this_month() )->get_data(), 'id' ) );
		$this->assertSame( 200, $this->call( 'GET', 'variants/' . $variant )->get_status() );
		$this->assertSame( 200, $this->call( 'GET', 'composer/variants/' . $variant )->get_status() );
		$this->assertCount( 1, $this->call( 'GET', 'broadcasts/' . $broadcast )->get_data()['broadcast']['variants'] );

		$this->assertSame( 200, $this->call( 'POST', 'composer/variants/' . $variant, array( 'text' => 'Rewritten' ) )->get_status() );
		$this->assertSame( 'Rewritten', Variants::text( $variant ) );
		$made = $this->call(
			'POST',
			'broadcasts',
			array(
				'text'        => 'A new one',
				'account_ids' => array( $account ),
			)
		);
		$this->assertSame( 201, $made->get_status() );
		$this->assertSame( 200, $this->call( 'DELETE', 'variants/' . $variant )->get_status() );
		$this->assertNull( get_post( $variant ) );
	}

	public function test_an_author_with_outbound_works_on_their_own_variants_only(): void {
		$this->user();
		$account   = $this->account();
		$broadcast = $this->broadcast( 'Someone else’s' );
		$others    = $this->variant( $broadcast, $account );
		$this->outbound_user( 'author' );

		$made = $this->call(
			'POST',
			'broadcasts',
			array(
				'text'        => 'My own',
				'account_ids' => array( $account ),
			)
		);
		$this->assertSame( 201, $made->get_status() );
		$own = (int) $made->get_data()['variant_id'];
		$this->assertCount( 1, $made->get_data()['broadcast']['variants'] );

		$this->assertSame( 200, $this->call( 'POST', 'composer/variants/' . $own, array( 'action' => 'schedule' ) )->get_status(), 'An Author may publish their own.' );
		$this->assertSame( Variants::SCHEDULED, get_post_status( $own ) );
		$this->assertSame( array( $own ), array_column( $this->call( 'GET', 'variants' )->get_data()['items'], 'id' ), 'The list shows theirs only.' );

		$this->assertSame( 403, $this->call( 'GET', 'composer/variants/' . $others )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', 'composer/variants/' . $others, array( 'text' => 'Mine now' ) )->get_status() );
		$this->assertSame( 403, $this->call( 'DELETE', 'variants/' . $others )->get_status() );
		$this->assertSame( 'Someone else’s', Variants::text( $others ) );

		// The right to publish posts is not the right to send someone else's.
		$this->assertTrue( current_user_can( 'publish_post', $others ), 'WordPress’s own right says nothing about whose post it is.' );
		foreach ( array( 'send-now', 'retry', 'posted' ) as $action ) {
			$response = $this->call( 'POST', 'variants/' . $others . '/' . $action, array( 'url' => 'https://social.example/@me/1' ) );
			$this->assertSame( 403, $response->get_status(), $action );
			$this->assertSame( 'flaghoist_outbound_forbidden', $this->code( $response ), $action );
		}
		$this->assertSame( 403, $this->call( 'POST', 'composer/variants/' . $others, array( 'action' => 'now' ) )->get_status() );
		$this->assertSame( 'draft', get_post_status( $others ), 'It did not go out.' );
		$this->assertSame( 200, $this->call( 'POST', 'variants/' . $own . '/send-now' )->get_status(), 'Their own they send.' );
		$this->assertSame( array(), $this->call( 'GET', 'broadcasts/' . $broadcast )->get_data()['broadcast']['variants'] );
	}

	public function test_the_list_counts_and_pages_what_the_person_may_read(): void {
		$author  = $this->outbound_user( 'author' );
		$account = $this->account();
		$own     = array(
			$this->variant( $this->broadcast( 'Mine, first' ), $account ),
			$this->variant( $this->broadcast( 'Mine, second' ), $account ),
		);
		// Newer than the Author's: an Editor's drafts, and one post already sent.
		$this->outbound_user( 'editor' );
		$others = $this->broadcast( 'Someone else’s' );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->variant( $others, $account );
		}
		$sent = $this->variant( $others, $account );
		wp_update_post(
			array(
				'ID'          => $sent,
				'post_status' => 'publish',
			)
		);
		$editor = $this->call( 'GET', 'variants', array( 'per_page' => 2 ) );
		$this->assertSame( 6, $editor->get_data()['total'], 'An Editor may read them all, and counts them all.' );
		wp_set_current_user( $author );

		$first = $this->call( 'GET', 'variants', array( 'per_page' => 2 ) );
		$this->assertSame( array( $sent, $own[1] ), array_column( $first->get_data()['items'], 'id' ), 'The first page is full: what they may read, newest first.' );
		$this->assertSame( 3, $first->get_data()['total'] );
		$this->assertSame( 2, $first->get_data()['pages'] );
		$this->assertSame( '3', (string) $first->get_headers()['X-WP-Total'] );
		$second = $this->call(
			'GET',
			'variants',
			array(
				'per_page' => 2,
				'page'     => 2,
			)
		);
		$this->assertSame( array( $own[0] ), array_column( $second->get_data()['items'], 'id' ) );
	}

	public function test_a_contributor_with_outbound_writes_drafts_and_sends_nothing(): void {
		$this->user();
		$account = $this->account();
		$this->outbound_user( 'contributor' );

		$made = $this->call(
			'POST',
			'broadcasts',
			array(
				'text'        => 'For review',
				'account_ids' => array( $account ),
			)
		);
		$this->assertSame( 201, $made->get_status() );
		$own = (int) $made->get_data()['variant_id'];

		$this->assertSame( 200, $this->call( 'POST', 'composer/variants/' . $own, array( 'text' => 'For review, again' ) )->get_status() );
		$this->assertSame( 'For review, again', Variants::text( $own ) );
		foreach ( array( 'schedule', 'now', 'posted' ) as $action ) {
			$response = $this->call(
				'POST',
				'composer/variants/' . $own,
				array(
					'action'     => $action,
					'text'       => 'Changed while asking to send',
					'remote_url' => 'https://social.example/@me/1',
				)
			);
			$this->assertSame( 403, $response->get_status(), $action );
		}
		$this->assertSame( 403, $this->call( 'POST', 'variants/' . $own . '/send-now' )->get_status() );
		$this->assertSame( 'draft', get_post_status( $own ) );
		$this->assertSame( 'For review, again', Variants::text( $own ), 'A refused request saves nothing.' );
		$item = $this->call( 'GET', 'variants/' . $own )->get_data();
		$this->assertTrue( $item['can']['edit'] );
		$this->assertFalse( $item['can']['send_now'], 'The screen does not offer what would be refused.' );
	}

	public function test_a_sent_variant_reads_as_before_and_gets_no_new_right(): void {
		$this->user();
		$account = $this->account();
		$sent    = $this->variant( $this->broadcast( 'Out already' ), $account );
		wp_update_post(
			array(
				'ID'          => $sent,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( 409, $this->call( 'DELETE', 'variants/' . $sent )->get_status(), 'An administrator: a sent variant is a record, as before.' );
		$this->assertSame( 409, $this->call( 'POST', 'composer/variants/' . $sent, array( 'text' => 'Again' ) )->get_status() );

		$this->outbound_user( 'subscriber' );
		$this->assertSame( array( $sent ), array_column( $this->call( 'GET', 'variants' )->get_data()['items'], 'id' ), 'Anyone who may use Outbound reads a published post.' );
		$this->assertSame( 200, $this->call( 'GET', 'variants/' . $sent )->get_status() );
		$this->assertSame( 403, $this->call( 'DELETE', 'variants/' . $sent )->get_status() );
		$this->assertSame( 'publish', get_post_status( $sent ) );
	}
}
