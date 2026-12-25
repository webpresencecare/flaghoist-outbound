<?php
/**
 * Publishing settings of Flaghoist Log's networks and accounts. Secrets (server, token, identifier, app password) are
 * Log's connection details, encrypted by Log: one place for reading and publishing. What only publishing needs and
 * is not secret is term meta here: a network's limits, an account's connection type, character limit, state, the
 * LinkedIn author and the Facebook Page.
 *
 * Fields per protocol (the network's `publisher`):
 * - fediverse: server (instance), access_token.
 * - bluesky: identifier (handle or e-mail), app_password, server (PDS, default https://bsky.social).
 * - linkedin: access_token; author_urn (meta).
 * - facebook: access_token (the Page's token); page_id (meta).
 * - WordPress: server (the site's address), identifier (user name), app_password (an application password).
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Network and account publishing settings.
 *
 * @phpstan-type NetworkSettings array{char_limit: int, image_size: string, mentions: bool}
 * @phpstan-type AccountSettings array{connection: string, char_limit: int, status: string, connected_at: string, token_expires: string, author_urn: string, page_id: string}
 */
final class Publishing {

	/** Network meta. */
	public const NETWORK_META = array(
		'char_limit' => '_flaghoist_outbound_char_limit',
		'image_size' => '_flaghoist_outbound_image_size',
		'mentions'   => '_flaghoist_outbound_mentions',
	);

	/** Account meta. */
	public const ACCOUNT_META = array(
		'connection'    => '_flaghoist_outbound_connection',
		'char_limit'    => '_flaghoist_outbound_char_limit',
		'status'        => '_flaghoist_outbound_status',
		'connected_at'  => '_flaghoist_outbound_connected_at',
		'token_expires' => '_flaghoist_outbound_token_expires',
		'author_urn'    => '_flaghoist_outbound_author_urn',
		'page_id'       => '_flaghoist_outbound_page_id',
	);

	/** Connection types: automated (a publisher sends it) or manual (a reminder, then posted by hand). */
	public const CONNECTIONS = array( 'manual', 'automated' );

	/** Account states after a check. */
	public const STATES = array( '', 'connected', 'auth_failed', 'unreachable', 'incomplete' );

	/** Protocols with a publisher. */
	public const PROTOCOLS = array( 'fediverse', 'bluesky', 'linkedin', 'facebook', 'wordpress' );

	/** Which secrets each protocol needs (Log's connection fields), and which meta. */
	public const FIELDS = array(
		'fediverse' => array( 'server', 'access_token' ),
		'bluesky'   => array( 'identifier', 'app_password', 'server' ),
		'linkedin'  => array( 'access_token', 'author_urn' ),
		'facebook'  => array( 'access_token', 'page_id' ),
		'wordpress' => array( 'server', 'identifier', 'app_password' ),
	);

	/** Fields that may be left empty (a default applies). */
	public const OPTIONAL_FIELDS = array( 'bluesky' => array( 'server' ) );

	/**
	 * A network's publishing settings.
	 *
	 * @param int $network_id Network id.
	 * @return NetworkSettings
	 */
	public static function network( int $network_id ): array {
		$meta = static fn( string $field ): string => (string) get_term_meta( $network_id, self::NETWORK_META[ $field ], true );
		return array(
			'char_limit' => max( 0, (int) $meta( 'char_limit' ) ),
			'image_size' => $meta( 'image_size' ),
			'mentions'   => '1' === $meta( 'mentions' ),
		);
	}

	/**
	 * Saves a network's publishing settings (fields given only).
	 *
	 * @param int                  $network_id Network id.
	 * @param array<string, mixed> $data       char_limit, image_size, mentions.
	 * @return void
	 */
	public static function set_network( int $network_id, array $data ): void {
		if ( array_key_exists( 'char_limit', $data ) ) {
			self::term_meta( $network_id, self::NETWORK_META['char_limit'], (string) max( 0, (int) $data['char_limit'] ), '0' );
		}
		if ( array_key_exists( 'image_size', $data ) ) {
			self::term_meta( $network_id, self::NETWORK_META['image_size'], sanitize_text_field( (string) $data['image_size'] ), '' );
		}
		if ( array_key_exists( 'mentions', $data ) ) {
			self::term_meta( $network_id, self::NETWORK_META['mentions'], empty( $data['mentions'] ) ? '' : '1', '' );
		}
	}

	/**
	 * An account's publishing settings.
	 *
	 * @param int $account_id Account id.
	 * @return AccountSettings
	 */
	public static function account( int $account_id ): array {
		$meta       = static fn( string $field ): string => (string) get_term_meta( $account_id, self::ACCOUNT_META[ $field ], true );
		$connection = $meta( 'connection' );
		$status     = $meta( 'status' );
		return array(
			'connection'    => in_array( $connection, self::CONNECTIONS, true ) ? $connection : 'manual',
			'char_limit'    => max( 0, (int) $meta( 'char_limit' ) ),
			'status'        => in_array( $status, self::STATES, true ) ? $status : '',
			'connected_at'  => $meta( 'connected_at' ),
			'token_expires' => $meta( 'token_expires' ),
			'author_urn'    => $meta( 'author_urn' ),
			'page_id'       => $meta( 'page_id' ),
		);
	}

	/**
	 * Saves an account's publishing settings (fields given only; secrets go to Log::set_connection()).
	 *
	 * @param int                  $account_id Account id.
	 * @param array<string, mixed> $data       connection, char_limit, status, connected_at, token_expires, author_urn, page_id.
	 * @return void
	 */
	public static function set_account( int $account_id, array $data ): void {
		foreach ( self::ACCOUNT_META as $field => $key ) {
			if ( ! array_key_exists( $field, $data ) ) {
				continue;
			}
			$value = is_scalar( $data[ $field ] ) ? (string) $data[ $field ] : '';
			$value = match ( $field ) {
				'connection' => in_array( $value, self::CONNECTIONS, true ) ? $value : 'manual',
				'char_limit' => (string) max( 0, (int) $value ),
				'status'     => in_array( $value, self::STATES, true ) ? $value : '',
				default      => sanitize_text_field( $value ),
			};
			self::term_meta( $account_id, $key, $value, 'char_limit' === $field ? '0' : '' );
		}
	}

	/**
	 * Sets a term meta value, or deletes it when it equals the empty value.
	 *
	 * @param int    $term_id Term id.
	 * @param string $key     Meta key.
	 * @param string $value   Value.
	 * @param string $none   Value meaning "none".
	 * @return void
	 */
	private static function term_meta( int $term_id, string $key, string $value, string $none ): void {
		if ( $term_id < 1 ) {
			return;
		}
		if ( $value === $none || '' === $value ) {
			delete_term_meta( $term_id, $key );
		} else {
			update_term_meta( $term_id, $key, $value );
		}
	}

	/**
	 * The protocol of an account's network ('' when it has none: manual only).
	 *
	 * @param int $account_id Account id.
	 * @return string
	 */
	public static function protocol( int $account_id ): string {
		$account  = Log::account( $account_id );
		$network  = $account ? Log::network( (int) $account['network_id'] ) : null;
		$protocol = $network ? (string) $network['publisher'] : '';
		return in_array( $protocol, self::PROTOCOLS, true ) ? $protocol : '';
	}

	/**
	 * Everything a publisher needs for an account: Log's secrets plus the meta fields of its protocol.
	 *
	 * @param int $account_id Account id.
	 * @return array<string, string>
	 */
	public static function credentials( int $account_id ): array {
		$out      = Log::connection( $account_id );
		$settings = self::account( $account_id );
		foreach ( array( 'author_urn', 'page_id' ) as $field ) {
			if ( '' !== $settings[ $field ] ) {
				$out[ $field ] = $settings[ $field ];
			}
		}
		return $out;
	}

	/**
	 * Whether an account is sent by a publisher (automated, with a protocol and every needed field).
	 *
	 * @param int $account_id Account id.
	 * @return bool
	 */
	public static function is_automated( int $account_id ): bool {
		$protocol = self::protocol( $account_id );
		if ( '' === $protocol || 'automated' !== self::account( $account_id )['connection'] ) {
			return false;
		}
		return array() === self::missing_fields( $account_id );
	}

	/**
	 * The fields an automated account still lacks.
	 *
	 * @param int $account_id Account id.
	 * @return string[]
	 */
	public static function missing_fields( int $account_id ): array {
		$protocol = self::protocol( $account_id );
		if ( '' === $protocol ) {
			return array();
		}
		$have     = self::credentials( $account_id );
		$optional = self::OPTIONAL_FIELDS[ $protocol ] ?? array();
		return array_values( array_filter( self::FIELDS[ $protocol ], static fn( string $field ): bool => ! in_array( $field, $optional, true ) && empty( $have[ $field ] ) ) );
	}

	/**
	 * The character limit of an account: its own, else its network's; 0 = none.
	 *
	 * @param int $account_id Account id.
	 * @return int
	 */
	public static function char_limit( int $account_id ): int {
		$own = self::account( $account_id )['char_limit'];
		if ( $own > 0 ) {
			return $own;
		}
		$account = Log::account( $account_id );
		return $account ? self::network( (int) $account['network_id'] )['char_limit'] : 0;
	}
}
