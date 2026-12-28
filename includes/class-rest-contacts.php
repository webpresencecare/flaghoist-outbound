<?php
/**
 * The Contacts screen's routes (`flaghoist-outbound/v1/contacts...`): the list paged on the server, add, edit, delete,
 * merge, split, export and import. Contacts are private data about real people: only people who may use Outbound reach
 * these routes, nothing is cached publicly, nothing is logged.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

use WP_Error;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contacts routes.
 *
 * @phpstan-type Item array{id: int, name: string, aliases: array<int, string>, handles: array<int, array{id: int, network_id: int, network: string, handle: string, profile_url: string, url: string}>, from_text: string, date: string}
 */
final class Rest_Contacts {

	/** Most contacts per page. */
	public const MAX_PER_PAGE = 100;

	/** Most handles on one contact (the edit form). */
	public const MAX_HANDLES = 100;

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public static function routes(): void {
		$can    = array( Rest::class, 'can_use' );
		$id     = array(
			'type'     => 'integer',
			'minimum'  => 1,
			'required' => true,
		);
		$fields = self::contact_args();
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/contacts',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_list' ),
					'permission_callback' => $can,
					'args'                => array(
						'search'    => array(
							'type'      => 'string',
							'maxLength' => 200,
							'default'   => '',
						),
						'network'   => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
						'from_text' => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'page'      => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page'  => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => self::MAX_PER_PAGE,
							'default' => 20,
						),
						'orderby'   => array(
							'type'    => 'string',
							'enum'    => array( 'name', 'date' ),
							'default' => 'name',
						),
						'order'     => array(
							'type'    => 'string',
							'enum'    => array( 'asc', 'desc' ),
							'default' => 'asc',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'create' ),
					'permission_callback' => $can,
					'args'                => array_merge( $fields, array( 'name' => array_merge( $fields['name'], array( 'required' => true ) ) ) ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( __CLASS__, 'delete_many' ),
					'permission_callback' => $can,
					'args'                => array(
						'ids' => array(
							'type'     => 'array',
							'items'    => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'minItems' => 1,
							'maxItems' => self::MAX_PER_PAGE,
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/contacts/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get' ),
					'permission_callback' => $can,
					'args'                => array( 'id' => $id ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( __CLASS__, 'update' ),
					'permission_callback' => $can,
					'args'                => array_merge( array( 'id' => $id ), $fields ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( __CLASS__, 'delete' ),
					'permission_callback' => $can,
					'args'                => array( 'id' => $id ),
				),
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/contacts/merge',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'merge' ),
				'permission_callback' => $can,
				'args'                => array(
					'keep' => $id,
					'ids'  => array(
						'type'     => 'array',
						'items'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'minItems' => 1,
						'maxItems' => self::MAX_PER_PAGE,
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/contacts/(?P<id>\d+)/split',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'split' ),
				'permission_callback' => $can,
				'args'                => array(
					'id'      => $id,
					'handles' => array(
						'type'     => 'array',
						'items'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'minItems' => 1,
						'maxItems' => self::MAX_HANDLES,
						'required' => true,
					),
					'name'    => array_merge( $fields['name'], array( 'required' => true ) ),
				),
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/contacts/networks',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'networks' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/contacts/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'export' ),
				'permission_callback' => $can,
				'args'                => array(
					'format' => array(
						'type'    => 'string',
						'enum'    => array( 'json', 'csv' ),
						'default' => 'json',
					),
				),
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/contacts/import',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'import' ),
				'permission_callback' => $can,
				'args'                => array(
					'content' => array(
						'type'     => 'string',
						'required' => true,
					),
					'dry_run' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);
	}

	/**
	 * The fields of a contact, as route arguments.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function contact_args(): array {
		return array(
			'name'    => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 200,
			),
			'aliases' => array(
				'type'     => 'array',
				'items'    => array(
					'type'      => 'string',
					'maxLength' => 200,
				),
				'maxItems' => 200,
			),
			'handles' => array(
				'type'     => 'array',
				'maxItems' => self::MAX_HANDLES,
				'items'    => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'id'          => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'network_id'  => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'handle'      => array(
							'type'      => 'string',
							'maxLength' => 255,
						),
						'profile_url' => array(
							'type'      => 'string',
							'maxLength' => 2048,
						),
					),
				),
			),
		);
	}

	// Callbacks.

	/**
	 * GET /contacts: a page of contacts, with the totals.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function get_list( WP_REST_Request $request ): WP_REST_Response {
		$per_page = (int) $request->get_param( 'per_page' );
		$order    = 'desc' === $request->get_param( 'order' ) ? 'DESC' : 'ASC';
		$args     = array(
			'post_type'              => Contacts::TYPE,
			'post_status'            => 'publish',
			'posts_per_page'         => $per_page,
			'paged'                  => (int) $request->get_param( 'page' ),
			'orderby'                => 'date' === $request->get_param( 'orderby' ) ? array(
				'date' => $order,
				'ID'   => $order,
			) : array(
				'title' => $order,
				'ID'    => 'ASC',
			),
			'fields'                 => 'ids',
			'update_post_term_cache' => false,
		);
		$ids      = null;
		$search   = trim( (string) $request->get_param( 'search' ) );
		if ( '' !== $search ) {
			$ids = Contacts::search_ids( $search );
		}
		$network = (int) $request->get_param( 'network' );
		if ( $network > 0 ) {
			$on  = self::ids_on_network( $network );
			$ids = null === $ids ? $on : array_values( array_intersect( $ids, $on ) );
		}
		if ( null !== $ids ) {
			$args['post__in'] = $ids ? $ids : array( 0 );
		}
		if ( $request->get_param( 'from_text' ) ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one indexed meta key, on a screen people open by hand.
				array(
					'key'     => Contacts::META_FROM_TEXT,
					'compare' => 'EXISTS',
				),
			);
		}
		$query = new WP_Query( $args );
		$found = array();
		foreach ( is_array( $query->posts ) ? $query->posts : array() as $post ) {
			$found[] = $post instanceof \WP_Post ? $post->ID : (int) $post;
		}
		return new WP_REST_Response(
			array(
				'items' => self::items( $found ),
				'total' => (int) $query->found_posts,
				'pages' => (int) $query->max_num_pages,
			)
		);
	}

	/**
	 * GET /contacts/<id>.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get( WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );
		return Contacts::exists( $id ) ? new WP_REST_Response( self::item( $id ) ) : self::missing();
	}

	/**
	 * POST /contacts: adds a contact.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create( WP_REST_Request $request ) {
		$id = Contacts::create( (string) $request->get_param( 'name' ) );
		if ( is_wp_error( $id ) ) {
			return Rest::error( $id );
		}
		self::save_fields( $id, $request );
		return new WP_REST_Response( self::item( $id ), 201 );
	}

	/**
	 * POST /contacts/<id>: changes the fields given. Saving a contact here counts as checking it, so the "added from a
	 * text" mark goes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function update( WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );
		if ( ! Contacts::exists( $id ) ) {
			return self::missing();
		}
		if ( $request->has_param( 'name' ) ) {
			$saved = Contacts::rename( $id, (string) $request->get_param( 'name' ) );
			if ( is_wp_error( $saved ) ) {
				return Rest::error( $saved, 'flaghoist_outbound_contact_name' === $saved->get_error_code() ? 400 : 500 );
			}
		}
		self::save_fields( $id, $request );
		delete_post_meta( $id, Contacts::META_FROM_TEXT );
		return new WP_REST_Response( self::item( $id ) );
	}

	/**
	 * DELETE /contacts/<id>: deletes a contact (Privacy::forget_contact()).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete( WP_REST_Request $request ) {
		$texts = Privacy::forget_contact( (int) $request->get_param( 'id' ) );
		if ( false === $texts ) {
			return self::missing();
		}
		return new WP_REST_Response(
			array(
				'deleted' => 1,
				'texts'   => $texts,
			)
		);
	}

	/**
	 * DELETE /contacts: deletes several contacts (contacts already gone are skipped).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function delete_many( WP_REST_Request $request ): WP_REST_Response {
		$deleted = 0;
		$texts   = 0;
		foreach ( array_unique( array_map( 'intval', (array) $request->get_param( 'ids' ) ) ) as $id ) {
			$changed = Privacy::forget_contact( $id );
			if ( false !== $changed ) {
				++$deleted;
				$texts += $changed;
			}
		}
		return new WP_REST_Response(
			array(
				'deleted' => $deleted,
				'texts'   => $texts,
			)
		);
	}

	/**
	 * POST /contacts/merge: merges the contacts into the one kept.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function merge( WP_REST_Request $request ) {
		$keep   = (int) $request->get_param( 'keep' );
		$others = array_values( array_diff( array_unique( array_map( 'intval', (array) $request->get_param( 'ids' ) ) ), array( $keep ) ) );
		$result = Contacts::merge( $keep, $others );
		if ( is_wp_error( $result ) ) {
			return Rest::error( $result, Contacts::exists( $keep ) ? 400 : 404 );
		}
		return new WP_REST_Response(
			array_merge(
				array( 'merged' => count( $others ) ),
				$result,
				array( 'contact' => self::item( $keep ) )
			)
		);
	}

	/**
	 * POST /contacts/<id>/split: moves the handles given to a new contact.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function split( WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );
		if ( ! Contacts::exists( $id ) ) {
			return self::missing();
		}
		$new_id = Contacts::split( $id, array_map( 'intval', (array) $request->get_param( 'handles' ) ), (string) $request->get_param( 'name' ) );
		if ( is_wp_error( $new_id ) ) {
			return Rest::error( $new_id );
		}
		return new WP_REST_Response(
			array(
				'contact'  => self::item( $new_id ),
				'original' => self::item( $id ),
			),
			201
		);
	}

	/**
	 * GET /contacts/networks: the networks a handle can be on (Flaghoist Log's), by label.
	 *
	 * @return WP_REST_Response
	 */
	public static function networks(): WP_REST_Response {
		$out = array();
		foreach ( Log::networks() as $network ) {
			$out[] = array(
				'id'           => (int) $network['id'],
				'key'          => (string) $network['network_key'],
				'label'        => (string) $network['label'],
				'handle_style' => (string) $network['handle_style'],
				'example'      => (string) $network['example'],
			);
		}
		return new WP_REST_Response( $out );
	}

	/**
	 * GET /contacts/export: the whole directory as a file's content; the screen saves it as a download.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function export( WP_REST_Request $request ): WP_REST_Response {
		$format   = 'csv' === $request->get_param( 'format' ) ? 'csv' : 'json';
		$records  = Contacts_Transfer::records();
		$response = new WP_REST_Response(
			array(
				'filename' => Contacts_Transfer::filename( $format ),
				'type'     => 'csv' === $format ? 'text/csv;charset=utf-8' : 'application/json;charset=utf-8',
				'content'  => 'csv' === $format ? Contacts_Transfer::to_csv( $records ) : Contacts_Transfer::to_json( $records ),
				'count'    => count( $records ),
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * POST /contacts/import: reads an export file (its content, read by the screen) and imports it, or with dry_run only
	 * says what importing would do.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function import( WP_REST_Request $request ) {
		$records = Contacts_Transfer::parse( (string) $request->get_param( 'content' ) );
		if ( is_wp_error( $records ) ) {
			return Rest::error( $records );
		}
		$dry_run = (bool) $request->get_param( 'dry_run' );
		if ( ! $dry_run && function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- creating thousands of contacts on a new site takes a while.
		}
		$report = Contacts_Transfer::import( $records, $dry_run );
		unset( $report['created_ids'] );
		return new WP_REST_Response( array_merge( array( 'dry_run' => $dry_run ), $report ) );
	}

	// Items.

	/**
	 * A contact as the screen shows it.
	 *
	 * @param int $id Contact id.
	 * @return Item
	 */
	public static function item( int $id ): array {
		$items = self::items( array( $id ) );
		return $items[0];
	}

	/**
	 * Contacts as the screen shows them, in the order given; their handles read in one query.
	 *
	 * @param array<int, int> $ids Contact ids.
	 * @return array<int, Item>
	 */
	private static function items( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$labels = array();
		foreach ( Log::networks() as $network ) {
			$labels[ (int) $network['id'] ] = (string) $network['label'];
		}
		$table   = Schema::handles_table();
		$list    = implode( ',', array_map( 'intval', $ids ) );
		$rows    = $wpdb->get_results( "SELECT * FROM {$table} WHERE contact_id IN ( {$list} ) ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; the list holds integers only.
		$handles = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$handle = Contacts::handle_row( $row );

			$handles[ $handle['contact_id'] ][] = array(
				'id'          => $handle['id'],
				'network_id'  => $handle['network_id'],
				'network'     => $labels[ $handle['network_id'] ] ?? '',
				'handle'      => $handle['handle'],
				'profile_url' => $handle['profile_url'],
				'url'         => Contacts::profile_url( $handle ),
			);
		}
		_prime_post_caches( $ids, false, true );
		$out = array();
		foreach ( $ids as $id ) {
			$own = $handles[ $id ] ?? array();
			// Networks by label, then oldest first (as Contacts::handles()).
			usort( $own, static fn( array $a, array $b ): int => array( $a['network'], $a['id'] ) <=> array( $b['network'], $b['id'] ) );
			$date  = (string) get_post_field( 'post_date_gmt', $id );
			$out[] = array(
				'id'        => $id,
				'name'      => Contacts::name( $id ),
				'aliases'   => Contacts::aliases( $id ),
				'handles'   => $own,
				'from_text' => (string) get_post_meta( $id, Contacts::META_FROM_TEXT, true ),
				'date'      => '' !== $date && '0000-00-00 00:00:00' !== $date ? $date : '',
			);
		}
		return $out;
	}

	/**
	 * The contacts with a handle on a network.
	 *
	 * @param int $network_id Network id.
	 * @return array<int, int>
	 */
	private static function ids_on_network( int $network_id ): array {
		global $wpdb;
		$table = Schema::handles_table();
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT contact_id FROM {$table} WHERE network_id = %d", $network_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; value prepared.
	}

	/**
	 * Saves the alternative names and handles given (each only when the request has it).
	 *
	 * @param int             $id      Contact id.
	 * @param WP_REST_Request $request Request.
	 * @return void
	 */
	private static function save_fields( int $id, WP_REST_Request $request ): void {
		if ( $request->has_param( 'aliases' ) ) {
			$aliases = array_map( static fn( $alias ): string => str_replace( ',', ' ', (string) $alias ), (array) $request->get_param( 'aliases' ) );
			Contacts::set_aliases( $id, $aliases );
		}
		if ( $request->has_param( 'handles' ) ) {
			$rows = array();
			foreach ( (array) $request->get_param( 'handles' ) as $row ) {
				if ( is_array( $row ) ) {
					$rows[] = $row;
				}
			}
			Contacts::save_handles( $id, $rows );
		}
	}

	/**
	 * The error for a contact that is not there.
	 *
	 * @return WP_Error
	 */
	private static function missing(): WP_Error {
		return Rest::error( new WP_Error( 'flaghoist_outbound_no_contact', __( 'That contact no longer exists.', 'flaghoist-outbound' ) ), 404 );
	}
}
