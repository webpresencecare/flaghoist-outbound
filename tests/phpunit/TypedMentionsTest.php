<?php
/**
 * Typed @handles: which ones fit which network, which are unknown, and how they are filed as contacts.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Outbound\Contacts;
use Flaghoist\Outbound\Log;
use Flaghoist\Outbound\Typed_Mentions;

/**
 * Typed mentions tests.
 */
class TypedMentionsTest extends Outbound_TestCase {

	private const TEXT = 'Hi @ann@social.example, @bob.bsky.social and @carl! Mail me@mail.example, see https://s.example/@dan and {{contact:3}}.';

	/**
	 * A network by key, with mentions on.
	 *
	 * @param string $key       Key.
	 * @param string $publisher Protocol.
	 * @param string $style     Handle style.
	 * @param bool   $mentions  Takes mentions.
	 * @return array<string, mixed>
	 */
	private function network_row( string $key, string $publisher, string $style, bool $mentions = true ): array {
		$id = $this->network(
			array(
				'network_key'  => $key,
				'label'        => ucfirst( $key ),
				'publisher'    => $publisher,
				'handle_style' => $style,
			),
			array( 'mentions' => $mentions )
		);
		return (array) Log::network( $id );
	}

	public function test_each_shape_fits_only_its_network(): void {
		$this->assertSame( array( 'ann@social.example' ), Typed_Mentions::find( self::TEXT, $this->network_row( 'fedi', 'fediverse', 'fediverse' ) ) );
		$this->assertSame( array( 'bob.bsky.social' ), Typed_Mentions::find( self::TEXT, $this->network_row( 'bluesky', 'bluesky', 'simple' ) ) );
		$this->assertSame( array( 'carl' ), Typed_Mentions::find( self::TEXT, $this->network_row( 'linkedin', 'linkedin', 'simple' ) ) );
	}

	public function test_a_network_without_mentions_finds_nothing(): void {
		$this->assertSame( array(), Typed_Mentions::find( self::TEXT, $this->network_row( 'linkedin', 'linkedin', 'simple', false ) ) );
	}

	public function test_each_handle_is_found_once_whatever_its_case(): void {
		$network = $this->network_row( 'bluesky', 'bluesky', 'simple' );
		$this->assertSame( array( 'Bob.bsky.social' ), Typed_Mentions::find( '@Bob.bsky.social and @bob.bsky.social', $network ) );
	}

	public function test_known_handles_and_own_accounts_are_not_unknown(): void {
		$network = $this->network_row( 'bluesky', 'bluesky', 'simple' );
		$this->account(
			array(
				'label'      => 'Me on Bluesky',
				'handle'     => '@me.bsky.social',
				'network_id' => (int) $network['id'],
			)
		);
		$this->contact( 'Known Person', array( array( (int) $network['id'], 'known.bsky.social' ) ) );

		$this->assertSame(
			array( 'new.bsky.social' ),
			Typed_Mentions::find_unknown( '@me.bsky.social @Known.bsky.social @new.bsky.social', $network )
		);
	}

	public function test_an_unknown_handle_becomes_a_contact_named_after_it(): void {
		$network = $this->network_row( 'bluesky', 'bluesky', 'simple' );

		$added = Typed_Mentions::add_unknown( 'Thanks @new.bsky.social', $network );
		$this->assertCount( 1, $added );
		$this->assertTrue( $added[0]['new'] );
		$this->assertSame( 'new.bsky.social', $added[0]['handle'] );
		$this->assertSame( (int) $network['id'], $added[0]['network_id'] );
		$contact = $added[0]['contact_id'];
		$this->assertSame( 'new.bsky.social', Contacts::name( $contact ) );
		$this->assertNotSame( '', get_post_meta( $contact, Contacts::META_FROM_TEXT, true ) );
		$this->assertSame( array( 'new.bsky.social' ), array_column( Contacts::handles_on( $contact, (int) $network['id'] ), 'handle' ) );

		// Saved again: nothing more to add.
		$this->assertSame( array(), Typed_Mentions::add_unknown( 'Thanks @new.bsky.social', $network ) );
	}

	public function test_a_handle_joins_the_one_contact_already_named_after_it(): void {
		$bluesky = $this->network_row( 'bluesky', 'bluesky', 'simple' );
		$fedi    = $this->network_row( 'fedi', 'fediverse', 'fediverse' );
		$by_name = $this->contact( 'Ann Example', array(), array( 'ann.bsky.social' ) );
		$by_fedi = $this->contact( 'Sam Example', array( array( (int) $fedi['id'], 'sam.example' ) ) );

		$added = Typed_Mentions::add_unknown( '@ann.bsky.social and @sam.example', $bluesky );
		$this->assertCount( 2, $added );
		$this->assertSame( array( $by_name, $by_fedi ), array_column( $added, 'contact_id' ) );
		$this->assertSame( array( false, false ), array_column( $added, 'new' ) );
		$this->assertSame( $by_name, Contacts::find_by_handle( (int) $bluesky['id'], 'ann.bsky.social' ) );
	}

	public function test_two_contacts_of_that_name_make_a_new_one(): void {
		$network = $this->network_row( 'bluesky', 'bluesky', 'simple' );
		$this->contact( 'twin.bsky.social' );
		$this->contact( 'Other', array(), array( 'twin.bsky.social' ) );

		$this->assertSame( 0, Typed_Mentions::contact_named( 'twin.bsky.social' ) );
		$added = Typed_Mentions::add_unknown( '@twin.bsky.social', $network );
		$this->assertCount( 1, $added );
		$this->assertTrue( $added[0]['new'] );
	}
}
