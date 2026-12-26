<?php
/**
 * The one place that talks to Flaghoist Log. Outbound keeps its variants as Log entries (the timeline's post type) and
 * uses Log's networks, accounts, projects and connection details; everything it needs from Log goes through here,
 * so a change in Log means editing this file only.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

use Flaghoist\Log\Accounts;
use Flaghoist\Log\Archive_Api;
use Flaghoist\Log\Content_Styles;
use Flaghoist\Log\Entry;
use Flaghoist\Log\Link_Preview;
use Flaghoist\Log\Logger;
use Flaghoist\Log\Media_Alt;
use Flaghoist\Log\Networks;
use Flaghoist\Log\Post_Fetcher;
use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Remote_Ids;
use Flaghoist\Log\Taxonomies;
use Flaghoist\Log\Urls;
use Flaghoist\Log\Workspaces;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adapter to Flaghoist Log.
 */
final class Log {

	/** The archive API version this plugin is written for. */
	public const API_VERSION = 1;

	/** Origin written on an entry Outbound sent. */
	public const ORIGIN = 'outbound';

	/** Log's connection fields (secrets), shared by reading (Log) and publishing (Outbound). */
	public const CONNECTION_FIELDS = array( 'server', 'access_token', 'identifier', 'app_password' );

	/**
	 * The oldest Flaghoist Log this plugin works with. 0.2.0 draws sent entries as HTML (origin `outbound`) and has the
	 * incoming route; 0.2.1 keeps connection details encrypted itself (earlier versions used a WordPress API that no
	 * longer exists); 0.2.3 keeps the pictures of private entries away from visitors.
	 */
	public const MIN_LOG_VERSION = '0.2.3';

	/**
	 * Whether Flaghoist Log is active, recent enough and with a compatible archive API.
	 *
	 * @param string|null $log_version Flaghoist Log's version; null for the one that is loaded.
	 * @return bool
	 */
	public static function available( ?string $log_version = null ): bool {
		return function_exists( 'flaghoist_log_archive_api_version' )
			&& self::API_VERSION === flaghoist_log_archive_api_version()
			&& defined( 'FLAGHOIST_LOG_VERSION' )
			&& version_compare( $log_version ?? (string) constant( 'FLAGHOIST_LOG_VERSION' ), self::MIN_LOG_VERSION, '>=' );
	}

	// Names.

	/**
	 * The timeline's post type (variants are entries of it).
	 *
	 * @return string
	 */
	public static function post_type(): string {
		return Post_Type::NAME;
	}

	/**
	 * Taxonomy names.
	 *
	 * @param string $which account, network, workspace (the projects), language, hashtag, kind.
	 * @return string
	 */
	public static function taxonomy( string $which ): string {
		return match ( $which ) {
			'account'   => Taxonomies::ACCOUNT,
			'network'   => Taxonomies::NETWORK,
			'workspace' => Taxonomies::WORKSPACE,
			'language'  => Taxonomies::LANGUAGE,
			'hashtag'   => Taxonomies::HASHTAG,
			default     => Taxonomies::KIND,
		};
	}

	/**
	 * Log's meta key for an entry field.
	 *
	 * @param string $field origin, network_key, remote_id, remote_local_id, remote_url, link_url, link_title,
	 *                      link_description, link_image_id, video_url, video_thumbnail, media_ids, sent_at, group.
	 * @return string
	 */
	public static function meta_key( string $field ): string {
		return match ( $field ) {
			'origin'           => Entry::META_ORIGIN,
			'network_key'      => Entry::META_NETWORK_KEY,
			'remote_id'        => Entry::META_REMOTE_ID,
			'remote_local_id'  => Entry::META_REMOTE_LOCAL_ID,
			'remote_url'       => Entry::META_REMOTE_URL,
			'link_url'         => Entry::META_LINK_URL,
			'link_title'       => Entry::META_LINK_TITLE,
			'link_description' => Entry::META_LINK_DESCRIPTION,
			'link_image_id'    => Entry::META_LINK_IMAGE_ID,
			'video_url'        => Entry::META_VIDEO_URL,
			'video_thumbnail'  => Entry::META_VIDEO_THUMBNAIL,
			'media_ids'        => Entry::META_MEDIA_IDS,
			'sent_at'          => Entry::META_SENT_AT,
			default            => Entry::META_GROUP,
		};
	}

	// Networks, accounts, projects.

	/**
	 * A network.
	 *
	 * @param int $id Network id (term id).
	 * @return array<string, mixed>|null Log's network fields: id, network_key, label, publisher (protocol), handle_style,
	 *                                   url_template, example, content_style, icon, icon_image.
	 */
	public static function network( int $id ): ?array {
		return $id > 0 ? Networks::get( $id ) : null;
	}

	/**
	 * A network by its key.
	 *
	 * @param string $key Network key.
	 * @return array<string, mixed>|null
	 */
	public static function network_by_key( string $key ): ?array {
		return '' !== $key ? Networks::get_by_key( $key ) : null;
	}

	/**
	 * Every network, by label.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function networks(): array {
		return Networks::get_all();
	}

	/**
	 * An account.
	 *
	 * @param int $id Account id (term id).
	 * @return array<string, mixed>|null Log's account fields: id, label, network_id, workspace_id, handle, profile_url,
	 *                                   retired, network_key, network_label.
	 */
	public static function account( int $id ): ?array {
		return $id > 0 ? Accounts::get( $id ) : null;
	}

	/**
	 * Accounts.
	 *
	 * @param array{network_id?: int, workspace_id?: int, include_retired?: bool} $args Filters.
	 * @return array<int, array<string, mixed>>
	 */
	public static function accounts( array $args = array() ): array {
		return Accounts::get_all( $args );
	}

	/**
	 * How an account is shown (`@handle`, else its label).
	 *
	 * @param array<string, mixed> $account Account.
	 * @return string
	 */
	public static function account_name( array $account ): string {
		return Accounts::display_name( $account );
	}

	/**
	 * A project (`workspace` in Log's code).
	 *
	 * @param int $id Project id (term id).
	 * @return array{id: int, name: string, slug: string, color: string}|null
	 */
	public static function project( int $id ): ?array {
		return $id > 0 ? Workspaces::get( $id ) : null;
	}

	/**
	 * Every project.
	 *
	 * @return array<int, array{id: int, name: string, slug: string, color: string}>
	 */
	public static function projects(): array {
		return Workspaces::get_all();
	}

	/**
	 * A profile address for a handle on a network (the override when given), as Log builds it for accounts.
	 *
	 * @param array<string, mixed> $network  Network.
	 * @param string               $handle   Handle, without @.
	 * @param string               $override Profile address given by hand, or ''.
	 * @return string '' when none can be built.
	 */
	public static function profile_url( array $network, string $handle, string $override = '' ): string {
		return Accounts::profile_url_for(
			array(
				'handle'      => $handle,
				'profile_url' => $override,
				'network_id'  => (int) $network['id'],
			),
			$network
		);
	}

	/**
	 * The content style of a network (char_limit, title, text, video_url, kind...).
	 *
	 * @param array<string, mixed>|null $network Network.
	 * @return array<string, mixed>
	 */
	public static function content_style( ?array $network ): array {
		return Content_Styles::for_network( $network );
	}

	/**
	 * Whether a network takes replies (so a first comment can follow a post).
	 *
	 * @param array<string, mixed> $network Network.
	 * @return bool
	 */
	public static function supports_reply( array $network ): bool {
		return Networks::supports_reply( $network );
	}

	/**
	 * Address of Log's accounts screen (Log settings, Accounts tab).
	 *
	 * @return string
	 */
	public static function accounts_screen_url(): string {
		return \Flaghoist\Log\Admin::settings_url( 'accounts' );
	}

	// Connection details (secrets, in Log: one place for reading and publishing).

	/**
	 * An account's connection details: server, access_token, identifier, app_password (only those saved).
	 *
	 * @param int $account_id Account id.
	 * @return array<string, string>
	 */
	public static function connection( int $account_id ): array {
		return Accounts::connection( $account_id );
	}

	/**
	 * Saves connection details (given fields replace, empty strings remove).
	 *
	 * @param int                  $account_id Account id.
	 * @param array<string, mixed> $fields     Fields.
	 * @return true|WP_Error
	 */
	public static function set_connection( int $account_id, array $fields ) {
		return Accounts::set_connection( $account_id, array_intersect_key( $fields, array_flip( self::CONNECTION_FIELDS ) ) );
	}

	// Entries.

	/**
	 * Puts an entry on an account: its account term, then the network, project and language terms that follow.
	 *
	 * @param int $post_id    Entry id.
	 * @param int $account_id Account id.
	 * @return void
	 */
	public static function set_account( int $post_id, int $account_id ): void {
		Taxonomies::set_account( $post_id, $account_id );
	}

	/**
	 * The account an entry is on.
	 *
	 * @param int $post_id Entry id.
	 * @return int 0 when none.
	 */
	public static function account_of( int $post_id ): int {
		return Taxonomies::account_id( $post_id );
	}

	/**
	 * Sets an entry's kind, language and hashtags from its text (and the account).
	 *
	 * @param int         $post_id  Entry id.
	 * @param string|null $kind     Kind, or null for the network's.
	 * @param string|null $language Language code, or null to keep.
	 * @return void
	 */
	public static function assign_terms( int $post_id, ?string $kind = null, ?string $language = null ): void {
		Taxonomies::assign( $post_id, $kind, $language );
	}

	/**
	 * An entry's title, from its text, as Log makes them.
	 *
	 * @param array<string, mixed>|null $network        Network.
	 * @param string                    $text           Plain text or HTML.
	 * @param string                    $explicit_title A title given (long-form networks, videos).
	 * @param string                    $video_url      Video address.
	 * @return string Escaped plain text, as Log stores titles.
	 */
	public static function make_title( ?array $network, string $text, string $explicit_title = '', string $video_url = '' ): string {
		return esc_html( Entry::make_title( Content_Styles::for_network( $network ), $text, $explicit_title, $video_url ) );
	}

	/**
	 * An entry's slug (date and network key).
	 *
	 * @param string $network_key Network key.
	 * @param string $date_gmt    Y-m-d H:i:s.
	 * @return string
	 */
	public static function make_slug( string $network_key, string $date_gmt ): string {
		return Entry::make_slug( $network_key, $date_gmt );
	}

	/**
	 * Stores the network key on an entry (the duplicate index reads it).
	 *
	 * @param int    $post_id     Entry id.
	 * @param string $network_key Network key.
	 * @return void
	 */
	public static function stamp_network_key( int $post_id, string $network_key ): void {
		Entry::stamp_network_key( $post_id, $network_key );
	}

	/**
	 * Records an entry's platform id in the duplicate index (so an import never copies a sent post again).
	 *
	 * @param int    $post_id     Entry id.
	 * @param string $network_key Network key.
	 * @param string $remote_id   Platform id.
	 * @return int The entry holding that id (another one when it was already there).
	 */
	public static function register_remote_id( int $post_id, string $network_key, string $remote_id ): int {
		return Remote_Ids::register( $post_id, $network_key, $remote_id );
	}

	/**
	 * The entry already holding a platform id, or 0.
	 *
	 * @param string $network_key Network key.
	 * @param string $remote_id   Platform id.
	 * @return int
	 */
	public static function find_remote( string $network_key, string $remote_id ): int {
		return Remote_Ids::find( $network_key, $remote_id );
	}

	/**
	 * Writes an entry's link card fields.
	 *
	 * @param int                  $post_id Entry id.
	 * @param array<string, mixed> $link    url, title, description, image_id.
	 * @return void
	 */
	public static function write_link( int $post_id, array $link ): void {
		Archive_Api::write_link( $post_id, $link );
	}

	/**
	 * Writes an entry's video fields.
	 *
	 * @param int                  $post_id Entry id.
	 * @param array<string, mixed> $video   url, thumbnail_url, title.
	 * @return void
	 */
	public static function write_video( int $post_id, array $video ): void {
		Archive_Api::write_video( $post_id, $video );
	}

	/**
	 * An entry's pictures, in order.
	 *
	 * @param int $post_id Entry id.
	 * @return int[]
	 */
	public static function media_ids( int $post_id ): array {
		return Entry::media_ids( $post_id );
	}

	/**
	 * Gives every picture of an entry its alt text (the default one when empty).
	 *
	 * @param int $post_id Entry id.
	 * @return void
	 */
	public static function ensure_alt( int $post_id ): void {
		Media_Alt::ensure_for_post( $post_id );
	}

	/**
	 * Tells Log the timeline changed (year counts and caches).
	 *
	 * @return void
	 */
	public static function changed(): void {
		Archive_Api::changed();
	}

	// Text and links.

	/**
	 * Plain text to paragraph blocks, with links and hashtags, as Log stores posts.
	 *
	 * @param string $text Plain text.
	 * @return string Block markup.
	 */
	public static function text_to_blocks( string $text ): string {
		return Post_Fetcher::text_to_blocks( $text );
	}

	/**
	 * HTML to plain text (HTML API).
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function html_to_text( string $html ): string {
		return Entry::html_to_text( $html );
	}

	/**
	 * The first web address in a text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function first_url( string $text ): string {
		return Link_Preview::extract_first_url( $text );
	}

	/**
	 * A web address, cleaned (or '').
	 *
	 * @param mixed $url Address.
	 * @return string
	 */
	public static function clean_url( $url ): string {
		return Urls::clean( $url );
	}

	/**
	 * A link card for an address (fetched and cached by Log, its picture copied once).
	 *
	 * @param string $url Address.
	 * @return array<string, mixed>|WP_Error url, final_url, title, description, image_id.
	 */
	public static function link_card( string $url ) {
		return Link_Preview::get( $url );
	}

	/**
	 * A link card already cached, without fetching.
	 *
	 * @param string $url Address.
	 * @return array<string, mixed>|null
	 */
	public static function cached_link_card( string $url ): ?array {
		return Link_Preview::cached( $url );
	}

	/**
	 * Writes a line to Log's debug log (when Log's debugging is on). Never pass a secret.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 * @return void
	 */
	public static function log( string $message, array $context = array() ): void {
		Logger::log( '[outbound] ' . $message, $context );
	}
}
