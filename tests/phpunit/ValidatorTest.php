<?php
/**
 * The last check before a send.
 *
 * @package Flaghoist\Outbound
 */

require_once __DIR__ . '/includes/class-sending-testcase.php';

use Flaghoist\Log\Accounts;
use Flaghoist\Outbound\Log;
use Flaghoist\Outbound\Validator;
use Flaghoist\Outbound\Variants;

/**
 * @covers \Flaghoist\Outbound\Validator
 */
class ValidatorTest extends Sending_TestCase {

	public function test_a_complete_variant_passes_and_is_stamped(): void {
		$id = $this->variant( $this->broadcast(), $this->fedi_account() );
		$this->assertSame( array(), Validator::check( $id ) );
		$this->assertNotSame( '', get_post_meta( $id, Variants::META_VALIDATED_AT, true ) );
	}

	public function test_a_contact_that_never_had_a_handle_is_written_as_a_name(): void {
		$contact = $this->contact( 'Nobody Here' );
		$id      = $this->variant( $this->broadcast( 'Hi {{contact:' . $contact . '}}' ), $this->fedi_account() );
		$this->assertSame( array(), Validator::check( $id ) );
	}

	public function test_a_retired_account(): void {
		$account = $this->fedi_account();
		$id      = $this->variant( $this->broadcast(), $account );
		$this->assertTrue( Accounts::set_retired( $account, true ) );
		$failures = Validator::check( $id );
		$this->assertCount( 1, $failures );
		$this->assertStringContainsString( 'retired', $failures[0] );
	}

	public function test_an_automated_account_missing_its_token(): void {
		$account  = $this->account( array( 'label' => 'Half' ), array( 'connection' => 'automated' ), array( 'server' => 'https://social.example' ) );
		$failures = Validator::check( $this->variant( $this->broadcast(), $account ) );
		$this->assertCount( 1, $failures );
		$this->assertStringContainsString( 'access_token', $failures[0] );
	}

	public function test_an_account_whose_credentials_were_refused(): void {
		$failures = Validator::check( $this->variant( $this->broadcast(), $this->fedi_account( array( 'status' => 'auth_failed' ) ) ) );
		$this->assertCount( 1, $failures );
		$this->assertStringContainsString( 'refused', $failures[0] );
	}

	public function test_a_manual_account_needs_no_credentials(): void {
		$this->assertSame( array(), Validator::check( $this->variant( $this->broadcast(), $this->manual_account() ) ) );
	}

	public function test_the_character_limit_counts_the_text_as_sent(): void {
		$network = $this->network();
		$contact = $this->contact( 'Ada', array( array( $network, 'ada@social.example' ) ) );
		// "Hi {{contact:N}}" is short as written, but goes out as "Hi @ada@social.example" (22 characters).
		$id = $this->variant( $this->broadcast( 'Hi {{contact:' . $contact . '}}' ), $this->fedi_account( array( 'char_limit' => 21 ) ) );
		$this->assertCount( 1, Validator::check( $id ) );
		$ok = $this->variant( $this->broadcast( 'Hi {{contact:' . $contact . '}}' ), $this->fedi_account( array( 'char_limit' => 22 ) ) );
		$this->assertSame( array(), Validator::check( $ok ) );
	}

	public function test_graphemes_count_as_one_character(): void {
		if ( ! function_exists( 'grapheme_strlen' ) ) {
			$this->markTestSkipped( 'PHP intl is not installed.' );
		}
		$id = $this->variant( $this->broadcast( '👍🏽👍🏽👍🏽' ), $this->fedi_account( array( 'char_limit' => 3 ) ) );
		$this->assertSame( array(), Validator::check( $id ) );
	}

	public function test_a_video_network_needs_a_valid_video_address(): void {
		$network = $this->network(
			array(
				'network_key'   => 'tube',
				'label'         => 'Tube',
				'publisher'     => '',
				'content_style' => 'video',
			)
		);
		$account = $this->account(
			array(
				'label'      => 'Tube channel',
				'network_id' => $network,
			)
		);
		$without = $this->variant( $this->broadcast(), $account );
		$this->assertCount( 1, Validator::check( $without ) );
		$bad = $this->variant( $this->broadcast(), $account, array( 'video_url' => 'javascript:alert(1)' ) );
		$this->assertCount( 1, Validator::check( $bad ) );
		$good = $this->variant( $this->broadcast(), $account, array( 'video_url' => 'https://tube.example/watch/1' ) );
		$this->assertSame( 'https://tube.example/watch/1', get_post_meta( $good, Log::meta_key( 'video_url' ), true ) );
		$this->assertSame( array(), Validator::check( $good ) );
	}

	public function test_something_that_is_not_a_variant(): void {
		$this->assertCount( 1, Validator::check( self::factory()->post->create() ) );
	}
}
