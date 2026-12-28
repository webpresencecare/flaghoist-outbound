<?php
/**
 * The Posts and Calendar routes: who may use them, what the list shows by default (unsent, and sent in the last 30
 * days), its filters, search and paging, texts with mentions resolved for each network, the row actions' refusals
 * (a sent variant is never deleted), and the calendar's range.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Workspaces;
use Flaghoist\Outbound\Rest;
use Flaghoist\Outbound\Variants;

/**
 * @covers \Flaghoist\Outbound\Rest_Variants
 */
class VariantsRestTest extends Outbound_TestCase {

	public function set_up(): void {
		parent::set_up();
		// A fresh server, so the routes are registered for this test.
		$GLOBALS['wp_rest_server'] = null;
		$this->user();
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
	 * Ids of the variants a list answer holds.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return int[]
	 */
	private function ids( WP_REST_Response $response ): array {
		$this->assertSame( 200, $response->get_status() );
		return array_map( static fn( array $item ): int => $item['id'], $response->get_data()['items'] );
	}

	/**
	 * Gives a variant a status and a date (GMT).
	 *
	 * @param int    $id     Variant id.
	 * @param string $status Status.
	 * @param int    $time   Timestamp.
	 * @return void
	 */
	private function set_state( int $id, string $status, int $time ): void {
		$done = wp_update_post(
			array(
				'ID'            => $id,
				'post_status'   => $status,
				'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $time ) ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $time ),
				'edit_date'     => true,
			),
			true
		);
		$this->assertSame( $id, $done );
		$this->assertSame( $status, get_post_status( $id ) );
	}

	/**
	 * A request for a route with an optional query string (the test site has plain permalinks, so from_url() of
	 * rest_url() with a query cannot be used).
	 */
	private function request( string $method, string $route ): WP_REST_Request {
		$parts   = explode( '?', $route, 2 );
		$request = new WP_REST_Request( $method, '/' . Rest::REST_NAMESPACE . '/' . $parts[0] );
		if ( isset( $parts[1] ) ) {
			parse_str( $parts[1], $query );
			$request->set_query_params( $query );
		}
		return $request;
	}

	public function test_visitors_and_editors_are_refused(): void {
		$routes = array(
			array( 'GET', 'variants' ),
			array( 'GET', 'variants/filters' ),
			array( 'GET', 'calendar?start=2026-01-01T00:00:00Z&end=2026-02-01T00:00:00Z' ),
			array( 'DELETE', 'variants/1' ),
			array( 'POST', 'variants/1/to-draft' ),
		);
		wp_set_current_user( 0 );
		foreach ( $routes as list( $method, $route ) ) {
			$request = $this->request( $method, $route );
			$this->assertSame( 401, rest_do_request( $request )->get_status(), "Visitor, {$method} {$route}." );
		}
		$this->user( 'editor' );
		foreach ( $routes as list( $method, $route ) ) {
			$request = $this->request( $method, $route );
			$this->assertSame( 403, rest_do_request( $request )->get_status(), "Editor, {$method} {$route}." );
		}
	}

	public function test_default_list_shows_unsent_and_recently_sent_variants_only(): void {
		$account   = $this->account();
		$broadcast = $this->broadcast( 'Default list' );
		$draft     = $this->variant( $broadcast, $account );
		$scheduled = $this->variant( $broadcast, $account );
		$recent    = $this->variant( $broadcast, $account );
		$old       = $this->variant( $broadcast, $account );
		$this->set_state( $scheduled, Variants::SCHEDULED, time() + DAY_IN_SECONDS );
		$this->set_state( $recent, 'publish', time() - 5 * DAY_IN_SECONDS );
		$this->set_state( $old, 'publish', time() - 40 * DAY_IN_SECONDS );
		// A timeline entry Outbound did not make (imported or logged): never in Outbound's list.
		$other = self::factory()->post->create(
			array(
				'post_type'   => Post_Type::NAME,
				'post_status' => 'publish',
				'post_title'  => 'Default list, logged by hand',
			)
		);

		$ids = $this->ids( $this->call( 'GET', 'variants' ) );
		$this->assertContains( $draft, $ids );
		$this->assertContains( $scheduled, $ids );
		$this->assertContains( $recent, $ids );
		$this->assertNotContains( $old, $ids, 'Sent more than 30 days ago: only with a status filter.' );
		$this->assertNotContains( $other, $ids );

		$sent = $this->ids( $this->call( 'GET', 'variants', array( 'status' => array( 'publish' ) ) ) );
		$this->assertEqualsCanonicalizing( array( $recent, $old ), $sent );
	}

	public function test_items_resolve_mentions_and_say_what_can_be_done(): void {
		$network   = $this->bluesky();
		$account   = $this->account(
			array(
				'network_id' => $network,
				'label'      => 'Me on Bluesky',
				'handle'     => 'me.example',
			)
		);
		$ada       = $this->contact( 'Ada Lovelace', array( array( $network, 'ada.example' ) ) );
		$broadcast = $this->broadcast( 'Thanks {{contact:' . $ada . '}} for the help' );
		$variant   = $this->variant( $broadcast, $account );

		$response = $this->call( 'GET', 'variants/' . $variant );
		$this->assertSame( 200, $response->get_status() );
		$item = $response->get_data();
		$this->assertSame( 'Thanks @ada.example for the help', $item['text'] );
		$this->assertStringNotContainsString( '{{contact:', $item['text'] );
		$this->assertSame( $broadcast, $item['broadcast_id'] );
		$this->assertSame( $account, $item['account_id'] );
		$this->assertSame( $network, $item['network_id'] );
		$this->assertSame( 'Bluesky', $item['network'] );
		$this->assertSame( 'draft', $item['status'] );
		$this->assertSame( 'Draft', $item['status_label'] );
		$this->assertSame( '', $item['date'], 'A draft never scheduled has no date.' );
		$this->assertFalse( $item['sent'] );
		$this->assertStringContainsString( 'variant=' . $variant, $item['edit_url'] );
		$this->assertTrue( $item['can']['edit'] );
		$this->assertTrue( $item['can']['send_now'] );
		$this->assertTrue( $item['can']['delete'] );
		$this->assertFalse( $item['can']['retry'] );
		$this->assertFalse( $item['can']['to_draft'] );

		$this->set_state( $variant, 'publish', time() - HOUR_IN_SECONDS );
		$sent = $this->call( 'GET', 'variants/' . $variant )->get_data();
		$this->assertTrue( $sent['sent'] );
		$this->assertNotSame( '', $sent['wall_url'] );
		$this->assertFalse( $sent['can']['edit'] );
		$this->assertFalse( $sent['can']['delete'] );
		$this->assertFalse( $sent['can']['send_now'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $sent['date'] );
	}

	public function test_filters_search_and_paging(): void {
		$fedi_project  = $this->project( 'Filters, first project' );
		$other_project = $this->project( 'Filters, second project' );
		$fedi          = $this->account( array( 'workspace_id' => $fedi_project ) );
		$bluesky       = $this->account(
			array(
				'network_id'   => $this->bluesky(),
				'workspace_id' => $other_project,
				'label'        => 'Filters on Bluesky',
				'handle'       => 'filters.example',
			)
		);
		$first         = $this->broadcast( 'Apples and pears' );
		$second        = $this->broadcast( 'Plums only' );
		$a             = $this->variant( $first, $fedi );
		$b             = $this->variant( $first, $bluesky );
		$c             = $this->variant( $second, $bluesky );

		$this->assertEqualsCanonicalizing( array( $b, $c ), $this->ids( $this->call( 'GET', 'variants', array( 'account' => array( $bluesky ) ) ) ) );
		$this->assertSame( array( $a ), $this->ids( $this->call( 'GET', 'variants', array( 'project' => array( $fedi_project ) ) ) ) );
		$this->assertEqualsCanonicalizing( array( $b, $c ), $this->ids( $this->call( 'GET', 'variants', array( 'network' => array( $this->bluesky() ) ) ) ) );
		$this->assertEqualsCanonicalizing( array( $a, $b ), $this->ids( $this->call( 'GET', 'variants', array( 'search' => 'pears' ) ) ) );

		$page = $this->call(
			'GET',
			'variants',
			array(
				'per_page' => 2,
				'page'     => 1,
				'search'   => 'Apples',
			)
		);
		$this->assertCount( 2, $page->get_data()['items'] );
		$this->assertSame( 2, $page->get_data()['total'] );
		$this->assertSame( '2', $page->get_headers()['X-WP-Total'] );
		$all = $this->call( 'GET', 'variants', array( 'per_page' => 1 ) );
		$this->assertCount( 1, $all->get_data()['items'] );
		$this->assertGreaterThanOrEqual( 3, $all->get_data()['pages'] );

		$this->assertSame( 400, $this->call( 'GET', 'variants', array( 'status' => array( 'trash' ) ) )->get_status(), 'Only the statuses a variant has.' );
		$this->assertSame( 400, $this->call( 'GET', 'variants', array( 'per_page' => 500 ) )->get_status() );
	}

	public function test_filter_options_list_accounts_networks_projects_and_statuses(): void {
		$project = $this->project( 'Options project' );
		$account = $this->account(
			array(
				'workspace_id' => $project,
				'label'        => 'Options account',
				'handle'       => '',
			)
		);
		$data    = $this->call( 'GET', 'variants/filters' )->get_data();
		$this->assertContains( $account, array_column( $data['accounts'], 'value' ) );
		$this->assertContains( $project, array_column( $data['projects'], 'value' ) );
		$this->assertContains( $this->network(), array_column( $data['networks'], 'value' ) );
		$this->assertArrayHasKey( Variants::SCHEDULED, $data['statuses'] );
		$this->assertSame( (int) get_option( 'start_of_week' ), $data['start_of_week'] );
	}

	public function test_network_and_account_in_the_account_filter_is_a_text_of_its_own_for_translators(): void {
		$account = $this->account(
			array(
				'label'  => 'Options account',
				'handle' => '',
			)
		);
		$filter  = function () use ( $account ): string {
			$labels = array_column( $this->call( 'GET', 'variants/filters' )->get_data()['accounts'], 'label', 'value' );
			return (string) $labels[ $account ];
		};
		$this->assertSame( 'Fediverse: Options account', $filter() );

		// "%1$s: %2$s" means other things elsewhere (a network and a handle, an account and its test result).
		add_filter(
			'gettext_with_context_flaghoist-outbound',
			static fn ( string $translation, string $text, string $context ): string => 'network and account' === $context && '%1$s: %2$s' === $text ? '%2$s on %1$s' : $translation,
			10,
			3
		);
		$this->assertSame( 'Options account on Fediverse', $filter() );
	}

	public function test_delete_removes_unsent_variants_only(): void {
		$account   = $this->account();
		$broadcast = $this->broadcast( 'Delete me' );
		$draft     = $this->variant( $broadcast, $account );
		$sent      = $this->variant( $broadcast, $account );
		$sending   = $this->variant( $broadcast, $account );
		$this->set_state( $sent, 'publish', time() - HOUR_IN_SECONDS );
		$this->set_state( $sending, Variants::SENDING, time() );

		$this->assertSame( 200, $this->call( 'DELETE', 'variants/' . $draft )->get_status() );
		$this->assertNull( get_post( $draft ) );

		$refused = $this->call( 'DELETE', 'variants/' . $sent );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'flaghoist_outbound_cannot_delete', $this->code( $refused ) );
		$this->assertSame( 'publish', get_post_status( $sent ), 'A sent variant is a wall record: it stays.' );

		$this->assertSame( 409, $this->call( 'DELETE', 'variants/' . $sending )->get_status() );
		$this->assertSame( Variants::SENDING, get_post_status( $sending ) );

		$this->assertSame( 404, $this->call( 'DELETE', 'variants/' . $draft )->get_status(), 'Gone already.' );
		$other = self::factory()->post->create( array( 'post_type' => Post_Type::NAME ) );
		$this->assertSame( 404, $this->call( 'DELETE', 'variants/' . $other )->get_status(), 'Not a variant: not Outbound’s to delete.' );
		$this->assertSame( Post_Type::NAME, get_post_type( $other ) );
	}

	public function test_row_actions_refuse_what_does_not_apply_and_check_the_address(): void {
		$account   = $this->account();
		$broadcast = $this->broadcast( 'Row actions' );
		$draft     = $this->variant( $broadcast, $account );
		$manual    = $this->variant( $broadcast, $account );
		$this->set_state( $manual, Variants::MANUAL, time() - MINUTE_IN_SECONDS );

		$this->assertSame( 409, $this->call( 'POST', 'variants/' . $draft . '/retry' )->get_status(), 'Only a failed variant is retried.' );
		$this->assertSame( 409, $this->call( 'POST', 'variants/' . $draft . '/to-draft' )->get_status(), 'Already a draft.' );
		$this->assertSame( 409, $this->call( 'POST', 'variants/' . $draft . '/posted', array( 'url' => 'https://social.example/@me/1' ) )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', 'variants/999999/retry' )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', 'variants/' . $draft . '/publish' )->get_status(), 'No such action.' );

		$this->assertSame( 400, $this->call( 'POST', 'variants/' . $manual . '/posted', array( 'url' => 'not an address' ) )->get_status() );
		$missing = $this->call( 'POST', 'variants/' . $manual . '/posted' );
		$this->assertSame( 400, $missing->get_status() );
		$this->assertSame( 'flaghoist_outbound_posted_url', $this->code( $missing ) );
		$this->assertSame( Variants::MANUAL, get_post_status( $manual ) );
	}

	public function test_back_to_draft(): void {
		$account   = $this->account();
		$broadcast = $this->broadcast( 'Back to draft' );
		$variant   = $this->variant( $broadcast, $account );
		$this->set_state( $variant, Variants::SCHEDULED, time() + DAY_IN_SECONDS );

		$response = $this->call( 'POST', 'variants/' . $variant . '/to-draft' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'draft', get_post_status( $variant ) );
		$this->assertSame( 'draft', $response->get_data()['status'] );
	}

	public function test_calendar_places_dated_variants_in_the_range(): void {
		$project = Workspaces::insert(
			array(
				'name'  => 'Calendar project',
				'color' => '#112233',
			)
		);
		$this->assertIsInt( $project );
		$account   = $this->account( array( 'workspace_id' => $project ) );
		$broadcast = $this->broadcast( 'On the calendar' );
		$inside    = $this->variant( $broadcast, $account );
		$outside   = $this->variant( $broadcast, $account );
		$undated   = $this->variant( $broadcast, $account );
		$this->set_state( $inside, Variants::SCHEDULED, strtotime( '2030-03-10 09:30:00 UTC' ) );
		$this->set_state( $outside, Variants::SCHEDULED, strtotime( '2030-05-10 09:30:00 UTC' ) );

		$response = $this->call(
			'GET',
			'calendar',
			array(
				'start' => '2030-03-01T00:00:00+01:00',
				'end'   => '2030-04-01T00:00:00+02:00',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$events = $response->get_data();
		$ids    = array_column( $events, 'id' );
		$this->assertContains( $inside, $ids );
		$this->assertNotContains( $outside, $ids );
		$this->assertNotContains( $undated, $ids, 'A draft never scheduled has no day.' );
		$event = $events[ array_search( $inside, $ids, true ) ];
		$this->assertSame( '2030-03-10T09:30:00Z', $event['date'] );
		$this->assertSame( 'Calendar project', $event['project'], 'The project in words: the colour is never the only sign.' );
		$this->assertSame( '#112233', $event['project_color'] );
		$this->assertSame( 'Scheduled', $event['status_label'] );
		$this->assertStringContainsString( 'variant=' . $inside, $event['edit_url'] );

		$backwards = $this->call(
			'GET',
			'calendar',
			array(
				'start' => '2030-04-01T00:00:00Z',
				'end'   => '2030-03-01T00:00:00Z',
			)
		);
		$this->assertSame( 400, $backwards->get_status() );
		$too_long = $this->call(
			'GET',
			'calendar',
			array(
				'start' => '2030-01-01T00:00:00Z',
				'end'   => '2031-01-01T00:00:00Z',
			)
		);
		$this->assertSame( 400, $too_long->get_status() );
		$this->assertSame( 400, $this->call( 'GET', 'calendar', array( 'start' => 'yesterday' ) )->get_status() );
	}
}
