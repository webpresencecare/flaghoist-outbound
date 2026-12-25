<?php
/**
 * Contacts (the model): names and alternative names, handles, search, merge, split, deletion, and the answer given to
 * Flaghoist Log.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Outbound\Contacts;
use Flaghoist\Outbound\Log;
use Flaghoist\Outbound\Mentions;
use Flaghoist\Outbound\Sender;
use Flaghoist\Outbound\Variants;

/**
 * @covers \Flaghoist\Outbound\Contacts
 */
class ContactsTest extends Outbound_TestCase {

	public function test_a_contact_needs_a_name(): void {
		$this->assertWPError( Contacts::create( '   ' ) );
		$id = Contacts::create( ' Jane Doe ' );
		$this->assertIsInt( $id );
		$this->assertSame( 'Jane Doe', Contacts::name( $id ) );
		$this->assertTrue( Contacts::exists( $id ) );
		$this->assertFalse( Contacts::exists( self::factory()->post->create() ) );
	}

	public function test_contacts_are_never_public(): void {
		$type = get_post_type_object( Contacts::TYPE );
		$this->assertNotNull( $type );
		$this->assertFalse( $type->public );
		$this->assertFalse( $type->publicly_queryable );
		$this->assertFalse( $type->show_in_rest );
		$this->assertFalse( $type->can_export );
	}

	public function test_alternative_names_are_cleaned_and_leave_out_the_name(): void {
		$id = $this->contact( 'Jane Doe' );
		Contacts::set_aliases( $id, array( ' J. Doe ', 'j. doe', 'JANE DOE', '', 'Janie' ) );
		$this->assertSame( array( 'J. Doe', 'Janie' ), Contacts::aliases( $id ) );
		Contacts::set_aliases( $id, array() );
		$this->assertSame( array(), Contacts::aliases( $id ) );
		$this->assertSame( '', get_post_meta( $id, Contacts::META_ALIASES, true ) );
	}

	public function test_add_handle_drops_the_at_and_keeps_a_handle_once_per_network(): void {
		$fedi = $this->network();
		$bsky = $this->bluesky();
		$id   = $this->contact( 'Jane Doe' );
		$this->assertGreaterThan( 0, Contacts::add_handle( $id, $fedi, ' @jane@example.social ' ) );
		$this->assertSame( 0, Contacts::add_handle( $id, $fedi, 'JANE@example.social' ), 'Same handle, any case.' );
		$this->assertGreaterThan( 0, Contacts::add_handle( $id, $bsky, 'jane@example.social' ), 'Another network.' );
		$this->assertSame( 0, Contacts::add_handle( $id, $fedi, '' ) );
		$this->assertSame( 0, Contacts::add_handle( $id, 999999, 'jane' ), 'Unknown network.' );
		$this->assertSame( 0, Contacts::add_handle( 999999, $fedi, 'jane' ), 'Unknown contact.' );
		$handles = Contacts::handles( $id );
		$this->assertCount( 2, $handles );
		$this->assertSame( 'jane@example.social', $handles[0]['handle'] );
		$this->assertSame( 'Bluesky', Flaghoist\Outbound\Log::network( $handles[0]['network_id'] )['label'], 'Networks by label.' );
	}

	public function test_find_by_handle_ignores_case_and_the_at(): void {
		$fedi = $this->network();
		$id   = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ) ) );
		$this->assertSame( $id, Contacts::find_by_handle( $fedi, '@JANE@Example.Social' ) );
		$this->assertSame( 0, Contacts::find_by_handle( $this->bluesky(), 'jane@example.social' ) );
		$this->assertSame( 0, Contacts::find_by_handle( $fedi, 'nobody@example.social' ) );
	}

	public function test_profile_url_is_built_from_the_network_or_given_by_hand(): void {
		$bsky = $this->bluesky();
		$fedi = $this->network();
		$id   = $this->contact( 'Jane Doe' );
		Contacts::add_handle( $id, $bsky, 'jane.bsky.social' );
		Contacts::add_handle( $id, $fedi, 'jane@example.social' );
		Contacts::add_handle( $id, $fedi, 'other@example.social', 'https://example.social/users/other' );
		$urls = array();
		foreach ( Contacts::handles( $id ) as $row ) {
			$urls[ $row['handle'] ] = Contacts::profile_url( $row );
		}
		$this->assertSame( 'https://bsky.app/profile/jane.bsky.social', $urls['jane.bsky.social'] );
		$this->assertSame( 'https://example.social/@jane', $urls['jane@example.social'] );
		$this->assertSame( 'https://example.social/users/other', $urls['other@example.social'] );
	}

	public function test_search_finds_names_alternative_names_and_handles(): void {
		$fedi  = $this->network();
		$jane  = $this->contact( 'Qwx Jane Doe', array( array( $fedi, 'jdoe@example.social' ) ), array( 'Janie' ) );
		$other = $this->contact( 'Someone Else', array( array( $fedi, 'qwxhandle@example.social' ) ) );
		$this->assertSame( array( $jane ), Contacts::search_ids( 'qwx jane' ) );
		$this->assertSame( array( $jane ), Contacts::search_ids( 'JANIE' ) );
		$this->assertSame( array( $jane ), Contacts::search_ids( '@jdoe@' ) );
		$both = Contacts::search_ids( 'qwx' );
		sort( $both );
		$this->assertSame( array( $jane, $other ), $both );
		$this->assertSame( array(), Contacts::search_ids( '   ' ) );

		$found = Contacts::search( 'qwx' );
		$this->assertSame( array( 'Qwx Jane Doe', 'Someone Else' ), array_column( $found, 'name' ), 'Sorted by name.' );
		$this->assertSame(
			array(
				array(
					'network' => 'Fediverse',
					'handle'  => 'jdoe@example.social',
				),
			),
			$found[0]['handles']
		);
	}

	public function test_merge_moves_handles_names_and_mentions(): void {
		$fedi      = $this->network();
		$bsky      = $this->bluesky();
		$keep      = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ) ), array( 'J. Doe' ) );
		$absorb    = $this->contact( 'Jane D.', array( array( $fedi, 'JANE@example.social' ), array( $bsky, 'jane.bsky.social' ) ), array( 'Janie', 'j. doe' ) );
		$broadcast = $this->broadcast( 'Thanks {{contact:' . $absorb . '}} for the talk' );

		$result = Contacts::merge( $keep, array( $keep, $absorb ) );

		$this->assertSame(
			array(
				'handles'    => 1,
				'duplicates' => 1,
				'aliases'    => 2,
				'mentions'   => 1,
			),
			$result
		);
		$this->assertFalse( Contacts::exists( $absorb ) );
		$this->assertSame( array( 'J. Doe', 'Jane D.', 'Janie' ), Contacts::aliases( $keep ) );
		$this->assertSame( array( 'jane.bsky.social', 'jane@example.social' ), array_column( Contacts::handles( $keep ), 'handle' ) );
		$this->assertSame( 'Thanks {{contact:' . $keep . '}} for the talk', get_post_field( 'post_content', $broadcast ) );
		$this->assertSame( $keep, Contacts::find_by_handle( $bsky, 'jane.bsky.social' ) );
	}

	public function test_merge_repoints_unsent_variants_and_keeps_the_chosen_handle(): void {
		$fedi    = $this->network();
		$keep    = $this->contact( 'Ada Lovelace', array( array( $fedi, 'ada@x.social' ), array( $fedi, 'ada@y.social' ) ) );
		$absorb  = $this->contact( 'Ada L.', array( array( $fedi, 'ADA@y.social' ) ) );
		$kept    = array_column( Contacts::handles( $keep ), 'id', 'handle' );
		$chosen  = Contacts::handles( $absorb )[0]['id'];
		$account = $this->account();
		$variant = $this->variant(
			$this->broadcast( 'Hello' ),
			$account,
			array(
				'text'          => 'Thanks {{contact:' . $absorb . '}} and {{contact:' . $absorb . '|first}}',
				'first_comment' => 'More from {{contact:' . $absorb . '}}',
				'choices'       => array( $absorb => $chosen ),
			)
		);
		// A sent entry is never read (it holds final HTML): even a token left in one stays as it is.
		$sent = self::factory()->post->create(
			array(
				'post_type'    => Log::post_type(),
				'post_status'  => 'publish',
				'post_content' => 'Old {{contact:' . $absorb . '}}',
			)
		);

		Contacts::merge( $keep, array( $absorb ) );

		$this->assertSame( 'Thanks {{contact:' . $keep . '}} and {{contact:' . $keep . '|first}}', Variants::text( $variant ) );
		$this->assertSame( 'More from {{contact:' . $keep . '}}', Variants::first_comment( $variant ) );
		$this->assertSame( array( $keep => $kept['ada@y.social'] ), Mentions::choices( $variant ), 'The dropped duplicate row is translated to the kept one.' );
		$resolved = Sender::resolve( $variant, $fedi, Variants::text( $variant ) );
		$this->assertStringContainsString( '@ada@y.social', $resolved['text'], 'The person chose this handle: not the oldest one.' );
		$this->assertSame( array(), Mentions::lost_handles( $variant, $resolved['missing'] ) );
		$this->assertSame( array( $keep ), array_map( 'intval', (array) get_post_meta( $variant, Mentions::HANDLED_META, true ) ) );
		$this->assertSame( 'Old {{contact:' . $absorb . '}}', get_post_field( 'post_content', $sent ) );
	}

	public function test_merge_needs_two_existing_contacts(): void {
		$keep = $this->contact( 'Jane Doe' );
		$this->assertWPError( Contacts::merge( $keep, array( $keep ) ) );
		$this->assertWPError( Contacts::merge( $keep, array( 999999 ) ) );
		$this->assertWPError( Contacts::merge( 999999, array( $keep ) ) );
		$this->assertTrue( Contacts::exists( $keep ) );
	}

	public function test_split_moves_the_ticked_handles_and_drops_their_choices(): void {
		$fedi    = $this->network();
		$id      = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ), array( $fedi, 'john@example.social' ) ) );
		$handles = array_column( Contacts::handles( $id ), 'id', 'handle' );
		$variant = $this->variant( $this->broadcast( 'Hello {{contact:' . $id . '}}' ), $this->account() );
		Mentions::set_choices( $variant, array( $id => $handles['john@example.social'] ) );

		$new_id = Contacts::split( $id, array( $handles['john@example.social'] ), 'John Doe' );

		$this->assertIsInt( $new_id );
		$this->assertSame( 'John Doe', Contacts::name( $new_id ) );
		$this->assertSame( array( 'john@example.social' ), array_column( Contacts::handles( $new_id ), 'handle' ) );
		$this->assertSame( array( 'jane@example.social' ), array_column( Contacts::handles( $id ), 'handle' ) );
		$this->assertSame( array(), Mentions::choices( $variant ), 'A choice of a handle that moved is dropped.' );
		$this->assertStringContainsString( '{{contact:' . $id . '}}', (string) get_post_field( 'post_content', $variant ), 'Mentions keep pointing at the original contact.' );
	}

	public function test_split_leaves_at_least_one_handle(): void {
		$fedi    = $this->network();
		$id      = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ), array( $fedi, 'john@example.social' ) ) );
		$all     = array_column( Contacts::handles( $id ), 'id' );
		$another = $this->contact( 'Other', array( array( $fedi, 'other@example.social' ) ) );
		$this->assertWPError( Contacts::split( $id, $all, 'John Doe' ) );
		$this->assertWPError( Contacts::split( $id, array(), 'John Doe' ) );
		$this->assertWPError( Contacts::split( $id, array_column( Contacts::handles( $another ), 'id' ), 'John Doe' ), 'Only its own handles.' );
		$this->assertWPError( Contacts::split( $id, array( $all[0] ), '' ), 'The new contact needs a name.' );
		$this->assertWPError( Contacts::split( 999999, array( $all[0] ), 'John Doe' ) );
		$this->assertCount( 2, Contacts::handles( $id ) );
	}

	public function test_deleting_a_contact_takes_its_handles_along(): void {
		$fedi = $this->network();
		$id   = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ) ) );
		wp_delete_post( $id, true );
		$this->assertSame( 0, Contacts::find_by_handle( $fedi, 'jane@example.social' ) );
		$this->assertSame( array(), Contacts::handles( $id ) );
	}

	public function test_handles_count_as_uses_of_a_network(): void {
		$fedi = $this->network();
		$this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ), array( $fedi, 'john@example.social' ) ) );
		$this->assertSame( 5, Contacts::count_network_uses( 3, $fedi ) );
		$this->assertSame( 3, Contacts::count_network_uses( 3, $this->bluesky() ) );
		$this->assertGreaterThanOrEqual( 2, apply_filters( 'flaghoist_log_network_other_uses', 0, $fedi ), 'Hooked for Log.' );
	}
}
