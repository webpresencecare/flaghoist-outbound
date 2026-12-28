<?php
/**
 * Settings on a network: each site's own (reminder address, delete data), read and saved through REST by the site's
 * administrators; the network's (delete data everywhere) only when the plugin is active for the whole network, by
 * network administrators.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Outbound\Rest;
use Flaghoist\Outbound\Settings;

/**
 * @covers \Flaghoist\Outbound\Settings
 * @covers \Flaghoist\Outbound\Rest
 */
class SettingsTest extends Outbound_TestCase {

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null;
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

	public function test_defaults(): void {
		$this->assertSame(
			array(
				'delete_data' => false,
				'notify'      => '',
			),
			Settings::site_values()
		);
		$this->assertFalse( Settings::delete_data() );
		$this->assertSame( get_option( 'admin_email' ), Settings::notify_email(), 'Empty: the site’s administration address.' );
	}

	public function test_site_settings_through_rest(): void {
		$this->user();
		$response = $this->call(
			'POST',
			'settings',
			array(
				'notify'      => 'reminders@example.com',
				'delete_data' => true,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'delete_data' => true,
				'notify'      => 'reminders@example.com',
			),
			$response->get_data()
		);
		$this->assertSame( 'reminders@example.com', Settings::notify_email() );
		$this->assertTrue( Settings::delete_data() );
		$this->assertSame( $response->get_data(), $this->call( 'GET', 'settings' )->get_data() );

		// Not an address: none (the site's is used); fields left out stay.
		$this->call( 'POST', 'settings', array( 'notify' => 'not an address' ) );
		$this->assertSame( '', Settings::site_values()['notify'] );
		$this->assertTrue( Settings::site_values()['delete_data'] );
		$this->assertSame( get_option( 'admin_email' ), Settings::notify_email() );

		$this->assertSame( 400, $this->call( 'POST', 'settings', array( 'notify' => str_repeat( 'a', 250 ) . '@example.com' ) )->get_status() );
	}

	public function test_site_settings_are_refused_to_editors_and_visitors(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', 'settings' )->get_status() );
		$this->user( 'editor' );
		$this->assertSame( 403, $this->call( 'POST', 'settings', array( 'delete_data' => true ) )->get_status() );
		$this->assertFalse( Settings::site_values()['delete_data'] );
	}

	public function test_each_site_keeps_its_own_settings(): void {
		Settings::update_site( array( 'notify' => 'main@example.com' ) );
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		$this->assertSame( '', Settings::site_values()['notify'] );
		Settings::update_site( array( 'delete_data' => true ) );
		restore_current_blog();
		$this->assertFalse( Settings::site_values()['delete_data'] );
		$this->assertSame( 'main@example.com', Settings::site_values()['notify'] );
	}

	public function test_network_settings_only_when_network_wide(): void {
		$id = $this->user();
		grant_super_admin( $id );
		$this->assertSame( 404, $this->call( 'GET', 'network-settings' )->get_status(), 'Activated site by site: no network screen.' );

		$this->activate_for_network();
		$this->assertTrue( Settings::network_wide() );
		$response = $this->call( 'POST', 'network-settings', array( 'delete_data' => true ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'delete_data' => true ), $response->get_data() );
		$this->assertTrue( Settings::network_values()['delete_data'] );
		$this->assertTrue( Settings::delete_data(), 'The network’s choice covers every site.' );
		revoke_super_admin( $id );
	}

	public function test_network_settings_are_refused_to_site_administrators(): void {
		$this->activate_for_network();
		$this->user();
		$this->assertSame( 403, $this->call( 'POST', 'network-settings', array( 'delete_data' => true ) )->get_status() );
		$this->assertFalse( Settings::network_values()['delete_data'] );
	}
}
