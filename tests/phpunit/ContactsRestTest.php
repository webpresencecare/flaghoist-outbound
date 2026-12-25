<?php
/**
 * The Contacts screen's routes: who may use them, the list paged on the server with its search and filters, add, edit
 * (handles keep their ids), delete, merge, split, networks, export and import.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Outbound\Contacts;
use Flaghoist\Outbound\Contacts_Transfer;
use Flaghoist\Outbound\Mentions;

/**
 * @covers \Flaghoist\Outbound\Rest_Contacts
 */
class ContactsRestTest extends Outbound_TestCase {

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null;
		$this->user();
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Calls a route as the screen does (JSON body for writes).
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route after the namespace.
	 * @param array<string, mixed> $params Parameters.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/flaghoist-outbound/v1' . $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} elseif ( $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		return rest_do_request( $request );
	}

	public function test_only_people_who_may_use_outbound_reach_the_routes(): void {
		$id = $this->contact( 'Jane Doe' );
		$this->user( 'editor' );
		$this->assertSame( 403, $this->call( 'GET', '/contacts' )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/contacts/' . $id )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/contacts/export' )->get_status() );
		$this->assertSame( 403, $this->call( 'DELETE', '/contacts/' . $id )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/contacts' )->get_status() );
		$this->assertSame( 401, $this->call( 'POST', '/contacts/import', array( 'content' => '{}' ) )->get_status() );
		$this->assertTrue( Contacts::exists( $id ) );
	}

	public function test_contacts_are_not_in_core_routes(): void {
		$this->contact( 'Jane Doe' );
		$routes = rest_get_server()->get_routes();
		foreach ( array_keys( $routes ) as $route ) {
			$this->assertStringNotContainsString( Contacts::TYPE, $route );
		}
	}

	public function test_the_list_is_paged_sorted_and_searched_on_the_server(): void {
		$fedi = $this->network();
		$this->contact( 'Qwx Carol', array( array( $fedi, 'carol@example.social' ) ) );
		$this->contact( 'Qwx Alice', array(), array( 'Ally' ) );
		$this->contact( 'Qwx Bob' );

		$page = $this->call(
			'GET',
			'/contacts',
			array(
				'search'   => 'qwx',
				'per_page' => 2,
			)
		)->get_data();
		$this->assertSame( 3, $page['total'] );
		$this->assertSame( 2, $page['pages'] );
		$this->assertSame( array( 'Qwx Alice', 'Qwx Bob' ), array_column( $page['items'], 'name' ) );

		$last = $this->call(
			'GET',
			'/contacts',
			array(
				'search'   => 'qwx',
				'per_page' => 2,
				'page'     => 2,
			)
		)->get_data();
		$this->assertSame( array( 'Qwx Carol' ), array_column( $last['items'], 'name' ) );

		$desc = $this->call(
			'GET',
			'/contacts',
			array(
				'search' => 'qwx',
				'order'  => 'desc',
			)
		)->get_data();
		$this->assertSame( array( 'Qwx Carol', 'Qwx Bob', 'Qwx Alice' ), array_column( $desc['items'], 'name' ) );

		$this->assertSame( array( 'Qwx Alice' ), array_column( $this->call( 'GET', '/contacts', array( 'search' => 'ally' ) )->get_data()['items'], 'name' ), 'An alternative name.' );
		$this->assertSame( array( 'Qwx Carol' ), array_column( $this->call( 'GET', '/contacts', array( 'search' => '@carol@example' ) )->get_data()['items'], 'name' ), 'A handle.' );
		$none = $this->call( 'GET', '/contacts', array( 'search' => 'nobody-has-this-qwx' ) )->get_data();
		$this->assertSame( array(), $none['items'] );
		$this->assertSame( 0, $none['total'] );

		$this->assertSame( 400, $this->call( 'GET', '/contacts', array( 'per_page' => 101 ) )->get_status() );
		$this->assertSame( 400, $this->call( 'GET', '/contacts', array( 'orderby' => 'post_password' ) )->get_status() );
	}

	public function test_the_list_filters_by_network_and_by_added_from_a_text(): void {
		$fedi  = $this->network();
		$bsky  = $this->bluesky();
		$jane  = $this->contact( 'Qwx Jane', array( array( $bsky, 'jane.bsky.social' ) ) );
		$john  = $this->contact( 'Qwx John', array( array( $fedi, 'john@example.social' ) ) );
		$typed = $this->contact( 'Qwx Typed', array( array( $fedi, 'typed@example.social' ) ) );
		update_post_meta( $typed, Contacts::META_FROM_TEXT, '2026-11-12 10:00:00' );

		$on_bluesky = $this->call(
			'GET',
			'/contacts',
			array(
				'search'  => 'qwx',
				'network' => $bsky,
			)
		)->get_data();
		$this->assertSame( array( $jane ), array_column( $on_bluesky['items'], 'id' ) );

		$on_fediverse = $this->call(
			'GET',
			'/contacts',
			array(
				'search'  => 'qwx',
				'network' => $fedi,
			)
		)->get_data();
		$this->assertSame( array( $john, $typed ), array_column( $on_fediverse['items'], 'id' ) );

		$from_text = $this->call(
			'GET',
			'/contacts',
			array(
				'search'    => 'qwx',
				'from_text' => true,
			)
		)->get_data();
		$this->assertSame( array( $typed ), array_column( $from_text['items'], 'id' ) );
		$this->assertSame( '2026-11-12 10:00:00', $from_text['items'][0]['from_text'] );
	}

	public function test_an_item_has_its_names_and_linked_handles(): void {
		$bsky = $this->bluesky();
		$fedi = $this->network();
		$id   = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ), array( $bsky, 'jane.bsky.social' ) ), array( 'Janie' ) );

		$response = $this->call( 'GET', '/contacts/' . $id );

		$this->assertSame( 200, $response->get_status() );
		$item = $response->get_data();
		$this->assertSame( $id, $item['id'] );
		$this->assertSame( 'Jane Doe', $item['name'] );
		$this->assertSame( array( 'Janie' ), $item['aliases'] );
		$this->assertSame( '', $item['from_text'] );
		$this->assertSame( array( 'Bluesky', 'Fediverse' ), array_column( $item['handles'], 'network' ) );
		$this->assertSame( 'https://bsky.app/profile/jane.bsky.social', $item['handles'][0]['url'] );
		$this->assertSame( 'https://example.social/@jane', $item['handles'][1]['url'] );
		$this->assertSame( '', $item['handles'][1]['profile_url'], 'Only an address given by hand.' );
		$this->assertSame( 404, $this->call( 'GET', '/contacts/999999' )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', '/contacts/' . self::factory()->post->create() )->get_status(), 'Another post type.' );
	}

	public function test_adding_a_contact_with_names_and_handles(): void {
		$fedi = $this->network();

		$response = $this->call(
			'POST',
			'/contacts',
			array(
				'name'    => ' Jane Doe ',
				'aliases' => array( 'J. Doe', 'jane doe', 'Doe, Jane' ),
				'handles' => array(
					array(
						'id'          => 0,
						'network_id'  => $fedi,
						'handle'      => '@jane@example.social',
						'profile_url' => '',
					),
					array(
						'network_id' => 0,
						'handle'     => 'no-network',
					),
					array(
						'network_id' => $fedi,
						'handle'     => 'JANE@example.social',
					),
				),
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$item = $response->get_data();
		$this->assertSame( 'Jane Doe', $item['name'] );
		$this->assertSame( array( 'J. Doe', 'Doe Jane' ), $item['aliases'], 'The name itself left out; a comma would split a name.' );
		$this->assertSame( array( 'jane@example.social' ), array_column( $item['handles'], 'handle' ) );
		$this->assertTrue( Contacts::exists( $item['id'] ) );
	}

	public function test_a_contact_needs_a_name(): void {
		$this->assertSame( 400, $this->call( 'POST', '/contacts', array( 'aliases' => array( 'x' ) ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', '/contacts', array( 'name' => '' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', '/contacts', array( 'name' => '   ' ) )->get_status() );
		$id = $this->contact( 'Jane Doe' );
		$this->assertSame( 400, $this->call( 'POST', '/contacts/' . $id, array( 'name' => '  ' ) )->get_status() );
		$this->assertSame( 'Jane Doe', Contacts::name( $id ) );
	}

	public function test_unknown_handle_fields_are_refused(): void {
		$this->assertSame(
			400,
			$this->call(
				'POST',
				'/contacts',
				array(
					'name'    => 'Jane Doe',
					'handles' => array(
						array(
							'network_id' => 1,
							'handle'     => 'x',
							'contact_id' => 5,
						),
					),
				)
			)->get_status()
		);
	}

	public function test_editing_keeps_the_handles_ids_and_marks_the_contact_checked(): void {
		$fedi = $this->network();
		$bsky = $this->bluesky();
		$id   = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ), array( $fedi, 'old@example.social' ) ) );
		update_post_meta( $id, Contacts::META_FROM_TEXT, '2026-11-12 10:00:00' );
		$ids       = array_column( Contacts::handles( $id ), 'id', 'handle' );
		$broadcast = $this->broadcast( 'Hello {{contact:' . $id . '}}' );
		$account   = $this->account();
		$kept      = $this->variant( $broadcast, $account );
		$dropped   = $this->variant( $broadcast, $account );
		Mentions::set_choices( $kept, array( $id => $ids['jane@example.social'] ) );
		Mentions::set_choices( $dropped, array( $id => $ids['old@example.social'] ) );

		$response = $this->call(
			'POST',
			'/contacts/' . $id,
			array(
				'name'    => 'Jane Q. Doe',
				'aliases' => array( 'Jane Doe' ),
				'handles' => array(
					array(
						'id'          => $ids['jane@example.social'],
						'network_id'  => $fedi,
						'handle'      => 'jane@new.example',
						'profile_url' => 'https://new.example/@jane',
					),
					array(
						'id'         => 0,
						'network_id' => $bsky,
						'handle'     => 'jane.bsky.social',
					),
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$item = $response->get_data();
		$this->assertSame( 'Jane Q. Doe', $item['name'] );
		$this->assertSame( array( 'Jane Doe' ), $item['aliases'] );
		$this->assertSame( '', $item['from_text'], 'Saved here: checked.' );
		$this->assertSame( '', get_post_meta( $id, Contacts::META_FROM_TEXT, true ) );
		$handles = array_column( Contacts::handles( $id ), null, 'handle' );
		$this->assertSame( array( 'jane.bsky.social', 'jane@new.example' ), array_keys( $handles ) );
		$this->assertSame( $ids['jane@example.social'], $handles['jane@new.example']['id'], 'Changed in place.' );
		$this->assertSame( 'https://new.example/@jane', $handles['jane@new.example']['profile_url'] );
		$this->assertSame( array( $id => $ids['jane@example.social'] ), Mentions::choices( $kept ) );
		$this->assertSame( array(), Mentions::choices( $dropped ), 'The choice of a removed handle goes.' );
		$this->assertSame( 0, Contacts::find_by_handle( $fedi, 'old@example.social' ) );
	}

	public function test_editing_only_the_name_keeps_the_rest(): void {
		$fedi = $this->network();
		$id   = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ) ), array( 'Janie' ) );
		$item = $this->call( 'POST', '/contacts/' . $id, array( 'name' => 'Jane Q. Doe' ) )->get_data();
		$this->assertSame( array( 'Janie' ), $item['aliases'] );
		$this->assertSame( array( 'jane@example.social' ), array_column( $item['handles'], 'handle' ) );
		$this->assertSame( 404, $this->call( 'POST', '/contacts/999999', array( 'name' => 'x' ) )->get_status() );
	}

	public function test_deleting_writes_the_name_into_texts_not_sent_yet(): void {
		$fedi      = $this->network();
		$id        = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ) ) );
		$other     = $this->contact( 'John Roe' );
		$broadcast = $this->broadcast( 'Hi {{contact:' . $id . '}} and {{contact:' . $id . '|first}}, with {{contact:' . $other . '}}!' );

		$response = $this->call( 'DELETE', '/contacts/' . $id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'deleted' => 1,
				'texts'   => 1,
			),
			$response->get_data()
		);
		$this->assertFalse( Contacts::exists( $id ) );
		$this->assertSame( 0, Contacts::find_by_handle( $fedi, 'jane@example.social' ) );
		$this->assertSame( 'Hi Jane Doe and Jane, with {{contact:' . $other . '}}!', get_post_field( 'post_content', $broadcast ) );
		$this->assertSame( 404, $this->call( 'DELETE', '/contacts/' . $id )->get_status() );
	}

	public function test_deleting_several_contacts(): void {
		$a = $this->contact( 'Jane Doe' );
		$b = $this->contact( 'John Roe' );
		$c = $this->contact( 'Kept' );

		$data = $this->call( 'DELETE', '/contacts', array( 'ids' => array( $a, $b, 999999 ) ) )->get_data();

		$this->assertSame( 2, $data['deleted'] );
		$this->assertFalse( Contacts::exists( $a ) );
		$this->assertFalse( Contacts::exists( $b ) );
		$this->assertTrue( Contacts::exists( $c ) );
		$this->assertSame( 400, $this->call( 'DELETE', '/contacts', array( 'ids' => array() ) )->get_status() );
	}

	public function test_merging_through_the_route(): void {
		$fedi = $this->network();
		$keep = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ) ) );
		$gone = $this->contact( 'J. Doe', array( array( $fedi, 'jdoe@example.social' ) ) );

		$response = $this->call(
			'POST',
			'/contacts/merge',
			array(
				'keep' => $keep,
				'ids'  => array( $keep, $gone ),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 1, $data['merged'] );
		$this->assertSame( 1, $data['handles'] );
		$this->assertSame( 1, $data['aliases'] );
		$this->assertSame( $keep, $data['contact']['id'] );
		$this->assertSame( array( 'J. Doe' ), $data['contact']['aliases'] );
		$this->assertFalse( Contacts::exists( $gone ) );

		$this->assertSame(
			400,
			$this->call(
				'POST',
				'/contacts/merge',
				array(
					'keep' => $keep,
					'ids'  => array( $keep ),
				)
			)->get_status(),
			'Two contacts at least.'
		);
		$this->assertSame(
			404,
			$this->call(
				'POST',
				'/contacts/merge',
				array(
					'keep' => 999999,
					'ids'  => array( $keep ),
				)
			)->get_status()
		);
	}

	public function test_splitting_through_the_route(): void {
		$fedi    = $this->network();
		$id      = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ), array( $fedi, 'john@example.social' ) ) );
		$handles = array_column( Contacts::handles( $id ), 'id', 'handle' );

		$all = $this->call(
			'POST',
			'/contacts/' . $id . '/split',
			array(
				'handles' => array_values( $handles ),
				'name'    => 'John Doe',
			)
		);
		$this->assertSame( 400, $all->get_status(), 'One handle at least stays.' );

		$response = $this->call(
			'POST',
			'/contacts/' . $id . '/split',
			array(
				'handles' => array( $handles['john@example.social'] ),
				'name'    => 'John Doe',
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'John Doe', $data['contact']['name'] );
		$this->assertSame( array( 'john@example.social' ), array_column( $data['contact']['handles'], 'handle' ) );
		$this->assertSame( array( 'jane@example.social' ), array_column( $data['original']['handles'], 'handle' ) );
		$this->assertSame(
			404,
			$this->call(
				'POST',
				'/contacts/999999/split',
				array(
					'handles' => array( 1 ),
					'name'    => 'x',
				)
			)->get_status()
		);
	}

	public function test_the_networks_a_handle_can_be_on(): void {
		$fedi  = $this->network();
		$bsky  = $this->bluesky();
		$data  = $this->call( 'GET', '/contacts/networks' )->get_data();
		$by_id = array_column( $data, null, 'id' );
		$this->assertSame( 'bluesky', $by_id[ $bsky ]['key'] );
		$this->assertSame( 'Bluesky', $by_id[ $bsky ]['label'] );
		$this->assertSame( 'fediverse', $by_id[ $fedi ]['handle_style'] );
	}

	public function test_export_gives_the_file_content_never_cached(): void {
		$fedi = $this->network();
		$this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ) ) );

		$json = $this->call( 'GET', '/contacts/export', array( 'format' => 'json' ) );
		$this->assertSame( 200, $json->get_status() );
		$this->assertSame( 'no-store, private', $json->get_headers()['Cache-Control'] );
		$file = $json->get_data();
		$this->assertStringEndsWith( '.json', $file['filename'] );
		$this->assertStringStartsWith( 'application/json', $file['type'] );
		$decoded = json_decode( $file['content'], true );
		$this->assertSame( Contacts_Transfer::FORMAT, $decoded['format'] );
		$this->assertContains( 'Jane Doe', array_column( $decoded['contacts'], 'name' ) );
		$this->assertSame( count( $decoded['contacts'] ), $file['count'] );

		$csv = $this->call( 'GET', '/contacts/export', array( 'format' => 'csv' ) )->get_data();
		$this->assertStringEndsWith( '.csv', $csv['filename'] );
		$this->assertStringStartsWith( "\xEF\xBB\xBFcontact,name,alternative_names,network,handle,profile_url", $csv['content'] );
		// PHP's CSV writer quotes a cell with a space.
		$this->assertStringContainsString( '"Jane Doe",,fedi,jane@example.social,', $csv['content'] );

		$this->assertSame( 400, $this->call( 'GET', '/contacts/export', array( 'format' => 'xml' ) )->get_status() );
	}

	public function test_import_checks_first_then_writes(): void {
		$fedi    = $this->network();
		$content = (string) wp_json_encode(
			array(
				'format'   => Contacts_Transfer::FORMAT,
				'version'  => 1,
				'contacts' => array(
					array(
						'name'    => 'Qwx Imported',
						'aliases' => array(),
						'handles' => array(
							array(
								'network'     => 'fedi',
								'handle'      => 'imported@example.social',
								'profile_url' => '',
							),
						),
					),
				),
			)
		);

		$check = $this->call( 'POST', '/contacts/import', array( 'content' => $content ) );
		$this->assertSame( 200, $check->get_status() );
		$report = $check->get_data();
		$this->assertTrue( $report['dry_run'], 'A check unless told otherwise.' );
		$this->assertSame( 1, $report['created'] );
		$this->assertSame( array( 'Qwx Imported' ), $report['examples']['created'] );
		$this->assertArrayNotHasKey( 'created_ids', $report );
		$this->assertSame( array(), Contacts::search_ids( 'Qwx Imported' ), 'Nothing written.' );

		$done = $this->call(
			'POST',
			'/contacts/import',
			array(
				'content' => $content,
				'dry_run' => false,
			)
		)->get_data();
		$this->assertFalse( $done['dry_run'] );
		$this->assertSame( 1, $done['created'] );
		$this->assertCount( 1, Contacts::search_ids( 'Qwx Imported' ) );
		$this->assertGreaterThan( 0, Contacts::find_by_handle( $fedi, 'imported@example.social' ) );
	}

	public function test_import_refuses_files_that_are_no_contacts_export(): void {
		$this->assertSame( 400, $this->call( 'POST', '/contacts/import', array( 'content' => 'just some text' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', '/contacts/import', array( 'content' => '{"format":"another-format","version":1,"contacts":[]}' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', '/contacts/import', array( 'content' => '' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', '/contacts/import', array() )->get_status(), 'The content is required.' );
	}
}
