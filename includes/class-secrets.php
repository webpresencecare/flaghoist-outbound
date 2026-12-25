<?php
/**
 * Secrets: small values that must stay private (the other timelines' application passwords), encrypted in the site's
 * options. Accounts' connection details are Flaghoist Log's, kept by Log the same way.
 *
 * Each secret is one option, `flaghoist_outbound_secret_<name>` (dashes become underscores), not autoloaded, holding
 * base64( nonce . sodium_crypto_secretbox( value ) ) with a random nonce for every write. The key is derived with
 * sodium_crypto_generichash from the site's `SECURE_AUTH` key and salt (wp_salt( 'secure_auth' )) and the option's
 * name, so a value copied to another option or another site with other salts does not open. WordPress bundles
 * sodium_compat, so this works on every server.
 *
 * Changing the site's salts (wp-config.php) makes every saved secret unreadable: the application passwords must then
 * be entered again. A value that no longer opens is treated as absent, never as an error.
 *
 * Values are never logged, returned by REST routes or sent to the browser: callers keep that rule.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

use SodiumException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Encrypted secrets in the current site's options.
 */
final class Secrets {

	/** Prefix of the options. */
	public const OPTION_PREFIX = 'flaghoist_outbound_secret_';

	/**
	 * A secret's value ('' when none, or when it no longer opens). Never print, return or log it.
	 *
	 * @param string $name Name, for example "wall-3".
	 * @return string
	 */
	public static function get( string $name ): string {
		$stored = get_option( self::option( $name ) );
		return is_string( $stored ) ? self::open( $stored, $name ) : '';
	}

	/**
	 * Saves a secret ('' deletes it).
	 *
	 * @param string $name  Name.
	 * @param string $value Value.
	 * @return bool False when it could not be saved.
	 */
	public static function set( string $name, string $value ): bool {
		if ( '' === $value ) {
			self::delete( $name );
			return true;
		}
		$sealed = self::seal( $value, $name );
		if ( '' === $sealed ) {
			return false;
		}
		// Never unchanged (the nonce is new), so false means the database refused it.
		return update_option( self::option( $name ), $sealed, false );
	}

	/**
	 * Deletes a secret.
	 *
	 * @param string $name Name.
	 * @return void
	 */
	public static function delete( string $name ): void {
		delete_option( self::option( $name ) );
	}

	/**
	 * A secret's option name.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function option( string $name ): string {
		return self::OPTION_PREFIX . str_replace( '-', '_', sanitize_key( $name ) );
	}

	/**
	 * Encrypts a value: base64 of a random nonce followed by the box ('' when sodium fails).
	 *
	 * @param string $value Value.
	 * @param string $name  Secret's name (part of the key).
	 * @return string
	 */
	private static function seal( string $value, string $name ): string {
		try {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$box   = sodium_crypto_secretbox( $value, $nonce, self::key( $name ) );
		} catch ( SodiumException ) {
			return '';
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext stored as text, not obfuscation.
		return base64_encode( $nonce . $box );
	}

	/**
	 * Decrypts a stored value ('' when it does not open: other salts, another option's value, damaged data).
	 *
	 * @param string $stored Stored value.
	 * @param string $name   Secret's name (part of the key).
	 * @return string
	 */
	private static function open( string $stored, string $name ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary ciphertext stored as text, not obfuscation.
		$raw = base64_decode( $stored, true );
		if ( ! is_string( $raw ) || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return '';
		}
		try {
			$value = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key( $name ) );
		} catch ( SodiumException ) {
			return '';
		}
		return is_string( $value ) ? $value : '';
	}

	/**
	 * The key of one secret: the site's secure auth key and salt, hashed, then hashed again with the option's name.
	 *
	 * @param string $name Secret's name.
	 * @return string SODIUM_CRYPTO_SECRETBOX_KEYBYTES bytes.
	 * @throws SodiumException When sodium cannot hash (never with these lengths).
	 */
	private static function key( string $name ): string {
		$site = sodium_crypto_generichash( wp_salt( 'secure_auth' ), '', SODIUM_CRYPTO_GENERICHASH_BYTES );
		return sodium_crypto_generichash( self::option( $name ), $site, SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}
}
