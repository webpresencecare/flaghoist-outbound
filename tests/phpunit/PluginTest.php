<?php
/**
 * Start-up and Outbound's place on Flaghoist Log's timeline: the plugin boots with Log, registers its post types, tags
 * and private statuses and its routes, and answers Log's hooks (the entry editor leaves unsent variants alone, an
 * account with variants still to go out stays active, an unsent variant's edit link opens the composer, a project or
 * network Outbound still uses cannot be deleted).
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Log\Accounts;
use Flaghoist\Log\Entry_Editor;
use Flaghoist\Log\Networks;
use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Workspaces;
use Flaghoist\Outbound\Admin;
use Flaghoist\Outbound\Broadcasts;
use Flaghoist\Outbound\Contacts;
use Flaghoist\Outbound\Log;
use Flaghoist\Outbound\Plugin;
use Flaghoist\Outbound\Rest;
use Flaghoist\Outbound\Statuses;
use Flaghoist\Outbound\Variants;

/**
 * @covers \Flaghoist\Outbound\Plugin
 * @covers \Flaghoist\Outbound\Statuses
 */
class PluginTest extends Outbound_TestCase {

	/**
	 * Gives a variant a status (and a date, for statuses that need one).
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

	public function test_boots_with_flaghoist_log(): void {
		$this->assertTrue( Log::available() );
		$this->assertSame( Post_Type::NAME, Log::post_type() );
		$this->assertNotFalse( has_action( 'init', array( Statuses::class, 'register' ) ) );
		$this->assertNotFalse( has_filter( 'flaghoist_log_entry_editor_applies', array( Statuses::class, 'entry_editor_applies' ) ) );
		$this->assertNotFalse( has_filter( 'flaghoist_log_can_retire_account', array( Statuses::class, 'can_retire_account' ) ) );
		$this->assertNotFalse( has_filter( 'flaghoist_log_workspace_other_uses', array( Broadcasts::class, 'count_project_uses' ) ) );
		$this->assertNotFalse( has_filter( 'flaghoist_log_network_other_uses', array( Contacts::class, 'count_network_uses' ) ) );
	}

	public function test_flaghoist_log_before_0_2_3_is_too_old(): void {
		$this->assertFalse( Log::available( '0.2.0' ), 'It used a WordPress API that no longer exists.' );
		$this->assertFalse( Log::available( '0.2.2' ), 'Pictures of private entries are protected from 0.2.3.' );
		$this->assertTrue( Log::available( '0.2.3' ) );
		$this->assertTrue( Log::available( '0.10.0' ) );
	}

	public function test_the_notice_names_the_version_needed(): void {
		$this->user( 'subscriber' );
		ob_start();
		Plugin::missing_log_notice();
		$this->assertSame( '', ob_get_clean(), 'Only for people who can change plugins.' );

		$admin = $this->user();
		grant_super_admin( $admin );
		ob_start();
		Plugin::missing_log_notice();
		$notice = (string) ob_get_clean();
		$this->assertStringContainsString( 'Flaghoist Log ' . Log::MIN_LOG_VERSION . ' or later', $notice );
		$this->assertStringContainsString( 'notice-warning', $notice );
	}

	public function test_post_types_tags_and_statuses_are_registered_and_private(): void {
		foreach ( array( Broadcasts::TYPE, Contacts::TYPE ) as $type ) {
			$object = get_post_type_object( $type );
			$this->assertInstanceOf( WP_Post_Type::class, $object, $type );
			$this->assertFalse( $object->public, $type );
			$this->assertFalse( $object->show_in_rest, $type );
		}
		$this->assertTrue( taxonomy_exists( Broadcasts::TAG ) );
		$this->assertFalse( get_taxonomy( Broadcasts::TAG )->public );

		$labels = Statuses::labels();
		foreach ( array( Variants::SCHEDULED, Variants::SENDING, Variants::REVIEW, Variants::MANUAL, Variants::FAILED ) as $status ) {
			$object = get_post_status_object( $status );
			$this->assertInstanceOf( stdClass::class, $object, $status );
			$this->assertFalse( $object->public, $status );
			$this->assertTrue( $object->private, $status );
			$this->assertSame( $labels[ $status ], $object->label );
			$this->assertLessThanOrEqual( 20, strlen( $status ), 'WordPress keeps 20 characters of a status.' );
		}
	}

	public function test_routes_are_registered(): void {
		$GLOBALS['wp_rest_server'] = null;
		$routes                    = rest_get_server()->get_routes( Rest::REST_NAMESPACE );
		foreach ( array( '/settings', '/variants', '/variants/filters', '/variants/(?P<id>\d+)', '/calendar', '/accounts', '/accounts/(?P<id>\d+)', '/accounts/(?P<id>\d+)/test', '/networks/(?P<id>\d+)' ) as $route ) {
			$this->assertArrayHasKey( '/' . Rest::REST_NAMESPACE . $route, $routes, $route );
		}
		foreach ( $routes as $route => $handlers ) {
			foreach ( $handlers as $handler ) {
				if ( isset( $handler['permission_callback'] ) ) {
					$this->assertNotSame( '__return_true', $handler['permission_callback'], "{$route} is open to anyone." );
				}
			}
		}
	}

	public function test_log_entry_editor_leaves_unsent_variants_to_the_composer(): void {
		$variant = $this->variant( $this->broadcast( 'Editor' ), $this->account() );
		$entry   = self::factory()->post->create(
			array(
				'post_type'   => Post_Type::NAME,
				'post_status' => 'publish',
			)
		);
		$this->assertFalse( Entry_Editor::applies( get_post( $variant ) ), 'An unsent variant is edited in the composer.' );
		$this->assertTrue( Entry_Editor::applies( get_post( $entry ) ), 'Any other wall entry: Log’s panels.' );
		$this->set_status( $variant, 'publish' );
		$this->assertTrue( Entry_Editor::applies( get_post( $variant ) ), 'Once sent it is an ordinary wall entry.' );
	}

	public function test_an_account_with_variants_still_to_go_out_cannot_be_retired(): void {
		$account   = $this->account();
		$broadcast = $this->broadcast( 'Pending' );
		$draft     = $this->variant( $broadcast, $account );
		$this->assertTrue( Accounts::set_retired( $account, true ), 'A draft is not on its way.' );
		$this->assertTrue( Accounts::set_retired( $account, false ) );

		$scheduled = $this->variant( $broadcast, $account );
		$this->set_status( $scheduled, Variants::SCHEDULED );
		$this->assertSame( 1, Variants::count_pending( $account ) );
		$this->assertWPError( Accounts::set_retired( $account, true ), 'A scheduled variant keeps its account active.' );
		$this->assertFalse( Log::account( $account )['retired'] );

		$this->set_status( $scheduled, 'publish' );
		$this->assertTrue( Accounts::set_retired( $account, true ), 'Sent: nothing left to go out.' );
		$this->assertSame( 'draft', get_post_status( $draft ) );
	}

	public function test_an_unsent_variants_edit_link_opens_the_composer(): void {
		$this->user();
		$broadcast = $this->broadcast( 'Edit link' );
		$variant   = $this->variant( $broadcast, $this->account() );
		$this->assertSame( Admin::composer_url( $broadcast, $variant ), get_edit_post_link( $variant, 'raw' ) );

		$this->set_status( $variant, 'publish' );
		$this->assertStringContainsString( 'post.php?post=' . $variant, (string) get_edit_post_link( $variant, 'raw' ), 'Sent: the wall’s own editor.' );
	}

	public function test_a_project_with_broadcasts_cannot_be_deleted(): void {
		$project = Workspaces::insert( array( 'name' => 'Project with a broadcast' ) );
		$this->assertIsInt( $project );
		$this->assertSame( 0, (int) apply_filters( 'flaghoist_log_workspace_other_uses', 0, $project ) );

		$broadcast = $this->broadcast( 'In a project', array( 'project_id' => $project ) );
		$this->assertSame( 1, (int) apply_filters( 'flaghoist_log_workspace_other_uses', 0, $project ) );
		$this->assertWPError( Workspaces::delete( $project ) );

		Broadcasts::delete( $broadcast );
		$this->assertTrue( Workspaces::delete( $project ) );
	}

	public function test_a_network_with_contact_handles_cannot_be_deleted(): void {
		$network = Networks::insert(
			array(
				'network_key' => 'handles-only',
				'label'       => 'Handles only',
			)
		);
		$this->assertIsInt( $network );
		$contact = $this->contact( 'Grace Hopper', array( array( $network, 'grace' ) ) );
		$this->assertSame( 1, (int) apply_filters( 'flaghoist_log_network_other_uses', 0, $network ) );
		$this->assertWPError( Networks::delete( $network ) );

		wp_delete_post( $contact, true );
		$this->assertSame( 0, (int) apply_filters( 'flaghoist_log_network_other_uses', 0, $network ) );
		$this->assertTrue( Networks::delete( $network ) );
	}
}
