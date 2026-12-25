<?php
/**
 * Contacts: the private directory behind @mentions. A contact is a private post (its title is the name), with
 * alternative names in meta and any number of handles in the handles table (Schema). Never public: no front end, no
 * core REST route, no search; only this plugin's own routes, for people who may use Outbound.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

use WP_Error;
use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The contact post type and its handles.
 *
 * @phpstan-type Handle array{id: int, contact_id: int, network_id: int, handle: string, profile_url: string}
 */
final class Contacts {

	/** Post type. */
	public const TYPE = 'flaghoist_ob_contact';

	/** Meta: alternative names, comma separated. */
	public const META_ALIASES = '_flaghoist_outbound_aliases';

	/** Meta: GMT time the contact was created from an @handle typed in a text. */
	public const META_FROM_TEXT = '_flaghoist_outbound_added_from_text';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ), 10, 2 );
		add_filter( 'flaghoist_log_network_other_uses', array( __CLASS__, 'count_network_uses' ), 10, 2 );
	}

	/**
	 * Registers the post type: private, managed only through Outbound's screens.
	 *
	 * @return void
	 */
	public static function register(): void {
		register_post_type(
			self::TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Contacts', 'flaghoist-outbound' ),
					'singular_name' => __( 'Contact', 'flaghoist-outbound' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'show_in_nav_menus'   => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'can_export'          => false,
				'supports'            => array( 'title' ),
				'capabilities'        => Access::post_type_capabilities(),
				'map_meta_cap'        => false,
			)
		);
		register_post_meta(
			self::TYPE,
			self::META_ALIASES,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => array( __CLASS__, 'clean_aliases' ),
				'auth_callback'     => array( Access::class, 'can_use' ),
			)
		);
	}

	/**
	 * Creates a contact.
	 *
	 * @param string   $name    Name.
	 * @param string[] $aliases Alternative names.
	 * @return int|WP_Error Contact id.
	 */
	public static function create( string $name, array $aliases = array() ) {
		$name = Broadcasts::clean_line( $name );
		if ( '' === $name ) {
			return new WP_Error( 'flaghoist_outbound_contact_name', __( 'A contact needs a name.', 'flaghoist-outbound' ) );
		}
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'   => self::TYPE,
					'post_status' => 'publish',
					'post_title'  => Broadcasts::escape( $name ),
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		if ( $aliases ) {
			self::set_aliases( $id, $aliases );
		}
		return $id;
	}

	/**
	 * Renames a contact.
	 *
	 * @param int    $id   Contact id.
	 * @param string $name New name.
	 * @return true|WP_Error
	 */
	public static function rename( int $id, string $name ) {
		$name = Broadcasts::clean_line( $name );
		if ( '' === $name ) {
			return new WP_Error( 'flaghoist_outbound_contact_name', __( 'A contact needs a name.', 'flaghoist-outbound' ) );
		}
		$saved = wp_update_post(
			wp_slash(
				array(
					'ID'         => $id,
					'post_title' => Broadcasts::escape( $name ),
				)
			),
			true
		);
		return is_wp_error( $saved ) ? $saved : true;
	}

	/**
	 * Whether an id is a contact.
	 *
	 * @param int $id Post id.
	 * @return bool
	 * @phpstan-assert-if-true positive-int $id
	 */
	public static function exists( int $id ): bool {
		return $id > 0 && self::TYPE === get_post_type( $id );
	}

	/**
	 * A contact's name.
	 *
	 * @param int $id Contact id.
	 * @return string '' when gone.
	 */
	public static function name( int $id ): string {
		return self::exists( $id ) ? self::stored_name( (string) get_post_field( 'post_title', $id, 'raw' ) ) : '';
	}

	/**
	 * A name as typed from its stored title. The title keeps `&`, `<` and `>` escaped (Broadcasts::escape()), so KSES
	 * leaves it alone; not get_the_title(), whose display filters would turn an apostrophe into an entity.
	 *
	 * @param string $title Stored title.
	 * @return string
	 */
	public static function stored_name( string $title ): string {
		return trim( Sender::plain( $title ) );
	}

	/**
	 * A contact's alternative names.
	 *
	 * @param int $id Contact id.
	 * @return string[]
	 */
	public static function aliases( int $id ): array {
		return self::split_aliases( (string) get_post_meta( $id, self::META_ALIASES, true ) );
	}

	/**
	 * Saves a contact's alternative names (duplicates and the name itself dropped).
	 *
	 * @param int      $id      Contact id.
	 * @param string[] $aliases Names.
	 * @return void
	 */
	public static function set_aliases( int $id, array $aliases ): void {
		if ( $id < 1 ) {
			return;
		}
		$value = self::clean_aliases( implode( ',', array_map( 'strval', $aliases ) ) );
		$name  = mb_strtolower( self::name( $id ) );
		$kept  = array_filter( self::split_aliases( $value ), static fn( string $alias ): bool => mb_strtolower( $alias ) !== $name );
		if ( $kept ) {
			update_post_meta( $id, self::META_ALIASES, implode( ', ', $kept ) );
		} else {
			delete_post_meta( $id, self::META_ALIASES );
		}
	}

	/**
	 * Cleans a comma-separated list of names: trimmed, deduplicated (any case), joined with ", ".
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function clean_aliases( $value ): string {
		$seen = array();
		$out  = array();
		foreach ( self::split_aliases( sanitize_text_field( is_string( $value ) ? $value : '' ) ) as $alias ) {
			$key = mb_strtolower( $alias );
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$out[]        = $alias;
			}
		}
		return implode( ', ', $out );
	}

	/**
	 * Name normalized for matching (case, accents, spaces).
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function normalize_name( string $name ): string {
		$name = (string) preg_replace( '/\s+/u', ' ', mb_strtolower( remove_accents( $name ), 'UTF-8' ) );
		return trim( $name );
	}

	/**
	 * Splits a comma-separated list (trimmed, without empty parts).
	 *
	 * @param string $value List.
	 * @return string[]
	 */
	public static function split_aliases( string $value ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), static fn( string $part ): bool => '' !== $part ) );
	}

	// Handles.

	/**
	 * A handle row as typed values.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return Handle
	 */
	public static function handle_row( array $row ): array {
		return array(
			'id'          => (int) $row['id'],
			'contact_id'  => (int) $row['contact_id'],
			'network_id'  => (int) $row['network_id'],
			'handle'      => (string) $row['handle'],
			'profile_url' => (string) $row['profile_url'],
		);
	}

	/**
	 * Every handle of a contact (networks by label, then oldest first).
	 *
	 * @param int $contact_id Contact id.
	 * @return array<int, Handle>
	 */
	public static function handles( int $contact_id ): array {
		global $wpdb;
		$table = Schema::handles_table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE contact_id = %d ORDER BY id ASC", $contact_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; values prepared.
		$out   = array_map( array( __CLASS__, 'handle_row' ), is_array( $rows ) ? $rows : array() );
		$label = static function ( int $network_id ): string {
			$network = Log::network( $network_id );
			return $network ? (string) $network['label'] : '';
		};
		usort( $out, static fn( array $a, array $b ): int => array( $label( $a['network_id'] ), $a['id'] ) <=> array( $label( $b['network_id'] ), $b['id'] ) );
		return $out;
	}

	/**
	 * A contact's handles on one network, oldest first.
	 *
	 * @param int $contact_id Contact id.
	 * @param int $network_id Network id.
	 * @return array<int, Handle>
	 */
	public static function handles_on( int $contact_id, int $network_id ): array {
		global $wpdb;
		$table = Schema::handles_table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE contact_id = %d AND network_id = %d ORDER BY id ASC", $contact_id, $network_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; values prepared.
		return array_map( array( __CLASS__, 'handle_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * One handle row.
	 *
	 * @param int $handle_id Handle id.
	 * @return Handle|null
	 */
	public static function handle( int $handle_id ): ?array {
		global $wpdb;
		$table = Schema::handles_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $handle_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; value prepared.
		return is_array( $row ) ? self::handle_row( $row ) : null;
	}

	/**
	 * Saves a contact's list of handles (the contact screen): rows with an `id` of this contact are changed in place
	 * (so texts' choices of that handle stay), rows without one are added, the contact's other handles are removed (and
	 * texts' choices of them dropped). Rows without a network or a handle, and repeats, are left out.
	 *
	 * @param int                              $contact_id Contact id.
	 * @param array<int, array<string, mixed>> $rows       Each: id (optional), network_id, handle, profile_url.
	 * @return void
	 */
	public static function save_handles( int $contact_id, array $rows ): void {
		global $wpdb;
		$table   = Schema::handles_table();
		$current = array();
		foreach ( self::handles( $contact_id ) as $row ) {
			$current[ $row['id'] ] = $row;
		}
		$seen  = array();
		$kept  = array();
		$added = array();
		foreach ( $rows as $row ) {
			$network_id = (int) ( $row['network_id'] ?? 0 );
			$handle     = self::clean_handle( (string) ( $row['handle'] ?? '' ) );
			$key        = $network_id . '|' . mb_strtolower( $handle );
			if ( '' === $handle || ! Log::network( $network_id ) || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$url          = Log::clean_url( (string) ( $row['profile_url'] ?? '' ) );
			$handle_id    = (int) ( $row['id'] ?? 0 );
			if ( isset( $current[ $handle_id ] ) && ! isset( $kept[ $handle_id ] ) ) {
				$kept[ $handle_id ] = true;
				$old                = $current[ $handle_id ];
				if ( $old['network_id'] !== $network_id || $old['handle'] !== $handle || $old['profile_url'] !== $url ) {
					$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; parameterised.
						$table,
						array(
							'network_id'  => $network_id,
							'handle'      => $handle,
							'profile_url' => $url,
						),
						array( 'id' => $handle_id ),
						array( '%d', '%s', '%s' ),
						array( '%d' )
					);
				}
				continue;
			}
			$added[] = array( $network_id, $handle, $url );
		}
		$removed = array_values( array_diff( array_keys( $current ), array_keys( $kept ) ) );
		foreach ( $removed as $handle_id ) {
			$wpdb->delete( $table, array( 'id' => $handle_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; parameterised.
		}
		if ( $removed ) {
			Mentions::drop_choices( $contact_id, $removed );
		}
		foreach ( $added as $new ) {
			self::add_handle( $contact_id, $new[0], $new[1], $new[2] );
		}
	}

	/**
	 * A handle cleaned: no leading @, no spaces around.
	 *
	 * @param string $handle Handle.
	 * @return string
	 */
	public static function clean_handle( string $handle ): string {
		return ltrim( trim( sanitize_text_field( $handle ) ), '@' );
	}

	/**
	 * Adds a handle to a contact unless it already has it (same network, any case).
	 *
	 * @param int    $contact_id  Contact id.
	 * @param int    $network_id  Network id.
	 * @param string $handle      Handle.
	 * @param string $profile_url Profile address given by hand, or ''.
	 * @return int The new row's id, 0 when nothing was added.
	 */
	public static function add_handle( int $contact_id, int $network_id, string $handle, string $profile_url = '' ): int {
		global $wpdb;
		$handle = self::clean_handle( $handle );
		if ( '' === $handle || ! Log::network( $network_id ) || ! self::exists( $contact_id ) ) {
			return 0;
		}
		foreach ( self::handles_on( $contact_id, $network_id ) as $row ) {
			if ( mb_strtolower( $row['handle'] ) === mb_strtolower( $handle ) ) {
				return 0;
			}
		}
		$added = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; parameterised.
			Schema::handles_table(),
			array(
				'contact_id'  => $contact_id,
				'network_id'  => $network_id,
				'handle'      => $handle,
				'profile_url' => Log::clean_url( $profile_url ),
			),
			array( '%d', '%d', '%s', '%s' )
		);
		return $added ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * The contact holding a handle on a network (any case), or 0.
	 *
	 * @param int    $network_id Network id.
	 * @param string $handle     Handle.
	 * @return int
	 */
	public static function find_by_handle( int $network_id, string $handle ): int {
		global $wpdb;
		$table = Schema::handles_table();
		// Equality on the column (a case-insensitive collation), so the index serves it.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT h.contact_id FROM {$table} h INNER JOIN {$wpdb->posts} p ON p.ID = h.contact_id WHERE h.network_id = %d AND h.handle = %s ORDER BY h.id ASC LIMIT 1", $network_id, self::clean_handle( $handle ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; values prepared.
	}

	/**
	 * A handle's public profile address (the one given by hand, else built from the network), or ''.
	 *
	 * @param array<string, mixed> $row Handle row.
	 * @phpstan-param Handle $row
	 * @return string
	 */
	public static function profile_url( array $row ): string {
		$network = Log::network( $row['network_id'] );
		if ( ! $network ) {
			return '';
		}
		$url   = Log::profile_url( $network, $row['handle'], $row['profile_url'] );
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && ! empty( $parts['host'] ) && in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) ? $url : '';
	}

	// Search.

	/**
	 * Contact ids matching a search in the name, an alternative name or a handle (any case, anywhere).
	 *
	 * @param string $search Search text (a leading @ is ignored).
	 * @return int[]
	 */
	public static function search_ids( string $search ): array {
		global $wpdb;
		$search = ltrim( trim( $search ), '@' );
		if ( '' === $search ) {
			return array();
		}
		$like  = '%' . $wpdb->esc_like( $search ) . '%';
		$title = '%' . $wpdb->esc_like( Broadcasts::escape( $search ) ) . '%'; // Titles are stored escaped.
		$table = Schema::handles_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core tables and the plugin's own; values prepared.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status = 'publish' AND ( p.post_title LIKE %s OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value LIKE %s ) OR EXISTS ( SELECT 1 FROM {$table} h WHERE h.contact_id = p.ID AND h.handle LIKE %s ) )", self::TYPE, $title, self::META_ALIASES, $like, $like ) );
		return array_map( 'intval', $ids );
	}

	/**
	 * Search for the composer's @ list: sorted by name, each with a couple of handles so two people of the same name
	 * can be told apart.
	 *
	 * @param string $search Search text.
	 * @param int    $limit  Most results.
	 * @return array<int, array{id: int, name: string, handles: array<int, array{network: string, handle: string}>}>
	 */
	public static function search( string $search, int $limit = 10 ): array {
		$ids = self::search_ids( $search );
		if ( ! $ids ) {
			return array();
		}
		$query = new WP_Query(
			array(
				'post_type'      => self::TYPE,
				'post_status'    => 'publish',
				'post__in'       => $ids,
				'posts_per_page' => $limit,
				'no_found_rows'  => true,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		$out   = array();
		foreach ( is_array( $query->posts ) ? $query->posts : array() as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$handles = array();
			foreach ( array_slice( self::handles( $post->ID ), 0, 2 ) as $row ) {
				$network   = Log::network( $row['network_id'] );
				$handles[] = array(
					'network' => $network ? (string) $network['label'] : '',
					'handle'  => $row['handle'],
				);
			}
			$out[] = array(
				'id'      => $post->ID,
				'name'    => self::stored_name( $post->post_title ),
				'handles' => $handles,
			);
		}
		return $out;
	}

	// Merge and split.

	/**
	 * Merges contacts into one: the others' handles move to it (an identical one on the same network is kept once),
	 * their names become alternative names, every mention of them now points at it, then they are deleted.
	 *
	 * @param int   $keep_id    The contact that stays.
	 * @param int[] $absorb_ids The contacts merged into it.
	 * @return array{handles: int, duplicates: int, aliases: int, mentions: int}|WP_Error
	 */
	public static function merge( int $keep_id, array $absorb_ids ) {
		global $wpdb;
		$absorb_ids = array_values( array_diff( array_unique( array_map( 'intval', $absorb_ids ) ), array( $keep_id, 0 ) ) );
		if ( ! self::exists( $keep_id ) || ! $absorb_ids ) {
			return new WP_Error( 'flaghoist_outbound_merge', __( 'Choose at least two contacts to merge.', 'flaghoist-outbound' ) );
		}
		foreach ( $absorb_ids as $id ) {
			if ( ! self::exists( $id ) ) {
				return new WP_Error( 'flaghoist_outbound_merge', __( 'One of the contacts to merge no longer exists.', 'flaghoist-outbound' ) );
			}
		}
		$table   = Schema::handles_table();
		$result  = array(
			'handles'    => 0,
			'duplicates' => 0,
			'aliases'    => 0,
			'mentions'   => 0,
		);
		$aliases = self::aliases( $keep_id );
		$seen    = array( mb_strtolower( self::name( $keep_id ) ) => true );
		foreach ( $aliases as $alias ) {
			$seen[ mb_strtolower( $alias ) ] = true;
		}
		// Network and handle => the row the kept contact has for it.
		$known = array();
		foreach ( self::handles( $keep_id ) as $row ) {
			$known[ $row['network_id'] . '|' . mb_strtolower( $row['handle'] ) ] = $row['id'];
		}
		foreach ( $absorb_ids as $id ) {
			// A duplicate row that goes => the kept row: texts that chose it keep the same handle.
			$replaced = array();
			foreach ( self::handles( $id ) as $row ) {
				$key = $row['network_id'] . '|' . mb_strtolower( $row['handle'] );
				if ( isset( $known[ $key ] ) ) {
					$wpdb->delete( $table, array( 'id' => $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; parameterised.
					$replaced[ $row['id'] ] = $known[ $key ];
					++$result['duplicates'];
					continue;
				}
				$wpdb->update( $table, array( 'contact_id' => $keep_id ), array( 'id' => $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; parameterised.
				$known[ $key ] = $row['id'];
				++$result['handles'];
			}
			foreach ( array_merge( array( self::name( $id ) ), self::aliases( $id ) ) as $other ) {
				if ( '' !== $other && ! isset( $seen[ mb_strtolower( $other ) ] ) ) {
					$aliases[]                       = $other;
					$seen[ mb_strtolower( $other ) ] = true;
					++$result['aliases'];
				}
			}
			$result['mentions'] += Mentions::repoint( $id, $keep_id, $replaced );
			wp_delete_post( $id, true );
		}
		self::set_aliases( $keep_id, $aliases );
		return $result;
	}

	/**
	 * Moves some of a contact's handles to a new contact. Mentions keep pointing at the original contact; a variant's
	 * choice of a handle that moved is dropped.
	 *
	 * @param int    $contact_id The contact to split.
	 * @param int[]  $handle_ids The handles that move.
	 * @param string $new_name   The new contact's name.
	 * @return int|WP_Error The new contact's id.
	 */
	public static function split( int $contact_id, array $handle_ids, string $new_name ) {
		global $wpdb;
		if ( ! self::exists( $contact_id ) ) {
			return new WP_Error( 'flaghoist_outbound_split', __( 'That contact no longer exists.', 'flaghoist-outbound' ) );
		}
		$own    = array_map( static fn( array $row ): int => $row['id'], self::handles( $contact_id ) );
		$moving = array_values( array_intersect( array_unique( array_map( 'intval', $handle_ids ) ), $own ) );
		if ( ! $moving || count( $moving ) === count( $own ) ) {
			return new WP_Error( 'flaghoist_outbound_split', __( 'Tick at least one handle to move, and leave at least one with this contact.', 'flaghoist-outbound' ) );
		}
		$new_id = self::create( $new_name );
		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}
		foreach ( $moving as $handle_id ) {
			$wpdb->update( Schema::handles_table(), array( 'contact_id' => $new_id ), array( 'id' => $handle_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; parameterised.
		}
		Mentions::drop_choices( $contact_id, $moving );
		return $new_id;
	}

	/**
	 * A contact deleted any way takes its handles along.
	 *
	 * @param int           $post_id Post id.
	 * @param \WP_Post|null $post    Post.
	 * @return void
	 */
	public static function on_delete( $post_id, $post = null ): void {
		if ( ! $post instanceof \WP_Post || self::TYPE !== $post->post_type ) {
			return;
		}
		global $wpdb;
		$wpdb->delete( Schema::handles_table(), array( 'contact_id' => (int) $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; parameterised.
	}

	// Answers to Flaghoist Log.

	/**
	 * How many handles are on a network (Log refuses to delete a network still in use).
	 *
	 * @param int $count      Uses counted so far.
	 * @param int $network_id Network id.
	 * @return int
	 */
	public static function count_network_uses( $count, $network_id ): int {
		global $wpdb;
		$table = Schema::handles_table();
		return (int) $count + (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE network_id = %d", (int) $network_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; value prepared.
	}
}
