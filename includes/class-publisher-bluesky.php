<?php
/**
 * Bluesky publisher (AT Protocol): a login with an app password (`createSession`), pictures as blobs (`uploadBlob`), then
 * the post (`createRecord`). Bluesky links nothing by itself: links, @mentions and #hashtags become facets, with UTF-8
 * byte offsets. One embed per post: pictures (at most four, each under about 1 MB, made smaller when needed), else the
 * link card.
 *
 * Credentials: identifier (handle or e-mail), app_password, server (the PDS, default https://bsky.social).
 *
 * Remote id: the post's `at://` URI.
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
 * AT Protocol.
 *
 * @phpstan-import-type Post from Publisher
 * @phpstan-import-type LinkCard from Publisher
 * @phpstan-import-type Check from Publisher
 * @phpstan-type Session array{accessJwt: string, did: string}
 * @phpstan-type Facet array{index: array{byteStart: int, byteEnd: int}, features: list<array<string, string>>}
 */
final class Publisher_Bluesky extends Publisher {

	/** AT Protocol's limit for app.bsky.embed.images. */
	public const MAX_IMAGES = 4;

	/** The PDS when the account names none. */
	public const DEFAULT_PDS = 'https://bsky.social';

	/** Bluesky refuses a picture blob over 1,000,000 bytes (a link card's thumbnail too): a margin below. */
	public const MAX_BLOB_BYTES = 950000;

	/** Longest hashtag Bluesky takes (graphemes; counted as characters here). */
	private const MAX_TAG = 64;

	/**
	 * A handle in sent text: domain-shaped (at least one dot), at the start, after a space or an opening parenthesis.
	 * Plain text only.
	 */
	private const MENTION_PATTERN = '/(?:^|(?<=[\s(]))@([a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?)+)/';

	/** A web address in plain text. */
	private const LINK_PATTERN = '#https?://[^\s<>"]+#i';

	/** A hashtag in plain text (as Flaghoist Log reads them). */
	private const TAG_PATTERN = '/(?<![\p{L}\p{N}_&\/#])#([\p{L}\p{N}_]*\p{L}[\p{L}\p{N}_]*)/u';

	/**
	 * Sessions of this request, by PDS and identifier (a post and its first comment share one login).
	 *
	 * @var array<string, Session>
	 */
	private array $sessions = array();

	/**
	 * Sends a post.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @param array<string, mixed>  $post        Post.
	 * @phpstan-param Post $post
	 * @return array<string, string> remote_url, remote_id (at:// URI), remote_cid (for the reply).
	 * @throws Publish_Exception On failure.
	 */
	public function publish( array $credentials, array $post ): array {
		[ $pds, $session ] = $this->login( $credentials );

		$record = array(
			'$type'     => 'app.bsky.feed.post',
			'text'      => $post['text'],
			'createdAt' => gmdate( 'Y-m-d\TH:i:s.v\Z' ),
		);
		$facets = $this->facets( $pds, $post['text'] );
		if ( $facets ) {
			$record['facets'] = $facets;
		}
		$language = self::language( $post['language'] );
		if ( '' !== $language ) {
			$record['langs'] = array( $language );
		}

		$images = $this->upload_images( $pds, $session['accessJwt'], array_slice( $post['media'], 0, self::MAX_IMAGES ) );
		if ( $images ) {
			$record['embed'] = array(
				'$type'  => 'app.bsky.embed.images',
				'images' => $images,
			);
		} elseif ( null !== $post['link'] ) {
			$external = $this->external_embed( $pds, $session['accessJwt'], $post['link'] );
			if ( null !== $external ) {
				$record['embed'] = $external;
			}
		}

		return $this->create_record( $pds, $session, $record );
	}

	/**
	 * Bluesky threads replies.
	 *
	 * @return bool
	 */
	public function supports_reply(): bool {
		return true;
	}

	/**
	 * Posts the first comment: a reply whose root and parent are the post.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @param array<string, string> $parent_post What publish() returned (remote_id and remote_cid).
	 * @param string                $text        Comment.
	 * @return array<string, string>
	 * @throws Publish_Exception On failure.
	 */
	public function reply( array $credentials, array $parent_post, string $text ): array {
		if ( empty( $parent_post['remote_id'] ) || empty( $parent_post['remote_cid'] ) ) {
			throw Publish_Exception::because( __( 'The post\'s address on Bluesky is unknown, so no reply can be posted.', 'flaghoist-outbound' ) );
		}
		[ $pds, $session ] = $this->login( $credentials );
		$parent            = array(
			'uri' => $parent_post['remote_id'],
			'cid' => $parent_post['remote_cid'],
		);
		$record            = array(
			'$type'     => 'app.bsky.feed.post',
			'text'      => $text,
			'createdAt' => gmdate( 'Y-m-d\TH:i:s.v\Z' ),
			'reply'     => array(
				'root'   => $parent,
				'parent' => $parent,
			),
		);
		$facets            = $this->facets( $pds, $text );
		if ( $facets ) {
			$record['facets'] = $facets;
		}
		return $this->create_record( $pds, $session, $record );
	}

	/**
	 * Check: a login, which names the account. Posts nothing.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @return Check
	 */
	public function verify( array $credentials ): array {
		$missing = self::missing(
			$credentials,
			array(
				'identifier'   => __( 'identifier', 'flaghoist-outbound' ),
				'app_password' => __( 'app password', 'flaghoist-outbound' ),
			)
		);
		if ( $missing ) {
			return $missing;
		}
		$pds = self::pds( $credentials );
		if ( '' === $pds ) {
			return self::check( 'incomplete', __( 'The PDS address must be a full https address (https://…).', 'flaghoist-outbound' ) );
		}
		$response = self::request(
			'POST',
			$pds . '/xrpc/com.atproto.server.createSession',
			array(
				'timeout' => self::CHECK_TIMEOUT,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => (string) wp_json_encode(
					array(
						'identifier' => $credentials['identifier'],
						'password'   => $credentials['app_password'],
					)
				),
			)
		);
		$failure  = self::check_failure( $response, self::host( $pds ), array( 400, 401, 403 ) );
		if ( null !== $failure ) {
			return $failure;
		}
		$data = is_wp_error( $response ) ? array() : self::json( $response );
		if ( empty( $data['did'] ) ) {
			return self::check( 'unreachable', __( 'That address answered, but not like an AT Protocol server. Check the PDS address (an API host, not a website).', 'flaghoist-outbound' ) );
		}
		// "handle.invalid" is what a PDS says when the handle no longer resolves.
		$handle = strtolower( (string) ( $data['handle'] ?? '' ) );
		$handle = 'handle.invalid' === $handle ? '' : $handle;
		if ( '' === $handle ) {
			return self::check( 'connected', __( 'Connected, but the handle does not resolve right now.', 'flaghoist-outbound' ) );
		}
		return self::check(
			'connected',
			sprintf(
				/* translators: %s: the account's handle or, for a WordPress site, the user's name on that site. */
				__( 'Connected as %s.', 'flaghoist-outbound' ),
				$handle
			),
			$handle,
			'https://bsky.app/profile/' . rawurlencode( $handle )
		);
	}

	// Facets (UTF-8 byte offsets: PHP strings are bytes, and PCRE offsets are byte offsets even with /u).

	/**
	 * Every facet of a text: mentions (handles that resolve to an account), links, hashtags.
	 *
	 * @param string $pds  PDS.
	 * @param string $text Text.
	 * @return list<Facet>
	 */
	private function facets( string $pds, string $text ): array {
		$links    = self::link_facets( $text );
		$mentions = array();
		foreach ( self::mention_spans( $text ) as $span ) {
			$did = self::resolve_handle( $pds, $span['handle'] );
			if ( '' === $did ) {
				Log::log( 'Bluesky handle did not resolve, left as plain text', array( 'handle' => $span['handle'] ) );
				continue;
			}
			$mentions[] = array(
				'index'    => array(
					'byteStart' => $span['start'],
					'byteEnd'   => $span['end'],
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#mention',
						'did'   => $did,
					),
				),
			);
		}
		$all = array_merge( $mentions, $links, self::tag_facets( $text, $links ) );
		usort( $all, static fn( array $a, array $b ): int => $a['index']['byteStart'] <=> $b['index']['byteStart'] );
		return $all;
	}

	/**
	 * Handles written in a text, with their byte span (the @ included).
	 *
	 * @param string $text Text.
	 * @return list<array{handle: string, start: int, end: int}>
	 */
	public static function mention_spans( string $text ): array {
		if ( ! preg_match_all( self::MENTION_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$out = array();
		foreach ( $matches[0] as $i => $match ) {
			$out[] = array(
				'handle' => strtolower( $matches[1][ $i ][0] ),
				'start'  => $match[1],
				'end'    => $match[1] + strlen( $match[0] ),
			);
		}
		return $out;
	}

	/**
	 * Link facets for every web address (sentence punctuation at its end left out).
	 *
	 * @param string $text Text.
	 * @return list<Facet>
	 */
	public static function link_facets( string $text ): array {
		if ( ! preg_match_all( self::LINK_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$out = array();
		foreach ( $matches[0] as $match ) {
			$url = rtrim( $match[0], '.,;:!?\'")]}' );
			if ( ! wp_parse_url( $url, PHP_URL_HOST ) ) {
				continue;
			}
			$out[] = array(
				'index'    => array(
					'byteStart' => $match[1],
					'byteEnd'   => $match[1] + strlen( $url ),
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => $url,
					),
				),
			);
		}
		return $out;
	}

	/**
	 * Tag facets for every hashtag outside the links.
	 *
	 * @param string                           $text  Text.
	 * @param array<int, array<string, mixed>> $taken Facets already there (links), whose spans hold no tag.
	 * @phpstan-param list<Facet> $taken
	 * @return list<Facet>
	 */
	public static function tag_facets( string $text, array $taken = array() ): array {
		if ( ! preg_match_all( self::TAG_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$out = array();
		foreach ( $matches[0] as $i => $match ) {
			$start = $match[1];
			$end   = $start + strlen( $match[0] );
			$tag   = $matches[1][ $i ][0];
			if ( mb_strlen( $tag ) > self::MAX_TAG ) {
				continue;
			}
			foreach ( $taken as $facet ) {
				if ( $start < $facet['index']['byteEnd'] && $end > $facet['index']['byteStart'] ) {
					continue 2;
				}
			}
			$out[] = array(
				'index'    => array(
					'byteStart' => $start,
					'byteEnd'   => $end,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#tag',
						'tag'   => $tag,
					),
				),
			);
		}
		return $out;
	}

	/**
	 * A handle's DID (identity resolution is network-wide, so any PDS answers for any handle).
	 *
	 * @param string $pds    PDS.
	 * @param string $handle Handle, no @.
	 * @return string '' when it does not resolve.
	 */
	private static function resolve_handle( string $pds, string $handle ): string {
		$response = self::request(
			'GET',
			$pds . '/xrpc/com.atproto.identity.resolveHandle?handle=' . rawurlencode( $handle ),
			array( 'timeout' => self::CHECK_TIMEOUT )
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}
		$did = (string) ( self::json( $response )['did'] ?? '' );
		return str_starts_with( $did, 'did:' ) ? $did : '';
	}

	// Requests.

	/**
	 * The PDS address of an account.
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @return string '' when the one given is not usable.
	 */
	private static function pds( array $credentials ): string {
		return self::base_url( ! empty( $credentials['server'] ) ? $credentials['server'] : self::DEFAULT_PDS );
	}

	/**
	 * Logs in (once per request and account).
	 *
	 * @param array<string, string> $credentials Credentials.
	 * @return array{0: string, 1: Session} PDS and session.
	 * @throws Publish_Exception On failure.
	 */
	private function login( array $credentials ): array {
		if ( empty( $credentials['identifier'] ) || empty( $credentials['app_password'] ) ) {
			throw Publish_Exception::because( __( 'This Bluesky account is missing its identifier or app password.', 'flaghoist-outbound' ) );
		}
		$pds = self::pds( $credentials );
		if ( '' === $pds ) {
			throw Publish_Exception::because( __( 'The PDS address must be a full https address (https://…).', 'flaghoist-outbound' ) );
		}
		$key = $pds . '|' . $credentials['identifier'];
		if ( ! isset( $this->sessions[ $key ] ) ) {
			$response = self::send(
				'POST',
				$pds . '/xrpc/com.atproto.server.createSession',
				array(
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => (string) wp_json_encode(
						array(
							'identifier' => $credentials['identifier'],
							'password'   => $credentials['app_password'],
						)
					),
				),
				'Bluesky'
			);
			$data     = self::json( $response );
			if ( empty( $data['accessJwt'] ) || empty( $data['did'] ) ) {
				throw Publish_Exception::because( __( 'The Bluesky login did not return a session.', 'flaghoist-outbound' ) );
			}
			$this->sessions[ $key ] = array(
				'accessJwt' => (string) $data['accessJwt'],
				'did'       => (string) $data['did'],
			);
		}
		return array( $pds, $this->sessions[ $key ] );
	}

	/**
	 * Creates a record and says where it is.
	 *
	 * @param string               $pds     PDS.
	 * @param array<string, mixed> $session Session.
	 * @phpstan-param Session $session
	 * @param array<string, mixed> $record  Record.
	 * @return array<string, string>
	 * @throws Publish_Exception On failure.
	 */
	private function create_record( string $pds, array $session, array $record ): array {
		$response = self::send(
			'POST',
			$pds . '/xrpc/com.atproto.repo.createRecord',
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $session['accessJwt'],
					'Content-Type'  => 'application/json',
				),
				'body'    => (string) wp_json_encode(
					array(
						'repo'       => $session['did'],
						'collection' => 'app.bsky.feed.post',
						'record'     => $record,
					)
				),
			),
			'Bluesky',
			true
		);
		$data     = self::json( $response );
		$uri      = (string) ( $data['uri'] ?? '' );
		if ( '' === $uri || empty( $data['cid'] ) ) {
			throw self::unclear_answer( 'Bluesky' );
		}
		$rkey = substr( $uri, (int) strrpos( $uri, '/' ) + 1 );
		return array(
			'remote_url' => esc_url_raw( sprintf( 'https://bsky.app/profile/%1$s/post/%2$s', $session['did'], rawurlencode( $rkey ) ) ),
			'remote_id'  => $uri,
			'remote_cid' => (string) $data['cid'],
		);
	}

	/**
	 * Uploads pictures; answers the embed's images, each with its alt text.
	 *
	 * @param string                            $pds    PDS.
	 * @param string                            $jwt    Access token.
	 * @param list<array{id: int, alt: string}> $media  Pictures.
	 * @return list<array{image: array<mixed>, alt: string}>
	 * @throws Publish_Exception On failure.
	 */
	private function upload_images( string $pds, string $jwt, array $media ): array {
		$images = array();
		foreach ( $media as $picture ) {
			$prepared = self::prepare_image( $picture['id'] );
			if ( null === $prepared ) {
				$exception = Publish_Exception::because(
					sprintf(
						/* translators: %d: attachment id. */
						__( 'Picture %d is too large for Bluesky and could not be made smaller. Use a smaller version.', 'flaghoist-outbound' ),
						$picture['id']
					)
				);
				// The same file fails the same way next time.
				$exception->review = true;
				throw $exception;
			}
			$images[] = array(
				'image' => self::upload_blob( $pds, $jwt, $prepared['bytes'], $prepared['mime'] ),
				'alt'   => self::cut( $picture['alt'], 1000 ),
			);
		}
		return $images;
	}

	/**
	 * One blob upload (the raw file as the body).
	 *
	 * @param string $pds   PDS.
	 * @param string $jwt   Access token.
	 * @param string $bytes File.
	 * @param string $mime  Its type.
	 * @return array<mixed> The blob reference.
	 * @throws Publish_Exception On failure.
	 */
	private static function upload_blob( string $pds, string $jwt, string $bytes, string $mime ): array {
		$response = self::send(
			'POST',
			$pds . '/xrpc/com.atproto.repo.uploadBlob',
			array(
				'timeout' => self::UPLOAD_TIMEOUT,
				'headers' => array(
					'Authorization' => 'Bearer ' . $jwt,
					'Content-Type'  => $mime,
				),
				'body'    => $bytes,
			),
			'Bluesky'
		);
		$blob     = self::json( $response )['blob'] ?? null;
		if ( ! is_array( $blob ) || ! $blob ) {
			throw Publish_Exception::because( __( 'The Bluesky picture upload gave an unexpected answer.', 'flaghoist-outbound' ) );
		}
		return $blob;
	}

	/**
	 * A picture's bytes under Bluesky's limit: as it is when it fits, else saved again as a smaller JPEG until it does.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return array{bytes: string, mime: string}|null Null when it cannot be made small enough.
	 * @throws Publish_Exception When the file is gone.
	 */
	public static function prepare_image( int $attachment_id ): ?array {
		$file = self::file( $attachment_id );
		if ( (int) filesize( $file['path'] ) <= self::MAX_BLOB_BYTES ) {
			try {
				return array(
					'bytes' => self::bytes( $file['path'] ),
					'mime'  => $file['mime'],
				);
			} catch ( Publish_Exception $e ) {
				return null;
			}
		}
		foreach ( array( array( 2000, 85 ), array( 1600, 75 ), array( 1200, 70 ), array( 1000, 60 ), array( 800, 50 ) ) as $attempt ) {
			$editor = wp_get_image_editor( $file['path'] );
			if ( is_wp_error( $editor ) ) {
				return null;
			}
			$editor->resize( $attempt[0], $attempt[0], false ); // Only ever shrinks; an error means "already smaller".
			$editor->set_quality( $attempt[1] );
			$temp  = wp_tempnam( 'flaghoist-outbound-bluesky.jpg' );
			$saved = $editor->save( $temp, 'image/jpeg' );
			if ( is_wp_error( $saved ) || empty( $saved['path'] ) ) {
				wp_delete_file( $temp );
				continue;
			}
			$bytes = null;
			if ( (int) filesize( $saved['path'] ) <= self::MAX_BLOB_BYTES ) {
				try {
					$bytes = self::bytes( $saved['path'] );
				} catch ( Publish_Exception $e ) {
					$bytes = null;
				}
			}
			wp_delete_file( $saved['path'] );
			wp_delete_file( $temp );
			if ( null !== $bytes ) {
				return array(
					'bytes' => $bytes,
					'mime'  => 'image/jpeg',
				);
			}
		}
		return null;
	}

	/**
	 * The link card as an external embed: address, title, description and its picture as a thumbnail. A thumbnail that
	 * cannot be uploaded is left out (a rate limit is not: nothing was posted yet, so the send is retried).
	 *
	 * @param string               $pds  PDS.
	 * @param string               $jwt  Access token.
	 * @param array<string, mixed> $card Card.
	 * @phpstan-param LinkCard $card
	 * @return array<string, mixed>|null
	 * @throws Publish_Exception On a rate limit.
	 */
	private function external_embed( string $pds, string $jwt, array $card ): ?array {
		$url = Log::clean_url( $card['url'] );
		if ( '' === $url ) {
			return null;
		}
		$title    = trim( wp_strip_all_tags( $card['title'] ) );
		$external = array(
			'uri'         => $url,
			'title'       => self::cut( '' !== $title ? $title : self::host( $url ), 300 ),
			'description' => self::cut( wp_strip_all_tags( $card['description'] ), 1000 ),
		);
		if ( $card['image_id'] > 0 && 'attachment' === get_post_type( $card['image_id'] ) ) {
			try {
				$prepared = self::prepare_image( $card['image_id'] );
				if ( null !== $prepared ) {
					$external['thumb'] = self::upload_blob( $pds, $jwt, $prepared['bytes'], $prepared['mime'] );
				}
			} catch ( Publish_Exception $e ) {
				if ( $e->rate_limited ) {
					throw $e;
				}
				Log::log( 'Bluesky link card picture not uploaded; the card goes without it', array( 'message' => $e->getMessage() ) );
			}
		}
		return array(
			'$type'    => 'app.bsky.embed.external',
			'external' => $external,
		);
	}

	/**
	 * A language tag as a post's `langs` takes it.
	 *
	 * @param string $language Code.
	 * @return string
	 */
	private static function language( string $language ): string {
		$language = str_replace( '_', '-', trim( $language ) );
		return 1 === preg_match( '/^[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*$/', $language ) ? $language : '';
	}
}
