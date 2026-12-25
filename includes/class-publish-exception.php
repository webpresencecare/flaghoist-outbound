<?php
/**
 * A failed send, as a publisher reports it: whether it was a rate limit (and how long to wait), and whether the post may
 * have gone out anyway (then it is never retried: a person checks).
 *
 * Messages are plain text for the variant's error line, the log and e-mails; they never hold a secret.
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
 * Thrown by publishers.
 */
final class Publish_Exception extends \Exception {

	/** Longest part of a platform's answer kept in a message. */
	private const BODY_LENGTH = 300;

	/**
	 * Whether the platform refused because of a rate limit (HTTP 429 or the platform's own code).
	 *
	 * @var bool
	 */
	public bool $rate_limited = false;

	/**
	 * Seconds to wait before trying again, when the platform said.
	 *
	 * @var int|null
	 */
	public ?int $retry_after = null;

	/**
	 * Whether the post may be live despite the failure (a timeout on the final request): never retried.
	 *
	 * @var bool
	 */
	public bool $outcome_unknown = false;

	/**
	 * Whether a person must act (a missing picture, a refusal no retry can change): never retried, goes to review.
	 *
	 * @var bool
	 */
	public bool $review = false;

	/** Answers to the request that creates the post that a retry never changes: review instead. */
	public const FINAL_REFUSALS = array( 400, 401, 403, 404, 422 );

	/** Answers to the request that creates the post where the post may have been made anyway (a gateway gave up). */
	private const UNKNOWN_CODES = array( 502, 504, 524 );

	/** The cURL errors that prove nothing reached the platform (DNS, connection refused, TLS handshake). */
	private const NOT_SENT_CURL = array( 6, 7, 35 );

	/**
	 * A failure with a plain message.
	 *
	 * @param string $message Plain text.
	 * @return self
	 */
	public static function because( string $message ): self {
		return new self( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text for a log line and e-mails, never printed as HTML.
	}

	/**
	 * A request that got no answer. On the final request (the one that creates the post) any transport error means the
	 * post may be live (a reset or an empty reply can come after the platform saved it), except the errors that prove
	 * the request never reached the platform: unknown host, connection refused, TLS handshake.
	 *
	 * @param WP_Error $error The HTTP API's error.
	 * @param bool     $creates Whether it was the request that creates the post.
	 * @return self
	 */
	public static function from_error( WP_Error $error, bool $creates = false ): self {
		$exception = self::because( $error->get_error_message() );
		if ( $creates ) {
			$curl                       = preg_match( '/curl error (\d+)/i', $error->get_error_message(), $m ) ? (int) $m[1] : 0;
			$exception->outcome_unknown = ! in_array( $curl, self::NOT_SENT_CURL, true );
		}
		return $exception;
	}

	/**
	 * A platform's refusal (any answer outside 2xx).
	 *
	 * @param array<string, mixed> $response The HTTP API's response.
	 * @param string               $service  Platform name for the message.
	 * @param bool                 $creates    Whether it was the request that creates the post (a gateway timeout there
	 *                                       may hide a post that went out).
	 * @return self
	 */
	public static function from_response( array $response, string $service, bool $creates = false ): self {
		$code     = (int) wp_remote_retrieve_response_code( $response );
		$location = self::header( $response, 'location' );
		if ( $code >= 300 && $code < 400 && '' !== $location ) {
			$exception = self::because(
				sprintf(
					/* translators: 1: platform or site name, 2: HTTP status code, 3: web address. */
					__( '%1$s answered with a redirect (HTTP %2$d) to %3$s. Enter that address in the account instead.', 'flaghoist-outbound' ),
					$service,
					$code,
					esc_url_raw( $location )
				)
			);
		} else {
			$exception = self::because(
				sprintf(
					/* translators: 1: platform or site name, 2: HTTP status code, 3: the start of the platform's answer. */
					__( '%1$s answered with HTTP %2$d: %3$s', 'flaghoist-outbound' ),
					$service,
					$code,
					self::short_body( (string) wp_remote_retrieve_body( $response ) )
				)
			);
		}
		if ( 429 === $code ) {
			$exception->rate_limited = true;
			$exception->retry_after  = self::retry_after( $response );
		}
		if ( $creates ) {
			// A gateway gave up waiting: the platform behind it may have created the post.
			$exception->outcome_unknown = in_array( $code, self::UNKNOWN_CODES, true );
			// A refusal of the post itself (bad request, token revoked, not found, too many pictures): retrying cannot help.
			$exception->review = in_array( $code, self::FINAL_REFUSALS, true );
		}
		return $exception;
	}

	/**
	 * The wait a platform asked for: Retry-After (seconds or a date), else RateLimit-Reset (a Unix time).
	 *
	 * @param array<string, mixed> $response Response.
	 * @return int|null Seconds.
	 */
	public static function retry_after( array $response ): ?int {
		$header = trim( self::header( $response, 'retry-after' ) );
		if ( '' !== $header ) {
			if ( ctype_digit( $header ) ) {
				return max( 1, (int) $header );
			}
			$time = strtotime( $header );
			if ( false !== $time ) {
				return max( 1, $time - time() );
			}
		}
		$reset = trim( self::header( $response, 'ratelimit-reset' ) );
		if ( '' !== $reset && ctype_digit( $reset ) ) {
			$reset = (int) $reset;
			// Either a Unix time or (some servers) seconds from now.
			return max( 1, $reset > 1000000000 ? $reset - time() : $reset );
		}
		return null;
	}

	/**
	 * One header of an answer ('' when absent; the last one when it came several times).
	 *
	 * @param array<string, mixed> $response Response.
	 * @param string               $name     Header name, lowercase.
	 * @return string
	 */
	public static function header( array $response, string $name ): string {
		$value = wp_remote_retrieve_header( $response, $name );
		if ( is_array( $value ) ) {
			$value = (string) end( $value );
		}
		return trim( $value );
	}

	/**
	 * The start of an answer, as plain text on one line.
	 *
	 * @param string $body Body.
	 * @return string
	 */
	private static function short_body( string $body ): string {
		$text = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $body ) ) );
		return mb_strlen( $text ) > self::BODY_LENGTH ? mb_substr( $text, 0, self::BODY_LENGTH ) . '…' : $text;
	}
}
