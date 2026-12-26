<?php
/**
 * A publisher sends one variant to one protocol (the `publisher` of the account's Flaghoist Log network): Fediverse,
 * Bluesky, LinkedIn, Facebook Pages, WordPress sites. It receives the account's credentials and the post, ready to send
 * (mentions resolved), and answers with where the post went, or throws a Publish_Exception. Retries, review and the
 * timeline entry are the Scheduler's and the Sender's business, never a publisher's.
 *
 * Requests: an address the owner typed (a Fediverse server, a Bluesky PDS, a WordPress site) goes through
 * `wp_safe_remote_request()` and must be https (a token goes along); fixed platform hosts through `wp_remote_request()`.
 * Requests carrying a token never follow redirects (the token would follow them to another host).
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are plain text for a log line, e-mails and the variant's error line; never printed as HTML.

/**
 * Base publisher.
 *
 * @phpstan-type Picture array{id: int, alt: string}
 * @phpstan-type LinkCard array{url: string, title: string, description: string, image_id: int}
 * @phpstan-type Post array{text: string, title: string, media: list<Picture>, link: LinkCard|null, video_url: string, language: string, key: string, variant_id?: int}
 * @phpstan-type Check array{state: string, message: string, handle?: string, profile_url?: string}
 */
abstract class Publisher {

	/** Most pictures one post may carry (0: no limit). */
	public const MAX_IMAGES = 0;

	/** Seconds allowed for a post or a comment. */
	protected const TIMEOUT = 30;

	/** Seconds allowed for an upload. */
	protected const UPLOAD_TIMEOUT = 60;

	/** Seconds allowed for a check ("Test connection"). */
	protected const CHECK_TIMEOUT = 15;

	/**
	 * Sends a post.
	 *
	 * @param array<string, string> $credentials The account's credentials (Publishing::credentials()).
	 * @param array<string, mixed>  $post        text (mentions resolved), title, media (id, alt), link card, video_url,
	 *                                           language (code or ''), key (a stable id of this variant, for platforms
	 *                                           that refuse a repeated request), variant_id (for publishers that keep
	 *                                           what they uploaded across retries).
	 * @phpstan-param Post $post
	 * @return array<string, string> remote_url, remote_id, and remote_local_id (or other keys reply() needs).
	 * @throws Publish_Exception On any failure.
	 */
	abstract public function publish( array $credentials, array $post ): array;

	/**
	 * Whether the publisher can post a first comment (a reply to its own post).
	 *
	 * @return bool
	 */
	public function supports_reply(): bool {
		return false;
	}

	// phpcs:disable Squiz.Commenting.FunctionComment.InvalidNoReturn -- the base refuses; publishers that take comments return.
	/**
	 * Posts a first comment under a post this publisher just sent.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @param array<string, string> $parent_post What publish() returned for the post.
	 * @param string                $text        Comment, mentions resolved.
	 * @return array<string, string> remote_url, remote_id.
	 * @throws Publish_Exception Always, unless a publisher overrides it.
	 */
	public function reply( array $credentials, array $parent_post, string $text ): array {
		unset( $credentials, $parent_post, $text );
		throw Publish_Exception::because( __( 'This network does not take a first comment.', 'flaghoist-outbound' ) );
	}
	// phpcs:enable Squiz.Commenting.FunctionComment.InvalidNoReturn

	/**
	 * Checks the credentials with one read-only request (or a login): never posts.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @return Check state: connected, auth_failed, unreachable, incomplete or unsupported.
	 */
	public function verify( array $credentials ): array {
		unset( $credentials );
		return self::check( 'unsupported', __( 'This kind of account cannot be tested yet.', 'flaghoist-outbound' ) );
	}

	// Helpers for publishers.

	/**
	 * A check result.
	 *
	 * @param string $state       State.
	 * @param string $message     Plain text, never a secret.
	 * @param string $handle      The account's handle, when the platform said.
	 * @param string $profile_url The account's page, when the platform said.
	 * @return Check
	 */
	protected static function check( string $state, string $message, string $handle = '', string $profile_url = '' ): array {
		$out = array(
			'state'   => $state,
			'message' => $message,
		);
		if ( '' !== $handle ) {
			$out['handle'] = $handle;
		}
		if ( '' !== $profile_url ) {
			$out['profile_url'] = esc_url_raw( $profile_url );
		}
		return $out;
	}

	/**
	 * A check result for the fields missing, or null when none is.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @param array<string, string> $labels      Field => label, for every field needed.
	 * @return Check|null
	 */
	protected static function missing( array $credentials, array $labels ): ?array {
		$missing = array();
		foreach ( $labels as $field => $label ) {
			if ( empty( $credentials[ $field ] ) ) {
				$missing[] = $label;
			}
		}
		if ( ! $missing ) {
			return null;
		}
		return self::check(
			'incomplete',
			sprintf(
				/* translators: %s: list of missing fields, separated by commas. */
				__( 'Missing: %s.', 'flaghoist-outbound' ),
				implode( ', ', $missing )
			)
		);
	}

	/**
	 * Turns a failed check request into a result, or null when the answer was a success.
	 *
	 * @param array<string, mixed>|WP_Error $response   Response.
	 * @param string                        $service    Platform or site name.
	 * @param int[]                         $auth_codes HTTP codes meaning "credentials refused".
	 * @return Check|null
	 */
	protected static function check_failure( $response, string $service, array $auth_codes = array( 401, 403 ) ): ?array {
		if ( is_wp_error( $response ) ) {
			return self::check(
				'unreachable',
				sprintf(
					/* translators: 1: platform or site name, 2: the error. */
					__( 'Could not reach %1$s: %2$s', 'flaghoist-outbound' ),
					$service,
					$response->get_error_message()
				)
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return null;
		}
		if ( in_array( $code, $auth_codes, true ) ) {
			return self::check(
				'auth_failed',
				sprintf(
					/* translators: 1: platform or site name, 2: HTTP status code. */
					__( '%1$s refused these credentials (HTTP %2$d). Enter them again; until a test passes, nothing is sent to this account.', 'flaghoist-outbound' ),
					$service,
					$code
				)
			);
		}
		if ( 429 === $code ) {
			return self::check(
				'unreachable',
				sprintf(
					/* translators: %s: platform or site name. */
					__( '%s is limiting requests right now. Wait a few minutes and test again.', 'flaghoist-outbound' ),
					$service
				)
			);
		}
		if ( $code >= 300 && $code < 400 ) {
			return self::check(
				'unreachable',
				sprintf(
					/* translators: 1: platform or site name, 2: web address. */
					__( '%1$s redirects to %2$s. Enter that address instead.', 'flaghoist-outbound' ),
					$service,
					esc_url_raw( Publish_Exception::header( $response, 'location' ) )
				)
			);
		}
		return self::check(
			'unreachable',
			sprintf(
				/* translators: 1: platform or site name, 2: HTTP status code. */
				__( '%1$s answered with an unexpected error (HTTP %2$d). The address may be wrong, or the server may be having trouble.', 'flaghoist-outbound' ),
				$service,
				$code
			)
		);
	}

	/**
	 * An address the owner typed, as the base of API requests: https, a host, no trailing slash.
	 *
	 * @param string $address Address.
	 * @return string '' when it is not one.
	 */
	protected static function base_url( string $address ): string {
		$address = untrailingslashit( trim( $address ) );
		if ( '' === $address ) {
			return '';
		}
		$parts = wp_parse_url( $address );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || empty( $parts['host'] ) || isset( $parts['query'] ) || isset( $parts['user'] ) ) {
			return '';
		}
		return $address;
	}

	/**
	 * Like base_url(), but throws when the address is not usable.
	 *
	 * @param string $address Address.
	 * @return string
	 * @throws Publish_Exception When it is not an https address.
	 */
	protected static function require_base_url( string $address ): string {
		$base = self::base_url( $address );
		if ( '' === $base ) {
			throw Publish_Exception::because( __( 'The account\'s server address must be a full https address (https://…).', 'flaghoist-outbound' ) );
		}
		return $base;
	}

	/**
	 * The host of an address, for messages.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	protected static function host( string $url ): string {
		return (string) wp_parse_url( $url, PHP_URL_HOST );
	}

	/**
	 * One request. Never follows redirects.
	 *
	 * @param string               $method GET, POST, PUT.
	 * @param string               $url    Address.
	 * @param array<string, mixed> $args   HTTP API arguments.
	 * @param bool                 $safe   Whether the address came from the owner or an answer (wp_safe_remote_request).
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function request( string $method, string $url, array $args = array(), bool $safe = true ) {
		$args = array_merge(
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'user-agent'  => Plugin::user_agent(),
			),
			$args,
			array( 'method' => $method )
		);
		return $safe ? wp_safe_remote_request( $url, $args ) : wp_remote_request( $url, $args );
	}

	/**
	 * One request that must succeed (2xx).
	 *
	 * @param string               $method  Method.
	 * @param string               $url     Address.
	 * @param array<string, mixed> $args    HTTP API arguments.
	 * @param string               $service Platform or site name for messages.
	 * @param bool                 $creates   Whether this request creates the post (a timeout there: outcome unknown).
	 * @param bool                 $safe    See request().
	 * @return array<string, mixed>
	 * @throws Publish_Exception On no answer or a refusal.
	 */
	protected static function send( string $method, string $url, array $args, string $service, bool $creates = false, bool $safe = true ): array {
		$response = self::request( $method, $url, $args, $safe );
		if ( is_wp_error( $response ) ) {
			throw Publish_Exception::from_error( $response, $creates );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			throw Publish_Exception::from_response( $response, $service, $creates );
		}
		return $response;
	}

	/**
	 * A JSON answer as an array (empty when it is not JSON).
	 *
	 * @param array<string, mixed> $response Response.
	 * @return array<mixed>
	 */
	protected static function json( array $response ): array {
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Thrown when the post was accepted (2xx) but the answer does not say where it is: it may be live, so it is never
	 * retried.
	 *
	 * @param string $service Platform or site name.
	 * @return Publish_Exception
	 */
	protected static function unclear_answer( string $service ): Publish_Exception {
		$exception = Publish_Exception::because(
			sprintf(
				/* translators: %s: platform or site name. */
				__( '%s accepted the request but did not say where the post is.', 'flaghoist-outbound' ),
				$service
			)
		);
		$exception->outcome_unknown = true;
		return $exception;
	}

	/**
	 * A local picture's file.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return array{path: string, mime: string, name: string}
	 * @throws Publish_Exception When the file is gone (for example removed by a media offload): a person must act, a
	 *                           retry never brings it back.
	 */
	protected static function file( int $attachment_id ): array {
		$path = get_attached_file( $attachment_id );
		if ( ! is_string( $path ) || '' === $path || ! is_readable( $path ) ) {
			$exception = Publish_Exception::because(
				sprintf(
					/* translators: %d: attachment id. */
					__( 'Picture %d is missing from the media library: remove it from the post or upload it again.', 'flaghoist-outbound' ),
					$attachment_id
				)
			);
			$exception->review = true;
			throw $exception;
		}
		$mime = (string) get_post_mime_type( $attachment_id );
		return array(
			'path' => $path,
			'mime' => '' !== $mime ? $mime : 'application/octet-stream',
			'name' => sanitize_file_name( wp_basename( $path ) ),
		);
	}

	/**
	 * A local file's bytes.
	 *
	 * @param string $path Path.
	 * @return string
	 * @throws Publish_Exception When it cannot be read.
	 */
	protected static function bytes( string $path ): string {
		$bytes = Files::read( $path );
		if ( null === $bytes ) {
			throw Publish_Exception::because( __( 'A picture could not be read from the media library.', 'flaghoist-outbound' ) );
		}
		return $bytes;
	}

	/**
	 * A multipart/form-data body (the HTTP API has no helper for file uploads).
	 *
	 * @param array<string, string>                                          $fields Text fields.
	 * @param array{field: string, path: string, mime: string, name: string} $file   The file.
	 * @return array{body: string, type: string} Body and Content-Type header.
	 * @throws Publish_Exception When the file cannot be read.
	 */
	protected static function multipart( array $fields, array $file ): array {
		$boundary = 'flaghoist' . wp_generate_password( 24, false );
		$body     = '';
		foreach ( $fields as $name => $value ) {
			$body .= '--' . $boundary . "\r\n";
			$body .= 'Content-Disposition: form-data; name="' . $name . "\"\r\n\r\n";
			$body .= $value . "\r\n";
		}
		$body .= '--' . $boundary . "\r\n";
		$body .= 'Content-Disposition: form-data; name="' . $file['field'] . '"; filename="' . str_replace( '"', '', $file['name'] ) . "\"\r\n";
		$body .= 'Content-Type: ' . $file['mime'] . "\r\n\r\n";
		$body .= self::bytes( $file['path'] ) . "\r\n";
		$body .= '--' . $boundary . "--\r\n";
		return array(
			'body' => $body,
			'type' => 'multipart/form-data; boundary=' . $boundary,
		);
	}

	/**
	 * Text cut to a length (characters).
	 *
	 * @param string $text Text.
	 * @param int    $max  Length.
	 * @return string
	 */
	protected static function cut( string $text, int $max ): string {
		return mb_substr( trim( $text ), 0, $max );
	}
}
