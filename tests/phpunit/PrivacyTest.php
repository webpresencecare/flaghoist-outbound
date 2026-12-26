<?php
/**
 * Privacy: the suggested policy text, the personal data exporter and eraser (a request's address matched against the
 * handles), and deleting a contact without losing a word in the texts not sent yet.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Outbound\Contacts;
use Flaghoist\Outbound\Privacy;

/**
 * @covers \Flaghoist\Outbound\Privacy
 */
class PrivacyTest extends Outbound_TestCase {

	public function test_the_policy_text_names_the_private_contacts(): void {
		$text = Privacy::text();
		$this->assertStringStartsWith( '<p>', $text );
		$this->assertStringContainsString( 'private list of people', $text );
		$this->assertStringContainsString( 'AI provider', $text );
		$this->assertSame( 10, has_action( 'admin_init', array( Privacy::class, 'policy_content' ) ) );
	}

	public function test_the_exporter_and_eraser_are_registered(): void {
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$this->assertSame( array( Privacy::class, 'export' ), $exporters[ Privacy::ID ]['callback'] );
		$this->assertSame( array( Privacy::class, 'erase' ), $erasers[ Privacy::ID ]['callback'] );
	}

	public function test_the_export_finds_the_contact_holding_the_address_as_a_handle(): void {
		$fedi = $this->network();
		$bsky = $this->bluesky();
		$id   = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@social.example' ), array( $bsky, 'jane.example' ) ), array( 'Janie' ) );
		$this->contact( 'John Roe', array( array( $fedi, 'john@social.example' ) ) );

		$export = Privacy::export( 'JANE@social.example' );

		$this->assertTrue( $export['done'] );
		$this->assertCount( 1, $export['data'] );
		$item = $export['data'][0];
		$this->assertSame( 'flaghoist-outbound-contact-' . $id, $item['item_id'] );
		$values = array_column( $item['data'], 'value', 'name' );
		$this->assertSame( 'Jane Doe', $values['Name'] );
		$this->assertSame( 'Janie', $values['Alternative names'] );
		$this->assertSame( 'Bluesky: jane.example, Fediverse: jane@social.example', $values['Handles'] );

		$this->assertSame( array(), Privacy::export( 'jane@social.example', 2 )['data'], 'One page holds them all.' );
		$this->assertSame( array(), Privacy::export( 'nobody@social.example' )['data'] );
		$this->assertSame( array(), Privacy::contacts_with_handle( 'jane.example' ), 'Only an address shape matches.' );
	}

	public function test_network_and_handle_is_a_text_of_its_own_for_translators(): void {
		$this->contact( 'Jane Doe', array( array( $this->network(), 'jane@social.example' ) ) );
		// "%1$s: %2$s" means other things elsewhere (a network and an account, an account and its test result).
		add_filter(
			'gettext_with_context_flaghoist-outbound',
			static fn ( string $translation, string $text, string $context ): string => 'network and handle' === $context && '%1$s: %2$s' === $text ? '%2$s (%1$s)' : $translation,
			10,
			3
		);
		$values = array_column( Privacy::export( 'jane@social.example' )['data'][0]['data'], 'value', 'name' );
		$this->assertSame( 'jane@social.example (Fediverse)', $values['Handles'] );
	}

	public function test_the_eraser_deletes_the_contact_and_keeps_the_texts_whole(): void {
		$fedi      = $this->network();
		$id        = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@social.example' ) ) );
		$other     = $this->contact( 'John Roe', array( array( $fedi, 'john@social.example' ) ) );
		$broadcast = $this->broadcast( 'Thanks {{contact:' . $id . '|first}} and {{contact:' . $other . '}}' );
		$variant   = $this->variant( $broadcast, $this->account() );

		$result = Privacy::erase( 'jane@social.example' );

		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertTrue( $result['done'] );
		$this->assertCount( 1, $result['messages'] );
		$this->assertStringContainsString( '2 texts', $result['messages'][0] );
		$this->assertFalse( Contacts::exists( $id ) );
		$this->assertSame( 0, Contacts::find_by_handle( $fedi, 'jane@social.example' ) );
		$this->assertTrue( Contacts::exists( $other ) );
		$this->assertSame( 'Thanks Jane and {{contact:' . $other . '}}', get_post_field( 'post_content', $broadcast ) );
		$this->assertSame( 'Thanks Jane and {{contact:' . $other . '}}', get_post_field( 'post_content', $variant ) );

		$again = Privacy::erase( 'jane@social.example' );
		$this->assertFalse( $again['items_removed'] );
		$this->assertSame( array(), $again['messages'] );
	}

	public function test_forget_contact_only_deletes_contacts(): void {
		$post = self::factory()->post->create();
		$this->assertFalse( Privacy::forget_contact( $post ) );
		$this->assertFalse( Privacy::forget_contact( 999999 ) );
		$this->assertNotNull( get_post( $post ) );
		$this->assertSame( 0, Privacy::forget_contact( $this->contact( 'Jane Doe' ) ), 'Mentioned nowhere.' );
	}
}
