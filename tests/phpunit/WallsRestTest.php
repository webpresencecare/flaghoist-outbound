<?php
/**
 * Other timelines' REST routes: who may use them, the password write-only (and dropped with a new host), Test, Retry,
 * the failures list and the projects for the form. Remote answers are faked with pre_http_request.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Outbound\Log;
use Flaghoist\Outbound\Rest;
use Flaghoist\Outbound\Walls;

/**
 * @covers \Flaghoist\Outbound\Rest_Walls
 */
class WallsRestTest extends Outbound_TestCase {

	/**
	 * The fake timeline's answer to every request: [ code, body ].
	 *
	 * @var array{0: int, 1: array<string, mixed>}
	 */
	private array $answer = array( 500, array() );

	public function set_up(): void {
		parent::set_up();
		// A fresh server, so the routes are registered for this test.
		$GLOBALS['wp_rest_server'] = null;
		add_filter( 'pre_http_request', array( $this, 'fake_http' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake_http' ), 10 );
		delete_option( Walls::OPTION );
		delete_option( Walls::LAST_ID_OPTION );
		parent::tear_down();
	}

	/**
	 * Answers every request with $this->answer.
	 *
	 * @param mixed                $pre  Short-circuit value.
	 * @param array<string, mixed> $args Request arguments.
	 * @param string               $url  Address.
	 * @return array<string, mixed>
	 */
	public function fake_http( $pre, array $args, string $url ): array {
		return array(
			'headers'  => array(),
			'body'     => (string) wp_json_encode( $this->answer[1] ),
			'response' => array(
				'code'    => $this->answer[0],
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Sends a request to a route.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route, without the namespace.
	 * @param array<string, mixed> $body   JSON body.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $route, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . Rest::REST_NAMESPACE . '/' . ltrim( $route, '/' ) );
		if ( $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	/**
	 * A new timeline through the route.
	 *
	 * @param array<string, mixed> $fields Fields to change.
	 * @return array<string, mixed> The answer.
	 */
	private function create( array $fields = array() ): array {
		$response = $this->call(
			'POST',
			'walls',
			array_merge(
				array(
					'label'       => 'Public site',
					'url'         => 'https://wall.example',
					'username'    => 'admin',
					'password'    => 'abcd efgh ijkl mnop qrst uvwx',
					'project_ids' => array( $this->project() ),
				),
				$fields
			)
		);
		$this->assertSame( 201, $response->get_status() );
		return (array) $response->get_data();
	}

	public function test_visitors_and_editors_are_refused(): void {
		$routes = array(
			array( 'GET', 'walls', array() ),
			array(
				'POST',
				'walls',
				array(
					'label'    => 'Refused',
					'url'      => 'https://wall.example',
					'username' => 'admin',
				),
			),
			array( 'GET', 'walls/setup', array() ),
			array( 'GET', 'walls/failures', array() ),
			array( 'POST', 'walls/1/test', array() ),
			array( 'POST', 'walls/1/retry', array() ),
		);
		wp_set_current_user( 0 );
		foreach ( $routes as list( $method, $route, $body ) ) {
			$this->assertSame( 401, $this->call( $method, $route, $body )->get_status(), "Visitor, {$method} {$route}." );
		}
		$this->user( 'editor' );
		foreach ( $routes as list( $method, $route, $body ) ) {
			$this->assertSame( 403, $this->call( $method, $route, $body )->get_status(), "Editor, {$method} {$route}." );
		}
		$this->assertSame( array(), Walls::all(), 'Nothing was created by a refused request.' );
	}

	public function test_walls_are_created_changed_and_deleted_and_the_password_never_comes_back(): void {
		$this->user();
		$created = $this->create();
		$this->assertSame( 'https://wall.example', $created['url'] );
		$this->assertTrue( $created['password_saved'] );
		$this->assertArrayNotHasKey( 'password', $created );

		$list = $this->call( 'GET', 'walls' );
		$this->assertSame( 200, $list->get_status() );
		$this->assertCount( 1, $list->get_data() );
		$this->assertStringNotContainsString( 'efgh', (string) wp_json_encode( $list->get_data() ) );

		$changed = $this->call(
			'POST',
			'walls/' . $created['id'],
			array(
				'label'  => 'Renamed',
				'active' => false,
			)
		);
		$this->assertSame( 200, $changed->get_status() );
		$this->assertSame( 'Renamed', $changed->get_data()['label'] );
		$this->assertFalse( $changed->get_data()['active'] );
		$this->assertTrue( $changed->get_data()['password_saved'], 'No password given keeps the saved one.' );

		$this->assertSame( 200, $this->call( 'DELETE', 'walls/' . $created['id'] )->get_status() );
		$this->assertSame( 404, $this->call( 'DELETE', 'walls/' . $created['id'] )->get_status() );
		$this->assertFalse( Walls::has_password( (int) $created['id'] ) );
	}

	public function test_bad_walls_are_refused(): void {
		$this->user();
		$this->assertSame(
			400,
			$this->call(
				'POST',
				'walls',
				array(
					'label'    => 'Plain http',
					'url'      => 'http://wall.example',
					'username' => 'admin',
				)
			)->get_status()
		);
		$this->assertSame(
			400,
			$this->call(
				'POST',
				'walls',
				array(
					'label' => 'No user',
					'url'   => 'https://wall.example',
				)
			)->get_status(),
			'The user name is required.'
		);
		$this->assertSame( 404, $this->call( 'POST', 'walls/999', array( 'label' => 'Ghost' ) )->get_status() );
	}

	public function test_setup_lists_the_projects(): void {
		$this->user();
		$project = $this->project( 'Garden Club' );
		$data    = $this->call( 'GET', 'walls/setup' )->get_data();
		$this->assertArrayNotHasKey( 'secrets_available', $data, 'Passwords can always be saved: nothing to warn about.' );
		$this->assertContains(
			array(
				'id'   => $project,
				'name' => 'Garden Club',
			),
			$data['projects']
		);
	}

	public function test_test_answers_the_matches_or_the_wall_s_refusal(): void {
		$this->user();
		$wall    = $this->create();
		$account = $this->account();

		$this->answer = array(
			200,
			array(
				'api'      => 1,
				'version'  => '0.2.0',
				'accounts' => array(
					array(
						'network_key' => 'fedi',
						'handle'      => 'me@social.example',
						'label'       => 'Me',
					),
				),
			),
		);
		$response     = $this->call( 'POST', 'walls/' . $wall['id'] . '/test' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $account ), array_column( $response->get_data()['matched'], 'id' ) );

		$this->answer = array( 401, array( 'code' => 'incorrect_password' ) );
		$refused      = $this->call( 'POST', 'walls/' . $wall['id'] . '/test' );
		$this->assertSame( 502, $refused->get_status() );
		$this->assertStringContainsString( 'refused the user name or application password', (string) $refused->get_data()['message'] );
	}

	public function test_failures_and_retry(): void {
		$this->user();
		$wall      = $this->create();
		$broadcast = $this->broadcast( 'Hello walls' );
		$variant   = $this->variant( $broadcast, $this->account() );
		wp_update_post(
			array(
				'ID'          => $variant,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $variant, Log::meta_key( 'remote_id' ), 'https://social.example/objects/2' );
		update_post_meta( $variant, Log::meta_key( 'sent_at' ), '2026-11-10 08:00:00' );

		$this->answer = array( 422, array( 'message' => 'No such account there.' ) );
		Walls::push_now( $variant, (int) $wall['id'] );

		$failures = $this->call( 'GET', 'walls/failures' )->get_data();
		$this->assertCount( 1, $failures );
		$this->assertSame( $variant, $failures[0]['variant_id'] );
		$this->assertSame( 'Public site', $failures[0]['wall'] );
		$this->assertStringContainsString( 'No such account there.', $failures[0]['error'] );

		$retry = $this->call( 'POST', 'walls/' . $wall['id'] . '/retry', array( 'variant_id' => $variant ) );
		$this->assertSame( 200, $retry->get_status() );
		$this->assertSame( 1, $retry->get_data()['scheduled'] );
		$this->assertNotFalse( wp_next_scheduled( Walls::PUSH_HOOK, array( $variant, (int) $wall['id'] ) ) );
		$this->assertSame( array(), $this->call( 'GET', 'walls/failures' )->get_data(), 'Waiting again: no longer a failure.' );

		$this->assertSame( 404, $this->call( 'POST', 'walls/999/retry' )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', 'variants/' . $variant . '/walls' )->get_status(), 'The per-variant route is gone (no screen used it).' );
	}

	public function test_a_new_host_without_a_new_password_drops_the_saved_one(): void {
		$this->user();
		$wall = $this->create();

		$path = $this->call( 'POST', 'walls/' . $wall['id'], array( 'url' => 'https://wall.example/social' ) );
		$this->assertSame( 200, $path->get_status() );
		$this->assertTrue( $path->get_data()['password_saved'], 'Same host: the password stays.' );

		$moved = $this->call( 'POST', 'walls/' . $wall['id'], array( 'url' => 'https://elsewhere.example' ) );
		$this->assertSame( 200, $moved->get_status() );
		$this->assertFalse( $moved->get_data()['password_saved'], 'Another host: the password is gone.' );
		$this->assertFalse( Walls::has_password( (int) $wall['id'] ) );

		$this->answer = array( 200, array( 'api' => 1 ) );
		$test         = $this->call( 'POST', 'walls/' . $wall['id'] . '/test' );
		$this->assertSame( 400, $test->get_status(), 'Test sends nothing without a password.' );
		$this->assertSame( 'flaghoist_outbound_no_password', $test->get_data()['code'] );

		$both = $this->call(
			'POST',
			'walls/' . $wall['id'],
			array(
				'url'      => 'https://third.example',
				'password' => 'abcd efgh ijkl mnop qrst uvwx',
			)
		);
		$this->assertTrue( $both->get_data()['password_saved'], 'A new host with a new password keeps the new one.' );
	}
}
