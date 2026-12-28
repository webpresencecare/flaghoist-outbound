<?php
/**
 * REST routes of the Other timelines screen (`flaghoist-outbound/v1`; an other timeline is a `wall` in the code):
 *
 * - `walls` (list, create), `walls/<id>` (change, delete): the application password is write-only, answers only say
 *   `password_saved`.
 * - `walls/<id>/test`: the password works, and which accounts have a match there.
 * - `walls/<id>/retry`: pushes again what failed for that timeline (or one `variant_id`).
 * - `walls/setup`: Log's projects for the form.
 * - `walls/failures`: recent failures, every timeline.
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
 * Other timelines' routes.
 */
final class Rest_Walls {

	/**
	 * Registers the routes (from Rest::routes()).
	 *
	 * @return void
	 */
	public static function routes(): void {
		$can = array( Rest::class, 'can_use' );
		$id  = array(
			'id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);

		register_rest_route(
			Rest::REST_NAMESPACE,
			'/walls',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'list_walls' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'create_wall' ),
					'permission_callback' => $can,
					'args'                => self::wall_args( true ),
				),
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/walls/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( __CLASS__, 'update_wall' ),
					'permission_callback' => $can,
					'args'                => array_merge( self::wall_args( false ), $id ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( __CLASS__, 'delete_wall' ),
					'permission_callback' => $can,
					'args'                => $id,
				),
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/walls/(?P<id>\d+)/test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'test_wall' ),
				'permission_callback' => $can,
				'args'                => $id,
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/walls/(?P<id>\d+)/retry',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'retry_wall' ),
				'permission_callback' => $can,
				'args'                => array_merge(
					$id,
					array(
						'variant_id' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					)
				),
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/walls/setup',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'setup' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/walls/failures',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'failures' ),
				'permission_callback' => $can,
			)
		);
	}

	/**
	 * A timeline's arguments.
	 *
	 * @param bool $create Whether the timeline is being created (name, address and user name required).
	 * @return array<string, array<string, mixed>>
	 */
	private static function wall_args( bool $create ): array {
		$text = static fn( int $max ): array => array(
			'type'      => 'string',
			'maxLength' => $max,
			'required'  => $create,
		);
		return array(
			'label'       => $text( 200 ),
			'url'         => $text( 2000 ),
			'username'    => $text( 200 ),
			'password'    => array(
				'type'      => 'string',
				'maxLength' => 200,
			),
			'project_ids' => array(
				'type'  => 'array',
				'items' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'active'      => array( 'type' => 'boolean' ),
		);
	}

	/**
	 * A timeline as the screen sees it (never its password).
	 *
	 * @param array<string, mixed> $wall Wall.
	 * @return array<string, mixed>
	 */
	public static function wall_data( array $wall ): array {
		return array(
			'id'             => (int) $wall['id'],
			'label'          => (string) $wall['label'],
			'url'            => (string) $wall['url'],
			'username'       => (string) $wall['username'],
			'project_ids'    => array_values( array_map( 'intval', (array) $wall['project_ids'] ) ),
			'active'         => (bool) $wall['active'],
			'password_saved' => Walls::has_password( (int) $wall['id'] ),
		);
	}

	/**
	 * GET walls.
	 *
	 * @return WP_REST_Response
	 */
	public static function list_walls(): WP_REST_Response {
		return new WP_REST_Response( array_map( array( __CLASS__, 'wall_data' ), Walls::all() ) );
	}

	/**
	 * POST walls.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create_wall( WP_REST_Request $request ) {
		$wall = Walls::save( self::fields( $request ) );
		return is_wp_error( $wall ) ? Rest::error( $wall ) : new WP_REST_Response( self::wall_data( $wall ), 201 );
	}

	/**
	 * POST walls/<id>.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function update_wall( WP_REST_Request $request ) {
		$wall = Walls::save( self::fields( $request ), (int) $request['id'] );
		return is_wp_error( $wall ) ? Rest::error( $wall ) : new WP_REST_Response( self::wall_data( $wall ) );
	}

	/**
	 * DELETE walls/<id>.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_wall( WP_REST_Request $request ) {
		if ( ! Walls::delete( (int) $request['id'] ) ) {
			return self::not_found();
		}
		return new WP_REST_Response( array( 'deleted' => true ) );
	}

	/**
	 * POST walls/<id>/test.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function test_wall( WP_REST_Request $request ) {
		$result = Walls::test( (int) $request['id'] );
		return is_wp_error( $result ) ? Rest::error( $result, 502 ) : new WP_REST_Response( $result );
	}

	/**
	 * POST walls/<id>/retry.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function retry_wall( WP_REST_Request $request ) {
		if ( ! Walls::get( (int) $request['id'] ) ) {
			return self::not_found();
		}
		return new WP_REST_Response( array( 'scheduled' => Walls::retry( (int) $request['id'], (int) $request['variant_id'] ) ) );
	}

	/**
	 * GET walls/setup: Log's projects.
	 *
	 * @return WP_REST_Response
	 */
	public static function setup(): WP_REST_Response {
		$projects = array();
		foreach ( Log::projects() as $project ) {
			$projects[] = array(
				'id'   => (int) $project['id'],
				'name' => (string) $project['name'],
			);
		}
		return new WP_REST_Response(
			array(
				'projects' => $projects,
			)
		);
	}

	/**
	 * GET walls/failures.
	 *
	 * @return WP_REST_Response
	 */
	public static function failures(): WP_REST_Response {
		return new WP_REST_Response( Walls::failures() );
	}

	/**
	 * The timeline fields given.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	private static function fields( WP_REST_Request $request ): array {
		return Rest::changes( $request, array( 'label', 'url', 'username', 'password', 'project_ids', 'active' ) );
	}

	/**
	 * The "no such wall" answer.
	 *
	 * @return WP_Error
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'flaghoist_outbound_no_wall', __( 'That timeline no longer exists.', 'flaghoist-outbound' ), array( 'status' => 404 ) );
	}
}
