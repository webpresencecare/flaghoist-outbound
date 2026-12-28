<?php
/**
 * On a single site (phpunit-single.xml.dist): the settings are the site's own (no network screen), and uninstall keeps
 * everything but the queue's events without the opt-in, and with it removes Outbound's data but never the timeline's
 * sent entries.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Outbound\Broadcasts;
use Flaghoist\Outbound\Contacts;
use Flaghoist\Outbound\Rest;
use Flaghoist\Outbound\Settings;
use Flaghoist\Outbound\Uninstall;
use Flaghoist\Outbound\Variants;

/**
 * Single site tests.
 */
class SingleSiteTest extends Outbound_TestCase {

	/**
	 * A sent variant and an unsent one, with their contact and broadcast.
	 *
	 * @return array<string, int>
	 */
	private function make_data(): array {
		$account   = $this->account();
		$contact   = $this->contact( 'Single site contact', array( array( $this->network(), 'single@social.example' ) ) );
		$broadcast = $this->broadcast( 'Single site {{contact:' . $contact . '}}' );
		$draft     = $this->variant( $broadcast, $account );
		$sent      = $this->variant( $broadcast, $account );
		wp_update_post(
			array(
				'ID'            => $sent,
				'post_status'   => 'publish',
				'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
				'edit_date'     => true,
			)
		);
		$this->assertSame( 'publish', get_post_status( $sent ) );
		return array(
			'contact'   => $contact,
			'broadcast' => $broadcast,
			'draft'     => $draft,
			'sent'      => $sent,
		);
	}

	public function test_settings_are_the_sites_own(): void {
		$this->assertFalse( is_multisite() );
		$this->assertFalse( Settings::network_wide() );
		$this->assertFalse( Settings::network_values()['delete_data'] );
		Settings::update_site( array( 'notify' => 'single@example.com' ) );
		$this->assertSame( 'single@example.com', Settings::notify_email() );
		Settings::update_site( array( 'notify' => '' ) );
		$this->assertSame( get_option( 'admin_email' ), Settings::notify_email() );
	}

	public function test_no_network_settings_route_on_a_single_site(): void {
		$GLOBALS['wp_rest_server'] = null;
		$this->user();
		$request = new WP_REST_Request( 'GET', '/' . Rest::REST_NAMESPACE . '/settings' );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$request = new WP_REST_Request( 'GET', '/' . Rest::REST_NAMESPACE . '/network-settings' );
		$this->assertNotSame( 200, rest_do_request( $request )->get_status() );
	}

	public function test_uninstall_keeps_everything_without_the_opt_in(): void {
		$data = $this->make_data();
		wp_schedule_event( time(), 'hourly', 'flaghoist_outbound_queue' );

		Uninstall::run();

		$this->assertFalse( wp_next_scheduled( 'flaghoist_outbound_queue' ), 'The queue stops in any case.' );
		$this->assertSame( Contacts::TYPE, get_post_type( $data['contact'] ) );
		$this->assertSame( Broadcasts::TYPE, get_post_type( $data['broadcast'] ) );
		$this->assertSame( 'draft', get_post_status( $data['draft'] ) );
	}

	public function test_uninstall_with_the_opt_in_keeps_the_wall_only(): void {
		$data = $this->make_data();
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		Settings::update_site( array( 'delete_data' => true ) );

		Uninstall::run();

		$this->assertNull( get_post( $data['contact'] ) );
		$this->assertNull( get_post( $data['broadcast'] ) );
		$this->assertNull( get_post( $data['draft'] ) );
		$this->assertSame( 'publish', get_post_status( $data['sent'] ) );
		$this->assertSame( '', get_post_meta( $data['sent'], Variants::META_BROADCAST, true ) );
		$this->assertSame( 'page', get_post_type( $page ) );
		$this->assertFalse( get_option( Settings::OPTION ) );
	}
}
