<?php
/**
 * Broadcasts: what is written once. A broadcast is a private post: its text (with mention tokens) in `post_content`,
 * its language and project in meta, the broadcast it translates in `post_parent`, its tags in a private taxonomy. Each
 * account it goes to gets a variant (Variants), an entry of Flaghoist Log's timeline.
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
 * The broadcast post type and its tags.
 *
 * @phpstan-type Broadcast array{id: int, text: string, language: string, project_id: int, translated_from: int, tags: string[], author: int, created_gmt: string}
 */
final class Broadcasts {

	/** Post type. */
	public const TYPE = 'flaghoist_ob_post';

	/** Tags taxonomy (private: the composer's own). */
	public const TAG = 'flaghoist_ob_tag';

	/** Meta: language code (en, fr...). */
	public const META_LANGUAGE = '_flaghoist_outbound_language';

	/** Meta: Flaghoist Log project id. */
	public const META_PROJECT = '_flaghoist_outbound_project';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'flaghoist_log_workspace_other_uses', array( __CLASS__, 'count_project_uses' ), 10, 2 );
	}

	/**
	 * Registers the post type and the tags.
	 *
	 * @return void
	 */
	public static function register(): void {
		register_post_type(
			self::TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Broadcasts', 'flaghoist-outbound' ),
					'singular_name' => __( 'Broadcast', 'flaghoist-outbound' ),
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
				'hierarchical'        => false,
				'supports'            => array( 'author', 'editor' ),
				'capabilities'        => Access::post_type_capabilities(),
				'map_meta_cap'        => false,
			)
		);
		register_taxonomy(
			self::TAG,
			self::TYPE,
			array(
				'labels'            => array(
					'name'          => __( 'Tags', 'flaghoist-outbound' ),
					'singular_name' => __( 'Tag', 'flaghoist-outbound' ),
				),
				'public'            => false,
				'show_ui'           => false,
				'show_in_rest'      => false,
				'show_admin_column' => false,
				'hierarchical'      => false,
				'rewrite'           => false,
				'query_var'         => false,
				'capabilities'      => array(
					'manage_terms' => Access::capability(),
					'edit_terms'   => Access::capability(),
					'delete_terms' => Access::capability(),
					'assign_terms' => Access::capability(),
				),
			)
		);
	}

	/**
	 * Creates a broadcast.
	 *
	 * @param array<string, mixed> $data text, language, project_id, translated_from, tags (names).
	 * @return int|WP_Error Broadcast id.
	 */
	public static function create( array $data ) {
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => self::TYPE,
					'post_status'  => 'publish',
					'post_content' => self::escape( self::clean_text( $data['text'] ?? '' ) ),
					'post_parent'  => self::parent_id( $data['translated_from'] ?? 0 ),
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		self::write( $id, $data );
		return $id;
	}

	/**
	 * Changes a broadcast (fields given only).
	 *
	 * @param int                  $id   Broadcast id.
	 * @param array<string, mixed> $data text, language, project_id, tags.
	 * @return true|WP_Error
	 */
	public static function update( int $id, array $data ) {
		if ( ! self::exists( $id ) ) {
			return new WP_Error( 'flaghoist_outbound_no_broadcast', __( 'That broadcast no longer exists.', 'flaghoist-outbound' ) );
		}
		if ( array_key_exists( 'text', $data ) ) {
			$done = wp_update_post(
				wp_slash(
					array(
						'ID'           => $id,
						'post_content' => self::escape( self::clean_text( $data['text'] ) ),
					)
				),
				true
			);
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		}
		self::write( $id, $data );
		return true;
	}

	/**
	 * Writes meta and tags given.
	 *
	 * @param int                  $id   Broadcast id.
	 * @param array<string, mixed> $data Fields.
	 * @return void
	 */
	private static function write( int $id, array $data ): void {
		if ( $id < 1 ) {
			return;
		}
		if ( array_key_exists( 'language', $data ) ) {
			$language = sanitize_key( is_string( $data['language'] ) ? $data['language'] : '' );
			if ( '' !== $language ) {
				update_post_meta( $id, self::META_LANGUAGE, $language );
			} else {
				delete_post_meta( $id, self::META_LANGUAGE );
			}
		}
		if ( array_key_exists( 'project_id', $data ) ) {
			$project = Log::project( (int) $data['project_id'] );
			if ( $project ) {
				update_post_meta( $id, self::META_PROJECT, $project['id'] );
			} else {
				delete_post_meta( $id, self::META_PROJECT );
			}
		}
		if ( array_key_exists( 'tags', $data ) && is_array( $data['tags'] ) ) {
			$tags = array_values( array_filter( array_map( static fn( $tag ): string => trim( sanitize_text_field( is_string( $tag ) ? $tag : '' ) ), $data['tags'] ) ) );
			wp_set_object_terms( $id, $tags, self::TAG, false );
		}
	}

	/**
	 * Text as typed, cleaned: plain text, tokens kept (stored through escape()).
	 *
	 * @param mixed $text Text.
	 * @return string
	 */
	public static function clean_text( $text ): string {
		// Plain text as typed: never read as HTML (every screen and publisher escapes it), so tags and percent-encoded
		// addresses stay as they are. Only invalid UTF-8 and control characters (other than tab and new line) go.
		$text = wp_check_invalid_utf8( is_string( $text ) ? $text : '', true );
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$text = (string) preg_replace( '/[^\P{Cc}\t\n]/u', '', $text );
		return trim( $text );
	}

	/**
	 * A plain text as `post_content` keeps it: `&`, `<` and `>` as entities. KSES (which runs on a save by anyone without
	 * unfiltered_html, so every site administrator on a network) would read `a<b and c>d` or `<template>` as tags and
	 * drop words; escaped, it leaves the text alone. Every reader decodes it with Sender::plain(). Existing entities are
	 * escaped too (`&amp;lt;`), so a text that mentions an entity comes back exactly as typed.
	 *
	 * @param string $text Plain text.
	 * @return string
	 */
	public static function escape( string $text ): string {
		return htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8', true );
	}

	/**
	 * One line of plain text as typed (a title, a name): invalid UTF-8 and control characters gone, white space
	 * collapsed. Nothing that looks like a tag is stripped: it is escaped wherever it is shown.
	 *
	 * @param mixed $text Text.
	 * @return string
	 */
	public static function clean_line( $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', self::clean_text( $text ) ) );
	}

	/**
	 * A parent broadcast id, when it is one.
	 *
	 * @param mixed $id Id.
	 * @return int
	 */
	private static function parent_id( $id ): int {
		$id = (int) $id;
		return self::exists( $id ) ? $id : 0;
	}

	/**
	 * Whether an id is a broadcast.
	 *
	 * @param int $id Post id.
	 * @return bool
	 * @phpstan-assert-if-true positive-int $id
	 */
	public static function exists( int $id ): bool {
		return $id > 0 && self::TYPE === get_post_type( $id );
	}

	/**
	 * A broadcast.
	 *
	 * @param int $id Broadcast id.
	 * @return Broadcast|null
	 */
	public static function get( int $id ): ?array {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || self::TYPE !== $post->post_type ) {
			return null;
		}
		$tags = wp_get_object_terms( $id, self::TAG, array( 'fields' => 'names' ) );
		return array(
			'id'              => $id,
			'text'            => Sender::plain( $post->post_content ),
			'language'        => (string) get_post_meta( $id, self::META_LANGUAGE, true ),
			'project_id'      => (int) get_post_meta( $id, self::META_PROJECT, true ),
			'translated_from' => (int) $post->post_parent,
			'tags'            => is_array( $tags ) ? array_map( 'strval', $tags ) : array(),
			'author'          => (int) $post->post_author,
			'created_gmt'     => $post->post_date_gmt,
		);
	}

	/**
	 * Deletes a broadcast and its variants not sent yet (sent ones stay on the timeline, they are records).
	 *
	 * @param int $id Broadcast id.
	 * @return void
	 */
	public static function delete( int $id ): void {
		if ( ! self::exists( $id ) ) {
			return;
		}
		foreach ( Variants::of_broadcast( $id ) as $variant_id ) {
			if ( ! Variants::is_sent( $variant_id ) ) {
				wp_delete_post( $variant_id, true );
			}
		}
		wp_delete_post( $id, true );
	}

	/**
	 * How many broadcasts are in a project (Log refuses to delete a project still in use).
	 *
	 * @param int $count      Uses counted so far.
	 * @param int $project_id Project id.
	 * @return int
	 */
	public static function count_project_uses( $count, $project_id ): int {
		$ids = get_posts(
			array(
				'post_type'      => self::TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => false,
				'meta_key'       => self::META_PROJECT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only when a project is deleted.
				'meta_value'     => (string) (int) $project_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
			)
		);
		return (int) $count + count( $ids );
	}
}
