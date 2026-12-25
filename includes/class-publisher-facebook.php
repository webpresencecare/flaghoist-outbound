<?php
/**
 * Facebook publisher: the Graph API, posting as a Page (Facebook lets no app post on a personal profile). Pictures are
 * uploaded first as unpublished Page photos (the file itself, so the site need not be public), then attached to the post.
 * Graph sometimes answers HTTP 200 with an error in the body: every answer is read for one.
 *
 * Credentials: access_token (the Page's own long-lived token, not a user token), page_id.
 *
 * Not yet tried against a real Page: a Page token needs a registered Meta app. Written from Meta's published API.
 *
 * Remote id: the Graph post id.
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
 * Facebook Pages.
 *
 * @phpstan-import-type Post from Publisher
 * @phpstan-import-type Check from Publisher
 */
final class Publisher_Facebook extends Publisher {

	/** Graph API version (each lives about two years): filter `flaghoist_outbound_facebook_api_version`. */
	public const API_VERSION = 'v26.0';

	/** Graph's rate limit error codes (application, user, Page, custom). */
	private const RATE_LIMIT_CODES = array( 4, 17, 32, 613 );

	/** Graph's error codes for a token that expired or was revoked. */
	private const TOKEN_CODES = array( 102, 190, 463, 467 );

	/** Name in messages. */
	private const SERVICE = 'Facebook';

	/**
	 * Sends a post to the Page.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @param array<string, mixed>  $post        Post.
	 * @phpstan-param Post $post
	 * @return array<string, string>
	 * @throws Publish_Exception On failure.
	 */
	public function publish( array $credentials, array $post ): array {
		[ $token, $page ] = self::connection( $credentials );

		$photos = array();
		foreach ( $post['media'] as $picture ) {
			$photos[] = array( 'media_fbid' => self::upload_photo( $token, $page, $picture['id'], $picture['alt'] ) );
		}
		$body = array(
			'message'      => $post['text'],
			'access_token' => $token,
		);
		if ( $photos ) {
			$body['attached_media'] = (string) wp_json_encode( $photos );
		}
		$data = self::graph( '/' . rawurlencode( $page ) . '/feed', array( 'body' => $body ), true );
		$id   = (string) ( $data['id'] ?? '' );
		if ( '' === $id ) {
			throw self::unclear_answer( self::SERVICE );
		}
		return array(
			'remote_url' => 'https://www.facebook.com/' . rawurlencode( $id ),
			'remote_id'  => $id,
		);
	}

	/**
	 * Facebook takes comments.
	 *
	 * @return bool
	 */
	public function supports_reply(): bool {
		return true;
	}

	/**
	 * Posts the first comment, as the Page.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @param array<string, string> $parent_post What publish() returned.
	 * @param string                $text        Comment.
	 * @return array<string, string>
	 * @throws Publish_Exception On failure.
	 */
	public function reply( array $credentials, array $parent_post, string $text ): array {
		$parent = (string) ( $parent_post['remote_id'] ?? '' );
		if ( '' === $parent ) {
			throw Publish_Exception::because( __( 'The post\'s id on Facebook is unknown, so no comment can be posted.', 'flaghoist-outbound' ) );
		}
		[ $token ] = self::connection( $credentials );
		$data      = self::graph(
			'/' . rawurlencode( $parent ) . '/comments',
			array(
				'body' => array(
					'message'      => $text,
					'access_token' => $token,
				),
			),
			true
		);
		$id        = (string) ( $data['id'] ?? '' );
		if ( '' === $id ) {
			$unclear = self::unclear_answer( self::SERVICE );
			throw $unclear;
		}
		return array(
			'remote_url' => 'https://www.facebook.com/' . rawurlencode( $parent ) . '?comment_id=' . rawurlencode( $id ),
			'remote_id'  => $id,
		);
	}

	/**
	 * Read-only check: /me with the token. A Page token answers as the Page, so this also proves the token belongs to the
	 * Page id given (a personal token, or another Page's, is named as such).
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @return Check
	 */
	public function verify( array $credentials ): array {
		$missing = self::missing(
			$credentials,
			array(
				'page_id'      => __( 'Page ID', 'flaghoist-outbound' ),
				'access_token' => __( 'Page access token', 'flaghoist-outbound' ),
			)
		);
		if ( $missing ) {
			return $missing;
		}
		$response = self::request(
			'GET',
			self::api_base() . '/me?fields=id,name,link,category',
			array(
				'timeout' => self::CHECK_TIMEOUT,
				'headers' => array( 'Authorization' => 'Bearer ' . $credentials['access_token'] ),
			),
			false
		);
		if ( is_wp_error( $response ) ) {
			return self::check_failure( $response, self::SERVICE ) ?? self::check( 'unreachable', $response->get_error_message() );
		}
		$data  = self::json( $response );
		$error = is_array( $data['error'] ?? null ) ? $data['error'] : null;
		if ( null !== $error ) {
			$code    = (int) ( $error['code'] ?? 0 );
			$message = sanitize_text_field( (string) ( $error['message'] ?? '' ) );
			if ( 100 === $code && false !== stripos( $message, '(User)' ) ) {
				return self::check( 'auth_failed', __( 'This is a personal (user) access token, not the Page\'s own token. Use the token that "me/accounts" lists next to the Page.', 'flaghoist-outbound' ) );
			}
			if ( in_array( $code, self::TOKEN_CODES, true ) ) {
				return self::check(
					'auth_failed',
					sprintf(
						/* translators: %s: Facebook's own error message. */
						__( 'Facebook refused this token (expired or revoked): %s Make a new long-lived Page access token and enter it again.', 'flaghoist-outbound' ),
						$message
					)
				);
			}
			return self::check(
				'auth_failed',
				sprintf(
					/* translators: %s: Facebook's own error message. */
					__( 'Facebook refused the check: %s', 'flaghoist-outbound' ),
					$message
				)
			);
		}
		$failure = self::check_failure( $response, self::SERVICE );
		if ( null !== $failure ) {
			return $failure;
		}
		$id   = (string) ( $data['id'] ?? '' );
		$name = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
		if ( '' === $id ) {
			return self::check( 'connected', __( 'Connected, but Facebook did not say which Page this is.', 'flaghoist-outbound' ) );
		}
		if ( $credentials['page_id'] !== $id ) {
			return self::check(
				'auth_failed',
				sprintf(
					/* translators: 1: Page name, 2: the Page id the token belongs to, 3: the Page id of the account. */
					__( 'This token belongs to the Page "%1$s" (ID %2$s), but the account\'s Page ID is %3$s. Correct the Page ID, or use that Page\'s own token.', 'flaghoist-outbound' ),
					$name,
					$id,
					$credentials['page_id']
				)
			);
		}
		return self::check(
			'connected',
			sprintf(
				/* translators: 1: Page name, 2: Page id. */
				__( 'Connected as the Page "%1$s" (ID %2$s).', 'flaghoist-outbound' ),
				$name,
				$id
			),
			'',
			(string) ( $data['link'] ?? '' )
		);
	}

	/**
	 * Token and Page id, checked.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @return array{0: string, 1: string}
	 * @throws Publish_Exception When one is missing.
	 */
	private static function connection( array $credentials ): array {
		if ( empty( $credentials['access_token'] ) || empty( $credentials['page_id'] ) ) {
			throw Publish_Exception::because( __( 'This Facebook account is missing its Page ID or Page access token.', 'flaghoist-outbound' ) );
		}
		return array( $credentials['access_token'], $credentials['page_id'] );
	}

	/**
	 * The Graph API's base address.
	 *
	 * @return string
	 */
	private static function api_base(): string {
		/**
		 * Filters the Graph API version (for example v26.0).
		 *
		 * @param string $version Version.
		 */
		$version = apply_filters( 'flaghoist_outbound_facebook_api_version', self::API_VERSION );
		return 'https://graph.facebook.com/' . rawurlencode( is_string( $version ) && '' !== $version ? $version : self::API_VERSION );
	}

	/**
	 * One POST to Graph that must succeed, read for an error even when the status is 200.
	 *
	 * @param string               $path  Path after the version.
	 * @param array<string, mixed> $args  HTTP API arguments.
	 * @param bool                 $creates Whether it creates the post.
	 * @return array<mixed> The answer.
	 * @throws Publish_Exception On failure.
	 */
	private static function graph( string $path, array $args, bool $creates = false ): array {
		$response = self::request( 'POST', self::api_base() . $path, $args, false );
		if ( is_wp_error( $response ) ) {
			throw Publish_Exception::from_error( $response, $creates );
		}
		$code  = (int) wp_remote_retrieve_response_code( $response );
		$data  = self::json( $response );
		$error = is_array( $data['error'] ?? null ) ? $data['error'] : null;
		if ( null === $error && $code >= 200 && $code < 300 ) {
			return $data;
		}
		if ( null === $error ) {
			throw Publish_Exception::from_response( $response, self::SERVICE, $creates );
		}
		$exception = Publish_Exception::because(
			sprintf(
				/* translators: 1: HTTP status code, 2: Facebook's own error message. */
				__( 'Facebook answered with HTTP %1$d: %2$s', 'flaghoist-outbound' ),
				$code,
				sanitize_text_field( (string) ( $error['message'] ?? '' ) )
			)
		);
		if ( 429 === $code || in_array( (int) ( $error['code'] ?? 0 ), self::RATE_LIMIT_CODES, true ) ) {
			$exception->rate_limited = true;
			$exception->retry_after  = Publish_Exception::retry_after( $response );
		} elseif ( $creates && $code >= 500 ) {
			// Graph's "unknown error" on /feed can come after the post was made: never retried.
			$exception->outcome_unknown = true;
		} elseif ( $creates && in_array( $code, Publish_Exception::FINAL_REFUSALS, true ) ) {
			$exception->review = true;
		}
		throw $exception;
	}

	/**
	 * Uploads a picture as an unpublished Page photo (with its alt text).
	 *
	 * @param string $token         Page token.
	 * @param string $page          Page id.
	 * @param int    $attachment_id Attachment id.
	 * @param string $alt           Alt text.
	 * @return string Photo id.
	 * @throws Publish_Exception On failure.
	 */
	private static function upload_photo( string $token, string $page, int $attachment_id, string $alt ): string {
		$file   = self::file( $attachment_id );
		$fields = array(
			'published'    => 'false',
			'access_token' => $token,
		);
		$alt    = self::cut( $alt, 1000 );
		if ( '' !== $alt ) {
			$fields['alt_text_custom'] = $alt;
		}
		$multipart = self::multipart( $fields, array_merge( $file, array( 'field' => 'source' ) ) );
		$data      = self::graph(
			'/' . rawurlencode( $page ) . '/photos',
			array(
				'timeout' => self::UPLOAD_TIMEOUT,
				'headers' => array( 'Content-Type' => $multipart['type'] ),
				'body'    => $multipart['body'],
			)
		);
		$id        = (string) ( $data['id'] ?? '' );
		if ( '' === $id ) {
			throw Publish_Exception::because( __( 'The Facebook picture upload gave an unexpected answer.', 'flaghoist-outbound' ) );
		}
		return $id;
	}
}
