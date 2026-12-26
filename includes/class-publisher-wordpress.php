<?php
/**
 * WordPress sites publisher: a post on another WordPress site through its REST API (`/wp-json/wp/v2/posts`), signed in
 * with an application password. The text goes as paragraph blocks; the first picture becomes the featured image, the
 * others image blocks after the text.
 *
 * Credentials: server (the site's address, https), identifier (the user name), app_password (an application password
 * made on that site).
 *
 * Remote id: the post's id on that site.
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
 * WordPress sites.
 *
 * @phpstan-import-type Post from Publisher
 * @phpstan-import-type Check from Publisher
 */
final class Publisher_WordPress extends Publisher {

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
		[ $base, $auth ] = self::connection( $credentials );
		$service         = self::host( $base );

		$content  = Log::text_to_blocks( $post['text'] );
		$featured = 0;
		$variant  = (int) ( $post['variant_id'] ?? 0 );
		$uploaded = self::uploaded( $variant, $base );
		foreach ( $post['media'] as $index => $picture ) {
			// A retry reuses the pictures an earlier try already put on the site.
			$media = $uploaded[ $picture['id'] ] ?? null;
			if ( null === $media ) {
				$media                      = self::upload( $base, $auth, $picture['id'], $picture['alt'] );
				$uploaded[ $picture['id'] ] = $media;
				self::remember_uploaded( $variant, $base, $uploaded );
			}
			if ( 0 === $index ) {
				$featured = $media['id'];
				continue;
			}
			$content .= self::image_block( $media['id'], $media['url'], $picture['alt'] );
		}

		$title = trim( $post['title'] );
		$body  = array(
			'title'   => '' !== $title ? $title : wp_trim_words( $post['text'], 10, '…' ),
			'content' => $content,
			'status'  => 'publish',
		);
		if ( $featured > 0 ) {
			$body['featured_media'] = $featured;
		}
		$response = self::send(
			'POST',
			$base . '/wp-json/wp/v2/posts',
			array(
				'headers' => array(
					'Authorization' => $auth,
					'Content-Type'  => 'application/json',
				),
				'body'    => (string) wp_json_encode( $body ),
			),
			$service,
			true
		);
		$data     = self::json( $response );
		if ( empty( $data['id'] ) || empty( $data['link'] ) ) {
			throw self::unclear_answer( $service );
		}
		self::remember_uploaded( $variant, $base, array() );
		// The post's number is only unique on its own site: two sites of one network key both have a post 1234. Its
		// GUID (else its address) is unique everywhere.
		$guid = is_array( $data['guid'] ?? null ) ? (string) ( $data['guid']['rendered'] ?? '' ) : '';
		return array(
			'remote_url' => esc_url_raw( (string) $data['link'] ),
			'remote_id'  => '' !== $guid ? $guid : (string) $data['link'],
		);
	}

	/**
	 * The pictures a variant already uploaded to a site (an earlier try that failed after its uploads).
	 *
	 * @param int    $variant_id Variant id (0: none).
	 * @param string $base       Site.
	 * @return array<int, array{id: int, url: string}> Local attachment id => the picture there.
	 */
	private static function uploaded( int $variant_id, string $base ): array {
		$raw  = $variant_id > 0 ? (string) get_post_meta( $variant_id, Variants::META_REMOTE_MEDIA, true ) : '';
		$data = '' !== $raw ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || ( $data['site'] ?? '' ) !== $base || ! is_array( $data['media'] ?? null ) ) {
			return array();
		}
		$out = array();
		foreach ( $data['media'] as $local => $remote ) {
			if ( is_array( $remote ) && (int) ( $remote['id'] ?? 0 ) > 0 ) {
				$out[ (int) $local ] = array(
					'id'  => (int) $remote['id'],
					'url' => esc_url_raw( (string) ( $remote['url'] ?? '' ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Keeps the pictures uploaded so far (an empty list forgets them: the post went out).
	 *
	 * @param int                                     $variant_id Variant id (0: none).
	 * @param string                                  $base       Site.
	 * @param array<int, array{id: int, url: string}> $media      Local attachment id => the picture there.
	 * @return void
	 */
	private static function remember_uploaded( int $variant_id, string $base, array $media ): void {
		if ( $variant_id <= 0 ) {
			return;
		}
		if ( ! $media ) {
			delete_post_meta( $variant_id, Variants::META_REMOTE_MEDIA );
			return;
		}
		update_post_meta(
			$variant_id,
			Variants::META_REMOTE_MEDIA,
			wp_slash(
				(string) wp_json_encode(
					array(
						'site'  => $base,
						'media' => $media,
					)
				)
			)
		);
	}

	/**
	 * Read-only check: who the application password signs in as.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @return Check
	 */
	public function verify( array $credentials ): array {
		$missing = self::missing(
			$credentials,
			array(
				'server'       => __( 'site address', 'flaghoist-outbound' ),
				'identifier'   => __( 'user name', 'flaghoist-outbound' ),
				'app_password' => __( 'application password', 'flaghoist-outbound' ),
			)
		);
		if ( $missing ) {
			return $missing;
		}
		$base = self::base_url( $credentials['server'] );
		if ( '' === $base ) {
			return self::check( 'incomplete', __( 'The site address must be a full https address (https://…).', 'flaghoist-outbound' ) );
		}
		$response = self::request(
			'GET',
			$base . '/wp-json/wp/v2/users/me',
			array(
				'timeout' => self::CHECK_TIMEOUT,
				'headers' => array( 'Authorization' => self::basic( $credentials ) ),
			)
		);
		$failure  = self::check_failure( $response, self::host( $base ) );
		if ( null !== $failure ) {
			return $failure;
		}
		$data = is_wp_error( $response ) ? array() : self::json( $response );
		$name = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
		if ( '' === $name ) {
			return self::check( 'connected', __( 'Connected.', 'flaghoist-outbound' ) );
		}
		return self::check(
			'connected',
			sprintf(
				/* translators: %s: the account's handle or, for a WordPress site, the user's name on that site. */
				__( 'Connected as %s.', 'flaghoist-outbound' ),
				$name
			),
			'',
			(string) ( $data['link'] ?? '' )
		);
	}

	/**
	 * Site address and the Authorization header, checked.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @return array{0: string, 1: string}
	 * @throws Publish_Exception When one is missing.
	 */
	private static function connection( array $credentials ): array {
		if ( empty( $credentials['server'] ) || empty( $credentials['identifier'] ) || empty( $credentials['app_password'] ) ) {
			throw Publish_Exception::because( __( 'This WordPress site account is missing its address, user name or application password.', 'flaghoist-outbound' ) );
		}
		return array( self::require_base_url( $credentials['server'] ), self::basic( $credentials ) );
	}

	/**
	 * The Basic authorization header of an application password.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @return string
	 */
	private static function basic( array $credentials ): string {
		return 'Basic ' . base64_encode( $credentials['identifier'] . ':' . $credentials['app_password'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication is base64 by definition.
	}

	/**
	 * Uploads a picture to the site's media library, its alt text with it.
	 *
	 * @param string $base          Site.
	 * @param string $auth          Authorization header.
	 * @param int    $attachment_id Attachment id.
	 * @param string $alt           Alt text.
	 * @return array{id: int, url: string}
	 * @throws Publish_Exception On failure.
	 */
	private static function upload( string $base, string $auth, int $attachment_id, string $alt ): array {
		$file = self::file( $attachment_id );
		$url  = $base . '/wp-json/wp/v2/media';
		$alt  = self::cut( $alt, 1000 );
		if ( '' !== $alt ) {
			// The body is the file itself, so the alt text goes as a query argument (the REST API reads both).
			$url = add_query_arg( 'alt_text', rawurlencode( $alt ), $url );
		}
		$response = self::send(
			'POST',
			$url,
			array(
				'timeout' => self::UPLOAD_TIMEOUT,
				'headers' => array(
					'Authorization'       => $auth,
					'Content-Type'        => $file['mime'],
					'Content-Disposition' => 'attachment; filename="' . str_replace( '"', '', $file['name'] ) . '"',
				),
				'body'    => self::bytes( $file['path'] ),
			),
			self::host( $base )
		);
		$data     = self::json( $response );
		$id       = (int) ( $data['id'] ?? 0 );
		if ( $id <= 0 ) {
			throw Publish_Exception::because(
				sprintf(
					/* translators: %s: site name. */
					__( 'The picture upload to %s gave an unexpected answer.', 'flaghoist-outbound' ),
					self::host( $base )
				)
			);
		}
		return array(
			'id'  => $id,
			'url' => esc_url_raw( (string) ( $data['source_url'] ?? '' ) ),
		);
	}

	/**
	 * An image block for a picture on the other site.
	 *
	 * @param int    $id  Its id there.
	 * @param string $url Its address.
	 * @param string $alt Alt text.
	 * @return string Block markup.
	 */
	private static function image_block( int $id, string $url, string $alt ): string {
		if ( '' === $url ) {
			return '';
		}
		return '<!-- wp:image ' . wp_json_encode(
			array(
				'id'       => $id,
				'sizeSlug' => 'full',
			)
		) . ' --><figure class="wp-block-image size-full"><img src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->';
	}
}
