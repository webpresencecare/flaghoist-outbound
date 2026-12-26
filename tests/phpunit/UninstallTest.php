<?php
/**
 * Uninstall on a network: the queue's events always go; the data only with the opt-in (a site's covers that site, the
 * network's covers every site). Sent variants stay on the timeline without Outbound's fields; Log's accounts and their
 * connection details stay; Outbound's own secrets, options and transients go.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Outbound\Broadcasts;
use Flaghoist\Outbound\Contacts;
use Flaghoist\Outbound\Log;
use Flaghoist\Outbound\Plugin;
use Flaghoist\Outbound\Publishing;
use Flaghoist\Outbound\Scheduler;
use Flaghoist\Outbound\Schema;
use Flaghoist\Outbound\Secrets;
use Flaghoist\Outbound\Settings;
use Flaghoist\Outbound\Uninstall;
use Flaghoist\Outbound\Updater;
use Flaghoist\Outbound\Variants;
use Flaghoist\Outbound\Walls;

/**
 * @covers \Flaghoist\Outbound\Uninstall
 */
class UninstallTest extends Outbound_TestCase {

	/**
	 * Gives a variant a status and a date.
	 *
	 * @param int    $id     Variant id.
	 * @param string $status Status.
	 * @return void
	 */
	private function set_status( int $id, string $status ): void {
		$time = time() + ( 'publish' === $status ? -HOUR_IN_SECONDS : DAY_IN_SECONDS );
		wp_update_post(
			array(
				'ID'            => $id,
				'post_status'   => $status,
				'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $time ) ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $time ),
				'edit_date'     => true,
			)
		);
		$this->assertSame( $status, get_post_status( $id ) );
	}

	/**
	 * Everything Outbound keeps on the current site, and what it shares with Log.
	 *
	 * @return array<string, int>
	 */
	private function make_data(): array {
		$network   = $this->network( array(), array( 'char_limit' => 500 ) );
		$account   = $this->account(
			array( 'network_id' => $network ),
			array(
				'connection' => 'automated',
				'char_limit' => 400,
			),
			array(
				'server'       => 'https://mastodon.example',
				'access_token' => 'log-token',
			)
		);
		$contact   = $this->contact( 'Ada Lovelace', array( array( $network, 'ada@social.example' ) ) );
		$broadcast = $this->broadcast( 'Hello {{contact:' . $contact . '}}', array( 'tags' => array( 'uninstall-tag' ) ) );
		$draft     = $this->variant( $broadcast, $account );
		$scheduled = $this->variant( $broadcast, $account );
		$this->set_status( $scheduled, Variants::SCHEDULED );
		$sent = $this->variant( $broadcast, $account, array( 'first_comment' => 'A first comment' ) );
		$this->set_status( $sent, 'publish' );
		$trashed_sent = $this->variant( $broadcast, $account );
		$this->set_status( $trashed_sent, 'publish' );
		wp_trash_post( $trashed_sent );
		$trashed_draft = $this->variant( $broadcast, $account );
		wp_trash_post( $trashed_draft );
		// Sent, put in the trash, restored: WordPress makes it a draft; the time it went out is still on it.
		$restored_sent = $this->variant( $broadcast, $account );
		$this->set_status( $restored_sent, 'publish' );
		update_post_meta( $restored_sent, Log::meta_key( 'sent_at' ), gmdate( 'Y-m-d H:i:s' ) );
		wp_trash_post( $restored_sent );
		wp_untrash_post( $restored_sent );
		$this->assertSame( 'draft', get_post_status( $restored_sent ) );
		return array(
			'network'       => $network,
			'account'       => $account,
			'contact'       => $contact,
			'broadcast'     => $broadcast,
			'draft'         => $draft,
			'scheduled'     => $scheduled,
			'sent'          => $sent,
			'trashed_sent'  => $trashed_sent,
			'trashed_draft' => $trashed_draft,
			'restored_sent' => $restored_sent,
		);
	}

	public function test_without_the_opt_in_only_the_events_the_release_cache_and_the_passwords_go(): void {
		$data = $this->make_data();
		$wall = array(
			'id'      => 7,
			'address' => 'https://other.example',
		);
		update_option( Walls::OPTION, array( $wall ) );
		$this->assertTrue( Secrets::set( Walls::secret_name( 7 ), 'wall-password' ) );
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		$this->assertTrue( Secrets::set( Walls::secret_name( 2 ), 'another-password' ) );
		restore_current_blog();
		wp_schedule_event( time(), 'hourly', 'flaghoist_outbound_queue' );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'flaghoist_outbound_retry', array( $data['scheduled'] ) );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'flaghoist_outbound_push', array( $data['sent'], 'wall' ) );
		set_site_transient( Updater::CACHE, array( 'status' => 'ok' ), HOUR_IN_SECONDS );

		Uninstall::run();

		$this->assertFalse( wp_next_scheduled( 'flaghoist_outbound_queue' ) );
		$this->assertFalse( wp_next_scheduled( 'flaghoist_outbound_retry', array( $data['scheduled'] ) ) );
		$this->assertFalse( wp_next_scheduled( 'flaghoist_outbound_push', array( $data['sent'], 'wall' ) ) );
		$this->assertFalse( get_site_transient( Updater::CACHE ) );
		$this->assertSame( Contacts::TYPE, get_post_type( $data['contact'] ) );
		$this->assertSame( Broadcasts::TYPE, get_post_type( $data['broadcast'] ) );
		$this->assertSame( 'draft', get_post_status( $data['draft'] ) );
		$this->assertSame( Variants::SCHEDULED, get_post_status( $data['scheduled'] ) );
		$this->assertSame( 500, Publishing::network( $data['network'] )['char_limit'] );
		$this->assertNotEmpty( Contacts::handles( $data['contact'] ) );

		// A credential never outlives the plugin: the passwords go on every site, the timelines stay with the data.
		$this->assertFalse( get_option( Secrets::option( Walls::secret_name( 7 ) ) ) );
		$this->assertSame( array( $wall ), get_option( Walls::OPTION ) );
		$this->assertFalse( Walls::has_password( 7 ) );
		$this->assertSame( 'log-token', Log::connection( $data['account'] )['access_token'], 'Log’s connection details are Log’s.' );
		switch_to_blog( $site );
		$this->assertFalse( get_option( Secrets::option( Walls::secret_name( 2 ) ) ) );
		restore_current_blog();
	}

	public function test_with_the_opt_in_the_sites_data_goes_and_the_wall_stays(): void {
		$data = $this->make_data();
		$tag  = term_exists( 'uninstall-tag', Broadcasts::TAG );
		$this->assertNotEmpty( $tag );
		update_option( Walls::OPTION, array( array( 'id' => 7 ) ) );
		$this->assertTrue( Secrets::set( 'wall-7', 'wall-password' ) );
		$this->assertTrue( Secrets::set( 'other-thing', 'another' ) );
		update_option( 'flaghoist_outbound_extra', 'x' );
		set_transient( 'flaghoist_outbound_cache', 'x', HOUR_IN_SECONDS );
		update_option( 'flaghoist_unrelated_option', 'kept' );
		Settings::update_site(
			array(
				'delete_data' => true,
				'notify'      => 'me@example.com',
			)
		);

		Uninstall::run();

		$this->assertNull( get_post( $data['contact'] ) );
		$this->assertNull( get_post( $data['broadcast'] ) );
		$this->assertNull( get_post( $data['draft'] ) );
		$this->assertNull( get_post( $data['scheduled'] ) );
		$this->assertNull( get_post( $data['trashed_draft'] ), 'An unsent variant in the trash goes too.' );
		$this->assertNull( term_exists( 'uninstall-tag', Broadcasts::TAG ) );

		// The sent variants are the timeline's: they stay, with Log's fields, without Outbound's.
		$this->assertSame( 'publish', get_post_status( $data['sent'] ) );
		$this->assertSame( 'trash', get_post_status( $data['trashed_sent'] ), 'A sent entry in the trash is still the wall’s.' );
		$this->assertSame( 'draft', get_post_status( $data['restored_sent'] ), 'A sent entry restored from the trash is still the wall’s.' );
		$this->assertSame( Uninstall::SENT_AT_META, Log::meta_key( 'sent_at' ) );
		$this->assertSame( Variants::group( $data['broadcast'] ), get_post_meta( $data['sent'], Log::meta_key( 'group' ), true ), '“Also posted to” keeps working.' );
		$this->assertSame( $data['account'], Log::account_of( $data['sent'] ) );
		$this->assertSame( '', get_post_meta( $data['sent'], Variants::META_BROADCAST, true ) );
		$this->assertSame( '', get_post_meta( $data['sent'], Variants::META_FIRST_COMMENT, true ) );

		// Log's networks and accounts stay, with their connection details, without Outbound's settings.
		$this->assertNotNull( Log::account( $data['account'] ) );
		$this->assertNotNull( Log::network( $data['network'] ) );
		foreach ( Publishing::ACCOUNT_META as $key ) {
			$this->assertSame( '', get_term_meta( $data['account'], $key, true ), $key );
		}
		foreach ( Publishing::NETWORK_META as $key ) {
			$this->assertSame( '', get_term_meta( $data['network'], $key, true ), $key );
		}
		$this->assertSame( 'log-token', Log::connection( $data['account'] )['access_token'], 'Log’s connection details are Log’s.' );

		// Outbound's secrets, options and transients go; nothing else.
		$this->assertFalse( get_option( Secrets::option( 'wall-7' ) ) );
		$this->assertFalse( get_option( Secrets::option( 'other-thing' ) ) );
		$this->assertFalse( get_option( Settings::OPTION ) );
		$this->assertFalse( get_option( Schema::VERSION_OPTION ) );
		$this->assertFalse( get_option( Walls::OPTION ) );
		$this->assertFalse( get_option( 'flaghoist_outbound_extra' ) );
		$this->assertFalse( get_transient( 'flaghoist_outbound_cache' ) );
		$this->assertSame( 'kept', get_option( 'flaghoist_unrelated_option' ) );
	}

	public function test_a_sites_opt_in_covers_that_site_only(): void {
		$here = $this->contact( 'Here' );
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		Schema::install();
		$there = $this->contact( 'There' );
		restore_current_blog();

		Settings::update_site( array( 'delete_data' => true ) );
		Uninstall::run();

		$this->assertNull( get_post( $here ) );
		switch_to_blog( $site );
		$this->assertSame( Contacts::TYPE, get_post_type( $there ), 'The other site did not opt in.' );
		restore_current_blog();
	}

	/**
	 * Whether a site's handles table can be read.
	 *
	 * @param int $site Site id.
	 * @return bool
	 */
	private function has_handles_table( int $site ): bool {
		global $wpdb;
		$table    = $wpdb->get_blog_prefix( $site ) . 'flaghoist_outbound_handles';
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( "SELECT 1 FROM `{$table}` LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a test's own table name.
		$found = '' === $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );
		return $found;
	}

	public function test_a_site_deleted_from_the_network_takes_its_handles_table_with_it(): void {
		$this->assertNotFalse( has_filter( 'wpmu_drop_tables', array( Schema::class, 'drop_with_site' ) ) );
		$other = self::factory()->blog->create();
		$site  = self::factory()->blog->create();
		foreach ( array( $other, $site ) as $blog ) {
			switch_to_blog( $blog );
			Schema::install();
			restore_current_blog();
			$this->assertTrue( $this->has_handles_table( $blog ) );
		}

		$this->assertInstanceOf( WP_Site::class, wp_delete_site( $site ) );

		$this->assertFalse( $this->has_handles_table( $site ) );
		$this->assertTrue( $this->has_handles_table( $other ), 'Only the deleted site’s table.' );
		$this->assertTrue( $this->has_handles_table( get_current_blog_id() ) );
	}

	public function test_a_contact_another_plugin_keeps_does_not_stop_the_uninstall(): void {
		$kept = $this->contact( 'Kept by another plugin' );
		$gone = $this->contact( 'Gone' );
		$keep = static fn( $delete, $post ) => $post instanceof WP_Post && $kept === $post->ID ? false : $delete;
		add_filter( 'pre_delete_post', $keep, 10, 2 );
		Settings::update_site( array( 'delete_data' => true ) );

		Uninstall::run(); // Before the fix, the same refused post came back on every pass, forever.

		remove_filter( 'pre_delete_post', $keep, 10 );
		$this->assertNull( get_post( $gone ) );
		$this->assertSame( Contacts::TYPE, get_post_type( $kept ) );
	}

	public function test_network_deactivation_stops_the_queue_on_every_site_and_forgets_the_network_setting(): void {
		$this->activate_for_network();
		$site = self::factory()->blog->create();
		foreach ( array( get_current_blog_id(), $site ) as $blog ) {
			switch_to_blog( $blog );
			Scheduler::schedule();
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, Scheduler::RETRY_HOOK, array( 5 ) );
			restore_current_blog();
		}
		Settings::update_network( array( 'delete_data' => true ) );

		Plugin::deactivate( true );

		foreach ( array( get_current_blog_id(), $site ) as $blog ) {
			switch_to_blog( $blog );
			$this->assertFalse( wp_next_scheduled( Scheduler::HOOK ), 'Site ' . $blog );
			$this->assertFalse( wp_next_scheduled( Scheduler::RETRY_HOOK, array( 5 ) ), 'Site ' . $blog );
			restore_current_blog();
		}
		$this->assertFalse( get_site_option( Settings::NETWORK_OPTION ), 'A later uninstall site by site follows each site’s own choice.' );
	}

	public function test_a_site_deactivation_stops_that_site_only(): void {
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		Scheduler::schedule();
		restore_current_blog();
		Scheduler::schedule();
		Settings::update_network( array( 'delete_data' => true ) );

		Plugin::deactivate( false );

		$this->assertFalse( wp_next_scheduled( Scheduler::HOOK ) );
		switch_to_blog( $site );
		$this->assertNotFalse( wp_next_scheduled( Scheduler::HOOK ) );
		Scheduler::unschedule();
		restore_current_blog();
		$this->assertTrue( Settings::network_values()['delete_data'] );
	}

	public function test_the_networks_opt_in_covers_every_site(): void {
		$this->activate_for_network();
		$here = $this->contact( 'Here' );
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		Schema::install();
		$there = $this->contact( 'There' );
		restore_current_blog();

		Settings::update_network( array( 'delete_data' => true ) );
		Uninstall::run();

		$this->assertNull( get_post( $here ) );
		switch_to_blog( $site );
		$this->assertNull( get_post( $there ) );
		restore_current_blog();
		$this->assertFalse( get_site_option( Settings::NETWORK_OPTION ) );
	}
}
