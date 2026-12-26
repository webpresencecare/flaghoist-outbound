<?php
/**
 * Other timelines (`walls` in the code, as the timeline is `wall` in Flaghoist Log's): other sites running Flaghoist
 * Log (0.2.0 or later) that get a copy of what is sent here. Each timeline has an address, the user name and
 * application password of a user with the Author role there, and the projects whose posts go to it. After each send
 * (`flaghoist_outbound_sent`) a single cron event per timeline (`flaghoist_outbound_push`) uploads the variant's
 * pictures through core's media route, then posts the finished entry to Log's incoming route.
 *
 * Model: option `flaghoist_outbound_walls` (list of timelines; ids never reused, the last one in
 * `flaghoist_outbound_walls_last_id`), passwords encrypted (Secrets, options `flaghoist_outbound_secret_wall_<id>`),
 * never returned or logged. Per variant, Variants::META_WALLS holds JSON `{ "<wall id>": { post_id, url, error, at,
 * tries, media } }` (`media`: this site's attachment id → the timeline's, so a retry never uploads a picture twice);
 * META_FAILING marks variants with a record still without an entry there (waiting or failed), for the screen's list,
 * Retry and reschedule_pending().
 *
 * A failure never touches the variant's own status. Retries with back-off (5 tries, at most an hour apart) for
 * answers that may change (no connection, 5xx, 408, 429); a refusal (wrong password, no matching account) waits for
 * the Retry button. The timeline answers a post it already has with its entry, so a retry is always safe. One push per
 * variant and timeline runs at a time (a lock row in the options table). Changing a timeline's host drops its saved
 * password: it is never sent to a host it was not made for.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Remote timelines and pushing to them.
 *
 * @phpstan-type Wall array{id: int, label: string, url: string, username: string, project_ids: list<int>, active: bool}
 * @phpstan-type Push array{post_id: int, url: string, error: string, at: string, tries: int, media: array<int, int>}
 */
final class Walls {

	/** Option: the timelines. */
	public const OPTION = 'flaghoist_outbound_walls';

	/** Option: the last timeline id given (ids are never reused: records on variants are keyed by them). */
	public const LAST_ID_OPTION = 'flaghoist_outbound_walls_last_id';

	/** Single cron event: push one variant to one timeline (args: variant id, timeline id). */
	public const PUSH_HOOK = 'flaghoist_outbound_push';

	/** Meta on a variant: '1' while one of its existing timelines has no entry yet (waiting or failed). */
	public const META_FAILING = '_flaghoist_outbound_walls_failing';

	/** Tries before giving up (the Retry button starts again). */
	public const MAX_TRIES = 5;

	/** Timeout of a request, in seconds (uploads get more). */
	private const TIMEOUT = 20;

	/** Timeout of an upload, in seconds. */
	private const UPLOAD_TIMEOUT = 60;

	/** Seconds after which a push lock is stale (a push that died without releasing it). */
	private const LOCK_TIMEOUT = 15 * MINUTE_IN_SECONDS;

	/** Prefix of a push lock's option name (then `<variant id>_<wall id>`). */
	private const LOCK_PREFIX = 'flaghoist_outbound_push_lock_';

	/** Answers worth trying again later. */
	private const RETRY_STATUSES = array( 408, 429, 500, 502, 503, 504 );

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'flaghoist_outbound_sent', array( __CLASS__, 'queue' ) );
		add_action( self::PUSH_HOOK, array( __CLASS__, 'push' ), 10, 2 );
	}

	// Model.

	/**
	 * Every timeline.
	 *
	 * @return list<Wall>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$walls  = array();
		foreach ( is_array( $stored ) ? $stored : array() as $wall ) {
			if ( is_array( $wall ) && ! empty( $wall['id'] ) ) {
				$walls[] = self::shape( $wall );
			}
		}
		return $walls;
	}

	/**
	 * A timeline.
	 *
	 * @param int $id Wall id.
	 * @return Wall|null
	 */
	public static function get( int $id ): ?array {
		foreach ( self::all() as $wall ) {
			if ( $wall['id'] === $id ) {
				return $wall;
			}
		}
		return null;
	}

	/**
	 * The active timelines that get a project's posts.
	 *
	 * @param int $project_id Project id (Log's).
	 * @return list<Wall>
	 */
	public static function for_project( int $project_id ): array {
		if ( $project_id <= 0 ) {
			return array();
		}
		return array_values( array_filter( self::all(), static fn( array $wall ): bool => $wall['active'] && in_array( $project_id, $wall['project_ids'], true ) ) );
	}

	/**
	 * Creates a timeline (id 0) or changes one (only the fields given). A password given replaces the saved one.
	 *
	 * @param array<string, mixed> $data label, url, username, project_ids, active, password.
	 * @param int                  $id   Wall id, 0 for a new one.
	 * @return Wall|WP_Error
	 */
	public static function save( array $data, int $id = 0 ) {
		$walls = self::all();
		$index = null;
		foreach ( $walls as $key => $wall ) {
			if ( $wall['id'] === $id ) {
				$index = $key;
			}
		}
		if ( $id > 0 && null === $index ) {
			return new WP_Error( 'flaghoist_outbound_no_wall', __( 'That timeline no longer exists.', 'flaghoist-outbound' ), array( 'status' => 404 ) );
		}
		$before = null !== $index ? $walls[ $index ] : null;
		$wall   = null !== $index ? $walls[ $index ] : array(
			'id'          => 0,
			'label'       => '',
			'url'         => '',
			'username'    => '',
			'project_ids' => array(),
			'active'      => true,
		);

		if ( array_key_exists( 'label', $data ) ) {
			$wall['label'] = mb_substr( trim( sanitize_text_field( (string) $data['label'] ) ), 0, 200 );
		}
		if ( array_key_exists( 'url', $data ) ) {
			$wall['url'] = self::clean_address( $data['url'] );
			if ( '' === $wall['url'] ) {
				return new WP_Error( 'flaghoist_outbound_invalid_wall', __( 'The address must be the https address of the other site, for example https://example.com or https://example.com/social.', 'flaghoist-outbound' ) );
			}
		}
		if ( array_key_exists( 'username', $data ) ) {
			$wall['username'] = mb_substr( trim( sanitize_text_field( (string) $data['username'] ) ), 0, 200 );
		}
		if ( array_key_exists( 'project_ids', $data ) ) {
			$projects = array();
			foreach ( (array) $data['project_ids'] as $project_id ) {
				$project_id = (int) $project_id;
				if ( $project_id > 0 && Log::project( $project_id ) && ! in_array( $project_id, $projects, true ) ) {
					$projects[] = $project_id;
				}
			}
			$wall['project_ids'] = $projects;
		}
		if ( array_key_exists( 'active', $data ) ) {
			$wall['active'] = (bool) $data['active'];
		}
		if ( '' === $wall['label'] || '' === $wall['url'] || '' === $wall['username'] ) {
			return new WP_Error( 'flaghoist_outbound_invalid_wall', __( 'A timeline needs a name, an address and a user name.', 'flaghoist-outbound' ) );
		}
		$password = array_key_exists( 'password', $data ) ? self::clean_password( $data['password'] ) : '';

		// A password belongs to the host it was made for: a new host without a new password drops it, so it is never
		// sent to a server someone else typed.
		$drop_password = null !== $before && '' === $password && self::origin( $before['url'] ) !== self::origin( $wall['url'] );

		if ( 0 === $wall['id'] ) {
			$last       = max( (int) get_option( self::LAST_ID_OPTION, 0 ), ...array_merge( array( 0 ), array_column( $walls, 'id' ) ) );
			$wall['id'] = $last + 1;
			update_option( self::LAST_ID_OPTION, $wall['id'], false );
			$walls[] = $wall;
		} else {
			$walls[ (int) $index ] = $wall;
		}
		update_option( self::OPTION, array_values( $walls ), false );

		if ( $drop_password ) {
			Secrets::delete( self::secret_name( $wall['id'] ) );
		}
		if ( null !== $before && $wall['active'] && ( ! $before['active'] || array_diff( $wall['project_ids'], $before['project_ids'] ) ) ) {
			// Pushes left waiting while the timeline was paused, or not yet for that project, can go now.
			self::reschedule_pending( $wall['id'] );
		}
		if ( '' !== $password && ! Secrets::set( self::secret_name( $wall['id'] ), $password ) ) {
			return new WP_Error( 'flaghoist_outbound_password_not_saved', __( 'The timeline was saved, but not its application password. Please try again.', 'flaghoist-outbound' ), array( 'status' => 500 ) );
		}
		return self::shape( $wall );
	}

	/**
	 * Deletes a timeline and its password (what was already sent stays there).
	 *
	 * @param int $id Wall id.
	 * @return bool False when there was no such timeline.
	 */
	public static function delete( int $id ): bool {
		$walls = self::all();
		$left  = array_values( array_filter( $walls, static fn( array $wall ): bool => $wall['id'] !== $id ) );
		if ( count( $left ) === count( $walls ) ) {
			return false;
		}
		update_option( self::OPTION, $left, false );
		Secrets::delete( self::secret_name( $id ) );
		return true;
	}

	/**
	 * Removes every timeline, password and option (for the uninstaller).
	 *
	 * @return void
	 */
	public static function delete_all(): void {
		foreach ( self::all() as $wall ) {
			self::delete( $wall['id'] );
		}
		delete_option( self::OPTION );
		delete_option( self::LAST_ID_OPTION );
	}

	/**
	 * The secret's name for a timeline (Secrets::option() gives its option).
	 *
	 * @param int $id Wall id.
	 * @return string
	 */
	public static function secret_name( int $id ): string {
		return 'wall-' . $id;
	}

	/**
	 * Whether a timeline has its application password saved.
	 *
	 * @param int $id Wall id.
	 * @return bool
	 */
	public static function has_password( int $id ): bool {
		return '' !== self::password( $id );
	}

	/**
	 * A timeline's application password ('' when none, or when it no longer decrypts: the site's salts changed). Never
	 * print, return or log it.
	 *
	 * @param int $id Wall id.
	 * @return string
	 */
	private static function password( int $id ): string {
		return Secrets::get( self::secret_name( $id ) );
	}

	/**
	 * A timeline's fields, typed.
	 *
	 * @param array<string, mixed> $wall Stored timeline.
	 * @return Wall
	 */
	private static function shape( array $wall ): array {
		return array(
			'id'          => (int) $wall['id'],
			'label'       => (string) ( $wall['label'] ?? '' ),
			'url'         => (string) ( $wall['url'] ?? '' ),
			'username'    => (string) ( $wall['username'] ?? '' ),
			'project_ids' => array_values( array_map( 'intval', (array) ( $wall['project_ids'] ?? array() ) ) ),
			'active'      => ! empty( $wall['active'] ),
		);
	}

	/**
	 * A site address as typed ("example.com/social") → `https://example.com/social`, or '' when it cannot be one.
	 *
	 * @param mixed $raw Address.
	 * @return string
	 */
	public static function clean_address( $raw ): string {
		$raw = trim( is_string( $raw ) ? $raw : '' );
		if ( '' === $raw ) {
			return '';
		}
		if ( ! str_contains( $raw, '://' ) ) {
			$raw = 'https://' . $raw;
		}
		$url  = esc_url_raw( $raw, array( 'https' ) );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( '' === $url || ! is_string( $host ) || '' === $host || null !== wp_parse_url( $url, PHP_URL_USER ) ) {
			return '';
		}
		$port = wp_parse_url( $url, PHP_URL_PORT );
		return untrailingslashit( 'https://' . strtolower( $host ) . ( is_int( $port ) ? ':' . $port : '' ) . ( is_string( $path ) ? $path : '' ) );
	}

	/**
	 * The host (and port) of a timeline's address: what a password is bound to.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function origin( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$port = wp_parse_url( $url, PHP_URL_PORT );
		return ( is_string( $host ) ? strtolower( $host ) : '' ) . ( is_int( $port ) ? ':' . $port : '' );
	}

	/**
	 * An application password as typed (core shows it in groups of four with spaces; it ignores them).
	 *
	 * @param mixed $raw Password.
	 * @return string
	 */
	private static function clean_password( $raw ): string {
		return is_string( $raw ) ? str_replace( array( ' ', "\t", "\n", "\r" ), '', $raw ) : '';
	}

	// Records on variants.

	/**
	 * A variant's push records, by timeline id.
	 *
	 * @param int $variant_id Variant id.
	 * @return array<int, Push>
	 */
	public static function records( int $variant_id ): array {
		$raw     = get_post_meta( $variant_id, Variants::META_WALLS, true );
		$decoded = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
		$records = array();
		foreach ( is_array( $decoded ) ? $decoded : array() as $wall_id => $record ) {
			if ( (int) $wall_id > 0 && is_array( $record ) ) {
				$records[ (int) $wall_id ] = self::record_shape( $record );
			}
		}
		return $records;
	}

	/**
	 * A record, typed.
	 *
	 * @param array<string, mixed> $record Stored record.
	 * @return Push
	 */
	private static function record_shape( array $record ): array {
		$media = array();
		foreach ( (array) ( $record['media'] ?? array() ) as $local => $remote ) {
			if ( (int) $local > 0 && (int) $remote > 0 ) {
				$media[ (int) $local ] = (int) $remote;
			}
		}
		return array(
			'post_id' => (int) ( $record['post_id'] ?? 0 ),
			'url'     => (string) ( $record['url'] ?? '' ),
			'error'   => (string) ( $record['error'] ?? '' ),
			'at'      => (string) ( $record['at'] ?? '' ),
			'tries'   => (int) ( $record['tries'] ?? 0 ),
			'media'   => $media,
		);
	}

	/**
	 * Saves one timeline's record on a variant, and the failure mark.
	 *
	 * @param int                  $variant_id Variant id.
	 * @param int                  $wall_id    Wall id.
	 * @param array<string, mixed> $record     Record.
	 * @return void
	 *
	 * @phpstan-param Push $record
	 */
	private static function save_record( int $variant_id, int $wall_id, array $record ): void {
		if ( $variant_id < 1 ) {
			return;
		}
		$records             = self::records( $variant_id );
		$records[ $wall_id ] = $record;
		$json                = array();
		$failing             = false;
		$walls               = array_column( self::all(), 'id', 'id' );
		foreach ( $records as $id => $one ) {
			$one['media'] = (object) $one['media'];
			$json[ $id ]  = $one;
			// Waiting or failed: either way not there yet. A deleted timeline's record never will be.
			$failing = $failing || ( 0 === $one['post_id'] && isset( $walls[ $id ] ) );
		}
		update_post_meta( $variant_id, Variants::META_WALLS, wp_slash( (string) wp_json_encode( (object) $json ) ) );
		if ( $failing ) {
			update_post_meta( $variant_id, self::META_FAILING, '1' );
		} else {
			delete_post_meta( $variant_id, self::META_FAILING );
		}
	}

	/**
	 * A record not tried yet.
	 *
	 * @return Push
	 */
	private static function blank(): array {
		return array(
			'post_id' => 0,
			'url'     => '',
			'error'   => '',
			'at'      => gmdate( 'Y-m-d H:i:s' ),
			'tries'   => 0,
			'media'   => array(),
		);
	}

	// Sending.

	/**
	 * After a send: one push per timeline of the variant's project (published variants only: a private one stays here).
	 *
	 * @param int $variant_id Variant id.
	 * @return void
	 */
	public static function queue( $variant_id ): void {
		$variant_id = (int) $variant_id;
		if ( ! Variants::exists( $variant_id ) || 'publish' !== get_post_status( $variant_id ) ) {
			return;
		}
		$records = self::records( $variant_id );
		foreach ( self::for_project( self::project_of( $variant_id ) ) as $wall ) {
			if ( isset( $records[ $wall['id'] ] ) && $records[ $wall['id'] ]['post_id'] > 0 ) {
				continue;
			}
			if ( ! isset( $records[ $wall['id'] ] ) ) {
				self::save_record( $variant_id, $wall['id'], self::blank() );
			}
			self::schedule( $variant_id, $wall['id'], time() );
		}
	}

	/**
	 * Schedules a push (once: an earlier one for the same pair is replaced).
	 *
	 * @param int $variant_id Variant id.
	 * @param int $wall_id    Wall id.
	 * @param int $when       Timestamp.
	 * @return void
	 */
	private static function schedule( int $variant_id, int $wall_id, int $when ): void {
		$args = array( $variant_id, $wall_id );
		wp_clear_scheduled_hook( self::PUSH_HOOK, $args );
		wp_schedule_single_event( $when, self::PUSH_HOOK, $args );
	}

	/**
	 * The cron event: pushes a variant to a timeline.
	 *
	 * @param int|string $variant_id Variant id.
	 * @param int|string $wall_id    Wall id.
	 * @return void
	 */
	public static function push( $variant_id, $wall_id ): void {
		self::push_now( (int) $variant_id, (int) $wall_id );
	}

	/**
	 * Pushes a variant to a timeline now: pictures first (once each), then the entry. Only one push of a variant to a
	 * timeline runs at a time: another one (the Retry button during an automatic try, two cron runs) finds the lock and
	 * stops.
	 *
	 * @param int $variant_id Variant id.
	 * @param int $wall_id    Wall id.
	 * @return Push|null The record, or null when there is nothing to do (no such timeline or variant, not published,
	 *                   the timeline paused or no longer for that project, another push of it running).
	 */
	public static function push_now( int $variant_id, int $wall_id ): ?array {
		$wall = self::get( $wall_id );
		if ( ! $wall || ! Variants::exists( $variant_id ) || 'publish' !== get_post_status( $variant_id ) ) {
			return null;
		}
		$lock = self::lock_name( $variant_id, $wall_id );
		if ( ! self::lock( $lock ) ) {
			return null;
		}
		try {
			return self::push_locked( $variant_id, $wall );
		} finally {
			delete_option( $lock );
		}
	}

	/**
	 * The push itself, under the lock (the records are read only now: a push that just finished has saved its own).
	 *
	 * @param int                  $variant_id Variant id.
	 * @param array<string, mixed> $wall       Wall.
	 * @return Push|null
	 *
	 * @phpstan-param Wall $wall
	 */
	private static function push_locked( int $variant_id, array $wall ): ?array {
		$wall_id = $wall['id'];
		$records = self::records( $variant_id );
		$record  = $records[ $wall_id ] ?? self::blank();
		if ( $record['post_id'] > 0 ) {
			return $record;
		}
		if ( ! $wall['active'] || ! in_array( self::project_of( $variant_id ), $wall['project_ids'], true ) ) {
			return null;
		}
		$password = self::password( $wall_id );
		if ( '' === $password ) {
			return self::fail( $variant_id, $wall_id, $record, new WP_Error( 'flaghoist_outbound_no_password', __( 'No application password is saved for this timeline.', 'flaghoist-outbound' ) ) );
		}
		$account = Log::account( Log::account_of( $variant_id ) );
		if ( ! $account || '' === trim( (string) $account['handle'] ) ) {
			return self::fail( $variant_id, $wall_id, $record, new WP_Error( 'flaghoist_outbound_no_handle', __( 'The account has no handle: the other timeline finds its account by network and handle.', 'flaghoist-outbound' ) ) );
		}

		$link_image = (int) get_post_meta( $variant_id, Log::meta_key( 'link_image_id' ), true );
		$pictures   = Log::media_ids( $variant_id );
		if ( $link_image > 0 && 'attachment' === get_post_type( $link_image ) ) {
			$pictures[] = $link_image;
		}
		foreach ( array_unique( $pictures ) as $local ) {
			if ( isset( $record['media'][ $local ] ) ) {
				continue;
			}
			$remote = self::upload( $wall, $password, (int) $local );
			if ( is_wp_error( $remote ) ) {
				return self::fail( $variant_id, $wall_id, $record, $remote );
			}
			$record['media'][ $local ] = $remote;
			self::save_record( $variant_id, $wall_id, $record );
		}

		$item = self::item( $variant_id, $account, $record['media'] );
		if ( is_wp_error( $item ) ) {
			return self::fail( $variant_id, $wall_id, $record, $item );
		}
		$answer = self::request( $wall, $password, 'POST', 'flaghoist-log/v1/incoming', (string) wp_json_encode( $item ), array( 'Content-Type' => 'application/json' ) );
		if ( is_wp_error( $answer ) ) {
			$data = $answer->get_error_data();
			if ( is_array( $data ) && 'flaghoist_log_invalid_media' === ( $data['remote_code'] ?? '' ) ) {
				// A picture was deleted there: upload them again on the next try.
				$record['media'] = array();
			}
			return self::fail( $variant_id, $wall_id, $record, $answer );
		}
		$record['post_id'] = (int) ( $answer['body']['id'] ?? 0 );
		$record['url']     = esc_url_raw( (string) ( $answer['body']['url'] ?? '' ) );
		$record['error']   = '';
		$record['at']      = gmdate( 'Y-m-d H:i:s' );
		++$record['tries'];
		if ( $record['post_id'] <= 0 ) {
			return self::fail( $variant_id, $wall_id, $record, new WP_Error( 'flaghoist_outbound_wall_answer', __( 'The other timeline answered without an entry id.', 'flaghoist-outbound' ) ) );
		}
		self::save_record( $variant_id, $wall_id, $record );
		wp_clear_scheduled_hook( self::PUSH_HOOK, array( $variant_id, $wall_id ) );
		Log::log(
			'Sent to another timeline.',
			array(
				'variant' => $variant_id,
				'wall'    => $wall_id,
				'entry'   => $record['post_id'],
			)
		);
		return $record;
	}

	/**
	 * The lock's option name for a variant and a timeline.
	 *
	 * @param int $variant_id Variant id.
	 * @param int $wall_id    Wall id.
	 * @return string
	 */
	public static function lock_name( int $variant_id, int $wall_id ): string {
		return self::LOCK_PREFIX . $variant_id . '_' . $wall_id;
	}

	/**
	 * Takes a lock: one row in the options table, inserted with INSERT IGNORE, so of two runs at once only one gets it
	 * (add_option() updates a row that is already there, so it cannot tell). A lock older than LOCK_TIMEOUT is stale and
	 * taken over. As core's WP_Upgrader::create_lock(), which only the admin loads.
	 *
	 * @param string $name Option name.
	 * @return bool Whether this run holds it.
	 */
	private static function lock( string $name ): bool {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- an atomic lock: the database must decide, never a cache.
		$taken = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", $name, (string) time() ) );
		if ( 1 === $taken ) {
			return true;
		}
		$since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( $since > time() - self::LOCK_TIMEOUT ) {
			return false;
		}
		// Stale: take it over only if no other run took it over first.
		$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) time(), $name, (string) $since ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		return 1 === $taken;
	}

	/**
	 * Records a failure, and schedules the next try when it may help.
	 *
	 * @param int                  $variant_id Variant id.
	 * @param int                  $wall_id    Wall id.
	 * @param array<string, mixed> $record Record.
	 * @param WP_Error             $error      What went wrong (data `retry`: worth trying again).
	 * @return Push
	 *
	 * @phpstan-param Push $record
	 */
	private static function fail( int $variant_id, int $wall_id, array $record, WP_Error $error ): array {
		$record['post_id'] = 0;
		$record['error']   = mb_substr( sanitize_text_field( $error->get_error_message() ), 0, 500 );
		$record['at']      = gmdate( 'Y-m-d H:i:s' );
		++$record['tries'];
		self::save_record( $variant_id, $wall_id, $record );
		$data = $error->get_error_data();
		if ( is_array( $data ) && ! empty( $data['retry'] ) && $record['tries'] < self::MAX_TRIES ) {
			self::schedule( $variant_id, $wall_id, time() + self::delay( $record['tries'] ) );
		} else {
			// Given up, or a refusal: only the Retry button tries again.
			wp_clear_scheduled_hook( self::PUSH_HOOK, array( $variant_id, $wall_id ) );
		}
		Log::log(
			'Sending to another timeline failed.',
			array(
				'variant' => $variant_id,
				'wall'    => $wall_id,
				'code'    => $error->get_error_code(),
				'tries'   => $record['tries'],
			)
		);
		return $record;
	}

	/**
	 * Seconds before the next try: 5, 10, 20, 40 minutes, never more than an hour.
	 *
	 * @param int $tries Tries so far.
	 * @return int
	 */
	public static function delay( int $tries ): int {
		return (int) min( HOUR_IN_SECONDS, 5 * MINUTE_IN_SECONDS * ( 2 ** max( 0, $tries - 1 ) ) );
	}

	/**
	 * Pushes again what failed for a timeline (or one variant of it): tries start over.
	 *
	 * @param int $wall_id    Wall id.
	 * @param int $variant_id One variant, 0 for every failed one.
	 * @return int How many were scheduled.
	 */
	public static function retry( int $wall_id, int $variant_id = 0 ): int {
		if ( ! self::get( $wall_id ) ) {
			return 0;
		}
		$ids   = $variant_id > 0 ? array( $variant_id ) : self::failing_variants( 500 );
		$count = 0;
		foreach ( $ids as $id ) {
			$records = self::records( $id );
			if ( ! isset( $records[ $wall_id ] ) || $records[ $wall_id ]['post_id'] > 0 || 'publish' !== get_post_status( $id ) ) {
				continue;
			}
			$record          = $records[ $wall_id ];
			$record['error'] = '';
			$record['tries'] = 0;
			self::save_record( $id, $wall_id, $record );
			self::schedule( $id, $wall_id, time() );
			++$count;
		}
		return $count;
	}

	/**
	 * Plans a push for every record still waiting (no entry there, no error) that has no event: after the plugin was
	 * deactivated (which drops every event), or when a timeline comes back from a pause or gets a project. Failed
	 * records keep waiting for Retry. For Plugin::activate().
	 *
	 * @param int $wall_id One timeline, 0 for every timeline.
	 * @return int How many were planned.
	 */
	public static function reschedule_pending( int $wall_id = 0 ): int {
		$count = 0;
		foreach ( self::failing_variants( 500 ) as $variant_id ) {
			foreach ( self::records( $variant_id ) as $id => $record ) {
				if ( ( $wall_id > 0 && $id !== $wall_id ) || $record['post_id'] > 0 || '' !== $record['error'] || ! self::get( $id ) ) {
					continue;
				}
				if ( false === wp_next_scheduled( self::PUSH_HOOK, array( $variant_id, $id ) ) ) {
					wp_schedule_single_event( time(), self::PUSH_HOOK, array( $variant_id, $id ) );
					++$count;
				}
			}
		}
		return $count;
	}

	/**
	 * Variants with a record not yet on its timeline (waiting or failed), newest first.
	 *
	 * @param int $limit How many at most.
	 * @return list<int>
	 */
	private static function failing_variants( int $limit ): array {
		return array_values(
			array_map(
				'intval',
				get_posts(
					array(
						'post_type'      => Log::post_type(),
						'post_status'    => 'publish',
						'posts_per_page' => $limit,
						'fields'         => 'ids',
						'no_found_rows'  => true,
						'orderby'        => 'date',
						'order'          => 'DESC',
						'meta_key'       => self::META_FAILING, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a handful of failed pushes.
					)
				)
			)
		);
	}

	/**
	 * Recent failures, for the screen.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function failures(): array {
		$labels = array_column( self::all(), 'label', 'id' );
		$rows   = array();
		$ids    = self::failing_variants( 100 );
		// Posts, meta (the records) and terms (the account) in three queries, not three per row.
		_prime_post_caches( $ids );
		foreach ( $ids as $variant_id ) {
			foreach ( self::records( $variant_id ) as $wall_id => $record ) {
				if ( '' === $record['error'] || $record['post_id'] > 0 || ! isset( $labels[ $wall_id ] ) ) {
					continue;
				}
				$account = Log::account( Log::account_of( $variant_id ) );
				$rows[]  = array(
					'id'         => $variant_id . '-' . $wall_id,
					'variant_id' => $variant_id,
					'wall_id'    => $wall_id,
					'wall'       => $labels[ $wall_id ],
					'title'      => html_entity_decode( get_the_title( $variant_id ), ENT_QUOTES, 'UTF-8' ),
					'account'    => $account ? Log::account_name( $account ) : '',
					'error'      => $record['error'],
					'at'         => $record['at'],
					'tries'      => $record['tries'],
					'next_try'   => self::next_try( $variant_id, $wall_id ),
				);
			}
		}
		return $rows;
	}

	/**
	 * When the next try is planned (UTC), or ''.
	 *
	 * @param int $variant_id Variant id.
	 * @param int $wall_id    Wall id.
	 * @return string
	 */
	private static function next_try( int $variant_id, int $wall_id ): string {
		$next = wp_next_scheduled( self::PUSH_HOOK, array( $variant_id, $wall_id ) );
		return false !== $next ? gmdate( 'Y-m-d H:i:s', $next ) : '';
	}

	/**
	 * The project a variant belongs to (its account's).
	 *
	 * @param int $variant_id Variant id.
	 * @return int
	 */
	private static function project_of( int $variant_id ): int {
		$account = Log::account( Log::account_of( $variant_id ) );
		return $account ? (int) $account['workspace_id'] : 0;
	}

	/**
	 * The cross-post group on other timelines: this site's whole home address (hashed) and the broadcast, so groups of
	 * different senders never meet, sites of one subdirectory network included (they share a host, not post ids).
	 *
	 * @param int $broadcast_id Broadcast id.
	 * @return string
	 */
	public static function group( int $broadcast_id ): string {
		return 'outbound-' . md5( home_url( '/' ) ) . '-' . $broadcast_id;
	}

	/**
	 * The item for Log's incoming route.
	 *
	 * @param int                  $variant_id Variant id.
	 * @param array<string, mixed> $account    Its account.
	 * @param array<int, int>      $media      This site's attachment id → the timeline's.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function item( int $variant_id, array $account, array $media ) {
		$meta      = static fn( string $field ): string => (string) get_post_meta( $variant_id, Log::meta_key( $field ), true );
		$remote_id = $meta( 'remote_id' );
		if ( '' === $remote_id ) {
			$remote_id = $meta( 'remote_url' );
		}
		if ( '' === $remote_id ) {
			return new WP_Error( 'flaghoist_outbound_no_remote_id', __( 'This post has no platform id or address, so another timeline could not tell it from a copy.', 'flaghoist-outbound' ) );
		}
		$sent = $meta( 'sent_at' );
		if ( '' === $sent ) {
			$sent = (string) get_post_field( 'post_date_gmt', $variant_id );
		}
		$item = array(
			'network_key'     => (string) $account['network_key'],
			'handle'          => ltrim( (string) $account['handle'], '@' ),
			'content_html'    => (string) get_post_field( 'post_content', $variant_id ),
			'published_gmt'   => str_replace( ' ', 'T', $sent ) . 'Z',
			'remote_post_id'  => $remote_id,
			'remote_post_url' => $meta( 'remote_url' ),
			'group'           => self::group( Variants::broadcast_of( $variant_id ) ),
			'status'          => 'publish',
			'media_ids'       => array(),
		);
		foreach ( Log::media_ids( $variant_id ) as $local ) {
			if ( isset( $media[ $local ] ) ) {
				$item['media_ids'][] = $media[ $local ];
			}
		}
		$link = $meta( 'link_url' );
		if ( '' !== $link ) {
			$image        = (int) $meta( 'link_image_id' );
			$item['link'] = array(
				'url'         => $link,
				'title'       => $meta( 'link_title' ),
				'description' => $meta( 'link_description' ),
				'image_id'    => $media[ $image ] ?? 0,
			);
		}
		$title = (string) get_post_meta( $variant_id, Variants::META_TITLE, true );
		$video = $meta( 'video_url' );
		if ( '' !== $video ) {
			$item['video'] = array(
				'url'           => $video,
				'thumbnail_url' => $meta( 'video_thumbnail' ),
				'title'         => $title,
			);
		}
		if ( '' !== $title ) {
			$item['title'] = $title;
		}
		$languages = wp_get_object_terms( $variant_id, Log::taxonomy( 'language' ), array( 'fields' => 'slugs' ) );
		if ( is_array( $languages ) && $languages ) {
			$item['language'] = (string) $languages[0];
		}
		return $item;
	}

	/**
	 * Uploads a picture to a timeline's Media Library, with its alt text (a query argument: the body is the file).
	 *
	 * @param array<string, mixed> $wall Wall.
	 * @param string               $password      Application password.
	 * @param int                  $attachment_id This site's attachment.
	 * @return int|WP_Error The timeline's attachment id.
	 *
	 * @phpstan-param Wall $wall
	 */
	private static function upload( array $wall, string $password, int $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		if ( ! is_string( $file ) || ! is_readable( $file ) ) {
			return new WP_Error(
				'flaghoist_outbound_no_file',
				sprintf(
					/* translators: %d: attachment id. */
					__( 'The file of picture %d is missing on this site.', 'flaghoist-outbound' ),
					$attachment_id
				)
			);
		}
		$body = Files::read( $file );
		if ( null === $body ) {
			return new WP_Error(
				'flaghoist_outbound_no_file',
				sprintf(
					/* translators: %d: attachment id. */
					__( 'The file of picture %d could not be read.', 'flaghoist-outbound' ),
					$attachment_id
				)
			);
		}
		$route = 'wp/v2/media';
		$alt   = mb_substr( trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) ), 0, 1000 );
		if ( '' !== $alt ) {
			// Without it, the timeline gives the picture its default alt text.
			$route = add_query_arg( 'alt_text', rawurlencode( $alt ), $route );
		}
		$answer = self::request(
			$wall,
			$password,
			'POST',
			$route,
			$body,
			array(
				'Content-Type'        => (string) get_post_mime_type( $attachment_id ),
				'Content-Disposition' => 'attachment; filename="' . sanitize_file_name( wp_basename( $file ) ) . '"',
			),
			self::UPLOAD_TIMEOUT
		);
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$remote = (int) ( $answer['body']['id'] ?? 0 );
		if ( $remote <= 0 ) {
			return new WP_Error( 'flaghoist_outbound_wall_answer', __( 'The other timeline did not say which picture it made.', 'flaghoist-outbound' ), array( 'retry' => true ) );
		}
		return $remote;
	}

	/**
	 * Checks a timeline: the password works, and which of this site's accounts (in the timeline's projects) have a
	 * match there.
	 *
	 * @param int $wall_id Wall id.
	 * @return array{version: string, matched: list<array<string, mixed>>, missing: list<array<string, mixed>>}|WP_Error
	 */
	public static function test( int $wall_id ) {
		$wall = self::get( $wall_id );
		if ( ! $wall ) {
			return new WP_Error( 'flaghoist_outbound_no_wall', __( 'That timeline no longer exists.', 'flaghoist-outbound' ), array( 'status' => 404 ) );
		}
		$password = self::password( $wall_id );
		if ( '' === $password ) {
			return new WP_Error( 'flaghoist_outbound_no_password', __( 'No application password is saved for this timeline.', 'flaghoist-outbound' ), array( 'status' => 400 ) );
		}
		$answer = self::request( $wall, $password, 'GET', 'flaghoist-log/v1/incoming' );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		if ( 1 !== (int) ( $answer['body']['api'] ?? 0 ) || ! is_array( $answer['body']['accounts'] ?? null ) ) {
			return new WP_Error( 'flaghoist_outbound_wall_version', __( 'The other site’s Flaghoist Log does not speak the same language as this one: update both.', 'flaghoist-outbound' ) );
		}
		$there = array();
		foreach ( $answer['body']['accounts'] as $remote ) {
			if ( is_array( $remote ) && isset( $remote['network_key'], $remote['handle'] ) ) {
				$there[ self::match_key( (string) $remote['network_key'], (string) $remote['handle'] ) ] = true;
			}
		}
		$result = array(
			'version' => sanitize_text_field( (string) ( $answer['body']['version'] ?? '' ) ),
			'matched' => array(),
			'missing' => array(),
		);
		foreach ( $wall['project_ids'] as $project_id ) {
			foreach ( Log::accounts(
				array(
					'workspace_id'    => $project_id,
					'include_retired' => false,
				)
			) as $account ) {
				$row = array(
					'id'          => (int) $account['id'],
					'label'       => (string) $account['label'],
					'name'        => Log::account_name( $account ),
					'network_key' => (string) $account['network_key'],
				);
				$key = self::match_key( (string) $account['network_key'], (string) $account['handle'] );
				$result[ '' !== $key && isset( $there[ $key ] ) ? 'matched' : 'missing' ][] = $row;
			}
		}
		return $result;
	}

	/**
	 * How Log's incoming route compares accounts: network key, and handle without @ in any case.
	 *
	 * @param string $network_key Network key.
	 * @param string $handle      Handle.
	 * @return string '' without a handle.
	 */
	private static function match_key( string $network_key, string $handle ): string {
		$handle = mb_strtolower( ltrim( trim( $handle ), '@' ), 'UTF-8' );
		return '' !== $handle ? $network_key . '|' . $handle : '';
	}

	/**
	 * A request to a timeline's REST API, signed in with the application password. https only, no redirects followed.
	 *
	 * @param array<string, mixed>  $wall     Wall.
	 * @param string                $password Application password.
	 * @param string                $method   GET or POST.
	 * @param string                $route    REST route, without /wp-json/.
	 * @param string|null           $body     Body.
	 * @param array<string, string> $headers  More headers.
	 * @param int                   $timeout  Seconds.
	 * @return array{code: int, body: array<string, mixed>}|WP_Error Errors carry `retry` (worth trying again),
	 *                                                               `remote_code` (the timeline's error code).
	 *
	 * @phpstan-param Wall $wall
	 */
	private static function request( array $wall, string $password, string $method, string $route, ?string $body = null, array $headers = array(), int $timeout = self::TIMEOUT ) {
		$url  = $wall['url'] . '/wp-json/' . ltrim( $route, '/' );
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return new WP_Error( 'flaghoist_outbound_not_https', __( 'The timeline’s address must start with https://: the application password is only ever sent over https.', 'flaghoist-outbound' ) );
		}
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'user-agent'  => Plugin::user_agent(),
			'headers'     => array_merge(
				array(
					'Accept'        => 'application/json',
					'Authorization' => 'Basic ' . base64_encode( $wall['username'] . ':' . $password ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication (application passwords).
				),
				$headers
			),
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		$response = wp_safe_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'flaghoist_outbound_wall_unreachable',
				sprintf(
					/* translators: 1: host name, 2: error message. */
					__( '%1$s could not be reached: %2$s', 'flaghoist-outbound' ),
					$host,
					$response->get_error_message()
				),
				array( 'retry' => true )
			);
		}
		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : array();
		if ( $code >= 200 && $code < 300 ) {
			return array(
				'code' => $code,
				'body' => $decoded,
			);
		}
		$remote_code = is_string( $decoded['code'] ?? null ) ? sanitize_key( $decoded['code'] ) : '';
		$said        = is_string( $decoded['message'] ?? null ) ? mb_substr( wp_strip_all_tags( $decoded['message'] ), 0, 300 ) : '';
		if ( $code >= 300 && $code < 400 ) {
			$location = wp_remote_retrieve_header( $response, 'location' );
			$message  = sprintf(
				/* translators: 1: host name, 2: the address it redirects to. */
				__( '%1$s redirects to %2$s: change the timeline’s address to the site’s own address (https, with or without www).', 'flaghoist-outbound' ),
				$host,
				is_string( $location ) && '' !== $location ? esc_url_raw( $location ) : __( 'another address', 'flaghoist-outbound' )
			);
		} elseif ( 401 === $code ) {
			$message = sprintf(
				/* translators: %s: host name. */
				__( '%s refused the user name or application password.', 'flaghoist-outbound' ),
				$host
			);
		} elseif ( 403 === $code ) {
			$message = sprintf(
				/* translators: %s: host name. */
				__( 'On %s, this user may not add log posts: use a user with the Author role there.', 'flaghoist-outbound' ),
				$host
			);
		} elseif ( 'rest_no_route' === $remote_code ) {
			$message = sprintf(
				/* translators: %s: host name. */
				__( '%s has no Flaghoist Log 0.2.0 or later at this address.', 'flaghoist-outbound' ),
				$host
			);
		} else {
			$message = sprintf(
				/* translators: 1: host name, 2: HTTP status code, 3: the site's own message. */
				__( '%1$s answered %2$d: %3$s', 'flaghoist-outbound' ),
				$host,
				$code,
				'' !== $said ? $said : __( 'no explanation.', 'flaghoist-outbound' )
			);
		}
		return new WP_Error(
			'flaghoist_outbound_wall_refused',
			$message,
			array(
				'retry'       => in_array( $code, self::RETRY_STATUSES, true ),
				'remote_code' => $remote_code,
			)
		);
	}
}
