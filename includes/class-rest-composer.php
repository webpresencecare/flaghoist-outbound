<?php
/**
 * The composer's REST routes (`flaghoist-outbound/v1`): what the Write screen needs to start, broadcasts and their
 * variants (create, read, change, add accounts, start a translation), live previews per account, the @ search, link
 * cards and the optional AI suggestions.
 *
 * Routes:
 * - GET  /composer                          accounts by project, tags, the default language.
 * - POST /broadcasts                        a new broadcast and one draft variant per account ticked.
 * - GET  /broadcasts/<id>                   a broadcast, its variants and the accounts it can still go to.
 * - POST /broadcasts/<id>                   changes the broadcast (text, language, project, tags).
 * - POST /broadcasts/<id>/variants          adds accounts (new drafts).
 * - POST /broadcasts/<id>/translations      starts a translation (a new broadcast).
 * - GET  /composer/variants/<id>            one variant (the composer's fields).
 * - POST /composer/variants/<id>            saves a variant, then: draft, schedule, send now, or marked as posted.
 * - POST /preview                           what a text becomes on each account (parts, count, limit).
 * - GET  /mentions/search                   contacts for the @ list.
 * - POST /link-card                         the card of an address (fetched once, then cached by Flaghoist Log).
 * - GET  /ai, POST /ai                      whether AI suggestions are offered; a rewrite or a translation.
 *
 * Every route needs Outbound's capability. On top of it, the routes that make variants need the right to add posts to
 * the timeline (Rest::can_add_variants()), and a variant is only read with the timeline's `read_post` on it, saved
 * with `edit_post`, and scheduled, sent or marked as posted with `publish_post` (Variant_Guard::allows()). A broadcast
 * shows the variants the person may read; a variant id the person may not read counts as none where it only helps
 * (previews, the @ search, AI suggestions, the variant new accounts start from).
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Composer routes.
 */
final class Rest_Composer {

	/** Most accounts in one request. */
	public const MAX_ACCOUNTS = 100;

	/** Longest text accepted (characters). */
	public const MAX_TEXT = 20000;

	/** Actions after a variant is saved. */
	public const ACTIONS = array( 'draft', 'schedule', 'now', 'posted' );

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public static function routes(): void {
		$ns         = Rest::REST_NAMESPACE;
		$permission = array( Rest::class, 'can_use' );
		$adding     = array( Rest::class, 'can_add_variants' );
		$text       = array(
			'type'      => 'string',
			'maxLength' => self::MAX_TEXT,
		);
		$ids        = array(
			'type'     => 'array',
			'items'    => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'maxItems' => self::MAX_ACCOUNTS,
		);
		$media      = array(
			'type'     => 'array',
			'items'    => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'maxItems' => 50,
		);
		$tags       = array(
			'type'     => 'array',
			'items'    => array(
				'type'      => 'string',
				'maxLength' => 100,
			),
			'maxItems' => 50,
		);
		$language   = array(
			'type'      => 'string',
			'maxLength' => 20,
			'pattern'   => '^[A-Za-z0-9_-]*$',
		);
		$url        = array(
			'type'      => 'string',
			'maxLength' => 2048,
		);
		$id_arg     = array(
			'id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		$choices    = array(
			'type'                 => 'object',
			'additionalProperties' => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
		);

		register_rest_route(
			$ns,
			'/composer',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'setup' ),
				'permission_callback' => $permission,
			)
		);
		register_rest_route(
			$ns,
			'/broadcasts',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'create_broadcast' ),
				'permission_callback' => $adding,
				'args'                => array(
					'text'        => array_merge( $text, array( 'required' => true ) ),
					'account_ids' => array_merge(
						$ids,
						array(
							'required' => true,
							'minItems' => 1,
						)
					),
					'language'    => $language,
					'project_id'  => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'tags'        => $tags,
					'media_ids'   => $media,
					'link_url'    => $url,
				),
			)
		);
		register_rest_route(
			$ns,
			'/broadcasts/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_broadcast' ),
					'permission_callback' => $permission,
					'args'                => $id_arg,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( __CLASS__, 'update_broadcast' ),
					'permission_callback' => $permission,
					'args'                => array_merge(
						$id_arg,
						array(
							'text'       => $text,
							'language'   => $language,
							'project_id' => array(
								'type'    => 'integer',
								'minimum' => 0,
							),
							'tags'       => $tags,
						)
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/broadcasts/(?P<id>\d+)/variants',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'add_accounts' ),
				'permission_callback' => $adding,
				'args'                => array_merge(
					$id_arg,
					array(
						'account_ids'  => array_merge(
							$ids,
							array(
								'required' => true,
								'minItems' => 1,
							)
						),
						'source'       => array(
							'type'    => 'string',
							'enum'    => array( 'broadcast', 'variant' ),
							'default' => 'broadcast',
						),
						'from_variant' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
					)
				),
			)
		);
		register_rest_route(
			$ns,
			'/broadcasts/(?P<id>\d+)/translations',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'translate_broadcast' ),
				'permission_callback' => $adding,
				'args'                => array_merge(
					$id_arg,
					array(
						'language' => array_merge(
							$language,
							array(
								'required'  => true,
								'minLength' => 2,
							)
						),
						'use_ai'   => array(
							'type'    => 'boolean',
							'default' => false,
						),
					)
				),
			)
		);
		register_rest_route(
			$ns,
			'/composer/variants/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_variant' ),
					'permission_callback' => $permission,
					'args'                => $id_arg,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( __CLASS__, 'save_variant' ),
					'permission_callback' => $permission,
					'args'                => array_merge(
						$id_arg,
						array(
							'text'          => $text,
							'title'         => array(
								'type'      => 'string',
								'maxLength' => 300,
							),
							'media_ids'     => $media,
							'link_url'      => $url,
							'video_url'     => $url,
							'first_comment' => $text,
							'choices'       => $choices,
							'ai_generated'  => array( 'type' => 'boolean' ),
							'action'        => array(
								'type'    => 'string',
								'enum'    => self::ACTIONS,
								'default' => 'draft',
							),
							'date'          => array(
								'type'      => 'string',
								'maxLength' => 25,
							),
							'remote_url'    => $url,
						)
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/preview',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'preview' ),
				'permission_callback' => $permission,
				'args'                => array(
					'text'        => array_merge( $text, array( 'required' => true ) ),
					'account_ids' => $ids,
					'variant_id'  => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'choices'     => $choices,
				),
			)
		);
		register_rest_route(
			$ns,
			'/mentions/search',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'search_mentions' ),
				'permission_callback' => $permission,
				'args'                => array(
					'search'      => array(
						'type'      => 'string',
						'required'  => true,
						'minLength' => 1,
						'maxLength' => 100,
					),
					'account_ids' => $ids,
					'variant_id'  => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/link-card',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'link_card' ),
				'permission_callback' => $permission,
				'args'                => array(
					'url' => array_merge(
						$url,
						array(
							'required'  => true,
							'minLength' => 8,
						)
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/ai',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'ai_status' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'ai_suggest' ),
					'permission_callback' => $permission,
					'args'                => array(
						'mode'       => array(
							'type'     => 'string',
							'enum'     => array( 'rewrite', 'translate' ),
							'required' => true,
						),
						'text'       => array_merge(
							$text,
							array(
								'required'  => true,
								'minLength' => 1,
							)
						),
						'variant_id' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'account_id' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'language'   => $language,
					),
				),
			)
		);
	}

	// Routes.

	/**
	 * GET /composer: what the screen starts with.
	 *
	 * @return WP_REST_Response
	 */
	public static function setup(): WP_REST_Response {
		$accounts = array();
		foreach ( Log::accounts( array( 'include_retired' => false ) ) as $account ) {
			$accounts[] = self::account_data( $account );
		}
		$projects = array();
		foreach ( Log::projects() as $project ) {
			$projects[] = array(
				'id'    => (int) $project['id'],
				'name'  => (string) $project['name'],
				'color' => (string) $project['color'],
			);
		}
		$tags = get_terms(
			array(
				'taxonomy'   => Broadcasts::TAG,
				'hide_empty' => false,
				'fields'     => 'names',
				'number'     => 500,
			)
		);
		return new WP_REST_Response(
			array(
				'projects' => $projects,
				'accounts' => $accounts,
				'tags'     => is_array( $tags ) ? array_values( array_map( 'strval', $tags ) ) : array(),
				'language' => self::site_language(),
			)
		);
	}

	/**
	 * POST /broadcasts: a broadcast and a draft variant on each account ticked (retired ones are never offered).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create_broadcast( WP_REST_Request $request ) {
		$text = Broadcasts::clean_text( $request->get_param( 'text' ) );
		if ( '' === $text ) {
			return new WP_Error( 'flaghoist_outbound_empty', __( 'Write some text first.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		$accounts = self::usable_accounts( self::ids( $request->get_param( 'account_ids' ) ) );
		if ( ! $accounts ) {
			return new WP_Error( 'flaghoist_outbound_no_accounts', __( 'Tick at least one account (retired accounts cannot be sent to).', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		$project = self::to_int( $request->get_param( 'project_id' ) );
		if ( ! Log::project( $project ) ) {
			$project = (int) $accounts[0]['workspace_id'];
		}
		$language = self::to_string( $request->get_param( 'language' ) );
		$id       = Broadcasts::create(
			array(
				'text'       => $text,
				'language'   => '' !== $language ? $language : self::site_language(),
				'project_id' => $project,
				'tags'       => self::strings( $request->get_param( 'tags' ) ),
			)
		);
		if ( is_wp_error( $id ) ) {
			return Rest::error( $id, 500 );
		}
		$media    = self::ids( $request->get_param( 'media_ids' ) );
		$link_url = $request->has_param( 'link_url' ) ? self::to_string( $request->get_param( 'link_url' ) ) : Log::first_url( $text );
		$created  = array();
		$added    = array();
		$failed   = array();
		foreach ( $accounts as $account ) {
			$variant = Variants::create( $id, (int) $account['id'], array( 'media_ids' => $media ) );
			if ( is_wp_error( $variant ) ) {
				$failed[] = $variant->get_error_message();
				continue;
			}
			$created[] = $variant;
			$network   = Log::network( (int) $account['network_id'] );
			self::apply_link_card( $variant, $link_url, $text, $network );
			$added = array_merge( $added, self::file_typed( $text, $network ) );
		}
		if ( ! $created ) {
			Broadcasts::delete( $id );
			return new WP_Error( 'flaghoist_outbound_no_variants', $failed ? $failed[0] : __( 'No variant could be made.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		$response = new WP_REST_Response(
			array(
				'broadcast'      => self::broadcast_data( $id ),
				'variant_id'     => $created[0],
				'added_contacts' => $added,
			)
		);
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * GET /broadcasts/<id>.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_broadcast( WP_REST_Request $request ) {
		$id = self::to_int( $request->get_param( 'id' ) );
		if ( ! Broadcasts::exists( $id ) ) {
			return self::no_broadcast();
		}
		return new WP_REST_Response( array( 'broadcast' => self::broadcast_data( $id ) ) );
	}

	/**
	 * POST /broadcasts/<id>: changes the broadcast itself (its variants keep their own texts).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function update_broadcast( WP_REST_Request $request ) {
		$id = self::to_int( $request->get_param( 'id' ) );
		if ( ! Broadcasts::exists( $id ) ) {
			return self::no_broadcast();
		}
		$changes = Rest::changes( $request, array( 'text', 'language', 'project_id', 'tags' ) );
		if ( array_key_exists( 'text', $changes ) && '' === Broadcasts::clean_text( $changes['text'] ) ) {
			return new WP_Error( 'flaghoist_outbound_empty', __( 'Write some text first.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		if ( array_key_exists( 'tags', $changes ) ) {
			$changes['tags'] = self::strings( $changes['tags'] );
		}
		$done = Broadcasts::update( $id, $changes );
		if ( is_wp_error( $done ) ) {
			return Rest::error( $done );
		}
		return new WP_REST_Response( array( 'broadcast' => self::broadcast_data( $id ) ) );
	}

	/**
	 * POST /broadcasts/<id>/variants: new drafts for accounts the broadcast does not go to yet. Each starts from the
	 * broadcast's text or the chosen variant's saved text, with that variant's pictures and link card.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function add_accounts( WP_REST_Request $request ) {
		$id        = self::to_int( $request->get_param( 'id' ) );
		$broadcast = Broadcasts::get( $id );
		if ( ! $broadcast ) {
			return self::no_broadcast();
		}
		$from = self::to_int( $request->get_param( 'from_variant' ) );
		if ( $from && ( Variants::broadcast_of( $from ) !== $id || ! self::readable( $from ) ) ) {
			$from = 0;
		}
		$text = $broadcast['text'];
		if ( $from && 'variant' === $request->get_param( 'source' ) ) {
			$text = Variants::is_sent( $from ) ? Broadcasts::clean_text( Log::html_to_text( (string) get_post_field( 'post_content', $from ) ) ) : Variants::text( $from );
		}
		$media    = $from ? Log::media_ids( $from ) : array();
		$card_url = $from ? (string) get_post_meta( $from, Log::meta_key( 'link_url' ), true ) : '';
		$used     = self::used_accounts( $id );
		$created  = array();
		$added    = array();
		foreach ( self::usable_accounts( self::ids( $request->get_param( 'account_ids' ) ) ) as $account ) {
			if ( in_array( (int) $account['id'], $used, true ) ) {
				continue;
			}
			$variant = Variants::create(
				$id,
				(int) $account['id'],
				array(
					'text'      => $text,
					'media_ids' => $media,
				)
			);
			if ( is_wp_error( $variant ) ) {
				continue;
			}
			$used[]    = (int) $account['id'];
			$created[] = $variant;
			$network   = Log::network( (int) $account['network_id'] );
			self::apply_link_card( $variant, '' !== $card_url ? $card_url : Log::first_url( $text ), $text, $network );
			$added = array_merge( $added, self::file_typed( $text, $network ) );
		}
		if ( ! $created ) {
			return new WP_Error( 'flaghoist_outbound_no_variants', __( 'None of those accounts can be added: each already has a variant of this broadcast, or is retired.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		$response = new WP_REST_Response(
			array(
				'broadcast'      => self::broadcast_data( $id ),
				'created'        => $created,
				'added_contacts' => $added,
			)
		);
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * POST /broadcasts/<id>/translations: a new broadcast in another language, translating this one, with a draft on each
	 * account this one goes to (retired ones and variants the person may not read left out), reusing mentions, pictures
	 * and video addresses. The text is the AI's translation when asked for and available, else the original for the
	 * person to translate.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function translate_broadcast( WP_REST_Request $request ) {
		$id        = self::to_int( $request->get_param( 'id' ) );
		$broadcast = Broadcasts::get( $id );
		if ( ! $broadcast ) {
			return self::no_broadcast();
		}
		$language = sanitize_key( self::to_string( $request->get_param( 'language' ) ) );
		if ( '' === $language ) {
			return new WP_Error( 'flaghoist_outbound_language', __( 'Choose the language of the translation.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		// Before the AI is asked: a translation that cannot be made asks it nothing.
		$sources = array();
		foreach ( Variants::of_broadcast( $id ) as $variant ) {
			$account = Log::account( Log::account_of( $variant ) );
			if ( $account && ! $account['retired'] && 'trash' !== get_post_status( $variant ) && ! isset( $sources[ (int) $account['id'] ] ) && self::readable( $variant ) ) {
				$sources[ (int) $account['id'] ] = $variant;
			}
		}
		if ( ! $sources ) {
			return new WP_Error( 'flaghoist_outbound_no_variants', __( 'This broadcast has no variant you can translate from: its accounts are retired, or its variants are not yours to read.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		$text     = $broadcast['text'];
		$ai       = false;
		$ai_error = '';
		if ( true === $request->get_param( 'use_ai' ) ) {
			$result = Ai::available() ? Ai::translate( $text, $language ) : Ai::unavailable();
			if ( is_wp_error( $result ) ) {
				$ai_error = $result->get_error_message();
			} else {
				$text = $result;
				$ai   = true;
			}
		}
		$new_id = Broadcasts::create(
			array(
				'text'            => $text,
				'language'        => $language,
				'project_id'      => $broadcast['project_id'],
				'translated_from' => $id,
				'tags'            => $broadcast['tags'],
			)
		);
		if ( is_wp_error( $new_id ) ) {
			return Rest::error( $new_id, 500 );
		}
		$created = array();
		foreach ( $sources as $account_id => $source ) {
			$fields = array(
				'media_ids'    => Log::media_ids( $source ),
				'ai_generated' => $ai,
			);
			$video  = (string) get_post_meta( $source, Log::meta_key( 'video_url' ), true );
			if ( '' !== $video ) {
				$fields['video_url'] = $video;
			}
			$variant = Variants::create( $new_id, $account_id, $fields );
			if ( is_wp_error( $variant ) ) {
				continue;
			}
			$created[] = $variant;
			$account   = Log::account( $account_id );
			self::apply_link_card( $variant, Log::first_url( $text ), $text, $account ? Log::network( (int) $account['network_id'] ) : null );
		}
		if ( ! $created ) {
			Broadcasts::delete( $new_id );
			return new WP_Error( 'flaghoist_outbound_no_variants', __( 'No variant could be made.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		$response = new WP_REST_Response(
			array(
				'broadcast'  => self::broadcast_data( $new_id ),
				'variant_id' => $created[0],
				'ai'         => $ai,
				'ai_error'   => $ai_error,
			)
		);
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * GET /composer/variants/<id>.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_variant( WP_REST_Request $request ) {
		$id = self::to_int( $request->get_param( 'id' ) );
		if ( ! Variants::exists( $id ) ) {
			return self::no_variant();
		}
		if ( ! Variant_Guard::allows( 'read', $id ) ) {
			return Rest::forbidden();
		}
		return new WP_REST_Response( array( 'variant' => self::variant_data( $id ) ) );
	}

	/**
	 * POST /composer/variants/<id>: saves the fields given, then keeps it as a draft, schedules it (a date in the site's time
	 * zone; none: as soon as possible), sends it now, or (a manual account's variant) marks it as posted at an address.
	 * A retired account's variant can only be a draft. A sent variant cannot change.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_variant( WP_REST_Request $request ) {
		$id = self::to_int( $request->get_param( 'id' ) );
		if ( ! Variants::exists( $id ) ) {
			return self::no_variant();
		}
		$action = self::to_string( $request->get_param( 'action' ) );
		$action = in_array( $action, self::ACTIONS, true ) ? $action : 'draft';
		// The timeline's rights on this post: to change it, and to make it go out (or say it did) when that is asked.
		if ( ! Variant_Guard::allows( 'edit', $id ) || ( 'draft' !== $action && ! Variant_Guard::allows( 'publish', $id ) ) ) {
			return Rest::forbidden();
		}
		if ( Variants::is_sent( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_sent', __( 'This variant was sent: it can no longer change here.', 'flaghoist-outbound' ), array( 'status' => 409 ) );
		}
		if ( 'posted' === $action ) {
			$done = Manual::mark_posted( $id, Log::clean_url( $request->get_param( 'remote_url' ) ) );
			if ( is_wp_error( $done ) ) {
				return Rest::error( $done );
			}
			return new WP_REST_Response(
				array(
					'variant'        => self::variant_data( $id ),
					'added_contacts' => array(),
					'notice'         => '',
				)
			);
		}

		$date = self::to_string( $request->get_param( 'date' ) );
		$gmt  = null;
		if ( 'schedule' === $action && '' !== $date ) {
			$gmt = self::gmt_from_local( $date );
			if ( null === $gmt ) {
				return new WP_Error( 'flaghoist_outbound_date', __( 'That date cannot be read. Choose a date and a time.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
			}
		}

		$fields = Rest::changes( $request, array( 'text', 'title', 'media_ids', 'video_url', 'first_comment', 'ai_generated' ) );
		if ( $request->has_param( 'choices' ) ) {
			$fields['choices'] = self::choices( $request->get_param( 'choices' ) );
		}
		if ( array_key_exists( 'media_ids', $fields ) ) {
			$fields['media_ids'] = self::ids( $fields['media_ids'] );
		}
		$account = Log::account( Log::account_of( $id ) );
		$network = $account ? Log::network( (int) $account['network_id'] ) : null;
		$style   = Log::content_style( $network );
		$old_vid = (string) get_post_meta( $id, Log::meta_key( 'video_url' ), true );
		// Out of the queue first (one conditional UPDATE), so the save can never write back a status the queue changed.
		$done = Scheduler::take_out( $id );
		if ( is_wp_error( $done ) ) {
			return Rest::error( $done, 409 );
		}
		$done = Variants::update( $id, $fields );
		if ( is_wp_error( $done ) ) {
			return Rest::error( $done );
		}

		$text = Variants::text( $id );
		if ( $request->has_param( 'link_url' ) || array_key_exists( 'text', $fields ) ) {
			$card_url = $request->has_param( 'link_url' ) ? self::to_string( $request->get_param( 'link_url' ) ) : (string) get_post_meta( $id, Log::meta_key( 'link_url' ), true );
			self::apply_link_card( $id, $card_url, $text, $network );
		}
		if ( ! empty( $style['video_url'] ) && array_key_exists( 'video_url', $fields ) ) {
			self::apply_video( $id, $old_vid );
		}

		$notice = '';
		if ( $account && $account['retired'] && 'draft' !== $action ) {
			$action = 'draft';
			$notice = __( 'This account is retired: the variant was saved as a draft.', 'flaghoist-outbound' );
		}
		$result = match ( $action ) {
			'schedule' => Scheduler::schedule_variant( $id, $gmt ),
			'now'      => Scheduler::schedule_variant( $id, null ),
			default    => Scheduler::to_draft( $id ),
		};
		$added = self::file_typed( $text . "\n" . Variants::first_comment( $id ), $network );
		if ( is_wp_error( $result ) ) {
			$result->add_data(
				array(
					'status'  => 400,
					'saved'   => true,
					'variant' => self::variant_data( $id ),
				)
			);
			return $result;
		}
		return new WP_REST_Response(
			array(
				'variant'        => self::variant_data( $id ),
				'added_contacts' => $added,
				'notice'         => $notice,
			)
		);
	}

	/**
	 * POST /preview: what a text becomes on each account (the variant's own account, with its handle choices, when a
	 * variant is given). Nothing is saved.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function preview( WP_REST_Request $request ): WP_REST_Response {
		$text       = Broadcasts::clean_text( $request->get_param( 'text' ) );
		$variant_id = self::to_int( $request->get_param( 'variant_id' ) );
		$choices    = $request->has_param( 'choices' ) ? self::choices( $request->get_param( 'choices' ) ) : array();
		$accounts   = array();
		if ( self::readable( $variant_id ) ) {
			$account = Log::account( Log::account_of( $variant_id ) );
			if ( $account ) {
				$accounts[] = $account;
			}
			if ( ! $request->has_param( 'choices' ) ) {
				$choices = Mentions::choices( $variant_id );
			}
		} else {
			$accounts = self::usable_accounts( self::ids( $request->get_param( 'account_ids' ) ) );
		}
		$previews = array();
		foreach ( $accounts as $account ) {
			$previews[] = self::preview_for( $text, $account, $choices );
		}
		return new WP_REST_Response(
			array(
				'first_url' => Log::first_url( $text ),
				'previews'  => $previews,
			)
		);
	}

	/**
	 * GET /mentions/search: contacts for the @ list, each saying whether to offer "only the first of the names": a name of
	 * two words or more, for a contact with no handle on one of the networks the text goes to (there its name is
	 * written; everywhere else its handle is, and the choice changes nothing).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function search_mentions( WP_REST_Request $request ): WP_REST_Response {
		$variant_id = self::to_int( $request->get_param( 'variant_id' ) );
		if ( self::readable( $variant_id ) ) {
			$account  = Log::account( Log::account_of( $variant_id ) );
			$accounts = $account ? array( $account ) : array();
		} else {
			$accounts = self::usable_accounts( self::ids( $request->get_param( 'account_ids' ) ) );
			if ( ! $accounts ) {
				$accounts = Log::accounts( array( 'include_retired' => false ) );
			}
		}
		$network_ids = array_values( array_unique( array_map( static fn( array $account ): int => (int) $account['network_id'], $accounts ) ) );
		$results     = array();
		foreach ( Contacts::search( self::to_string( $request->get_param( 'search' ) ), 10 ) as $contact ) {
			$words = preg_split( '/\s+/u', trim( $contact['name'] ) );
			$first = false;
			if ( is_array( $words ) && count( $words ) > 1 ) {
				foreach ( $network_ids as $network_id ) {
					if ( ! Contacts::handles_on( $contact['id'], $network_id ) ) {
						$first = true;
						break;
					}
				}
			}
			$results[] = array(
				'id'      => $contact['id'],
				'name'    => $contact['name'],
				'handles' => $contact['handles'],
				'first'   => $first,
			);
		}
		return new WP_REST_Response( array( 'contacts' => $results ) );
	}

	/**
	 * POST /link-card: the card of an address (Flaghoist Log fetches it once through wp_safe_remote_get() and keeps it).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function link_card( WP_REST_Request $request ) {
		$url = Log::first_url( self::to_string( $request->get_param( 'url' ) ) );
		if ( '' === $url ) {
			return new WP_Error( 'flaghoist_outbound_link', __( 'That is not a web address.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		$card = Log::link_card( $url );
		if ( is_wp_error( $card ) ) {
			return Rest::error( $card, 422 );
		}
		return new WP_REST_Response( array( 'link' => self::card_data( $url, $card ) ) );
	}

	/**
	 * GET /ai: whether suggestions are offered.
	 *
	 * @return WP_REST_Response
	 */
	public static function ai_status(): WP_REST_Response {
		return new WP_REST_Response( array( 'available' => Ai::available() ) );
	}

	/**
	 * POST /ai: a rewrite for a variant's network (or an account's), or a translation. Only a suggestion: nothing is saved.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function ai_suggest( WP_REST_Request $request ) {
		$text = Broadcasts::clean_text( $request->get_param( 'text' ) );
		if ( '' === $text ) {
			return new WP_Error( 'flaghoist_outbound_empty', __( 'There is no text to work on.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		if ( 'translate' === $request->get_param( 'mode' ) ) {
			$language = sanitize_key( self::to_string( $request->get_param( 'language' ) ) );
			if ( '' === $language ) {
				return new WP_Error( 'flaghoist_outbound_language', __( 'Choose the language of the translation.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
			}
			$result = Ai::translate( $text, $language );
		} else {
			$variant_id = self::to_int( $request->get_param( 'variant_id' ) );
			$account_id = self::readable( $variant_id ) ? Log::account_of( $variant_id ) : self::to_int( $request->get_param( 'account_id' ) );
			$account    = Log::account( $account_id );
			$network    = $account ? Log::network( (int) $account['network_id'] ) : null;
			if ( ! $account || ! $network ) {
				return new WP_Error( 'flaghoist_outbound_no_account', __( 'That account (or its network) no longer exists.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
			}
			$limit  = ! empty( Log::content_style( $network )['char_limit'] ) ? Publishing::char_limit( $account_id ) : 0;
			$result = Ai::rewrite( $text, (string) $network['label'], $limit );
		}
		if ( is_wp_error( $result ) ) {
			return Rest::error( $result, 'flaghoist_outbound_ai_unavailable' === $result->get_error_code() ? 404 : 502 );
		}
		return new WP_REST_Response(
			array(
				'text' => $result,
				'lost' => Ai::lost_mentions( $text, $result ),
			)
		);
	}

	// Building blocks (public: the tests use them).

	/**
	 * One account's preview of a text.
	 *
	 * @param string               $text    Text with tokens.
	 * @param array<string, mixed> $account Log account.
	 * @param array<int, int>      $choices Contact id => handle id.
	 * @return array<string, mixed> account_id, account, count, limit, over, parts, missing (names), new (typed handles
	 *                              saving files), several (contacts with more than one handle there), first_comment.
	 */
	public static function preview_for( string $text, array $account, array $choices = array() ): array {
		$network    = Log::network( (int) $account['network_id'] );
		$network_id = $network ? (int) $network['id'] : 0;
		$style      = Log::content_style( $network );
		$new        = $network ? Typed_Mentions::find_unknown( $text, $network ) : array();
		$resolved   = Mentions::for_network( $text, $network_id, $choices );
		$limit      = ! empty( $style['char_limit'] ) ? Publishing::char_limit( (int) $account['id'] ) : 0;
		$count      = Graphemes::count( $resolved['text'] );
		$several    = array();
		foreach ( Mentions::contact_ids( $text ) as $contact_id ) {
			$rows = Contacts::handles_on( $contact_id, $network_id );
			if ( count( $rows ) < 2 ) {
				continue;
			}
			$picked    = Mentions::pick_handle( $contact_id, $network_id, $choices );
			$several[] = array(
				'contact_id' => $contact_id,
				'name'       => Contacts::name( $contact_id ),
				'handles'    => array_map(
					static fn( array $row ): array => array(
						'id'     => $row['id'],
						'handle' => $row['handle'],
					),
					$rows
				),
				'chosen'     => $picked ? $picked['id'] : 0,
			);
		}
		return array(
			'account_id' => (int) $account['id'],
			'account'    => self::account_label( $account ),
			'count'      => $count,
			'limit'      => $limit,
			'over'       => $limit > 0 && $count > $limit,
			'parts'      => Mentions::preview_parts( $text, $network_id, $choices, $new ),
			'missing'    => array_values( array_filter( array_map( array( Contacts::class, 'name' ), $resolved['missing'] ) ) ),
			'new'        => $new,
			'several'    => $several,
		);
	}

	/**
	 * Files the unknown typed handles of a text under a network, for the response.
	 *
	 * @param string                    $text    Text.
	 * @param array<string, mixed>|null $network Log network.
	 * @return array<int, array<string, mixed>> contact_id, handle, network, new, url.
	 */
	public static function file_typed( string $text, ?array $network ): array {
		if ( ! $network ) {
			return array();
		}
		$out = array();
		foreach ( Typed_Mentions::add_unknown( $text, $network ) as $row ) {
			$out[] = array(
				'contact_id' => $row['contact_id'],
				'handle'     => $row['handle'],
				'network'    => (string) $network['label'],
				'new'        => $row['new'],
				'url'        => Admin::url( 'contacts', array( 'contact' => $row['contact_id'] ) ),
			);
		}
		return $out;
	}

	/**
	 * Puts the link card on a variant: the card of the first address of its text, from Flaghoist Log's cache (a save
	 * never waits on another site), unless the address given is not that one (or is empty: "no link card"). A card
	 * already on the variant that is no longer in the cache stays as it is. Video networks have no link card.
	 *
	 * @param int                       $id       Variant id.
	 * @param string                    $card_url The address the screen's card was built for ('' for none).
	 * @param string                    $text     The variant's text.
	 * @param array<string, mixed>|null $network  Log network.
	 * @return void
	 */
	public static function apply_link_card( int $id, string $card_url, string $text, ?array $network ): void {
		$none = array( 'url' => '' );
		if ( ! empty( Log::content_style( $network )['video_url'] ) ) {
			Log::write_link( $id, $none );
			return;
		}
		$card_url = Log::first_url( $card_url );
		if ( '' === $card_url || Log::first_url( $text ) !== $card_url ) {
			Log::write_link( $id, $none );
			return;
		}
		$card = Log::cached_link_card( $card_url );
		if ( ! $card ) {
			if ( Log::first_url( (string) get_post_meta( $id, Log::meta_key( 'link_url' ), true ) ) !== $card_url ) {
				Log::write_link( $id, $none );
			}
			return;
		}
		Log::write_link(
			$id,
			array(
				'url'         => $card_url,
				'title'       => (string) ( $card['title'] ?? '' ),
				'description' => (string) ( $card['description'] ?? '' ),
				'image_id'    => (int) ( $card['image_id'] ?? 0 ),
			)
		);
	}

	/**
	 * A video variant's thumbnail and, when it has no title, the video's own title, read once from the video site's
	 * oEmbed (known providers only: no discovery on other sites) when the address changed or has no thumbnail yet.
	 *
	 * @param int    $id      Variant id.
	 * @param string $old_url The address before the save.
	 * @return void
	 */
	private static function apply_video( int $id, string $old_url ): void {
		$url = (string) get_post_meta( $id, Log::meta_key( 'video_url' ), true );
		if ( '' === $url ) {
			Log::write_video( $id, array( 'url' => '' ) );
			return;
		}
		$thumbnail = (string) get_post_meta( $id, Log::meta_key( 'video_thumbnail' ), true );
		if ( $url === $old_url && '' !== $thumbnail ) {
			return;
		}
		$data = Plugin::with_own_agent( static fn() => _wp_oembed_get_object()->get_data( $url, array( 'discover' => false ) ) );
		if ( ! is_object( $data ) ) {
			Log::write_video( $id, array( 'url' => $url ) );
			return;
		}
		Log::write_video(
			$id,
			array(
				'url'           => $url,
				'thumbnail_url' => isset( $data->thumbnail_url ) && is_string( $data->thumbnail_url ) ? $data->thumbnail_url : '',
			)
		);
		if ( '' === (string) get_post_meta( $id, Variants::META_TITLE, true ) && isset( $data->title ) && is_string( $data->title ) && '' !== trim( $data->title ) ) {
			Variants::update( $id, array( 'title' => $data->title ) );
		}
	}

	/**
	 * A broadcast for the screen.
	 *
	 * @param int $id Broadcast id.
	 * @return array<string, mixed>
	 */
	public static function broadcast_data( int $id ): array {
		$broadcast = Broadcasts::get( $id );
		if ( ! $broadcast ) {
			return array();
		}
		$variants = array();
		foreach ( Variants::of_broadcast( $id ) as $variant ) {
			// The ones the person may read (the timeline's right on each; all of them for an administrator).
			if ( 'trash' !== get_post_status( $variant ) && Variant_Guard::allows( 'read', $variant ) ) {
				$variants[] = self::variant_data( $variant );
			}
		}
		$used    = self::used_accounts( $id );
		$addable = array();
		foreach ( Log::accounts( array( 'include_retired' => false ) ) as $account ) {
			if ( ! in_array( (int) $account['id'], $used, true ) ) {
				$addable[] = (int) $account['id'];
			}
		}
		$translations = array();
		$children     = get_posts(
			array(
				'post_type'      => Broadcasts::TYPE,
				'post_status'    => 'any',
				'post_parent'    => $id,
				'posts_per_page' => 50,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		foreach ( $children as $child ) {
			$translations[] = self::broadcast_link( (int) $child );
		}
		$project = Log::project( $broadcast['project_id'] );
		return array(
			'id'              => $id,
			'text'            => $broadcast['text'],
			'display'         => Mentions::display( $broadcast['text'] ),
			'language'        => $broadcast['language'],
			'project_id'      => $broadcast['project_id'],
			'project'         => $project ? $project['name'] : '',
			'tags'            => $broadcast['tags'],
			'created_gmt'     => $broadcast['created_gmt'],
			'translated_from' => $broadcast['translated_from'] ? self::broadcast_link( $broadcast['translated_from'] ) : null,
			'translations'    => $translations,
			'variants'        => $variants,
			'addable'         => $addable,
			'url'             => Admin::composer_url( $id ),
		);
	}

	/**
	 * A variant for the screen.
	 *
	 * @param int $id Variant id.
	 * @return array<string, mixed>
	 */
	public static function variant_data( int $id ): array {
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return array();
		}
		$account    = Log::account( Log::account_of( $id ) );
		$network    = $account ? Log::network( (int) $account['network_id'] ) : null;
		$sent       = Variants::is_sent( $id );
		$labels     = Statuses::labels();
		$choices    = Mentions::choices( $id );
		$link_url   = (string) get_post_meta( $id, Log::meta_key( 'link_url' ), true );
		$link_image = (int) get_post_meta( $id, Log::meta_key( 'link_image_id' ), true );
		$meta       = static fn( string $key ): string => (string) get_post_meta( $id, $key, true );
		$text       = $sent ? Log::html_to_text( $post->post_content ) : Sender::plain( $post->post_content );
		return array(
			'id'                => $id,
			'broadcast_id'      => Variants::broadcast_of( $id ),
			'account'           => $account ? self::account_data( $account ) : null,
			'status'            => $post->post_status,
			'status_label'      => $labels[ $post->post_status ] ?? $post->post_status,
			'sent'              => $sent,
			'remote_url'        => $meta( Log::meta_key( 'remote_url' ) ),
			'sent_gmt'          => $meta( Log::meta_key( 'sent_at' ) ),
			'text'              => $text,
			'title'             => $meta( Variants::META_TITLE ),
			'post_title'        => html_entity_decode( $post->post_title, ENT_QUOTES, 'UTF-8' ),
			'media'             => array_values( array_filter( array_map( array( __CLASS__, 'media_data' ), Log::media_ids( $id ) ) ) ),
			'link'              => '' !== $link_url ? array(
				'url'         => $link_url,
				'title'       => $meta( Log::meta_key( 'link_title' ) ),
				'description' => $meta( Log::meta_key( 'link_description' ) ),
				'image_id'    => $link_image,
				'image_url'   => $link_image ? (string) wp_get_attachment_image_url( $link_image, 'medium' ) : '',
			) : null,
			'video_url'         => $meta( Log::meta_key( 'video_url' ) ),
			'first_comment'     => $sent ? '' : Variants::first_comment( $id ),
			'first_comment_url' => $meta( Variants::META_FIRST_COMMENT_URL ),
			'ai_generated'      => '1' === $meta( Variants::META_AI ),
			'choices'           => (object) $choices,
			'schedule'          => $sent ? '' : self::local_schedule( $post ),
			'last_error'        => $meta( Variants::META_LAST_ERROR ),
			'final_text'        => Variants::MANUAL === $post->post_status && $network ? Sender::resolve( $id, (int) $network['id'], $text )['text'] : '',
			'url'               => Admin::composer_url( Variants::broadcast_of( $id ), $id ),
		);
	}

	/**
	 * An account for the screen: what its variants may have (title, video address, first comment), its limits, how it is
	 * sent.
	 *
	 * @param array<string, mixed> $account Log account.
	 * @return array<string, mixed>
	 */
	public static function account_data( array $account ): array {
		$id       = (int) $account['id'];
		$network  = Log::network( (int) $account['network_id'] );
		$style    = Log::content_style( $network );
		$protocol = Publishing::protocol( $id );
		return array(
			'id'            => $id,
			'label'         => (string) $account['label'],
			'name'          => Log::account_name( $account ),
			'title'         => self::account_label( $account ),
			'network_id'    => (int) $account['network_id'],
			'network_label' => (string) $account['network_label'],
			'project_id'    => (int) $account['workspace_id'],
			'retired'       => (bool) $account['retired'],
			'automated'     => Publishing::is_automated( $id ),
			'style'         => array(
				'title'      => (string) ( $style['title'] ?? 'excerpt' ),
				'text'       => (string) ( $style['text'] ?? 'required' ),
				'video_url'  => ! empty( $style['video_url'] ),
				'char_limit' => ! empty( $style['char_limit'] ),
			),
			'char_limit'    => ! empty( $style['char_limit'] ) ? Publishing::char_limit( $id ) : 0,
			'max_images'    => '' !== $protocol ? Publishers::max_images( $protocol ) : 0,
			'first_comment' => self::supports_reply( $network ),
		);
	}

	/**
	 * Whether a network takes a first comment.
	 *
	 * @param array<string, mixed>|null $network Log network.
	 * @return bool
	 */
	public static function supports_reply( ?array $network ): bool {
		return null !== $network && Log::supports_reply( $network );
	}

	/**
	 * "Network: account" for headings.
	 *
	 * @param array<string, mixed> $account Log account.
	 * @return string
	 */
	private static function account_label( array $account ): string {
		return sprintf(
			/* translators: 1: network name, 2: account name (its label or its @handle). */
			_x( '%1$s: %2$s', 'network and account', 'flaghoist-outbound' ),
			(string) $account['network_label'],
			(string) $account['label']
		);
	}

	/**
	 * A picture for the screen.
	 *
	 * @param int $id Attachment id.
	 * @return array{id: int, url: string, alt: string}|null
	 */
	public static function media_data( int $id ): ?array {
		if ( 'attachment' !== get_post_type( $id ) ) {
			return null;
		}
		$url = wp_get_attachment_image_url( $id, 'thumbnail' );
		return array(
			'id'  => $id,
			'url' => is_string( $url ) ? $url : (string) wp_get_attachment_url( $id ),
			'alt' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
		);
	}

	/**
	 * A link card for the screen.
	 *
	 * @param string               $url  Address.
	 * @param array<string, mixed> $card Card.
	 * @return array<string, mixed>
	 */
	private static function card_data( string $url, array $card ): array {
		$image = (int) ( $card['image_id'] ?? 0 );
		return array(
			'url'         => $url,
			'title'       => (string) ( $card['title'] ?? '' ),
			'description' => (string) ( $card['description'] ?? '' ),
			'image_id'    => $image,
			'image_url'   => $image ? (string) wp_get_attachment_image_url( $image, 'medium' ) : '',
		);
	}

	/**
	 * A broadcast named by its language, for links between translations.
	 *
	 * @param int $id Broadcast id.
	 * @return array{id: int, language: string, url: string}
	 */
	private static function broadcast_link( int $id ): array {
		return array(
			'id'       => $id,
			'language' => (string) get_post_meta( $id, Broadcasts::META_LANGUAGE, true ),
			'url'      => Admin::composer_url( $id ),
		);
	}

	/**
	 * The send time to show in the Schedule field: the site's time, only when one is set and still ahead (a draft has
	 * no time, and a past one would send at once anyway: both leave the field empty, which means "as soon as possible").
	 *
	 * @param WP_Post $post Variant.
	 * @return string `Y-m-d\TH:i` or ''.
	 */
	public static function local_schedule( WP_Post $post ): string {
		if ( '0000-00-00 00:00:00' === $post->post_date_gmt || strtotime( $post->post_date_gmt . ' UTC' ) <= time() ) {
			return '';
		}
		return get_date_from_gmt( $post->post_date_gmt, 'Y-m-d\TH:i' );
	}

	/**
	 * A `Y-m-d\TH:i` time in the site's time zone, in GMT (`Y-m-d H:i:s`), or null when it cannot be read. A time the
	 * clocks skip on the night they go forward (02:30 when 02:00 becomes 03:00) is taken as the same moment an hour on
	 * (03:30): it does not exist that night, and refusing it would only puzzle.
	 *
	 * @param string $local Local time.
	 * @return string|null
	 */
	public static function gmt_from_local( string $local ): ?string {
		$local = substr( trim( $local ), 0, 16 );
		$date  = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $local, wp_timezone() );
		// Warnings mean a date that does not exist (the 30th of February), which PHP would roll over silently.
		$errors = \DateTimeImmutable::getLastErrors();
		if ( ! $date || ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) ) {
			return null;
		}
		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	// Helpers.

	/**
	 * Whether an id is a variant the current user may read (the timeline's right on that post).
	 *
	 * @param int $id Post id.
	 * @return bool
	 */
	private static function readable( int $id ): bool {
		return Variants::exists( $id ) && Variant_Guard::allows( 'read', $id );
	}

	/**
	 * The accounts among ids that can be sent to (existing, not retired), each once, in order.
	 *
	 * @param int[] $ids Account ids.
	 * @return array<int, array<string, mixed>>
	 */
	private static function usable_accounts( array $ids ): array {
		$out = array();
		foreach ( array_slice( array_values( array_unique( $ids ) ), 0, self::MAX_ACCOUNTS ) as $id ) {
			$account = Log::account( $id );
			if ( $account && ! $account['retired'] && Log::network( (int) $account['network_id'] ) ) {
				$out[] = $account;
			}
		}
		return $out;
	}

	/**
	 * The accounts a broadcast already goes to (variants not in the trash).
	 *
	 * @param int $broadcast_id Broadcast id.
	 * @return int[]
	 */
	private static function used_accounts( int $broadcast_id ): array {
		$used = array();
		foreach ( Variants::of_broadcast( $broadcast_id ) as $variant ) {
			if ( 'trash' !== get_post_status( $variant ) ) {
				$used[] = Log::account_of( $variant );
			}
		}
		return array_values( array_unique( $used ) );
	}

	/**
	 * The site's language code (en, fr...).
	 *
	 * @return string
	 */
	private static function site_language(): string {
		$parts = explode( '_', get_locale() );
		return sanitize_key( $parts[0] );
	}

	/**
	 * A positive integer list.
	 *
	 * @param mixed $value Value.
	 * @return int[]
	 */
	private static function ids( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'intval', array_filter( $value, 'is_numeric' ) ), static fn( int $id ): bool => $id > 0 ) );
	}

	/**
	 * A string list.
	 *
	 * @param mixed $value Value.
	 * @return string[]
	 */
	private static function strings( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		return array_values( array_map( 'strval', array_filter( $value, 'is_string' ) ) );
	}

	/**
	 * Handle choices: contact id => handle id.
	 *
	 * @param mixed $value Value.
	 * @return array<int, int>
	 */
	private static function choices( $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $contact_id => $handle_id ) {
			if ( is_numeric( $contact_id ) && is_numeric( $handle_id ) && (int) $contact_id > 0 ) {
				$out[ (int) $contact_id ] = (int) $handle_id;
			}
		}
		return $out;
	}

	/**
	 * An integer.
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	private static function to_int( $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * A string.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function to_string( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * The error for a missing broadcast.
	 *
	 * @return WP_Error
	 */
	private static function no_broadcast(): WP_Error {
		return new WP_Error( 'flaghoist_outbound_no_broadcast', __( 'That broadcast no longer exists.', 'flaghoist-outbound' ), array( 'status' => 404 ) );
	}

	/**
	 * The error for a missing variant.
	 *
	 * @return WP_Error
	 */
	private static function no_variant(): WP_Error {
		return new WP_Error( 'flaghoist_outbound_no_variant', __( 'That variant no longer exists.', 'flaghoist-outbound' ), array( 'status' => 404 ) );
	}
}
