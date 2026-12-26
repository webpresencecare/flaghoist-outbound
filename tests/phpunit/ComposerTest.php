<?php
/**
 * The composer's routes: setup, broadcasts and their variants, previews, the @ search, link cards, adding accounts,
 * translations, saving and scheduling variants, and who may use them.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Log\Accounts;
use Flaghoist\Outbound\Broadcasts;
use Flaghoist\Outbound\Contacts;
use Flaghoist\Outbound\Graphemes;
use Flaghoist\Outbound\Log;
use Flaghoist\Outbound\Mentions;
use Flaghoist\Outbound\Rest_Composer;
use Flaghoist\Outbound\Sender;
use Flaghoist\Outbound\Variants;

/**
 * Composer tests.
 */
class ComposerTest extends Outbound_TestCase {

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Calls a route of the plugin.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route under the namespace.
	 * @param array<string, mixed> $params Parameters.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/flaghoist-outbound/v1' . $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A Bluesky account.
	 *
	 * @param string $label  Label.
	 * @param string $handle Handle.
	 * @return int
	 */
	private function bluesky_account( string $label = 'Me on Bluesky', string $handle = 'me.example' ): int {
		return $this->account(
			array(
				'label'      => $label,
				'handle'     => $handle,
				'network_id' => $this->bluesky(),
			)
		);
	}

	/**
	 * A Fediverse account on a network that takes mentions.
	 *
	 * @param string $label Label.
	 * @return int
	 */
	private function fedi_account( string $label = 'Me on the Fediverse' ): int {
		return $this->account(
			array(
				'label'      => $label,
				'network_id' => $this->network( array(), array( 'mentions' => true ) ),
			)
		);
	}

	/**
	 * Makes a variant look sent, without running any sending hook.
	 *
	 * @param int $id Variant id.
	 * @return void
	 */
	private function mark_sent( int $id ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a status change without the sending hooks; the cache is cleaned next.
		clean_post_cache( $id );
		update_post_meta( $id, Log::meta_key( 'remote_url' ), 'https://bsky.app/profile/me.example/post/1' );
	}

	public function test_setup_lists_active_accounts_with_what_their_variants_take(): void {
		$this->user();
		$active  = $this->bluesky_account();
		$retired = $this->fedi_account( 'Old account' );
		$this->assertTrue( Accounts::set_retired( $retired, true ) );

		$response = $this->call( 'GET', '/composer' );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$ids  = array_column( $data['accounts'], 'id' );
		$this->assertContains( $active, $ids );
		$this->assertNotContains( $retired, $ids );
		$row = $data['accounts'][ array_search( $active, $ids, true ) ];
		$this->assertSame( 300, $row['char_limit'] );
		$this->assertTrue( $row['style']['char_limit'] );
		$this->assertTrue( $row['first_comment'] );
		$this->assertIsInt( $row['max_images'] );
		$this->assertContains( $this->project(), array_column( $data['projects'], 'id' ) );
		$this->assertIsString( $data['language'] );
	}

	public function test_network_and_account_in_an_account_title_is_a_text_of_its_own_for_translators(): void {
		$account = (array) Log::account( $this->account( array( 'label' => 'Titled account' ) ) );
		$this->assertSame( 'Fediverse: Titled account', Rest_Composer::account_data( $account )['title'] );

		// "%1$s: %2$s" means other things elsewhere (a network and a handle, an account and its test result).
		add_filter(
			'gettext_with_context_flaghoist-outbound',
			static fn ( string $translation, string $text, string $context ): string => 'network and account' === $context && '%1$s: %2$s' === $text ? '%2$s on %1$s' : $translation,
			10,
			3
		);
		$this->assertSame( 'Titled account on Fediverse', Rest_Composer::account_data( $account )['title'] );
	}

	public function test_a_new_broadcast_makes_a_draft_variant_per_account(): void {
		$this->user();
		$bluesky = $this->bluesky_account();
		$fedi    = $this->fedi_account();

		$response = $this->call(
			'POST',
			'/broadcasts',
			array(
				'text'        => 'Off to the harvest',
				'account_ids' => array( $bluesky, $fedi ),
				'tags'        => array( 'harvest', 'ridge' ),
				'language'    => 'en',
			)
		);
		$this->assertSame( 201, $response->get_status() );
		$data      = $response->get_data();
		$broadcast = Broadcasts::get( $data['broadcast']['id'] );
		$this->assertNotNull( $broadcast );
		$this->assertSame( 'Off to the harvest', $broadcast['text'] );
		$this->assertSame( 'en', $broadcast['language'] );
		$this->assertSame( $this->project(), $broadcast['project_id'] );
		$this->assertEqualsCanonicalizing( array( 'harvest', 'ridge' ), $broadcast['tags'] );

		$variants = Variants::of_broadcast( $broadcast['id'] );
		$this->assertCount( 2, $variants );
		$this->assertSame( $variants[0], $data['variant_id'] );
		$this->assertEqualsCanonicalizing( array( $bluesky, $fedi ), array_map( array( Log::class, 'account_of' ), $variants ) );
		foreach ( $variants as $variant ) {
			$this->assertSame( 'draft', get_post_status( $variant ) );
			$this->assertSame( 'Off to the harvest', get_post_field( 'post_content', $variant ) );
		}
	}

	public function test_a_new_broadcast_needs_text_and_an_account_that_is_not_retired(): void {
		$this->user();
		$account = $this->bluesky_account();

		$empty = $this->call(
			'POST',
			'/broadcasts',
			array(
				'text'        => '   ',
				'account_ids' => array( $account ),
			)
		);
		$this->assertSame( 400, $empty->get_status() );

		$this->assertTrue( Accounts::set_retired( $account, true ) );
		$retired = $this->call(
			'POST',
			'/broadcasts',
			array(
				'text'        => 'Hello',
				'account_ids' => array( $account ),
			)
		);
		$this->assertSame( 400, $retired->get_status() );
		$this->assertSame( 'flaghoist_outbound_no_accounts', $retired->get_data()['code'] );
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'   => Broadcasts::TYPE,
					'post_status' => 'any',
					'fields'      => 'ids',
				)
			)
		);
	}

	public function test_a_new_broadcast_files_a_typed_handle_once_under_the_network_it_fits(): void {
		$this->user();
		$bluesky = $this->bluesky_account();
		$fedi    = $this->fedi_account();

		$response = $this->call(
			'POST',
			'/broadcasts',
			array(
				'text'        => 'Thanks @newcomer.example',
				'account_ids' => array( $bluesky, $fedi ),
			)
		);
		$this->assertSame( 201, $response->get_status() );
		$added = $response->get_data()['added_contacts'];
		$this->assertCount( 1, $added );
		$this->assertSame( 'newcomer.example', $added[0]['handle'] );
		$this->assertTrue( $added[0]['new'] );
		$this->assertSame( $added[0]['contact_id'], Contacts::find_by_handle( $this->bluesky(), 'newcomer.example' ) );
		$this->assertNotSame( '', get_post_meta( $added[0]['contact_id'], Contacts::META_FROM_TEXT, true ) );
	}

	public function test_a_broadcast_is_read_with_its_variants_and_the_accounts_it_can_still_go_to(): void {
		$this->user();
		$bluesky   = $this->bluesky_account();
		$fedi      = $this->fedi_account();
		$broadcast = $this->broadcast( 'Hello', array( 'project_id' => $this->project() ) );
		$variant   = $this->variant( $broadcast, $bluesky );

		$response = $this->call( 'GET', '/broadcasts/' . $broadcast );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data()['broadcast'];
		$this->assertSame( array( $variant ), array_column( $data['variants'], 'id' ) );
		$this->assertContains( $fedi, $data['addable'] );
		$this->assertNotContains( $bluesky, $data['addable'] );
		$this->assertSame( 'draft', $data['variants'][0]['status'] );
		$this->assertFalse( $data['variants'][0]['sent'] );

		$this->assertSame( 404, $this->call( 'GET', '/broadcasts/999999' )->get_status() );
	}

	public function test_the_broadcast_itself_can_change(): void {
		$this->user();
		$broadcast = $this->broadcast( 'Hello' );

		$response = $this->call(
			'POST',
			'/broadcasts/' . $broadcast,
			array(
				'text'     => 'Hello again',
				'language' => 'fr',
				'tags'     => array( 'news' ),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$saved = Broadcasts::get( $broadcast );
		$this->assertNotNull( $saved );
		$this->assertSame( 'Hello again', $saved['text'] );
		$this->assertSame( 'fr', $saved['language'] );
		$this->assertSame( array( 'news' ), $saved['tags'] );
	}

	public function test_a_preview_cuts_the_text_into_parts_for_the_network(): void {
		$this->user();
		$account = $this->bluesky_account();
		$ann     = $this->contact( 'Ann Example', array( array( $this->bluesky(), 'ann.example' ) ) );
		$bob     = $this->contact( 'Bob Builder' );
		$text    = 'Hi {{contact:' . $ann . '}} and {{contact:' . $bob . '|first}} see @new.example';

		$response = $this->call(
			'POST',
			'/preview',
			array(
				'text'        => $text,
				'account_ids' => array( $account ),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$previews = $response->get_data()['previews'];
		$this->assertCount( 1, $previews );
		$preview = $previews[0];
		$this->assertSame( $account, $preview['account_id'] );
		$this->assertSame(
			array( 'text', 'mention', 'text', 'missing', 'text', 'new' ),
			array_column( $preview['parts'], 'type' )
		);
		$this->assertSame( '@ann.example', $preview['parts'][1]['text'] );
		$this->assertSame( 'Bob', $preview['parts'][3]['text'] );
		$this->assertSame( '@new.example', $preview['parts'][5]['text'] );
		$this->assertSame( array( 'Bob Builder' ), $preview['missing'] );
		$this->assertSame( array( 'new.example' ), $preview['new'] );
		$this->assertSame( 300, $preview['limit'] );
		$this->assertSame( Graphemes::count( 'Hi @ann.example and Bob see @new.example' ), $preview['count'] );
		$this->assertFalse( $preview['over'] );
		// A preview saves nothing.
		$this->assertSame( 0, Contacts::find_by_handle( $this->bluesky(), 'new.example' ) );
	}

	public function test_a_preview_counts_against_the_limit(): void {
		$this->user();
		$account = $this->bluesky_account();

		$preview = Rest_Composer::preview_for( str_repeat( 'é', 301 ), (array) Log::account( $account ) );
		$this->assertSame( 301, $preview['count'] );
		$this->assertTrue( $preview['over'] );
	}

	public function test_a_variant_preview_uses_its_handle_choice(): void {
		$this->user();
		$account   = $this->bluesky_account();
		$contact   = $this->contact( 'Sam Two', array( array( $this->bluesky(), 'first.example' ), array( $this->bluesky(), 'second.example' ) ) );
		$broadcast = $this->broadcast( 'Hi {{contact:' . $contact . '}}' );
		$variant   = $this->variant( $broadcast, $account );
		$second    = Contacts::handles_on( $contact, $this->bluesky() )[1]['id'];
		Mentions::set_choices( $variant, array( $contact => $second ) );

		$response = $this->call(
			'POST',
			'/preview',
			array(
				'text'       => 'Hi {{contact:' . $contact . '}}',
				'variant_id' => $variant,
			)
		);
		$preview  = $response->get_data()['previews'][0];
		$this->assertSame( '@second.example', $preview['parts'][1]['text'] );
		$this->assertCount( 1, $preview['several'] );
		$this->assertSame( $contact, $preview['several'][0]['contact_id'] );
		$this->assertSame( $second, $preview['several'][0]['chosen'] );
		$this->assertCount( 2, $preview['several'][0]['handles'] );
	}

	public function test_the_mention_search_offers_the_first_name_only_where_it_matters(): void {
		$this->user();
		$account  = $this->bluesky_account();
		$murtagh  = $this->contact( 'Murtagh Fitzgibbons Fraser' );
		$jamie    = $this->contact( 'Jamie Fraser', array( array( $this->bluesky(), 'jamie.example' ) ) );
		$claire   = $this->contact( 'Fraserclaire' );
		$response = $this->call(
			'GET',
			'/mentions/search',
			array(
				'search'      => 'Fraser',
				'account_ids' => array( $account ),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$first = array();
		foreach ( $response->get_data()['contacts'] as $row ) {
			$first[ $row['id'] ] = $row['first'];
		}
		$this->assertTrue( $first[ $murtagh ] );
		$this->assertFalse( $first[ $jamie ] );
		$this->assertFalse( $first[ $claire ] );
	}

	public function test_saving_a_variant_changes_its_fields_and_files_typed_handles(): void {
		$this->user();
		$account   = $this->bluesky_account();
		$broadcast = $this->broadcast( 'Hello' );
		$variant   = $this->variant( $broadcast, $account );

		$response = $this->call(
			'POST',
			'/composer/variants/' . $variant,
			array(
				'action'        => 'draft',
				'text'          => 'Hello @someone.example',
				'first_comment' => 'More soon',
				'ai_generated'  => true,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'draft', get_post_status( $variant ) );
		$this->assertSame( 'Hello @someone.example', get_post_field( 'post_content', $variant ) );
		$this->assertSame( 'More soon', Variants::first_comment( $variant ) );
		$this->assertSame( '1', get_post_meta( $variant, Variants::META_AI, true ) );
		$this->assertCount( 1, $data['added_contacts'] );
		$this->assertSame( 'someone.example', $data['added_contacts'][0]['handle'] );
		$this->assertSame( 'Hello @someone.example', $data['variant']['text'] );
		$this->assertTrue( $data['variant']['ai_generated'] );
	}

	public function test_a_variant_is_scheduled_at_a_time_of_the_site(): void {
		$this->user();
		update_option( 'timezone_string', 'Europe/Paris' );
		$account   = $this->bluesky_account();
		$broadcast = $this->broadcast( 'Hello' );
		$variant   = $this->variant( $broadcast, $account );
		$local     = ( new DateTimeImmutable( '+2 days', wp_timezone() ) )->format( 'Y-m-d\TH:i' );
		$expected  = Rest_Composer::gmt_from_local( $local );

		$response = $this->call(
			'POST',
			'/composer/variants/' . $variant,
			array(
				'action' => 'schedule',
				'date'   => $local,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( Variants::SCHEDULED, get_post_status( $variant ) );
		$this->assertSame( $expected, get_post_field( 'post_date_gmt', $variant ) );
		$this->assertSame( $local, $response->get_data()['variant']['schedule'] );
	}

	public function test_a_date_that_cannot_be_read_is_refused(): void {
		$this->user();
		$broadcast = $this->broadcast( 'Hello' );
		$variant   = $this->variant( $broadcast, $this->bluesky_account() );

		$response = $this->call(
			'POST',
			'/composer/variants/' . $variant,
			array(
				'action' => 'schedule',
				'date'   => 'tomorrow',
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'draft', get_post_status( $variant ) );
		$this->assertNull( Rest_Composer::gmt_from_local( '2026-02-30T10:00' ) );
	}

	public function test_a_retired_account_variant_can_only_be_a_draft(): void {
		$this->user();
		$account   = $this->bluesky_account();
		$broadcast = $this->broadcast( 'Hello' );
		$variant   = $this->variant( $broadcast, $account );
		$this->assertTrue( Accounts::set_retired( $account, true ) );

		$response = $this->call( 'POST', '/composer/variants/' . $variant, array( 'action' => 'now' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertNotSame( '', $response->get_data()['notice'] );
		$this->assertSame( 'draft', get_post_status( $variant ) );
	}

	public function test_a_save_while_the_queue_sends_it_is_refused(): void {
		$this->user();
		$broadcast = $this->broadcast( 'Hello' );
		$variant   = $this->variant( $broadcast, $this->bluesky_account() );
		$this->assertTrue( \Flaghoist\Outbound\Scheduler::schedule_variant( $variant, null ) );
		$this->assertTrue( \Flaghoist\Outbound\Scheduler::claim( $variant, Variants::SENDING ) );

		foreach ( array( 'draft', 'schedule', 'now' ) as $action ) {
			$response = $this->call(
				'POST',
				'/composer/variants/' . $variant,
				array(
					'action' => $action,
					'text'   => 'Changed',
				)
			);
			$this->assertSame( 409, $response->get_status(), $action );
		}
		$this->assertSame( Variants::SENDING, get_post_status( $variant ), 'The claim stands: a second run cannot send it again.' );
		$this->assertSame( 'Hello', Variants::text( $variant ) );
		$this->assertWPError( Variants::update( $variant, array( 'text' => 'Changed' ) ) );
		$this->assertSame( Variants::SENDING, get_post_status( $variant ) );
	}

	public function test_a_draft_cannot_be_marked_as_posted(): void {
		$this->user();
		$broadcast = $this->broadcast( 'Hello' );
		$variant   = $this->variant( $broadcast, $this->bluesky_account() );

		$response = $this->call(
			'POST',
			'/composer/variants/' . $variant,
			array(
				'action'     => 'posted',
				'remote_url' => 'https://bsky.app/profile/me.example/post/1',
			)
		);
		$this->assertSame( 409, $response->get_status(), 'Nothing was posted: same rule as the list.' );
		$this->assertSame( 'draft', get_post_status( $variant ) );
	}

	public function test_text_typed_by_a_site_administrator_survives_kses(): void {
		$this->user();
		$this->assertFalse( current_user_can( 'unfiltered_html' ), 'A site administrator of a network: KSES runs on every save.' );
		$typed = "a<b and c>d & Use the <template> tag &amp; Fish & chips <3\nO'Brien \"quoted\"";
		$fedi  = $this->fedi_account();

		$created = $this->call(
			'POST',
			'/broadcasts',
			array(
				'text'        => $typed,
				'account_ids' => array( $fedi ),
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$data    = $created->get_data();
		$variant = (int) $data['variant_id'];
		$this->assertSame( $typed, $data['broadcast']['text'] );
		$this->assertSame( $typed, $this->call( 'GET', '/broadcasts/' . $data['broadcast']['id'] )->get_data()['broadcast']['text'] );
		$this->assertSame( $typed, $this->call( 'GET', '/composer/variants/' . $variant )->get_data()['variant']['text'] );
		$this->assertSame( $typed, Sender::resolve( $variant, $this->network(), Variants::text( $variant ) )['text'], 'What the platform gets.' );

		$saved = $this->call(
			'POST',
			'/composer/variants/' . $variant,
			array(
				'action' => 'draft',
				'text'   => $typed . ' again',
				'title'  => 'Why <details> beats JavaScript',
			)
		);
		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( $typed . ' again', $saved->get_data()['variant']['text'] );
		$this->assertSame( 'Why <details> beats JavaScript', $saved->get_data()['variant']['title'], 'A title keeps words that look like tags.' );

		$from = $this->call(
			'POST',
			'/broadcasts/' . $data['broadcast']['id'] . '/variants',
			array(
				'account_ids'  => array( $this->bluesky_account() ),
				'from_variant' => $variant,
				'source'       => 'variant',
			)
		);
		$this->assertSame( 201, $from->get_status() );
		$this->assertSame( $typed . ' again', Variants::text( (int) $from->get_data()['created'][0] ), 'Copied from the variant, not escaped twice.' );
	}

	public function test_a_contact_name_typed_by_a_site_administrator_survives_kses(): void {
		$this->user();
		$name = 'Tom <Jr> & Co';
		$id   = Contacts::create( $name );
		$this->assertIsInt( $id );
		$this->assertSame( $name, Contacts::name( $id ) );
		$this->assertTrue( Contacts::rename( $id, 'Fish & <chips>' ) );
		$this->assertSame( 'Fish & <chips>', Contacts::name( $id ) );
		$this->assertSame( array( $id ), Contacts::search_ids( 'fish & <ch' ) );
		$this->assertSame( 'Fish & <chips>', Contacts::search( 'fish' )[0]['name'] );
		$this->assertSame( 'Hi Fish & <chips>', Mentions::display( 'Hi {{contact:' . $id . '}}' ) );
	}

	public function test_a_time_the_clocks_skip_is_taken_an_hour_on(): void {
		update_option( 'timezone_string', 'Europe/Paris' );
		// 02:30 does not exist on 29 March 2026 in Paris (02:00 becomes 03:00): 03:30 summer time, 01:30 UTC.
		$this->assertSame( '2026-03-29 01:30:00', Rest_Composer::gmt_from_local( '2026-03-29T02:30' ) );
		$this->assertSame( '2026-03-29 00:30:00', Rest_Composer::gmt_from_local( '2026-03-29T01:30' ) );
		$this->assertNull( Rest_Composer::gmt_from_local( '2026-03-29T25:00' ) );
		$this->assertNull( Rest_Composer::gmt_from_local( '2026-02-30T10:00' ) );
	}

	public function test_a_sent_variant_is_read_only(): void {
		$this->user();
		$broadcast = $this->broadcast( 'Hello' );
		$variant   = $this->variant( $broadcast, $this->bluesky_account() );
		$this->mark_sent( $variant );

		$response = $this->call(
			'POST',
			'/composer/variants/' . $variant,
			array(
				'action' => 'draft',
				'text'   => 'Changed',
			)
		);
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'Hello', get_post_field( 'post_content', $variant ) );

		$read = $this->call( 'GET', '/composer/variants/' . $variant )->get_data()['variant'];
		$this->assertTrue( $read['sent'] );
		$this->assertSame( 'https://bsky.app/profile/me.example/post/1', $read['remote_url'] );
		$this->assertSame( '', $read['schedule'] );
	}

	public function test_more_accounts_get_drafts_with_the_open_variant_pictures(): void {
		$this->user();
		$fedi      = $this->fedi_account();
		$bluesky   = $this->bluesky_account();
		$picture   = self::factory()->attachment->create_object(
			array(
				'file'           => 'harvest.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Harvest',
			)
		);
		$broadcast = $this->broadcast( 'The broadcast text' );
		$variant   = $this->variant(
			$broadcast,
			$fedi,
			array(
				'text'      => 'The variant text',
				'media_ids' => array( $picture ),
			)
		);

		$response = $this->call(
			'POST',
			'/broadcasts/' . $broadcast . '/variants',
			array(
				'account_ids'  => array( $fedi, $bluesky ),
				'source'       => 'variant',
				'from_variant' => $variant,
			)
		);
		$this->assertSame( 201, $response->get_status() );
		$created = $response->get_data()['created'];
		$this->assertCount( 1, $created );
		$this->assertSame( $bluesky, Log::account_of( $created[0] ) );
		$this->assertSame( 'The variant text', get_post_field( 'post_content', $created[0] ) );
		$this->assertSame( array( $picture ), Log::media_ids( $created[0] ) );

		$again = $this->call( 'POST', '/broadcasts/' . $broadcast . '/variants', array( 'account_ids' => array( $fedi, $bluesky ) ) );
		$this->assertSame( 400, $again->get_status() );
		$this->assertCount( 2, Variants::of_broadcast( $broadcast ) );
	}

	public function test_a_translation_is_a_new_broadcast_on_the_same_accounts(): void {
		$this->user();
		$fedi      = $this->fedi_account();
		$bluesky   = $this->bluesky_account();
		$retired   = $this->bluesky_account( 'Old Bluesky', 'old.example' );
		$broadcast = $this->broadcast( 'Hello {{contact:7}}', array( 'tags' => array( 'news' ) ) );
		$this->variant( $broadcast, $fedi );
		$this->variant( $broadcast, $bluesky );
		$this->variant( $broadcast, $retired );
		$this->assertTrue( Accounts::set_retired( $retired, true ) );

		$response = $this->call(
			'POST',
			'/broadcasts/' . $broadcast . '/translations',
			array( 'language' => 'fr' )
		);
		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertFalse( $data['ai'] );
		$new = Broadcasts::get( $data['broadcast']['id'] );
		$this->assertNotNull( $new );
		$this->assertSame( $broadcast, $new['translated_from'] );
		$this->assertSame( 'fr', $new['language'] );
		$this->assertSame( 'Hello {{contact:7}}', $new['text'] );
		$this->assertSame( array( 'news' ), $new['tags'] );
		$variants = Variants::of_broadcast( $new['id'] );
		$this->assertEqualsCanonicalizing( array( $fedi, $bluesky ), array_map( array( Log::class, 'account_of' ), $variants ) );
		$this->assertContains( $new['id'], array_column( Rest_Composer::broadcast_data( $broadcast )['translations'], 'id' ) );
	}

	public function test_the_link_card_follows_the_first_address_of_the_text(): void {
		$this->user();
		$account   = $this->bluesky_account();
		$broadcast = $this->broadcast( 'See https://one.example/page' );
		$variant   = $this->variant( $broadcast, $account );
		Log::write_link(
			$variant,
			array(
				'url'   => 'https://one.example/page',
				'title' => 'One',
			)
		);
		$network = Log::network( $this->bluesky() );

		// The card is for the first address but not in Log's cache: the one on the variant stays.
		Rest_Composer::apply_link_card( $variant, 'https://one.example/page', 'See https://one.example/page', $network );
		$this->assertSame( 'https://one.example/page', get_post_meta( $variant, Log::meta_key( 'link_url' ), true ) );

		// The text now starts with another address: the card goes.
		Rest_Composer::apply_link_card( $variant, 'https://one.example/page', 'See https://two.example/', $network );
		$this->assertSame( '', get_post_meta( $variant, Log::meta_key( 'link_url' ), true ) );

		$this->assertSame( 400, $this->call( 'POST', '/link-card', array( 'url' => 'not an address' ) )->get_status() );
	}

	public function test_people_who_may_not_use_outbound_are_refused(): void {
		$this->user();
		$account   = $this->bluesky_account();
		$broadcast = $this->broadcast( 'Hello' );
		$variant   = $this->variant( $broadcast, $account );
		$this->user( 'editor' );

		$calls = array(
			array( 'GET', '/composer', array() ),
			array(
				'POST',
				'/broadcasts',
				array(
					'text'        => 'Hello',
					'account_ids' => array( $account ),
				),
			),
			array( 'GET', '/broadcasts/' . $broadcast, array() ),
			array( 'POST', '/broadcasts/' . $broadcast, array( 'text' => 'Changed' ) ),
			array( 'POST', '/broadcasts/' . $broadcast . '/variants', array( 'account_ids' => array( $account ) ) ),
			array( 'POST', '/broadcasts/' . $broadcast . '/translations', array( 'language' => 'fr' ) ),
			array( 'GET', '/composer/variants/' . $variant, array() ),
			array( 'POST', '/composer/variants/' . $variant, array( 'text' => 'Changed' ) ),
			array(
				'POST',
				'/preview',
				array(
					'text'        => 'Hello',
					'account_ids' => array( $account ),
				),
			),
			array( 'GET', '/mentions/search', array( 'search' => 'a' ) ),
			array( 'POST', '/link-card', array( 'url' => 'https://example.org/' ) ),
			array( 'GET', '/ai', array() ),
			array(
				'POST',
				'/ai',
				array(
					'mode' => 'rewrite',
					'text' => 'Hello',
				),
			),
		);
		foreach ( $calls as $call ) {
			$this->assertSame( 403, $this->call( $call[0], $call[1], $call[2] )->get_status(), $call[0] . ' ' . $call[1] );
		}
		$this->assertSame( 'Hello', get_post_field( 'post_content', $variant ) );
		$this->assertSame(
			1,
			count(
				get_posts(
					array(
						'post_type'   => Broadcasts::TYPE,
						'post_status' => 'any',
						'fields'      => 'ids',
					)
				)
			)
		);
	}
}
