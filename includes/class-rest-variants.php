<?php
/**
 * REST routes of the Posts and Calendar screens: the variants list (server-side paging, filters, search), one variant,
 * its row actions (send now, back to draft, retry, mark as posted, delete) and the calendar's events. Texts come back
 * as plain text (mention tokens resolved for the variant's network, or the final title once sent): the screens escape
 * them when drawing.
 *
 * Every route needs Outbound's capability. On top of it each variant needs the timeline's own right on that post
 * (Variant_Guard::allows()): `read_post` to be listed or read, `edit_post` to go back to draft, `publish_post` to be
 * sent, retried or marked as posted (with `edit_post`: their own, for an Author), `delete_post` to be deleted. The
 * lists ask the database only for what the person may read (readable_where()), so their pages and totals are right.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

use WP_Error;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Variants list, row actions and calendar events.
 *
 * @phpstan-type Item array{id: int, broadcast_id: int, text: string, account_id: int, account: string, account_retired: bool, network_id: int, network: string, project_id: int, project: string, project_color: string, status: string, status_label: string, sent: bool, automated: bool, date: string, date_display: string, remote_url: string, wall_url: string, edit_url: string, error: string, can: array<string, bool>}
 */
final class Rest_Variants {

	/** Days of sent variants the list shows when no status is chosen. */
	public const RECENT_DAYS = 30;

	/** Longest calendar range asked at once, in days (a month view with its leading and trailing weeks fits). */
	public const MAX_CALENDAR_DAYS = 120;

	/** Most events the calendar answers for one range. */
	public const MAX_EVENTS = 500;

	/** Query variable carrying the "sent after" cut-off of the default list (read by recent_where()). */
	private const RECENT_VAR = 'flaghoist_outbound_sent_after';

	/** Query variable of a list kept to what the current user may read (read by readable_where()). */
	private const READABLE_VAR = 'flaghoist_outbound_readable';

	/**
	 * Accounts already read while answering one request, by id (emptied at the start of each).
	 *
	 * @var array<int, array<string, mixed>|null>
	 */
	private static array $accounts = array();

	/**
	 * Whether each account is sent by a publisher, read once per request (it reads the account's secrets).
	 *
	 * @var array<int, bool>
	 */
	private static array $automated = array();

	/**
	 * Registers the routes (called by Rest::routes()).
	 *
	 * @return void
	 */
	public static function routes(): void {
		$ids = array(
			'type'  => 'array',
			'items' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/variants',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'list' ),
				'permission_callback' => array( Rest::class, 'can_use' ),
				'args'                => array(
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
					'search'   => array(
						'type'      => 'string',
						'maxLength' => 200,
						'default'   => '',
					),
					'status'   => array(
						'type'  => 'array',
						'items' => array(
							'type' => 'string',
							'enum' => self::statuses(),
						),
					),
					'account'  => $ids,
					'network'  => $ids,
					'project'  => $ids,
					'order'    => array(
						'type'    => 'string',
						'enum'    => array( 'asc', 'desc' ),
						'default' => 'desc',
					),
				),
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/variants/filters',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'filters' ),
				'permission_callback' => array( Rest::class, 'can_use' ),
			)
		);
		$id = array(
			'id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/variants/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get' ),
					'permission_callback' => array( Rest::class, 'can_use' ),
					'args'                => $id,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( __CLASS__, 'delete' ),
					'permission_callback' => array( Rest::class, 'can_use' ),
					'args'                => $id,
				),
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/variants/(?P<id>\d+)/(?P<action>send-now|to-draft|retry|posted)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'act' ),
				'permission_callback' => array( Rest::class, 'can_use' ),
				'args'                => array_merge(
					$id,
					array(
						'action' => array(
							'type'     => 'string',
							'enum'     => array( 'send-now', 'to-draft', 'retry', 'posted' ),
							'required' => true,
						),
						// No 'uri' format: it would turn plain words into http://... before mark_posted() checks them.
						'url'    => array(
							'type'      => 'string',
							'maxLength' => 2048,
						),
					)
				),
			)
		);
		register_rest_route(
			Rest::REST_NAMESPACE,
			'/calendar',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'calendar' ),
				'permission_callback' => array( Rest::class, 'can_use' ),
				'args'                => array(
					'start' => array(
						'type'     => 'string',
						'format'   => 'date-time',
						'required' => true,
					),
					'end'   => array(
						'type'     => 'string',
						'format'   => 'date-time',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Every status a variant may have (before and after sending).
	 *
	 * @return string[]
	 */
	public static function statuses(): array {
		return array_merge( Variants::UNSENT, array( 'publish', 'private' ) );
	}

	/**
	 * GET /variants: one page of variants.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function list( WP_REST_Request $request ): WP_REST_Response {
		self::$accounts  = array();
		self::$automated = array();

		$statuses = array_values( array_intersect( self::statuses(), self::strings( $request->get_param( 'status' ) ) ) );
		$args     = array(
			'post_type'        => Log::post_type(),
			'post_status'      => $statuses ? $statuses : self::statuses(),
			self::READABLE_VAR => true,
			'posts_per_page'   => (int) $request->get_param( 'per_page' ),
			'paged'            => (int) $request->get_param( 'page' ),
			'orderby'          => array(
				'date' => 'asc' === $request->get_param( 'order' ) ? 'ASC' : 'DESC',
				'ID'   => 'asc' === $request->get_param( 'order' ) ? 'ASC' : 'DESC',
			),
			// Only Outbound's variants: the timeline's imported and logged entries have no broadcast.
			'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- EXISTS on one indexed meta_key: finds the few variants among the timeline's entries.
				array(
					'key'     => Variants::META_BROADCAST,
					'compare' => 'EXISTS',
				),
			),
		);
		$search = trim( (string) $request->get_param( 'search' ) );
		if ( '' !== $search ) {
			$args['s']              = $search;
			$args['search_columns'] = array( 'post_title', 'post_content' );
		}
		$tax = array();
		foreach ( array(
			'account' => 'account',
			'network' => 'network',
			'project' => 'workspace',
		) as $param => $which ) {
			$terms = self::ids( $request->get_param( $param ) );
			if ( $terms ) {
				$tax[] = array(
					'taxonomy' => Log::taxonomy( $which ),
					'terms'    => $terms,
				);
			}
		}
		if ( $tax ) {
			$args['tax_query'] = $tax; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- filters chosen on the screen, on Log's indexed term relationships.
		}
		if ( ! $statuses ) {
			// The default list: everything not sent yet, and what was sent in the last days.
			$args[ self::RECENT_VAR ] = gmdate( 'Y-m-d H:i:s', time() - self::RECENT_DAYS * DAY_IN_SECONDS );
		}
		add_filter( 'posts_where', array( __CLASS__, 'recent_where' ), 10, 2 );
		add_filter( 'posts_where', array( __CLASS__, 'readable_where' ), 10, 2 );
		$query = new WP_Query( $args );
		remove_filter( 'posts_where', array( __CLASS__, 'recent_where' ), 10 );
		remove_filter( 'posts_where', array( __CLASS__, 'readable_where' ), 10 );

		$items = array();
		foreach ( is_array( $query->posts ) ? $query->posts : array() as $post ) {
			if ( $post instanceof WP_Post && Variant_Guard::allows( 'read', $post->ID ) ) {
				$items[] = self::item( $post );
			}
		}
		$total    = (int) $query->found_posts;
		$pages    = (int) $query->max_num_pages;
		$response = new WP_REST_Response(
			array(
				'items' => $items,
				'total' => $total,
				'pages' => $pages,
			)
		);
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) $pages );
		return $response;
	}

	/**
	 * The default list's condition: unsent variants, or sent after the cut-off.
	 *
	 * @param string   $where Where clause.
	 * @param WP_Query $query Query.
	 * @return string
	 */
	public static function recent_where( $where, $query ): string {
		global $wpdb;
		$after = $query instanceof WP_Query ? (string) $query->get( self::RECENT_VAR ) : '';
		if ( '' === $after ) {
			return (string) $where;
		}
		return (string) $where . $wpdb->prepare( " AND ( {$wpdb->posts}.post_status NOT IN ( 'publish', 'private' ) OR {$wpdb->posts}.post_date_gmt >= %s )", $after );
	}

	/**
	 * A list's condition for someone who may not read every variant, so that pages and totals count what they see:
	 * their own, what is published, other people's drafts with the timeline's `edit_others_posts`, other people's posts
	 * in any other status with its `read_private_posts` (WordPress's own rules for reading one post). Each item is
	 * still asked for by itself afterwards (Variant_Guard::allows()).
	 *
	 * @param string   $where Where clause.
	 * @param WP_Query $query Query.
	 * @return string
	 */
	public static function readable_where( $where, $query ): string {
		global $wpdb;
		$type = get_post_type_object( Log::post_type() );
		if ( ! $query instanceof WP_Query || ! $query->get( self::READABLE_VAR ) || ! $type instanceof \WP_Post_Type ) {
			return (string) $where;
		}
		$drafts  = current_user_can( (string) $type->cap->edit_others_posts );
		$private = current_user_can( (string) $type->cap->read_private_posts );
		if ( $drafts && $private ) {
			return (string) $where;
		}
		$readable = $wpdb->prepare( "{$wpdb->posts}.post_author = %d", get_current_user_id() ) . " OR {$wpdb->posts}.post_status = 'publish'";
		if ( $drafts ) {
			$readable .= " OR {$wpdb->posts}.post_status = 'draft'";
		}
		if ( $private ) {
			$readable .= " OR {$wpdb->posts}.post_status NOT IN ( 'publish', 'draft' )";
		}
		return (string) $where . " AND ( {$readable} )";
	}

	/**
	 * GET /variants/filters: what the list can be filtered by (and what the calendar needs to start).
	 *
	 * @return WP_REST_Response
	 */
	public static function filters(): WP_REST_Response {
		$accounts = array();
		foreach ( Log::accounts() as $account ) {
			$name  = Log::account_name( $account );
			$label = sprintf(
				/* translators: 1: network name, 2: account name (its label or its @handle). */
				_x( '%1$s: %2$s', 'network and account', 'flaghoist-outbound' ),
				(string) $account['network_label'],
				$name
			);
			$accounts[] = array(
				'value' => (int) $account['id'],
				'label' => ! empty( $account['retired'] ) ? sprintf(
					/* translators: %s: an account (its name, or its network and name). */
					__( '%s (retired)', 'flaghoist-outbound' ),
					$label
				) : $label,
			);
		}
		$networks = array();
		foreach ( Log::networks() as $network ) {
			$networks[] = array(
				'value' => (int) $network['id'],
				'label' => (string) $network['label'],
			);
		}
		$projects = array();
		foreach ( Log::projects() as $project ) {
			$projects[] = array(
				'value' => $project['id'],
				'label' => $project['name'],
				'color' => $project['color'],
			);
		}
		return new WP_REST_Response(
			array(
				'accounts'      => $accounts,
				'networks'      => $networks,
				'projects'      => $projects,
				'statuses'      => Statuses::labels(),
				// For the calendar: the site's first day of the week, the person's language.
				'start_of_week' => max( 0, min( 6, (int) get_option( 'start_of_week', 0 ) ) ),
				'locale'        => str_replace( '_', '-', get_user_locale() ),
			)
		);
	}

	/**
	 * GET /variants/<id>: one variant.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get( WP_REST_Request $request ) {
		self::$accounts  = array();
		self::$automated = array();

		$post = self::post( (int) $request->get_param( 'id' ) );
		if ( $post instanceof WP_Error ) {
			return $post;
		}
		return Variant_Guard::allows( 'read', $post->ID ) ? new WP_REST_Response( self::item( $post ) ) : Rest::forbidden();
	}

	/**
	 * DELETE /variants/<id>: deletes a variant not sent yet (a sent one is a timeline record; one being sent is left
	 * alone).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete( WP_REST_Request $request ) {
		self::$accounts  = array();
		self::$automated = array();

		$post = self::post( (int) $request->get_param( 'id' ) );
		if ( $post instanceof WP_Error ) {
			return $post;
		}
		if ( ! Variant_Guard::allows( 'delete', $post->ID ) ) {
			return Rest::forbidden();
		}
		if ( ! self::can( $post )['delete'] ) {
			return new WP_Error(
				'flaghoist_outbound_cannot_delete',
				Variants::SENDING === $post->post_status
					? __( 'This variant is being sent right now: it cannot be deleted.', 'flaghoist-outbound' )
					: __( 'This variant was sent: it is a record on the timeline now. Delete it from the timeline if you must.', 'flaghoist-outbound' ),
				array( 'status' => 409 )
			);
		}
		// Out of the queue first (one conditional UPDATE): a variant claimed meanwhile is never deleted mid-send.
		if ( 'trash' !== $post->post_status ) {
			$out = Scheduler::take_out( $post->ID );
			if ( is_wp_error( $out ) ) {
				return Rest::error( $out, 409 );
			}
		}
		if ( ! wp_delete_post( $post->ID, true ) ) {
			return new WP_Error( 'flaghoist_outbound_not_deleted', __( 'The variant could not be deleted.', 'flaghoist-outbound' ), array( 'status' => 500 ) );
		}
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $post->ID,
			)
		);
	}

	/**
	 * POST /variants/<id>/<action>: a row action.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function act( WP_REST_Request $request ) {
		self::$accounts  = array();
		self::$automated = array();

		$post = self::post( (int) $request->get_param( 'id' ) );
		if ( $post instanceof WP_Error ) {
			return $post;
		}
		$action = (string) $request->get_param( 'action' );
		// Back to draft changes the post; the others make it go out, or say it did.
		if ( ! Variant_Guard::allows( 'to-draft' === $action ? 'edit' : 'publish', $post->ID ) ) {
			return Rest::forbidden();
		}
		$key = match ( $action ) {
			'send-now' => 'send_now',
			'to-draft' => 'to_draft',
			'retry'    => 'retry',
			default    => 'mark_posted',
		};
		if ( ! self::can( $post )[ $key ] ) {
			return new WP_Error( 'flaghoist_outbound_not_now', __( 'This cannot be done to the variant in its present state. Reload the list: it may have changed.', 'flaghoist-outbound' ), array( 'status' => 409 ) );
		}
		$id     = $post->ID;
		$result = match ( $action ) {
			'send-now' => Scheduler::schedule_variant( $id, null ),
			'to-draft' => Scheduler::to_draft( $id ),
			'retry'    => Scheduler::retry( $id ),
			default    => Manual::mark_posted( $id, (string) $request->get_param( 'url' ) ),
		};
		if ( is_wp_error( $result ) ) {
			return Rest::error( $result );
		}
		clean_post_cache( $id );
		$fresh = get_post( $id );
		return new WP_REST_Response( $fresh instanceof WP_Post ? self::item( $fresh ) : array( 'id' => $id ) );
	}

	/**
	 * GET /calendar: the variants with a date (scheduled or sent) in a range.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function calendar( WP_REST_Request $request ) {
		self::$accounts  = array();
		self::$automated = array();

		$start = rest_parse_date( (string) $request->get_param( 'start' ) );
		$end   = rest_parse_date( (string) $request->get_param( 'end' ) );
		if ( false === $start || false === $end || $end <= $start ) {
			return new WP_Error( 'flaghoist_outbound_calendar_range', __( 'The calendar asked for a range that ends before it starts.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		if ( $end - $start > self::MAX_CALENDAR_DAYS * DAY_IN_SECONDS ) {
			return new WP_Error(
				'flaghoist_outbound_calendar_range',
				sprintf(
					/* translators: %d: number of days. */
					__( 'The calendar shows at most %d days at once.', 'flaghoist-outbound' ),
					self::MAX_CALENDAR_DAYS
				),
				array( 'status' => 400 )
			);
		}
		add_filter( 'posts_where', array( __CLASS__, 'readable_where' ), 10, 2 );
		$query = new WP_Query(
			array(
				'post_type'        => Log::post_type(),
				'post_status'      => self::statuses(),
				self::READABLE_VAR => true,
				'posts_per_page'   => self::MAX_EVENTS,
				'no_found_rows'    => true,
				'orderby'          => 'date',
				'order'            => 'ASC',
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- EXISTS on one indexed meta_key, within a date range.
					array(
						'key'     => Variants::META_BROADCAST,
						'compare' => 'EXISTS',
					),
				),
				'date_query'       => array(
					array(
						'column'    => 'post_date_gmt',
						'after'     => gmdate( 'Y-m-d H:i:s', $start ),
						'before'    => gmdate( 'Y-m-d H:i:s', $end ),
						'inclusive' => true,
					),
				),
			)
		);
		remove_filter( 'posts_where', array( __CLASS__, 'readable_where' ), 10 );
		$events = array();
		foreach ( is_array( $query->posts ) ? $query->posts : array() as $post ) {
			// A draft never scheduled has no date (its GMT date is zero): nothing to place.
			if ( $post instanceof WP_Post && '0000-00-00 00:00:00' !== $post->post_date_gmt && Variant_Guard::allows( 'read', $post->ID ) ) {
				$events[] = self::item( $post );
			}
		}
		return new WP_REST_Response( $events );
	}

	/**
	 * A variant for a screen.
	 *
	 * @param WP_Post $post Variant.
	 * @return Item
	 */
	public static function item( WP_Post $post ): array {
		$id         = $post->ID;
		$account_id = Log::account_of( $id );
		$account    = self::account( $account_id );
		$network_id = $account ? (int) $account['network_id'] : 0;
		$project    = $account ? Log::project( (int) $account['workspace_id'] ) : null;
		$sent       = Variants::is_sent( $id );
		$timestamp  = '0000-00-00 00:00:00' !== $post->post_date_gmt ? (int) strtotime( $post->post_date_gmt . ' UTC' ) : 0;
		$labels     = Statuses::labels();
		return array(
			'id'              => $id,
			'broadcast_id'    => Variants::broadcast_of( $id ),
			'text'            => self::text( $post, $network_id ),
			'account_id'      => $account_id,
			'account'         => $account ? Log::account_name( $account ) : '',
			'account_retired' => $account && ! empty( $account['retired'] ),
			'network_id'      => $network_id,
			'network'         => $account ? (string) $account['network_label'] : '',
			'project_id'      => $project ? $project['id'] : 0,
			'project'         => $project ? $project['name'] : '',
			'project_color'   => $project ? $project['color'] : '',
			'status'          => $post->post_status,
			'status_label'    => $labels[ $post->post_status ] ?? $post->post_status,
			'sent'            => $sent,
			'automated'       => $account_id > 0 && self::automated( $account_id ),
			'date'            => $timestamp ? gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ) : '',
			'date_display'    => $timestamp ? (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $timestamp ) : '',
			'remote_url'      => $sent ? Log::clean_url( get_post_meta( $id, Log::meta_key( 'remote_url' ), true ) ) : '',
			'wall_url'        => $sent ? (string) get_permalink( $post ) : '',
			'edit_url'        => Admin::composer_url( Variants::broadcast_of( $id ), $id ),
			'error'           => $sent ? '' : (string) get_post_meta( $id, Variants::META_LAST_ERROR, true ),
			'can'             => self::can( $post ),
		);
	}

	/**
	 * The text a list shows: before sending, the variant's text as its network will get it (mentions resolved); once
	 * sent, the entry's title (made from its final text).
	 *
	 * @param WP_Post $post       Variant.
	 * @param int     $network_id Its network.
	 * @return string Plain text.
	 */
	private static function text( WP_Post $post, int $network_id ): string {
		if ( Variants::is_sent( $post->ID ) ) {
			$text = html_entity_decode( wp_strip_all_tags( $post->post_title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		} else {
			$text = Mentions::for_network( Sender::plain( $post->post_content ), $network_id, Mentions::choices( $post->ID ) )['text'];
		}
		return wp_trim_words( $text, 40, '…' );
	}

	/**
	 * Which row actions apply to a variant now: what its state allows, to someone with the timeline's right for it
	 * (so the screens never offer what the route would refuse).
	 *
	 * @param WP_Post $post Variant.
	 * @return array<string, bool> edit, send_now, to_draft, retry, mark_posted, delete.
	 */
	public static function can( WP_Post $post ): array {
		$status  = $post->post_status;
		$sent    = in_array( $status, array( 'publish', 'private' ), true );
		$account = self::account( Log::account_of( $post->ID ) );
		$active  = $account && empty( $account['retired'] );
		$edit    = Variant_Guard::allows( 'edit', $post->ID );
		$publish = Variant_Guard::allows( 'publish', $post->ID );
		return array(
			'edit'        => $edit && ! $sent && Variants::SENDING !== $status,
			'send_now'    => $publish && $active && in_array( $status, array( 'draft', Variants::SCHEDULED ), true ),
			'to_draft'    => $edit && in_array( $status, array( Variants::SCHEDULED, Variants::REVIEW, Variants::FAILED, Variants::MANUAL ), true ),
			'retry'       => $publish && $active && in_array( $status, array( Variants::REVIEW, Variants::FAILED ), true ),
			// A manual account's post made by hand, or a stopped one that turned out to be live.
			'mark_posted' => $publish && in_array( $status, Manual::MARKABLE, true ),
			'delete'      => ! $sent && Variants::SENDING !== $status && Variant_Guard::allows( 'delete', $post->ID ),
		);
	}

	/**
	 * A variant by id, or a 404 error.
	 *
	 * @param int $id Id.
	 * @return WP_Post|WP_Error
	 */
	private static function post( int $id ) {
		$post = Variants::exists( $id ) ? get_post( $id ) : null;
		if ( ! $post instanceof WP_Post ) {
			return new WP_Error( 'flaghoist_outbound_no_variant', __( 'That variant no longer exists.', 'flaghoist-outbound' ), array( 'status' => 404 ) );
		}
		return $post;
	}

	/**
	 * An account, read once per request.
	 *
	 * @param int $id Account id.
	 * @return array<string, mixed>|null
	 */
	private static function account( int $id ): ?array {
		if ( ! array_key_exists( $id, self::$accounts ) ) {
			self::$accounts[ $id ] = Log::account( $id );
		}
		return self::$accounts[ $id ];
	}

	/**
	 * Whether an account is sent by a publisher, read once per request.
	 *
	 * @param int $id Account id.
	 * @return bool
	 */
	private static function automated( int $id ): bool {
		if ( ! array_key_exists( $id, self::$automated ) ) {
			self::$automated[ $id ] = Publishing::is_automated( $id );
		}
		return self::$automated[ $id ];
	}

	/**
	 * Positive integers from a parameter.
	 *
	 * @param mixed $value Value.
	 * @return int[]
	 */
	private static function ids( $value ): array {
		return array_values( array_filter( array_map( 'intval', is_array( $value ) ? $value : array() ), static fn( int $id ): bool => $id > 0 ) );
	}

	/**
	 * Strings from a parameter.
	 *
	 * @param mixed $value Value.
	 * @return string[]
	 */
	private static function strings( $value ): array {
		return array_values( array_filter( is_array( $value ) ? $value : array(), 'is_string' ) );
	}
}
