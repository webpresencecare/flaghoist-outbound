<?php
/**
 * Fediverse publisher: the Mastodon client API (`/api/v1/statuses`, `/api/v1/media`, `verify_credentials`), which
 * Mastodon and its forks, Friendica, Akkoma, Pleroma and GoToSocial all offer.
 *
 * Credentials: server (the instance's address), access_token.
 *
 * Remote id: the status's ActivityPub `uri` (the same on every server, so an import of an export finds it); local id:
 * the numeric status id this server's API needs for a reply.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are plain text for a log line, e-mails and the variant's error line; never printed as HTML.

/**
 * Mastodon-compatible servers.
 *
 * @phpstan-import-type Post from Publisher
 * @phpstan-import-type Check from Publisher
 */
final class Publisher_Fediverse extends Publisher {

	/** Most pictures a status may carry (Mastodon refuses a fifth with HTTP 422). */
	public const MAX_IMAGES = 4;

	/** Name in messages. */
	private const SERVICE = 'Fediverse';

	/**
	 * Sends a status, its pictures uploaded first (with their alt text).
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @param array<string, mixed>  $post        Post.
	 * @phpstan-param Post $post
	 * @return array<string, string>
	 * @throws Publish_Exception On failure.
	 */
	public function publish( array $credentials, array $post ): array {
		[ $base, $token ] = self::connection( $credentials );

		$media_ids = array();
		foreach ( array_slice( $post['media'], 0, self::MAX_IMAGES ) as $picture ) {
			$media_ids[] = self::upload( $base, $token, $picture['id'], $picture['alt'] );
		}

		$body = array( 'status' => $post['text'] );
		if ( $media_ids ) {
			$body['media_ids'] = $media_ids;
		}
		$language = self::language( $post['language'] );
		if ( '' !== $language ) {
			$body['language'] = $language;
		}
		$headers = array( 'Authorization' => 'Bearer ' . $token );
		if ( '' !== $post['key'] ) {
			// Mastodon answers a repeated request with the same key with the status it already made (for an hour).
			$headers['Idempotency-Key'] = $post['key'];
		}
		$response = self::send(
			'POST',
			$base . '/api/v1/statuses',
			array(
				'headers' => $headers,
				'body'    => $body,
			),
			self::host( $base ),
			true
		);
		return self::status( $response );
	}

	/**
	 * Mastodon-compatible servers thread a reply with `in_reply_to_id`.
	 *
	 * @return bool
	 */
	public function supports_reply(): bool {
		return true;
	}

	/**
	 * Posts the first comment: a reply to the status (its server-local id).
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @param array<string, string> $parent_post What publish() returned.
	 * @param string                $text        Comment.
	 * @return array<string, string>
	 * @throws Publish_Exception On failure.
	 */
	public function reply( array $credentials, array $parent_post, string $text ): array {
		$parent_id = (string) ( $parent_post['remote_local_id'] ?? '' );
		if ( '' === $parent_id ) {
			throw Publish_Exception::because( __( 'The post\'s id on its server is unknown, so no reply can be posted.', 'flaghoist-outbound' ) );
		}
		[ $base, $token ] = self::connection( $credentials );
		$response         = self::send(
			'POST',
			$base . '/api/v1/statuses',
			array(
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
				'body'    => array(
					'status'         => $text,
					'in_reply_to_id' => $parent_id,
				),
			),
			self::host( $base ),
			true
		);
		return self::status( $response );
	}

	/**
	 * Read-only check: verify_credentials, which names the account.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @return Check
	 */
	public function verify( array $credentials ): array {
		$missing = self::missing(
			$credentials,
			array(
				'server'       => __( 'server address', 'flaghoist-outbound' ),
				'access_token' => __( 'access token', 'flaghoist-outbound' ),
			)
		);
		if ( $missing ) {
			return $missing;
		}
		$base = self::base_url( $credentials['server'] );
		if ( '' === $base ) {
			return self::check( 'incomplete', __( 'The server address must be a full https address (https://…).', 'flaghoist-outbound' ) );
		}
		$response = self::request(
			'GET',
			$base . '/api/v1/accounts/verify_credentials',
			array(
				'timeout' => self::CHECK_TIMEOUT,
				'headers' => array( 'Authorization' => 'Bearer ' . $credentials['access_token'] ),
			)
		);
		$failure  = self::check_failure( $response, self::host( $base ) );
		if ( null !== $failure ) {
			return $failure;
		}
		$data = is_wp_error( $response ) ? array() : self::json( $response );
		$acct = ltrim( (string) ( $data['acct'] ?? '' ), '@' );
		if ( '' === $acct ) {
			$acct = (string) ( $data['username'] ?? '' );
		}
		if ( '' === $acct ) {
			return self::check( 'connected', __( 'Connected, but the server did not say which account this is.', 'flaghoist-outbound' ) );
		}
		// A local account comes as "user"; the full handle adds the server.
		$handle = str_contains( $acct, '@' ) ? $acct : $acct . '@' . self::host( $base );
		return self::check(
			'connected',
			sprintf(
				/* translators: %s: the account's handle or, for a WordPress site, the user's name on that site. */
				__( 'Connected as %s.', 'flaghoist-outbound' ),
				$handle
			),
			$handle,
			(string) ( $data['url'] ?? '' )
		);
	}

	/**
	 * Server address and token, checked.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @return array{0: string, 1: string}
	 * @throws Publish_Exception When one is missing.
	 */
	private static function connection( array $credentials ): array {
		if ( empty( $credentials['server'] ) || empty( $credentials['access_token'] ) ) {
			throw Publish_Exception::because( __( 'This Fediverse account is missing its server address or access token.', 'flaghoist-outbound' ) );
		}
		return array( self::require_base_url( $credentials['server'] ), $credentials['access_token'] );
	}

	/**
	 * Uploads a picture with its description (alt text).
	 *
	 * @param string $base          Server.
	 * @param string $token         Token.
	 * @param int    $attachment_id Attachment id.
	 * @param string $alt           Alt text.
	 * @return string The server's media id.
	 * @throws Publish_Exception On failure.
	 */
	private static function upload( string $base, string $token, int $attachment_id, string $alt ): string {
		$file      = self::file( $attachment_id );
		$fields    = '' !== $alt ? array( 'description' => self::cut( $alt, 1500 ) ) : array();
		$multipart = self::multipart( $fields, array_merge( $file, array( 'field' => 'file' ) ) );
		$response  = self::send(
			'POST',
			$base . '/api/v1/media',
			array(
				'timeout' => self::UPLOAD_TIMEOUT,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => $multipart['type'],
				),
				'body'    => $multipart['body'],
			),
			self::host( $base )
		);
		$data      = self::json( $response );
		if ( empty( $data['id'] ) ) {
			throw Publish_Exception::because( __( 'The Fediverse server\'s picture upload gave an unexpected answer.', 'flaghoist-outbound' ) );
		}
		return (string) $data['id'];
	}

	/**
	 * Where a new status is.
	 *
	 * @param array<string, mixed> $response Response.
	 * @return array<string, string>
	 * @throws Publish_Exception When the answer does not say.
	 */
	private static function status( array $response ): array {
		$data = self::json( $response );
		if ( empty( $data['id'] ) ) {
			throw self::unclear_answer( self::SERVICE );
		}
		$uri = (string) ( $data['uri'] ?? '' );
		return array(
			'remote_url'      => esc_url_raw( (string) ( $data['url'] ?? $uri ) ),
			'remote_id'       => '' !== $uri ? $uri : (string) $data['id'],
			'remote_local_id' => (string) $data['id'],
		);
	}

	/**
	 * A language code as the API takes it (ISO 639: the part before a region).
	 *
	 * @param string $language Code.
	 * @return string
	 */
	private static function language( string $language ): string {
		$code = strtolower( (string) strtok( $language, '-_' ) );
		return 1 === preg_match( '/^[a-z]{2,3}$/', $code ) ? $code : '';
	}
}
