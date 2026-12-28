<?php
/**
 * The Accounts routes: who may use them; networks' and accounts' publishing settings saved; connection details
 * accepted, kept by Flaghoist Log and never answered back (only which ones are saved); Test connection's refusals.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Log\Accounts;
use Flaghoist\Outbound\Log;
use Flaghoist\Outbound\Publishing;
use Flaghoist\Outbound\Rest;
use Flaghoist\Outbound\Rest_Accounts;

/**
 * @covers \Flaghoist\Outbound\Rest_Accounts
 */
class AccountsRestTest extends Outbound_TestCase {

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null;
		$this->user();
	}

	/**
	 * Sends a request to one of the plugin's routes.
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
	 * One account of the list answer.
	 *
	 * @param int $id Account id.
	 * @return array<string, mixed>
	 */
	private function listed( int $id ): array {
		$response = $this->call( 'GET', 'accounts' );
		$this->assertSame( 200, $response->get_status() );
		foreach ( $response->get_data()['accounts'] as $account ) {
			if ( $id === $account['id'] ) {
				return $account;
			}
		}
		$this->fail( "Account {$id} is not listed." );
	}

	public function test_visitors_and_editors_are_refused(): void {
		$account = $this->account();
		$network = $this->network();
		$routes  = array(
			array( 'GET', 'accounts', array() ),
			array( 'POST', 'networks/' . $network, array( 'char_limit' => 10 ) ),
			array( 'POST', 'accounts/' . $account, array( 'access_token' => 'refused' ) ),
			array( 'POST', 'accounts/' . $account . '/test', array() ),
		);
		wp_set_current_user( 0 );
		foreach ( $routes as list( $method, $route, $body ) ) {
			$this->assertSame( 401, $this->call( $method, $route, $body )->get_status(), "Visitor, {$method} {$route}." );
		}
		$this->user( 'editor' );
		foreach ( $routes as list( $method, $route, $body ) ) {
			$this->assertSame( 403, $this->call( $method, $route, $body )->get_status(), "Editor, {$method} {$route}." );
		}
		$this->assertSame( array(), Log::connection( $account ), 'Nothing saved by a refused request.' );
	}

	public function test_lists_networks_and_accounts_retired_ones_included(): void {
		$network = $this->network( array(), array( 'char_limit' => 500 ) );
		$active  = $this->account( array( 'label' => 'Listed, in use' ) );
		$retired = $this->account(
			array(
				'label'  => 'Listed, retired',
				'handle' => 'old@social.example',
			)
		);
		$this->assertTrue( Accounts::set_retired( $retired, true ) );

		$data = $this->call( 'GET', 'accounts' )->get_data();
		$this->assertArrayNotHasKey( 'secrets_available', $data, 'Secrets are always available: nothing to warn about.' );
		$networks = array_column( $data['networks'], null, 'id' );
		$this->assertSame( 500, $networks[ $network ]['char_limit'] );
		$this->assertSame( 'fediverse', $networks[ $network ]['protocol'] );
		$this->assertGreaterThanOrEqual( 2, $networks[ $network ]['account_count'] );

		$this->assertFalse( $this->listed( $active )['retired'] );
		$old = $this->listed( $retired );
		$this->assertTrue( $old['retired'] );
		$this->assertSame( 'manual', $old['connection'] );
		$this->assertSame( array( 'server', 'access_token' ), $old['fields'] );
		$this->assertSame(
			array(
				'server'       => false,
				'access_token' => false,
			),
			$old['saved']
		);
		$this->assertSame( 500, $old['limit'], 'The network’s limit when the account has none.' );
	}

	public function test_network_settings_are_saved_and_checked(): void {
		$network  = $this->network();
		$response = $this->call(
			'POST',
			'networks/' . $network,
			array(
				'char_limit' => 500,
				'image_size' => '1080x1080',
				'mentions'   => true,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'char_limit' => 500,
				'image_size' => '1080x1080',
				'mentions'   => true,
			),
			Publishing::network( $network )
		);
		$this->assertSame( 500, $response->get_data()['char_limit'] );

		$this->assertSame( 400, $this->call( 'POST', 'networks/' . $network, array( 'image_size' => 'large' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', 'networks/' . $network, array( 'char_limit' => -1 ) )->get_status() );
		$this->assertSame( '1080x1080', Publishing::network( $network )['image_size'], 'A refused request changes nothing.' );
		$this->assertSame( 404, $this->call( 'POST', 'networks/999999', array( 'char_limit' => 1 ) )->get_status() );

		$this->call( 'POST', 'networks/' . $network, array( 'mentions' => false ) );
		$this->assertFalse( Publishing::network( $network )['mentions'] );
		$this->assertSame( 500, Publishing::network( $network )['char_limit'], 'Fields left out stay.' );
	}

	public function test_connection_details_are_saved_by_log_and_never_answered(): void {
		$account  = $this->account();
		$token    = 'secret-token-' . wp_generate_password( 12, false );
		$response = $this->call(
			'POST',
			'accounts/' . $account,
			array(
				'connection'   => 'automated',
				'char_limit'   => 450,
				'server'       => 'https://mastodon.example',
				'access_token' => $token,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringNotContainsString( $token, (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame(
			array(
				'server'       => true,
				'access_token' => true,
			),
			$response->get_data()['saved']
		);
		$this->assertSame( array(), $response->get_data()['missing'] );
		$this->assertTrue( $response->get_data()['automated'] );
		$this->assertSame( $token, Log::connection( $account )['access_token'], 'Kept in Log’s connection details.' );
		$this->assertSame( 'https://mastodon.example', Log::connection( $account )['server'] );
		$this->assertSame( 'automated', Publishing::account( $account )['connection'] );
		$this->assertSame( 450, Publishing::char_limit( $account ) );

		$list = (string) wp_json_encode( $this->call( 'GET', 'accounts' )->get_data() );
		$this->assertStringNotContainsString( $token, $list );

		// Fields left out stay; an empty one is forgotten.
		$this->call( 'POST', 'accounts/' . $account, array( 'char_limit' => 0 ) );
		$this->assertSame( $token, Log::connection( $account )['access_token'] );
		$forgotten = $this->call( 'POST', 'accounts/' . $account, array( 'access_token' => '' ) )->get_data();
		$this->assertArrayNotHasKey( 'access_token', Log::connection( $account ) );
		$this->assertFalse( $forgotten['saved']['access_token'] );
		$this->assertSame( array( 'access_token' ), $forgotten['missing'] );
		$this->assertFalse( $forgotten['automated'] );
	}

	public function test_another_server_without_a_new_token_drops_the_saved_one(): void {
		$account = $this->account(
			array(),
			array( 'connection' => 'automated' ),
			array(
				'server'       => 'https://mastodon.example',
				'access_token' => 'made-for-mastodon-example',
			)
		);
		$this->call( 'POST', 'accounts/' . $account, array( 'server' => 'Mastodon.example/' ) );
		$this->assertSame( 'made-for-mastodon-example', Log::connection( $account )['access_token'] ?? '', 'Same host: the token stays.' );

		$moved = $this->call( 'POST', 'accounts/' . $account, array( 'server' => 'https://elsewhere.example' ) );
		$this->assertSame( 200, $moved->get_status() );
		$this->assertArrayNotHasKey( 'access_token', Log::connection( $account ), 'Another host: the token is gone.' );
		$this->assertFalse( $moved->get_data()['saved']['access_token'] );
		$this->assertSame( 'https://elsewhere.example', Log::connection( $account )['server'] );

		$both = $this->call(
			'POST',
			'accounts/' . $account,
			array(
				'server'       => 'https://third.example',
				'access_token' => 'made-for-third-example',
			)
		);
		$this->assertTrue( $both->get_data()['saved']['access_token'], 'A new server with a new token keeps the new one.' );

		$refused = $this->call( 'POST', 'accounts/' . $account, array( 'server' => 'http://plain.example' ) );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'made-for-third-example', Log::connection( $account )['access_token'] ?? '', 'A refused server changes nothing.' );
	}

	public function test_new_details_reset_the_last_test(): void {
		$account = $this->account(
			array(),
			array(
				'connection'   => 'automated',
				'status'       => 'connected',
				'connected_at' => '2026-01-02 03:04:05',
			),
			array(
				'server'       => 'https://mastodon.example',
				'access_token' => 'first',
			)
		);
		$this->call( 'POST', 'accounts/' . $account, array( 'char_limit' => 300 ) );
		$this->assertSame( 'connected', Publishing::account( $account )['status'], 'Other settings keep the last test.' );
		$this->call( 'POST', 'accounts/' . $account, array( 'access_token' => 'second' ) );
		$this->assertSame( '', Publishing::account( $account )['status'] );
		$this->assertSame( '', Publishing::account( $account )['connected_at'] );
	}

	public function test_protocol_fields_and_checks(): void {
		$linkedin = $this->network(
			array(
				'network_key' => 'linkedin',
				'label'       => 'LinkedIn',
				'publisher'   => 'linkedin',
			)
		);
		$account  = $this->account(
			array(
				'network_id' => $linkedin,
				'label'      => 'Me on LinkedIn',
				'handle'     => 'me',
			)
		);
		$response = $this->call(
			'POST',
			'accounts/' . $account,
			array(
				'connection'    => 'automated',
				'access_token'  => 'li-token',
				'author_urn'    => 'urn:li:person:AbC123',
				'token_expires' => '2030-06-01',
				// Not a LinkedIn field: ignored.
				'server'        => 'https://elsewhere.example',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'urn:li:person:AbC123', $data['author_urn'] );
		$this->assertSame( '2030-06-01', $data['token_expires'] );
		$this->assertSame( '2030-06-01 00:00:00', Publishing::account( $account )['token_expires'] );
		$this->assertSame(
			array(
				'access_token' => true,
				'author_urn'   => true,
			),
			$data['saved']
		);
		$this->assertArrayNotHasKey( 'server', Log::connection( $account ) );
		$this->assertSame( array( 'access_token' ), Rest_Accounts::secret_fields( 'linkedin' ) );

		$this->assertSame( 400, $this->call( 'POST', 'accounts/' . $account, array( 'connection' => 'sometimes' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', 'accounts/' . $account, array( 'author_urn' => 'me' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', 'accounts/' . $account, array( 'token_expires' => 'soon' ) )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', 'accounts/999999', array( 'char_limit' => 1 ) )->get_status() );
	}

	public function test_a_bad_server_address_is_refused_with_logs_reason(): void {
		$account  = $this->account();
		$response = $this->call( 'POST', 'accounts/' . $account, array( 'server' => 'http://plain.example' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'flaghoist_log_invalid_server', $this->code( $response ) );
		$this->assertSame( array(), Log::connection( $account ) );
	}

	public function test_test_connection_refusals(): void {
		$manual = $this->account( array( 'label' => 'Posted by hand' ) );
		$this->assertSame( 'flaghoist_outbound_manual_account', $this->code( $this->call( 'POST', 'accounts/' . $manual . '/test' ) ) );

		$incomplete = $this->account( array( 'label' => 'Incomplete' ), array( 'connection' => 'automated' ) );
		$response   = $this->call( 'POST', 'accounts/' . $incomplete . '/test' );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'flaghoist_outbound_incomplete', $this->code( $response ) );
		$this->assertSame( array( 'server', 'access_token' ), $response->get_data()['data']['missing'] );

		$retired = $this->account( array( 'label' => 'Retired one' ), array( 'connection' => 'automated' ) );
		$this->assertTrue( Accounts::set_retired( $retired, true ) );
		$this->assertSame( 'flaghoist_outbound_retired', $this->code( $this->call( 'POST', 'accounts/' . $retired . '/test' ) ) );

		$none    = $this->network(
			array(
				'network_key' => 'by-hand',
				'label'       => 'By hand',
				'publisher'   => '',
			)
		);
		$nowhere = $this->account(
			array(
				'network_id' => $none,
				'label'      => 'No protocol',
				'handle'     => 'me',
			),
			array( 'connection' => 'automated' )
		);
		$this->assertSame( 'flaghoist_outbound_no_protocol', $this->code( $this->call( 'POST', 'accounts/' . $nowhere . '/test' ) ) );

		$ready = $this->account(
			array( 'label' => 'Ready' ),
			array( 'connection' => 'automated' ),
			array(
				'server'       => 'https://mastodon.example',
				'access_token' => 'token',
			)
		);
		set_transient( Rest_Accounts::TEST_LOCK . $ready, 1, Rest_Accounts::TEST_PAUSE );
		$paused = $this->call( 'POST', 'accounts/' . $ready . '/test' );
		$this->assertSame( 429, $paused->get_status(), 'Tested a moment ago: no new request to the service.' );
		$this->assertSame( 404, $this->call( 'POST', 'accounts/999999/test' )->get_status() );
	}
}
