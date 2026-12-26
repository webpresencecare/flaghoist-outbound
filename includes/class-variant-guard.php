<?php
/**
 * Who may touch a variant before it is sent. A variant is an entry of Flaghoist Log's timeline, and the timeline's
 * entries follow the rules of posts: an Editor may read, change, publish and delete them. A variant not sent yet is
 * also Outbound's (its text is what will go out on an account), so until it is sent it needs both: the timeline's own
 * right on that entry, as for any post, and Outbound's capability (Access). Neither is enough alone: an Editor without
 * Outbound's capability is refused, and so is someone given Outbound's capability (through its filter) whose role may
 * not edit that entry. An administrator has both. This holds wherever WordPress asks (the block editor, Quick Edit,
 * the bulk actions, core's REST routes) and in Outbound's own routes, which ask WordPress for the right on each
 * variant they read or change (allows(), allows_new()).
 *
 * Two rules WordPress has for its own posts are kept for variants, whose statuses it does not know. Past `draft`
 * (scheduled, being sent, stopped for review, failed, ready to post by hand) someone with the right to publish sent
 * the variant on its way: changing or deleting it then takes that right too (the timeline's `publish_posts`), as for a
 * scheduled post of WordPress, so a Contributor writes drafts and cannot rewrite one that was approved. And sending
 * takes the right to edit that variant besides the right to publish (WordPress's `publish_post` never looks at whose
 * post it is): an Author sends their own only.
 *
 * Lists leave an unsent variant out for everyone without
 * Outbound's capability, and so do the list screen's counts. Once sent (published, or kept private) it is a timeline
 * entry like any other and Log's rules alone apply again, also when it is later put in the trash, restored (WordPress
 * restores as a draft) or switched back to draft: the time it was sent stays on it (Variants::is_sent()).
 *
 * Known limit. The title of a variant in `draft` (the first words of its text) can
 * still show in the Media Library's Attach search, to anyone who may upload files: core's `wp_ajax_find_posts` lists
 * posts with get_posts(), which switches query filters off, and asks no right per post. It does so for every draft of
 * the site. The other unsent statuses are left out of searches. Closing it means a private status of their own for
 * drafts.
 *
 * The queue and the WP-CLI commands run without a user and never ask WordPress for these rights: sending does not
 * depend on who is signed in.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps unsent variants to the people who may use Outbound.
 */
final class Variant_Guard {

	/** The rights on one post that an unsent variant gives only with Outbound's capability too. */
	private const RIGHTS = array( 'read_post', 'edit_post', 'delete_post', 'publish_post' );

	/** Statuses of a sent variant: a timeline entry like any other. */
	private const SENT = array( 'publish', 'private' );

	/** Statuses past `draft`: someone with the right to publish sent the variant on its way (Scheduler). */
	private const ON_ITS_WAY = array( Variants::SCHEDULED, Variants::SENDING, Variants::REVIEW, Variants::FAILED, Variants::MANUAL );

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'map_meta_cap', array( __CLASS__, 'map_meta_cap' ), 10, 4 );
		add_filter( 'posts_where', array( __CLASS__, 'posts_where' ), 10, 2 );
		add_filter( 'wp_count_posts', array( __CLASS__, 'count_posts' ), 10, 2 );
	}

	/**
	 * Whether a post is a variant not sent yet. In the trash it is still one, unless it was sent before it went there.
	 * A sent one stays sent whatever its status becomes. A revision or autosave follows its entry.
	 *
	 * @param int|\WP_Post $post Post, or its id.
	 * @return bool
	 */
	public static function covers( $post ): bool {
		return null !== self::unsent_status( $post );
	}

	/**
	 * The status of a variant not sent yet (in the trash: the one it had before), or null for any other post.
	 *
	 * @param int|\WP_Post $post Post, or its id.
	 * @return string|null
	 */
	private static function unsent_status( $post ): ?string {
		$post = get_post( $post );
		if ( $post instanceof \WP_Post && 'revision' === $post->post_type ) {
			$post = get_post( $post->post_parent );
		}
		if ( ! $post instanceof \WP_Post || Log::post_type() !== $post->post_type || Variants::broadcast_of( $post->ID ) <= 0 || Variants::is_sent( $post->ID ) ) {
			return null;
		}
		$status = 'trash' === $post->post_status ? (string) get_post_meta( $post->ID, '_wp_trash_meta_status', true ) : $post->post_status;
		return in_array( $status, self::SENT, true ) ? null : $status;
	}

	/**
	 * `map_meta_cap`: reading, editing, deleting or publishing an unsent variant needs Outbound's capability on top of
	 * what the timeline asks for that entry (the rights on its fields follow, WordPress derives them from `edit_post`).
	 * Editing or deleting one that is past `draft` needs the timeline's `publish_posts` too.
	 *
	 * @param mixed $caps    Capabilities required so far.
	 * @param mixed $cap     The right asked for.
	 * @param mixed $user_id User id.
	 * @param mixed $args    Arguments: the post id first.
	 * @return mixed
	 */
	public static function map_meta_cap( $caps, $cap, $user_id, $args ) {
		if ( ! is_string( $cap ) || ! in_array( $cap, self::RIGHTS, true ) || ! is_array( $caps ) || ! is_array( $args ) || ! isset( $args[0] ) ) {
			return $caps;
		}
		// The post as WordPress itself reads it here: an id, or the post.
		$post   = $args[0] instanceof \WP_Post ? $args[0] : ( is_numeric( $args[0] ) ? (int) $args[0] : 0 );
		$status = 0 === $post || in_array( 'do_not_allow', $caps, true ) ? null : self::unsent_status( $post );
		if ( null === $status ) {
			return $caps;
		}
		// Added, never instead: WordPress asks for every capability of the list.
		$caps[] = Access::capability();
		$type   = get_post_type_object( Log::post_type() );
		if ( $type instanceof \WP_Post_Type && in_array( $cap, array( 'edit_post', 'delete_post' ), true ) && in_array( $status, self::ON_ITS_WAY, true ) ) {
			$caps[] = (string) $type->cap->publish_posts;
		}
		return array_values( array_unique( $caps ) );
	}

	/**
	 * Whether the current user has one of WordPress's rights on a variant, for Outbound's own routes (which have
	 * checked Access already): `read`, `edit`, `delete` or `publish`. On an unsent variant map_meta_cap() above makes
	 * it both the timeline's right and Outbound's capability; on a sent one it is the timeline's right. `publish` also
	 * takes the right to edit that variant: WordPress's `publish_post` is the right to publish posts in general,
	 * whoever wrote this one.
	 *
	 * @param string $right `read`, `edit`, `delete` or `publish`.
	 * @param int    $id    Variant id.
	 * @return bool
	 */
	public static function allows( string $right, int $id ): bool {
		return current_user_can( $right . '_post', $id ) && ( 'publish' !== $right || current_user_can( 'edit_post', $id ) );
	}

	/**
	 * Whether the current user may add entries to the timeline, as a new variant is one (the post type's
	 * `create_posts`).
	 *
	 * @return bool
	 */
	public static function allows_new(): bool {
		$type = get_post_type_object( Log::post_type() );
		return $type instanceof \WP_Post_Type && current_user_can( (string) $type->cap->create_posts );
	}

	/**
	 * `posts_where`: a signed-in person who may not use Outbound gets no unsent variant in any list (the timeline's
	 * list screen, core's REST collection, a search). Visitors never get them (the statuses are not public), and
	 * Outbound's own lists are for people who may use it.
	 *
	 * @param mixed $where WHERE clause.
	 * @param mixed $query Query.
	 * @return mixed
	 */
	public static function posts_where( $where, $query = null ) {
		if ( ! is_string( $where ) || ! $query instanceof \WP_Query ) {
			return $where;
		}
		// A list of other post types only is left alone (and never asks who the user is).
		$types = $query->get( 'post_type' );
		$types = is_array( $types ) ? $types : array( $types );
		$types = array_filter( $types, static fn( $type ): bool => is_string( $type ) && '' !== $type );
		if ( $types && ! in_array( Log::post_type(), $types, true ) && ! in_array( 'any', $types, true ) ) {
			return $where;
		}
		return self::hides() ? $where . ' AND NOT ( ' . self::unsent_sql() . ' )' : $where;
	}

	/**
	 * `wp_count_posts`: the list screen's counts ("All", "Drafts", "Trash") leave the same variants out.
	 *
	 * @param mixed $counts Counts by status.
	 * @param mixed $type   Post type.
	 * @return mixed
	 */
	public static function count_posts( $counts, $type ) {
		if ( ! $counts instanceof \stdClass || Log::post_type() !== $type || ! self::hides() ) {
			return $counts;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- core's tables; the condition is prepared in unsent_sql(); only on the timeline's list screen, for people who may not use Outbound.
		$rows = $wpdb->get_results( "SELECT post_status, COUNT(*) AS hidden FROM {$wpdb->posts} WHERE " . self::unsent_sql() . ' GROUP BY post_status' );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$status = (string) $row->post_status;
			if ( isset( $counts->$status ) ) {
				$counts->$status = max( 0, (int) $counts->$status - (int) $row->hidden );
			}
		}
		return $counts;
	}

	/**
	 * Whether lists hide unsent variants from the current user: signed in, and may not use Outbound.
	 *
	 * @return bool
	 */
	private static function hides(): bool {
		return is_user_logged_in() && ! Access::can_use();
	}

	/**
	 * The SQL condition matching covers(): a timeline entry with a broadcast that was not sent (no time it went out; in
	 * the trash: not published before it went there).
	 *
	 * @return string
	 */
	private static function unsent_sql(): string {
		global $wpdb;
		return (string) $wpdb->prepare(
			"{$wpdb->posts}.post_type = %s
			AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = {$wpdb->posts}.ID AND meta_key = %s )
			AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = {$wpdb->posts}.ID AND meta_key = %s AND meta_value <> '' )
			AND ( {$wpdb->posts}.post_status NOT IN ( 'publish', 'private', 'trash' )
				OR ( {$wpdb->posts}.post_status = 'trash' AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = {$wpdb->posts}.ID AND meta_key = '_wp_trash_meta_status' AND meta_value IN ( 'publish', 'private' ) ) ) )",
			Log::post_type(),
			Variants::META_BROADCAST,
			Log::meta_key( 'sent_at' )
		);
	}
}
