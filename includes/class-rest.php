<?php
/**
 * REST routes (`flaghoist-outbound/v1`): the settings here; each part registers its own routes from its class
 * (ROUTE_CLASSES). Every route checks the one capability (Access) and sanitizes its input; secrets never come back.
 * A route that reads, changes or makes a variant also asks for the timeline's own right on that post (Variant_Guard).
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
 * Route registration and shared helpers.
 */
final class Rest {

	/** Namespace. */
	public const REST_NAMESPACE = 'flaghoist-outbound/v1';

	/** Classes with a static routes() method, registered in this order. */
	public const ROUTE_CLASSES = array(
		Rest_Composer::class,
		Rest_Variants::class,
		Rest_Contacts::class,
		Rest_Accounts::class,
		Rest_Walls::class,
	);

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public static function routes(): void {
		$flag = array( 'type' => 'boolean' );
		register_rest_route(
			self::REST_NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_site' ),
					'permission_callback' => array( __CLASS__, 'can_use' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( __CLASS__, 'save_site' ),
					'permission_callback' => array( __CLASS__, 'can_use' ),
					'args'                => array(
						'delete_data' => $flag,
						'notify'      => array(
							'type'      => 'string',
							'maxLength' => 254,
						),
					),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/network-settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_network' ),
					'permission_callback' => array( __CLASS__, 'can_manage_network' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( __CLASS__, 'save_network' ),
					'permission_callback' => array( __CLASS__, 'can_manage_network' ),
					'args'                => array( 'delete_data' => $flag ),
				),
			)
		);
		foreach ( self::ROUTE_CLASSES as $class ) {
			if ( class_exists( $class ) ) {
				$class::routes();
			}
		}
	}

	/**
	 * Permission callback of every Outbound route.
	 *
	 * @return bool
	 */
	public static function can_use(): bool {
		return Access::can_use();
	}

	/**
	 * Permission callback of the routes that make variants: Outbound's capability, and the right to add posts to the
	 * timeline (a variant is one).
	 *
	 * @return bool
	 */
	public static function can_add_variants(): bool {
		return Access::can_use() && Variant_Guard::allows_new();
	}

	/**
	 * The answer to someone who may use Outbound but lacks the timeline's right on a variant.
	 *
	 * @return WP_Error
	 */
	public static function forbidden(): WP_Error {
		return new WP_Error(
			'flaghoist_outbound_forbidden',
			__( 'You are not allowed to do this to that post: besides Flaghoist Outbound, it takes the right to do so on the timeline.', 'flaghoist-outbound' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Permission callback of the network route.
	 *
	 * @return bool|WP_Error
	 */
	public static function can_manage_network() {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return false;
		}
		if ( ! Settings::network_wide() ) {
			return new WP_Error( 'flaghoist_outbound_not_network_wide', __( 'The plugin is not active for the whole network.', 'flaghoist-outbound' ), array( 'status' => 404 ) );
		}
		return true;
	}

	/**
	 * A WP_Error with an HTTP status for a REST answer (400 unless it says otherwise).
	 *
	 * @param WP_Error $error  Error.
	 * @param int      $status Status.
	 * @return WP_Error
	 */
	public static function error( WP_Error $error, int $status = 400 ): WP_Error {
		$data = $error->get_error_data();
		if ( ! is_array( $data ) || ! isset( $data['status'] ) ) {
			$error->add_data( array_merge( is_array( $data ) ? $data : array(), array( 'status' => $status ) ) );
		}
		return $error;
	}

	/**
	 * GET: the site's settings.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_site(): WP_REST_Response {
		return new WP_REST_Response( Settings::site_values() );
	}

	/**
	 * POST: saves the site's settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function save_site( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( Settings::update_site( self::changes( $request, array( 'delete_data', 'notify' ) ) ) );
	}

	/**
	 * GET: the network's settings.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_network(): WP_REST_Response {
		return new WP_REST_Response( Settings::network_values() );
	}

	/**
	 * POST: saves the network's settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function save_network( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( Settings::update_network( self::changes( $request, array( 'delete_data' ) ) ) );
	}

	/**
	 * The given values among the known keys.
	 *
	 * @param WP_REST_Request    $request Request.
	 * @param array<int, string> $keys    Known keys.
	 * @return array<string, mixed>
	 */
	public static function changes( WP_REST_Request $request, array $keys ): array {
		$changes = array();
		foreach ( $keys as $key ) {
			if ( $request->has_param( $key ) ) {
				$changes[ $key ] = $request->get_param( $key );
			}
		}
		return $changes;
	}
}
