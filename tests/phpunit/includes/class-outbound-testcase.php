<?php
/**
 * Shared helpers for the tests: Flaghoist Log's networks, projects and accounts, and Outbound's contacts, broadcasts and
 * variants, made the way the plugin makes them.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Log\Accounts;
use Flaghoist\Log\Entry;
use Flaghoist\Log\Networks;
use Flaghoist\Log\Post_Type;
use Flaghoist\Log\Taxonomies;
use Flaghoist\Log\Workspaces;
use Flaghoist\Outbound\Broadcasts;
use Flaghoist\Outbound\Contacts;
use Flaghoist\Outbound\Publishing;
use Flaghoist\Outbound\Variants;

/**
 * Base test case.
 */
abstract class Outbound_TestCase extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		// The test library unregisters every meta key after each test.
		if ( ! registered_meta_key_exists( 'post', Entry::META_REMOTE_URL, Post_Type::NAME ) ) {
			Post_Type::register_meta();
		}
		if ( ! registered_meta_key_exists( 'post', Contacts::META_ALIASES, Contacts::TYPE ) ) {
			Contacts::register();
		}
	}

	/**
	 * Activates the plugin for the whole network (the tests load it as a must-use plugin, which is neither).
	 *
	 * @return void
	 */
	protected function activate_for_network(): void {
		$file            = plugin_basename( FLAGHOIST_OUTBOUND_FILE );
		$active          = get_site_option( 'active_sitewide_plugins', array() );
		$active          = is_array( $active ) ? $active : array();
		$active[ $file ] = time();
		update_site_option( 'active_sitewide_plugins', $active );
	}

	/**
	 * A user with a role, logged in when asked.
	 *
	 * @param string $role  Role.
	 * @param bool   $login Make it the current user.
	 * @return int
	 */
	protected function user( string $role = 'administrator', bool $login = true ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		if ( is_multisite() && 'administrator' === $role ) {
			// On a network, manage_options on a site is the site administrator's: no super admin needed.
			add_user_to_blog( get_current_blog_id(), $id, 'administrator' );
		}
		if ( $login ) {
			wp_set_current_user( $id );
		}
		return $id;
	}

	/**
	 * A user with a role who was given Outbound's capability through its filter (a capability of its own, as a site
	 * owner would do it), logged in. Until the end of the test, Outbound's capability is that one.
	 *
	 * @param string $role Role.
	 * @return int
	 */
	protected function outbound_user( string $role ): int {
		add_filter( 'flaghoist_outbound_capability', static fn(): string => 'use_flaghoist_outbound' );
		$id = $this->user( $role, false );
		( new WP_User( $id ) )->add_cap( 'use_flaghoist_outbound' );
		wp_set_current_user( $id );
		return $id;
	}

	/**
	 * A Log network (reused by key).
	 *
	 * @param array<string, mixed> $data network_key, label, publisher, handle_style, url_template.
	 * @param array<string, mixed> $publishing char_limit, image_size, mentions.
	 * @return int
	 */
	protected function network( array $data = array(), array $publishing = array() ): int {
		$key      = (string) ( $data['network_key'] ?? 'fedi' );
		$existing = Networks::get_by_key( $key );
		if ( $existing ) {
			$id = (int) $existing['id'];
		} else {
			$id = Networks::insert(
				array_merge(
					array(
						'network_key'  => 'fedi',
						'label'        => 'Fediverse',
						'publisher'    => 'fediverse',
						'handle_style' => 'fediverse',
					),
					$data
				)
			);
			$this->assertIsInt( $id );
		}
		if ( $publishing ) {
			Publishing::set_network( $id, $publishing );
		}
		return $id;
	}

	/**
	 * Bluesky (300 characters, mentions).
	 *
	 * @return int
	 */
	protected function bluesky(): int {
		return $this->network(
			array(
				'network_key'  => 'bluesky',
				'label'        => 'Bluesky',
				'publisher'    => 'bluesky',
				'handle_style' => 'simple',
				'url_template' => 'https://bsky.app/profile/{handle}',
			),
			array(
				'char_limit' => 300,
				'mentions'   => true,
			)
		);
	}

	/**
	 * A Log project (reused by name).
	 *
	 * @param string $name Name.
	 * @return int
	 */
	protected function project( string $name = 'Main project' ): int {
		$existing = get_term_by( 'name', $name, Taxonomies::WORKSPACE );
		if ( $existing instanceof WP_Term ) {
			return (int) $existing->term_id;
		}
		$id = Workspaces::insert( array( 'name' => $name ) );
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * A Log account.
	 *
	 * @param array<string, mixed> $data       label, handle, network_id, workspace_id.
	 * @param array<string, mixed> $publishing connection, char_limit...
	 * @param array<string, mixed> $secrets    server, access_token, identifier, app_password.
	 * @return int
	 */
	protected function account( array $data = array(), array $publishing = array(), array $secrets = array() ): int {
		$data['network_id']   = $data['network_id'] ?? $this->network();
		$data['workspace_id'] = $data['workspace_id'] ?? $this->project();
		$id                   = Accounts::insert(
			array_merge(
				array(
					'label'  => 'Me on the Fediverse',
					'handle' => 'me@example.social',
				),
				$data
			)
		);
		$this->assertIsInt( $id );
		if ( $publishing ) {
			Publishing::set_account( $id, $publishing );
		}
		if ( $secrets ) {
			$this->assertTrue( Accounts::set_connection( $id, $secrets ) );
		}
		return $id;
	}

	/**
	 * A contact with handles.
	 *
	 * @param string                       $name    Name.
	 * @param array<int, array{int, string}> $handles Pairs of network id and handle.
	 * @param string[]                     $aliases Alternative names.
	 * @return int
	 */
	protected function contact( string $name, array $handles = array(), array $aliases = array() ): int {
		$id = Contacts::create( $name, $aliases );
		$this->assertIsInt( $id );
		foreach ( $handles as $pair ) {
			Contacts::add_handle( $id, $pair[0], $pair[1] );
		}
		return $id;
	}

	/**
	 * A broadcast.
	 *
	 * @param string               $text Text.
	 * @param array<string, mixed> $data language, project_id, tags.
	 * @return int
	 */
	protected function broadcast( string $text = 'Hello world', array $data = array() ): int {
		$id = Broadcasts::create( array_merge( array( 'text' => $text ), $data ) );
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * A variant of a broadcast on an account.
	 *
	 * @param int                  $broadcast_id Broadcast id.
	 * @param int                  $account_id   Account id.
	 * @param array<string, mixed> $fields       Fields (Variants::create()).
	 * @return int
	 */
	protected function variant( int $broadcast_id, int $account_id, array $fields = array() ): int {
		$id = Variants::create( $broadcast_id, $account_id, $fields );
		$this->assertIsInt( $id );
		return $id;
	}
}
