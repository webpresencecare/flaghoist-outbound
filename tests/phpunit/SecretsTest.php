<?php
/**
 * Secrets: encrypted options (round trip, never autoloaded, nothing in plain text), values that no longer open (other
 * salts, damaged data, another option's value) read as empty.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Outbound\Secrets;
use Flaghoist\Outbound\Walls;

/**
 * @covers \Flaghoist\Outbound\Secrets
 */
class SecretsTest extends Outbound_TestCase {

	/** An application password as core shows it. */
	private const PASSWORD = 'abcd EFGH ijkl MNOP qrst UVWX';

	/**
	 * The stored row of a secret, straight from the database.
	 *
	 * @param string $name Secret's name.
	 * @return array{option_value: string, autoload: string}|null
	 */
	private function row( string $name ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the test reads what is really stored.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", Secrets::option( $name ) ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * A timeline, with the password or without.
	 *
	 * @param string $password Password ('' for none).
	 * @return int Wall id.
	 */
	private function wall( string $password = '' ): int {
		$wall = Walls::save(
			array(
				'label'    => 'Secret test',
				'url'      => 'https://wall.example',
				'username' => 'author',
				'password' => $password,
			)
		);
		$this->assertIsArray( $wall );
		return $wall['id'];
	}

	public function test_a_secret_round_trips_and_is_never_autoloaded(): void {
		$this->assertSame( '', Secrets::get( 'round-trip' ) );
		$this->assertTrue( Secrets::set( 'round-trip', 'café ☕ value' ) );
		$this->assertSame( 'café ☕ value', Secrets::get( 'round-trip' ) );
		$this->assertSame( 'flaghoist_outbound_secret_round_trip', Secrets::option( 'round-trip' ) );
		$this->assertContains( $this->row( 'round-trip' )['autoload'] ?? '', array( 'off', 'no' ) );

		$this->assertTrue( Secrets::set( 'round-trip', 'replaced' ) );
		$this->assertSame( 'replaced', Secrets::get( 'round-trip' ) );

		$this->assertTrue( Secrets::set( 'round-trip', '' ), 'An empty value deletes it.' );
		$this->assertNull( $this->row( 'round-trip' ) );
		$this->assertSame( '', Secrets::get( 'round-trip' ) );
	}

	public function test_nothing_is_stored_in_plain_text(): void {
		$wall   = $this->wall( self::PASSWORD );
		$stored = $this->row( Walls::secret_name( $wall ) )['option_value'] ?? '';
		$this->assertNotSame( '', $stored );
		foreach ( array( 'EFGH', 'abcdEFGH' ) as $plain ) {
			$this->assertStringNotContainsString( $plain, $stored );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the stored format.
			$this->assertStringNotContainsString( $plain, (string) base64_decode( $stored, true ) );
		}
		$this->assertTrue( Walls::has_password( $wall ) );

		// A new nonce for every write: the same value never looks the same twice.
		Secrets::set( 'twice', 'same' );
		$first = $this->row( 'twice' )['option_value'] ?? '';
		Secrets::set( 'twice', 'same' );
		$this->assertNotSame( $first, $this->row( 'twice' )['option_value'] ?? '' );
	}

	public function test_other_salts_give_empty_values_and_no_error(): void {
		$wall = $this->wall( self::PASSWORD );
		// The test case restores the hooks afterwards.
		add_filter( 'salt', static fn( string $salt, string $scheme ): string => 'secure_auth' === $scheme ? 'other-salt-' . $salt : $salt, 10, 2 );
		$this->assertFalse( Walls::has_password( $wall ), 'Changed salts: the password reads as absent.' );

		// Typed again with the new salts, it works again.
		$this->assertIsArray( Walls::save( array( 'password' => self::PASSWORD ), $wall ) );
		$this->assertTrue( Walls::has_password( $wall ) );
	}

	public function test_damaged_or_moved_values_give_empty_values(): void {
		foreach ( array( 'not base64 at all!', '', 'c2hvcnQ=', base64_encode( random_bytes( 80 ) ) ) as $garbage ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- random bytes in the stored format.
			update_option( Secrets::option( 'garbage' ), $garbage, false );
			$this->assertSame( '', Secrets::get( 'garbage' ) );
		}
		update_option( Secrets::option( 'garbage' ), array( 'not' => 'a string' ), false );
		$this->assertSame( '', Secrets::get( 'garbage' ) );

		// A value copied into another secret's option does not open there: the name is part of the key.
		Secrets::set( 'wall-1', 'one' );
		update_option( Secrets::option( 'wall-2' ), get_option( Secrets::option( 'wall-1' ) ), false );
		$this->assertSame( '', Secrets::get( 'wall-2' ) );
		$this->assertSame( 'one', Secrets::get( 'wall-1' ) );
	}
}
