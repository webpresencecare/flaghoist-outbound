<?php
/**
 * REST routes of the Accounts screen: the publishing settings of Flaghoist Log's networks and accounts (Publishing),
 * the connection details each account's protocol needs (Log's secrets: accepted and saved, never returned, only which
 * ones are saved) and Test connection. Networks and accounts themselves are added in Log.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Network and account publishing settings, connection details, Test connection.
 */
final class Rest_Accounts {

	/** Seconds between two tests of one account (some services rate-limit logins). */
	public const TEST_PAUSE = 5;

	/** Transient prefix of the pause between tests. */
	public const TEST_LOCK = 'flaghoist_outbound_test_';

	/** Fields kept in the account's term meta (not secret). */
	private const META_FIELDS = array( 'author_urn', 'page_id' );

	/** Secrets that only ever go to the account's server: a new server without a new one drops the saved one. */
	private const SERVER_BOUND = array( 'access_token', 'app_password' );

	/**
	 * Registers the routes (called by Rest::routes()).
	 *
	 * @return void
	 */
	public static function routes(): void {
		$id     = array(
			'id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);
		$secret = array(
			'type'      => 'string',
			'maxLength' => 4000,
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/accounts',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'list' ),
				'permission_callback' => array( Rest::class, 'can_use' ),
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/networks/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( __CLASS__, 'save_network' ),
				'permission_callback' => array( Rest::class, 'can_use' ),
				'args'                => array_merge(
					$id,
					array(
						'char_limit' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => 1000000,
						),
						'image_size' => array(
							'type'    => 'string',
							'pattern' => '^([0-9]{1,5}x[0-9]{1,5})?$',
						),
						'mentions'   => array( 'type' => 'boolean' ),
					)
				),
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/accounts/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( __CLASS__, 'save_account' ),
				'permission_callback' => array( Rest::class, 'can_use' ),
				'args'                => array_merge(
					$id,
					array(
						'connection'    => array(
							'type' => 'string',
							'enum' => Publishing::CONNECTIONS,
						),
						'char_limit'    => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => 1000000,
						),
						'token_expires' => array(
							'type'    => 'string',
							'pattern' => '^([0-9]{4}-[0-9]{2}-[0-9]{2})?$',
						),
						'author_urn'    => array(
							'type'      => 'string',
							'maxLength' => 200,
							'pattern'   => '^(urn:li:[a-zA-Z]+:[A-Za-z0-9_-]+)?$',
						),
						'page_id'       => array(
							'type'    => 'string',
							'pattern' => '^[0-9]{0,40}$',
						),
						'server'        => $secret,
						'access_token'  => $secret,
						'identifier'    => $secret,
						'app_password'  => $secret,
					)
				),
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/accounts/(?P<id>\d+)/test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'test' ),
				'permission_callback' => array( Rest::class, 'can_use' ),
				'args'                => $id,
			)
		);
	}

	/**
	 * GET /accounts: Log's networks and accounts (retired ones included) with their publishing settings.
	 *
	 * @return WP_REST_Response
	 */
	public static function list(): WP_REST_Response {
		$counts = array();
		$items  = array();
		foreach ( Log::accounts() as $account ) {
			$items[]                                = self::account_item( $account );
			$counts[ (int) $account['network_id'] ] = ( $counts[ (int) $account['network_id'] ] ?? 0 ) + 1;
		}
		$networks = array();
		foreach ( Log::networks() as $network ) {
			$networks[] = self::network_item( $network, $counts[ (int) $network['id'] ] ?? 0 );
		}
		return new WP_REST_Response(
			array(
				'networks' => $networks,
				'accounts' => $items,
			)
		);
	}

	/**
	 * POST /networks/<id>: saves a network's publishing settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_network( WP_REST_Request $request ) {
		$id      = (int) $request->get_param( 'id' );
		$network = Log::network( $id );
		if ( ! $network ) {
			return new WP_Error( 'flaghoist_outbound_no_network', __( 'That network no longer exists.', 'flaghoist-outbound' ), array( 'status' => 404 ) );
		}
		Publishing::set_network( $id, Rest::changes( $request, array( 'char_limit', 'image_size', 'mentions' ) ) );
		return new WP_REST_Response( self::network_item( $network, count( Log::accounts( array( 'network_id' => $id ) ) ) ) );
	}

	/**
	 * POST /accounts/<id>: saves an account's publishing settings and connection details. A connection field given
	 * replaces the saved one, an empty one removes it; fields left out stay as they are, except that a server on another
	 * host drops the saved token or password (it was made for the old server and is never sent to another one).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_account( WP_REST_Request $request ) {
		$id      = (int) $request->get_param( 'id' );
		$account = Log::account( $id );
		if ( ! $account ) {
			return new WP_Error( 'flaghoist_outbound_no_account', __( 'That account no longer exists.', 'flaghoist-outbound' ), array( 'status' => 404 ) );
		}
		$protocol = Publishing::protocol( $id );
		$secrets  = array();
		foreach ( self::secret_fields( $protocol ) as $field ) {
			if ( $request->has_param( $field ) ) {
				$secrets[ $field ] = trim( (string) $request->get_param( $field ) );
			}
		}
		if ( array_key_exists( 'server', $secrets ) && self::server_host( $secrets['server'], $protocol ) !== self::server_host( (string) ( Log::connection( $id )['server'] ?? '' ), $protocol ) ) {
			foreach ( array_intersect( self::secret_fields( $protocol ), self::SERVER_BOUND ) as $field ) {
				if ( '' === ( $secrets[ $field ] ?? '' ) ) {
					$secrets[ $field ] = '';
				}
			}
		}
		if ( $secrets ) {
			$saved = Log::set_connection( $id, $secrets );
			if ( is_wp_error( $saved ) ) {
				return Rest::error( $saved );
			}
		}

		$data = Rest::changes( $request, array( 'connection', 'char_limit' ) );
		foreach ( self::META_FIELDS as $field ) {
			if ( $request->has_param( $field ) && in_array( $field, Publishing::FIELDS[ $protocol ] ?? array(), true ) ) {
				$data[ $field ] = trim( (string) $request->get_param( $field ) );
			}
		}
		if ( $request->has_param( 'token_expires' ) ) {
			$date                  = (string) $request->get_param( 'token_expires' );
			$data['token_expires'] = '' !== $date && false !== strtotime( $date . ' 00:00:00 UTC' ) ? $date . ' 00:00:00' : '';
		}
		if ( $secrets || array_intersect_key( $data, array_flip( self::META_FIELDS ) ) ) {
			// New details: the last test no longer says anything about them.
			$data['status']       = '';
			$data['connected_at'] = '';
		}
		Publishing::set_account( $id, $data );
		return new WP_REST_Response( self::account_item( $account ) );
	}

	/**
	 * POST /accounts/<id>/test: checks an automated account's connection with one harmless read (or one login), never a
	 * post (Publishers::verify(), which records the result on the account).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function test( WP_REST_Request $request ) {
		$id      = (int) $request->get_param( 'id' );
		$account = Log::account( $id );
		if ( ! $account ) {
			return new WP_Error( 'flaghoist_outbound_no_account', __( 'That account no longer exists.', 'flaghoist-outbound' ), array( 'status' => 404 ) );
		}
		if ( ! empty( $account['retired'] ) ) {
			return new WP_Error( 'flaghoist_outbound_retired', __( 'This account is retired: nothing is sent to it, so there is nothing to test.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		if ( '' === Publishing::protocol( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_no_protocol', __( 'This account’s network has no protocol Outbound can publish with, so there is nothing to test. Set one in Flaghoist Log’s Networks, or post to it by hand.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		if ( 'automated' !== Publishing::account( $id )['connection'] ) {
			return new WP_Error( 'flaghoist_outbound_manual_account', __( 'This account is posted to by hand: it has no connection to test.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		$missing = Publishing::missing_fields( $id );
		if ( $missing ) {
			return new WP_Error(
				'flaghoist_outbound_incomplete',
				__( 'Some connection details are missing: fill them in, then test again.', 'flaghoist-outbound' ),
				array(
					'status'  => 400,
					'missing' => $missing,
				)
			);
		}
		if ( get_transient( self::TEST_LOCK . $id ) ) {
			return new WP_Error( 'flaghoist_outbound_test_pause', __( 'Just tested: wait a few seconds before testing again.', 'flaghoist-outbound' ), array( 'status' => 429 ) );
		}
		set_transient( self::TEST_LOCK . $id, 1, self::TEST_PAUSE );

		try {
			$result = Publishers::verify( $id );
		} catch ( \Throwable $error ) {
			Log::log(
				'Test connection stopped',
				array(
					'account_id' => $id,
					'error'      => get_class( $error ),
				)
			);
			$result = array(
				'state'   => 'unreachable',
				'message' => __( 'The test stopped unexpectedly. Flaghoist Log’s debug log has a line about it when debugging is on.', 'flaghoist-outbound' ),
			);
		}
		// Publishers::verify() has recorded the state (and when it last passed) on the account.
		$state   = isset( $result['state'] ) && is_string( $result['state'] ) && '' !== $result['state'] ? sanitize_key( $result['state'] ) : 'unreachable';
		$message = isset( $result['message'] ) && is_string( $result['message'] ) ? sanitize_text_field( $result['message'] ) : '';
		return new WP_REST_Response(
			array(
				'state'   => $state,
				'message' => '' !== $message ? $message : self::state_message( $state ),
				'account' => self::account_item( $account ),
			)
		);
	}

	/**
	 * A plain sentence for a state, when the test gave none.
	 *
	 * @param string $state State.
	 * @return string
	 */
	private static function state_message( string $state ): string {
		return match ( $state ) {
			'connected'   => __( 'Connected: the details work.', 'flaghoist-outbound' ),
			'auth_failed' => __( 'The service refused these details. Check them, save, and test again.', 'flaghoist-outbound' ),
			'incomplete'  => __( 'Some connection details are missing.', 'flaghoist-outbound' ),
			default       => __( 'The service could not be reached. Check the server address, or try again later.', 'flaghoist-outbound' ),
		};
	}

	/**
	 * A stored GMT time as the site's date ('' when none).
	 *
	 * @param string $gmt Y-m-d H:i:s, GMT.
	 * @return string
	 */
	private static function day( string $gmt ): string {
		$time = '' !== $gmt ? strtotime( $gmt . ' UTC' ) : false;
		return false !== $time ? (string) wp_date( (string) get_option( 'date_format' ), $time ) : '';
	}

	/**
	 * The secret fields (Log's connection details) a protocol needs.
	 *
	 * @param string $protocol Protocol ('' for none).
	 * @return string[]
	 */
	public static function secret_fields( string $protocol ): array {
		return array_values( array_intersect( Publishing::FIELDS[ $protocol ] ?? array(), Log::CONNECTION_FIELDS ) );
	}

	/**
	 * The host (and port) of a server address as typed or saved; an empty Bluesky server is its default.
	 *
	 * @param string $server   Address.
	 * @param string $protocol Protocol.
	 * @return string
	 */
	private static function server_host( string $server, string $protocol ): string {
		$server = trim( $server );
		if ( '' === $server && 'bluesky' === $protocol ) {
			$server = Publisher_Bluesky::DEFAULT_PDS;
		}
		if ( '' !== $server && ! str_contains( $server, '://' ) ) {
			$server = 'https://' . $server;
		}
		$host = wp_parse_url( $server, PHP_URL_HOST );
		$port = wp_parse_url( $server, PHP_URL_PORT );
		return ( is_string( $host ) ? strtolower( $host ) : '' ) . ( is_int( $port ) ? ':' . $port : '' );
	}

	/**
	 * A network for the screen.
	 *
	 * @param array<string, mixed> $network  Log's network.
	 * @param int                  $accounts How many accounts it has.
	 * @return array<string, mixed>
	 */
	private static function network_item( array $network, int $accounts ): array {
		$id       = (int) $network['id'];
		$settings = Publishing::network( $id );
		$protocol = (string) $network['publisher'];
		return array(
			'id'            => $id,
			'label'         => (string) $network['label'],
			'network_key'   => (string) $network['network_key'],
			'protocol'      => in_array( $protocol, Publishing::PROTOCOLS, true ) ? $protocol : '',
			'char_limit'    => $settings['char_limit'],
			'image_size'    => $settings['image_size'],
			'mentions'      => $settings['mentions'],
			'account_count' => $accounts,
		);
	}

	/**
	 * An account for the screen: its settings, which connection details are saved (never their values), what is missing.
	 *
	 * @param array<string, mixed> $account Log's account.
	 * @return array<string, mixed>
	 */
	public static function account_item( array $account ): array {
		$id       = (int) $account['id'];
		$protocol = Publishing::protocol( $id );
		$settings = Publishing::account( $id );
		$project  = Log::project( (int) $account['workspace_id'] );
		$stored   = Log::connection( $id );
		$saved    = array();
		foreach ( Publishing::FIELDS[ $protocol ] ?? array() as $field ) {
			$saved[ $field ] = in_array( $field, self::META_FIELDS, true ) ? '' !== $settings[ $field ] : ! empty( $stored[ $field ] );
		}
		unset( $stored );
		return array(
			'id'            => $id,
			'label'         => (string) $account['label'],
			'name'          => Log::account_name( $account ),
			'handle'        => (string) $account['handle'],
			'network_id'    => (int) $account['network_id'],
			'network'       => (string) $account['network_label'],
			'project_id'    => $project ? $project['id'] : 0,
			'project'       => $project ? $project['name'] : '',
			'retired'       => ! empty( $account['retired'] ),
			'protocol'      => $protocol,
			'connection'    => $settings['connection'],
			'char_limit'    => $settings['char_limit'],
			'limit'         => Publishing::char_limit( $id ),
			'status'        => $settings['status'],
			'connected_at'  => $settings['connected_at'],
			'connected_on'  => self::day( $settings['connected_at'] ),
			'token_expires' => '' !== $settings['token_expires'] ? substr( $settings['token_expires'], 0, 10 ) : '',
			'expires_on'    => self::day( $settings['token_expires'] ),
			'author_urn'    => $settings['author_urn'],
			'page_id'       => $settings['page_id'],
			'fields'        => Publishing::FIELDS[ $protocol ] ?? array(),
			'optional'      => Publishing::OPTIONAL_FIELDS[ $protocol ] ?? array(),
			'saved'         => $saved,
			'missing'       => 'automated' === $settings['connection'] ? Publishing::missing_fields( $id ) : array(),
			'automated'     => Publishing::is_automated( $id ),
			'pending'       => Variants::count_pending( $id ),
		);
	}
}
