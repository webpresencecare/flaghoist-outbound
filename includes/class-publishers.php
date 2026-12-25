<?php
/**
 * The publishers, by protocol (a Flaghoist Log network's `publisher`), never by a network's key or label: a network
 * called "My Mastodon" with the `fediverse` protocol uses the Fediverse publisher. Also "Test connection".
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Publisher registry.
 *
 * @phpstan-import-type Check from Publisher
 */
final class Publishers {

	/** Built-in publishers: protocol => class. */
	public const CLASSES = array(
		'fediverse' => Publisher_Fediverse::class,
		'bluesky'   => Publisher_Bluesky::class,
		'linkedin'  => Publisher_LinkedIn::class,
		'facebook'  => Publisher_Facebook::class,
		'wordpress' => Publisher_WordPress::class, // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- the protocol key, lowercase as Flaghoist Log stores it.
	);

	/**
	 * Every publisher: protocol => class (a subclass of Publisher).
	 *
	 * @return array<string, class-string<Publisher>>
	 */
	public static function classes(): array {
		/**
		 * Filters the publishers: protocol => class name (extending Flaghoist\Outbound\Publisher). Accounts of a network
		 * whose protocol has no publisher are posted by hand.
		 *
		 * @param array<string, string> $classes Classes.
		 */
		$classes = apply_filters( 'flaghoist_outbound_publishers', self::CLASSES );
		$out     = array();
		foreach ( is_array( $classes ) ? $classes : self::CLASSES as $protocol => $class ) {
			if ( is_string( $protocol ) && '' !== $protocol && is_string( $class ) && is_subclass_of( $class, Publisher::class ) ) {
				$out[ $protocol ] = $class;
			}
		}
		return $out;
	}

	/**
	 * A protocol's publisher.
	 *
	 * @param string $protocol Protocol.
	 * @return Publisher|null
	 */
	public static function for_protocol( string $protocol ): ?Publisher {
		$classes = self::classes();
		return isset( $classes[ $protocol ] ) ? new $classes[ $protocol ]() : null;
	}

	/**
	 * The protocol of an account's network ('' when none).
	 *
	 * @param int $account_id Account id.
	 * @return string
	 */
	public static function protocol( int $account_id ): string {
		$account = Log::account( $account_id );
		$network = $account ? Log::network( (int) $account['network_id'] ) : null;
		return $network ? (string) $network['publisher'] : '';
	}

	/**
	 * An account's publisher (null: its network has none, it is posted by hand).
	 *
	 * @param int $account_id Account id.
	 * @return Publisher|null
	 */
	public static function for_account( int $account_id ): ?Publisher {
		$protocol = self::protocol( $account_id );
		return '' !== $protocol ? self::for_protocol( $protocol ) : null;
	}

	/**
	 * Most pictures a protocol takes in one post.
	 *
	 * @param string $protocol Protocol.
	 * @return int 0: no limit.
	 */
	public static function max_images( string $protocol ): int {
		$classes = self::classes();
		return isset( $classes[ $protocol ] ) ? max( 0, (int) $classes[ $protocol ]::MAX_IMAGES ) : 0;
	}

	/**
	 * "Test connection": a read-only check of an account's credentials, then its state saved (connected, auth_failed,
	 * unreachable, incomplete; the time it last passed).
	 *
	 * @param int $account_id Account id.
	 * @return Check
	 */
	public static function verify( int $account_id ): array {
		if ( ! Log::account( $account_id ) ) {
			return array(
				'state'   => 'incomplete',
				'message' => __( 'That account no longer exists.', 'flaghoist-outbound' ),
			);
		}
		$publisher = self::for_account( $account_id );
		if ( ! $publisher ) {
			return array(
				'state'   => 'unsupported',
				'message' => __( 'This account\'s network has no publisher: its posts are made by hand.', 'flaghoist-outbound' ),
			);
		}
		try {
			$result = $publisher->verify( Publishing::credentials( $account_id ) );
		} catch ( \Throwable $e ) {
			$result = array(
				'state'   => 'unreachable',
				'message' => $e->getMessage(),
			);
		}
		$state = $result['state'];
		if ( 'connected' === $state ) {
			Publishing::set_account(
				$account_id,
				array(
					'status'       => 'connected',
					'connected_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
		} elseif ( in_array( $state, Publishing::STATES, true ) && '' !== $state ) {
			Publishing::set_account( $account_id, array( 'status' => $state ) );
		}
		Log::log(
			'Connection test',
			array(
				'account' => $account_id,
				'state'   => $state,
			)
		);
		return $result;
	}
}
