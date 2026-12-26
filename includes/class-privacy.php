<?php
/**
 * Privacy: the suggested text for the site's privacy policy, WordPress's personal data exporter and eraser (Tools,
 * Export Personal Data and Erase Personal Data), and removing a contact for good.
 *
 * Personal data Outbound keeps: the contacts, private notes about real people who are not users of the site (a name,
 * other names they go by, their public handles and profile addresses). No e-mail address, no user account. Core's tools
 * find people by an e-mail address, so the exporter and eraser match the request's address against the handles: a
 * Fediverse handle has that shape (`name@server.example`). Anyone else is found by name on the Contacts screen and deleted
 * there. Broadcasts and variants are the site's own writing (they record their author like any post) and stay.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Policy text, exporter, eraser.
 */
final class Privacy {

	/** Exporter and eraser ID. */
	public const ID = 'flaghoist-outbound';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'policy_content' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/**
	 * Adds the suggested text to core's privacy policy guide (Settings, Privacy, Policy guide).
	 *
	 * @return void
	 */
	public static function policy_content(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( 'Flaghoist Outbound', wp_kses_post( self::text() ) );
		}
	}

	/**
	 * The suggested text.
	 *
	 * @return string HTML.
	 */
	public static function text(): string {
		$paragraphs = array(
			__( 'We keep a private list of people and organizations we may mention in our social media posts: their name, other names they go by, and their public handles and profile addresses on social networks. It is never shown on this website. If you want to be removed from it, contact us: we delete your entry and its handles.', 'flaghoist-outbound' ),
			__( 'When we publish a post, its text and pictures are sent to the social networks and websites we chose for it, and the people we mention there are mentioned by their public handle. When we ask our AI provider to suggest or translate a text, that text is sent to the provider.', 'flaghoist-outbound' ),
		);
		return '<p>' . implode( '</p><p>', array_map( 'esc_html', $paragraphs ) ) . '</p>';
	}

	/**
	 * Registers the exporter.
	 *
	 * @param mixed $exporters Exporters.
	 * @return array<string, mixed>
	 */
	public static function register_exporter( $exporters ): array {
		$exporters             = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Contacts for mentions', 'flaghoist-outbound' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Registers the eraser.
	 *
	 * @param mixed $erasers Erasers.
	 * @return array<string, mixed>
	 */
	public static function register_eraser( $erasers ): array {
		$erasers             = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Contacts for mentions', 'flaghoist-outbound' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * The contacts holding a handle equal to an address (any case, any network).
	 *
	 * @param string $address E-mail address of the request.
	 * @return array<int, int>
	 */
	public static function contacts_with_handle( string $address ): array {
		global $wpdb;
		$handle = Contacts::clean_handle( $address );
		if ( '' === $handle || ! str_contains( $handle, '@' ) ) {
			return array();
		}
		$table = Schema::handles_table();
		// Equality on the column (a case-insensitive collation), so the index serves it.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT h.contact_id FROM {$table} h INNER JOIN {$wpdb->posts} p ON p.ID = h.contact_id AND p.post_type = %s WHERE h.handle = %s ORDER BY h.contact_id ASC", Contacts::TYPE, $handle ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; values prepared.
		return array_map( 'intval', $ids );
	}

	/**
	 * Exporter: the contacts with a handle equal to the address (name, alternative names, handles).
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$data = array();
		// One page holds them all: a person has few contacts.
		foreach ( (int) $page > 1 ? array() : self::contacts_with_handle( (string) $email ) as $id ) {
			$handles = array();
			foreach ( Contacts::handles( $id ) as $row ) {
				$network   = Log::network( $row['network_id'] );
				$handles[] = sprintf(
					/* translators: 1: network name, 2: handle. */
					_x( '%1$s: %2$s', 'network and handle', 'flaghoist-outbound' ),
					$network ? (string) $network['label'] : '',
					$row['handle']
				);
			}
			$fields = array(
				array(
					'name'  => __( 'Name', 'flaghoist-outbound' ),
					'value' => Contacts::name( $id ),
				),
				array(
					'name'  => __( 'Alternative names', 'flaghoist-outbound' ),
					'value' => implode( ', ', Contacts::aliases( $id ) ),
				),
				array(
					'name'  => __( 'Handles', 'flaghoist-outbound' ),
					'value' => implode( ', ', $handles ),
				),
			);
			$data[] = array(
				'group_id'          => self::ID . '-contacts',
				'group_label'       => __( 'Contacts for mentions', 'flaghoist-outbound' ),
				'group_description' => __( 'A private list of people this website may mention in its social media posts.', 'flaghoist-outbound' ),
				'item_id'           => self::ID . '-contact-' . $id,
				'data'              => $fields,
			);
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Eraser: deletes the contacts with a handle equal to the address (forget_contact()).
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		$removed = 0;
		$texts   = 0;
		foreach ( (int) $page > 1 ? array() : self::contacts_with_handle( (string) $email ) as $id ) {
			$changed = self::forget_contact( $id );
			if ( false !== $changed ) {
				++$removed;
				$texts += $changed;
			}
		}
		$messages = array();
		if ( $texts ) {
			$messages[] = sprintf(
				/* translators: %d: number of texts. */
				_n( '%d text not sent yet mentioned this person: their name is now written there as plain text.', '%d texts not sent yet mentioned this person: their name is now written there as plain text.', $texts, 'flaghoist-outbound' ),
				$texts
			);
		}
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * Deletes a contact for good: in the texts not sent yet each mention of it becomes its name as plain text (so no text
	 * loses a word), then the contact and its handles go.
	 *
	 * @param int $id Contact id.
	 * @return int|false How many texts changed; false when it is no contact.
	 */
	public static function forget_contact( int $id ) {
		if ( ! Contacts::exists( $id ) ) {
			return false;
		}
		$changed = Mentions::unmention( $id );
		wp_delete_post( $id, true );
		return $changed;
	}
}
