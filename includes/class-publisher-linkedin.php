<?php
/**
 * LinkedIn publisher: the Posts API (`/rest/posts`) with the `LinkedIn-Version` header, pictures through the Images API
 * (initialize, then upload the bytes), the first comment through the Social Actions API.
 *
 * Credentials: access_token (scope w_member_social, or the organization's), author_urn (urn:li:person:… or
 * urn:li:organization:…: the API needs it, the token does not say it).
 *
 * Not yet tried against a real account: LinkedIn's app registration needs a public https address. Written from
 * LinkedIn's published API; comments may need more API access than posts.
 *
 * Remote id: the post's URN.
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
 * LinkedIn.
 *
 * @phpstan-import-type Post from Publisher
 */
final class Publisher_LinkedIn extends Publisher {

	/** LinkedIn's limit for a multi-image post. */
	public const MAX_IMAGES = 9;

	/** API host. */
	public const API_BASE = 'https://api.linkedin.com';

	/** LinkedIn-Version (YYYYMM; each lives about a year): filter `flaghoist_outbound_linkedin_api_version`. */
	public const API_VERSION = '202609';

	/** Name in messages. */
	private const SERVICE = 'LinkedIn';

	/**
	 * Sends a post.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @param array<string, mixed>  $post        Post.
	 * @phpstan-param Post $post
	 * @return array<string, string>
	 * @throws Publish_Exception On failure.
	 */
	public function publish( array $credentials, array $post ): array {
		[ $token, $author ] = self::connection( $credentials );

		$images = array();
		foreach ( array_slice( $post['media'], 0, self::MAX_IMAGES ) as $picture ) {
			$image = array( 'id' => self::upload_image( $token, $author, $picture['id'] ) );
			$alt   = self::cut( $picture['alt'], 1000 );
			if ( '' !== $alt ) {
				$image['altText'] = $alt;
			}
			$images[] = $image;
		}

		$record = array(
			'author'                    => $author,
			'commentary'                => self::escape_little_text( $post['text'] ),
			'visibility'                => 'PUBLIC',
			'distribution'              => array(
				'feedDistribution'               => 'MAIN_FEED',
				'targetEntities'                 => array(),
				'thirdPartyDistributionChannels' => array(),
			),
			'lifecycleState'            => 'PUBLISHED',
			'isReshareDisabledByAuthor' => false,
		);
		if ( 1 === count( $images ) ) {
			$record['content'] = array( 'media' => $images[0] );
		} elseif ( count( $images ) > 1 ) {
			$record['content'] = array( 'multiImage' => array( 'images' => $images ) );
		}

		$response = self::send(
			'POST',
			self::API_BASE . '/rest/posts',
			array(
				'headers' => self::headers( $token ),
				'body'    => (string) wp_json_encode( $record ),
			),
			self::SERVICE,
			true,
			false
		);
		// The new post's URN comes in a header; the body is empty.
		$urn = Publish_Exception::header( $response, 'x-restli-id' );
		if ( '' === $urn ) {
			throw self::unclear_answer( self::SERVICE );
		}
		return array(
			'remote_url' => 'https://www.linkedin.com/feed/update/' . rawurlencode( $urn ) . '/',
			'remote_id'  => $urn,
		);
	}

	/**
	 * LinkedIn takes comments.
	 *
	 * @return bool
	 */
	public function supports_reply(): bool {
		return true;
	}

	/**
	 * Posts the first comment.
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
			throw Publish_Exception::because( __( 'The post\'s id on LinkedIn is unknown, so no comment can be posted.', 'flaghoist-outbound' ) );
		}
		[ $token, $author ] = self::connection( $credentials );
		$response           = self::send(
			'POST',
			self::API_BASE . '/rest/socialActions/' . rawurlencode( $parent ) . '/comments',
			array(
				'headers' => self::headers( $token ),
				'body'    => (string) wp_json_encode(
					array(
						'actor'   => $author,
						'object'  => $parent,
						'message' => array( 'text' => $text ),
					)
				),
			),
			self::SERVICE,
			true,
			false
		);
		$comment            = Publish_Exception::header( $response, 'x-restli-id' );
		if ( '' === $comment ) {
			$comment = (string) ( self::json( $response )['id'] ?? '' );
		}
		if ( '' === $comment ) {
			$unclear = self::unclear_answer( self::SERVICE );
			throw $unclear;
		}
		// A comment has no address of its own: it shows under the post.
		return array(
			'remote_url' => 'https://www.linkedin.com/feed/update/' . rawurlencode( $parent ) . '/',
			'remote_id'  => $comment,
		);
	}

	/**
	 * Escapes text for `commentary`, which LinkedIn reads as its "little" text format: every reserved character needs a
	 * backslash, or the post is cut or refused there. A # starting a word stays (a hashtag); @ is escaped (a little
	 * mention needs a URN, so handles go as text).
	 *
	 * @param string $text Plain text.
	 * @return string
	 */
	public static function escape_little_text( string $text ): string {
		return (string) preg_replace( '/([|{}@\[\]()<>\\\\*_~]|#(?![\p{L}\p{N}_])|(?<=\S)#)/u', '\\\\$1', $text );
	}

	/**
	 * Token and author, checked.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @return array{0: string, 1: string}
	 * @throws Publish_Exception When one is missing.
	 */
	private static function connection( array $credentials ): array {
		if ( empty( $credentials['access_token'] ) || empty( $credentials['author_urn'] ) ) {
			throw Publish_Exception::because( __( 'This LinkedIn account is missing its access token or author URN.', 'flaghoist-outbound' ) );
		}
		return array( $credentials['access_token'], $credentials['author_urn'] );
	}

	/**
	 * Headers of every LinkedIn request.
	 *
	 * @param string $token Token.
	 * @return array<string, string>
	 */
	private static function headers( string $token ): array {
		/**
		 * Filters the LinkedIn API version (YYYYMM) sent with every request.
		 *
		 * @param string $version Version.
		 */
		$version = apply_filters( 'flaghoist_outbound_linkedin_api_version', self::API_VERSION );
		return array(
			'Authorization'             => 'Bearer ' . $token,
			'Content-Type'              => 'application/json',
			'LinkedIn-Version'          => is_string( $version ) && '' !== $version ? $version : self::API_VERSION,
			'X-Restli-Protocol-Version' => '2.0.0',
		);
	}

	/**
	 * Uploads a picture: initialize (an upload address and the image URN), then the bytes.
	 *
	 * @param string $token         Token.
	 * @param string $author        Author URN (owns the picture).
	 * @param int    $attachment_id Attachment id.
	 * @return string Image URN.
	 * @throws Publish_Exception On failure.
	 */
	private static function upload_image( string $token, string $author, int $attachment_id ): string {
		$file     = self::file( $attachment_id );
		$response = self::send(
			'POST',
			self::API_BASE . '/rest/images?action=initializeUpload',
			array(
				'headers' => self::headers( $token ),
				'body'    => (string) wp_json_encode( array( 'initializeUploadRequest' => array( 'owner' => $author ) ) ),
			),
			self::SERVICE,
			false,
			false
		);
		$value    = self::json( $response )['value'] ?? array();
		$upload   = is_array( $value ) ? (string) ( $value['uploadUrl'] ?? '' ) : '';
		$urn      = is_array( $value ) ? (string) ( $value['image'] ?? '' ) : '';
		if ( '' === $urn || 'https' !== wp_parse_url( $upload, PHP_URL_SCHEME ) || '' === self::host( $upload ) ) {
			throw Publish_Exception::because( __( 'LinkedIn\'s picture upload gave an unexpected answer.', 'flaghoist-outbound' ) );
		}
		// The upload address comes from LinkedIn's answer: checked like an address someone typed.
		self::send(
			'PUT',
			$upload,
			array(
				'timeout' => self::UPLOAD_TIMEOUT,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => $file['mime'],
				),
				'body'    => self::bytes( $file['path'] ),
			),
			self::SERVICE
		);
		return $urn;
	}
}
