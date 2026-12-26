<?php
/**
 * Publishers: the registry, "Test connection" states, what each platform receives, Bluesky's facets (UTF-8 byte
 * offsets), rate limits and unknown outcomes.
 *
 * `https://bsky.social` here is Bluesky's own server, the publisher's default (Publisher_Bluesky::DEFAULT_PDS); the
 * handles are invented names on reserved domains. No request leaves the tests: Sending_TestCase::fake_http() answers
 * every one, and one that no route expects fails the test.
 *
 * @package Flaghoist\Outbound
 */

require_once __DIR__ . '/includes/class-sending-testcase.php';
require_once __DIR__ . '/includes/class-test-custom-publisher.php';

use Flaghoist\Outbound\Publish_Exception;
use Flaghoist\Outbound\Publisher;
use Flaghoist\Outbound\Publisher_Bluesky;
use Flaghoist\Outbound\Publisher_Facebook;
use Flaghoist\Outbound\Publisher_Fediverse;
use Flaghoist\Outbound\Publisher_LinkedIn;
use Flaghoist\Outbound\Publisher_WordPress;
use Flaghoist\Outbound\Publishers;
use Flaghoist\Outbound\Publishing;
use Flaghoist\Outbound\Variants;

/**
 * @covers \Flaghoist\Outbound\Publishers
 * @covers \Flaghoist\Outbound\Publisher
 * @covers \Flaghoist\Outbound\Publish_Exception
 */
class PublishersTest extends Sending_TestCase {

	/**
	 * A post as the Sender builds it.
	 *
	 * @param array<string, mixed> $changes Fields to change.
	 * @return array<string, mixed>
	 */
	private function post( array $changes = array() ): array {
		return array_merge(
			array(
				'text'      => 'Hello',
				'title'     => '',
				'media'     => array(),
				'link'      => null,
				'video_url' => '',
				'language'  => '',
				'key'       => 'test-key',
			),
			$changes
		);
	}

	// Registry.

	public function test_each_protocol_has_its_publisher(): void {
		$this->assertInstanceOf( Publisher_Fediverse::class, Publishers::for_protocol( 'fediverse' ) );
		$this->assertInstanceOf( Publisher_Bluesky::class, Publishers::for_protocol( 'bluesky' ) );
		$this->assertInstanceOf( Publisher_LinkedIn::class, Publishers::for_protocol( 'linkedin' ) );
		$this->assertInstanceOf( Publisher_Facebook::class, Publishers::for_protocol( 'facebook' ) );
		$this->assertInstanceOf( Publisher_WordPress::class, Publishers::for_protocol( 'wordpress' ) ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- the protocol key.
		$this->assertNull( Publishers::for_protocol( '' ) );
		$this->assertNull( Publishers::for_protocol( 'carrier-pigeon' ) );
	}

	public function test_the_filter_adds_publishers_and_drops_what_is_not_one(): void {
		$filter = static function ( array $classes ): array {
			$classes['custom'] = Test_Custom_Publisher::class;
			$classes['broken'] = stdClass::class;
			return $classes;
		};
		add_filter( 'flaghoist_outbound_publishers', $filter );
		$this->assertInstanceOf( Test_Custom_Publisher::class, Publishers::for_protocol( 'custom' ) );
		$this->assertNull( Publishers::for_protocol( 'broken' ) );
		$this->assertSame( 2, Publishers::max_images( 'custom' ) );
		remove_filter( 'flaghoist_outbound_publishers', $filter );
	}

	public function test_max_images(): void {
		$this->assertSame( 4, Publishers::max_images( 'bluesky' ) );
		$this->assertSame( 9, Publishers::max_images( 'linkedin' ) );
		$this->assertSame( 4, Publishers::max_images( 'fediverse' ), 'Mastodon refuses a fifth picture.' );
		$this->assertSame( 0, Publishers::max_images( 'nothing' ) );
	}

	public function test_the_publisher_follows_the_protocol_not_the_network_key(): void {
		$network = $this->network(
			array(
				'network_key' => 'my-pds',
				'label'       => 'My PDS',
				'publisher'   => 'bluesky',
			)
		);
		$account = $this->account(
			array(
				'label'      => 'On my PDS',
				'network_id' => $network,
			)
		);
		$this->assertInstanceOf( Publisher_Bluesky::class, Publishers::for_account( $account ) );
	}

	// Test connection.

	public function test_verify_connected_saves_the_state_and_time(): void {
		$account = $this->fedi_account( array( 'status' => '' ) );
		$this->route(
			'GET',
			'https://social.example/api/v1/accounts/verify_credentials',
			$this->answer(
				200,
				array(
					'acct' => 'me',
					'url'  => 'https://social.example/@me',
				)
			)
		);
		$result = Publishers::verify( $account );
		$this->assertSame( 'connected', $result['state'] );
		$this->assertSame( 'me@social.example', $result['handle'] );
		$this->assertSame( 'https://social.example/@me', $result['profile_url'] );
		$this->assertStringNotContainsString( 'secret-token', $result['message'] );
		$settings = Publishing::account( $account );
		$this->assertSame( 'connected', $settings['status'] );
		$this->assertNotSame( '', $settings['connected_at'] );
		$this->assertSame( array(), $this->requests_to( 'POST', 'https://social.example' ) );
	}

	public function test_verify_refused_credentials(): void {
		$account = $this->fedi_account();
		$this->route( 'GET', 'https://social.example/api/v1/accounts/verify_credentials', $this->answer( 401, array( 'error' => 'The access token is invalid' ) ) );
		$this->assertSame( 'auth_failed', Publishers::verify( $account )['state'] );
		$this->assertSame( 'auth_failed', Publishing::account( $account )['status'] );
	}

	public function test_verify_unreachable(): void {
		$account = $this->fedi_account();
		$this->route( 'GET', 'https://social.example/', new WP_Error( 'http_request_failed', 'Could not resolve host' ) );
		$this->assertSame( 'unreachable', Publishers::verify( $account )['state'] );
		$this->assertSame( 'unreachable', Publishing::account( $account )['status'] );
	}

	public function test_verify_incomplete(): void {
		$account = $this->account( array( 'label' => 'No token' ), array( 'connection' => 'automated' ), array( 'server' => 'https://social.example' ) );
		$result  = Publishers::verify( $account );
		$this->assertSame( 'incomplete', $result['state'] );
		$this->assertStringContainsString( 'access token', $result['message'] );
		$this->assertSame( 'incomplete', Publishing::account( $account )['status'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_verify_refuses_an_http_address_without_a_request(): void {
		$result = ( new Publisher_Fediverse() )->verify(
			array(
				'server'       => 'http://social.example',
				'access_token' => 'secret-token',
			)
		);
		$this->assertSame( 'incomplete', $result['state'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_verify_a_network_without_publisher(): void {
		$account = $this->manual_account();
		$this->assertSame( 'unsupported', Publishers::verify( $account )['state'] );
		$this->assertSame( '', Publishing::account( $account )['status'] );
	}

	public function test_verify_bluesky(): void {
		$account = $this->account(
			array(
				'label'      => 'Sky',
				'handle'     => 'me.example',
				'network_id' => $this->bluesky(),
			),
			array( 'connection' => 'automated' ),
			array(
				'identifier'   => 'me.example',
				'app_password' => 'xxxx-xxxx-xxxx-xxxx',
			)
		);
		$this->route(
			'POST',
			'https://bsky.social/xrpc/com.atproto.server.createSession',
			$this->answer(
				200,
				array(
					'did'       => 'did:plc:abc',
					'handle'    => 'me.example',
					'accessJwt' => 'jwt',
				)
			),
			1
		);
		$this->route( 'POST', 'https://bsky.social/xrpc/com.atproto.server.createSession', $this->answer( 401, array( 'error' => 'AuthenticationRequired' ) ), 1 );
		$ok = Publishers::verify( $account );
		$this->assertSame( 'connected', $ok['state'] );
		$this->assertSame( 'me.example', $ok['handle'] );
		$this->assertSame( 'auth_failed', Publishers::verify( $account )['state'] );
	}

	public function test_verify_facebook_names_a_token_of_another_page(): void {
		$publisher   = new Publisher_Facebook();
		$credentials = array(
			'access_token' => 'page-token',
			'page_id'      => '42',
		);
		$this->route(
			'GET',
			'https://graph.facebook.com/',
			$this->answer(
				200,
				array(
					'id'   => '7',
					'name' => 'Other Page',
				)
			),
			1
		);
		$this->route(
			'GET',
			'https://graph.facebook.com/',
			$this->answer(
				200,
				array(
					'id'   => '42',
					'name' => 'My Page',
					'link' => 'https://www.facebook.com/mypage',
				)
			),
			1
		);
		$wrong = $publisher->verify( $credentials );
		$this->assertSame( 'auth_failed', $wrong['state'] );
		$this->assertStringContainsString( 'Other Page', $wrong['message'] );
		$right = $publisher->verify( $credentials );
		$this->assertSame( 'connected', $right['state'] );
		// The token goes in a header, never in the address.
		foreach ( $this->requests as $request ) {
			$this->assertStringNotContainsString( 'page-token', $request['url'] );
		}
	}

	// Errors.

	public function test_retry_after_seconds_and_dates(): void {
		$this->assertSame( 30, Publish_Exception::retry_after( $this->answer( 429, '', array( 'retry-after' => '30' ) ) ) );
		$date = gmdate( 'D, d M Y H:i:s', time() + 120 ) . ' GMT';
		$wait = Publish_Exception::retry_after( $this->answer( 429, '', array( 'retry-after' => $date ) ) );
		$this->assertEqualsWithDelta( 120, $wait, 3 );
		$this->assertEqualsWithDelta( 45, Publish_Exception::retry_after( $this->answer( 429, '', array( 'ratelimit-reset' => (string) ( time() + 45 ) ) ) ), 2 );
		$this->assertNull( Publish_Exception::retry_after( $this->answer( 429 ) ) );
	}

	public function test_a_timeout_is_an_unknown_outcome_only_on_the_final_request(): void {
		$error = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		$this->assertTrue( Publish_Exception::from_error( $error, true )->outcome_unknown );
		$this->assertFalse( Publish_Exception::from_error( $error, false )->outcome_unknown );
	}

	public function test_on_the_final_request_only_errors_that_prove_nothing_was_sent_are_retried(): void {
		foreach ( array( 'cURL error 52: Empty reply from server', 'cURL error 56: Recv failure: Connection reset by peer', 'Something odd happened' ) as $message ) {
			$this->assertTrue( Publish_Exception::from_error( new WP_Error( 'http_request_failed', $message ), true )->outcome_unknown, $message );
			$this->assertFalse( Publish_Exception::from_error( new WP_Error( 'http_request_failed', $message ), false )->outcome_unknown, $message );
		}
		foreach ( array( 'cURL error 6: Could not resolve host: social.example', 'cURL error 7: Failed to connect', 'cURL error 35: TLS connect error' ) as $message ) {
			$this->assertFalse( Publish_Exception::from_error( new WP_Error( 'http_request_failed', $message ), true )->outcome_unknown, $message );
		}
	}

	public function test_answers_to_the_final_request_that_mean_unknown_or_review(): void {
		foreach ( array( 502, 504, 524 ) as $code ) {
			$this->assertTrue( Publish_Exception::from_response( $this->answer( $code, 'Bad gateway' ), 'X', true )->outcome_unknown, (string) $code );
			$this->assertFalse( Publish_Exception::from_response( $this->answer( $code, 'Bad gateway' ), 'X', false )->outcome_unknown, (string) $code );
		}
		$this->assertFalse( Publish_Exception::from_response( $this->answer( 500, 'Oops' ), 'X', true )->outcome_unknown );
		foreach ( array( 400, 401, 403, 404, 422 ) as $code ) {
			$exception = Publish_Exception::from_response( $this->answer( $code, 'No' ), 'X', true );
			$this->assertTrue( $exception->review, (string) $code );
			$this->assertFalse( $exception->outcome_unknown, (string) $code );
			$this->assertFalse( Publish_Exception::from_response( $this->answer( $code, 'No' ), 'X', false )->review, (string) $code );
		}
		$this->assertFalse( Publish_Exception::from_response( $this->answer( 429, 'Slow' ), 'X', true )->review );
	}

	public function test_facebook_graph_error_on_the_feed_is_unknown_or_review(): void {
		$credentials = array(
			'access_token' => 'page-token',
			'page_id'      => '42',
		);
		$graph_error = array(
			'error' => array(
				'code'    => 1,
				'message' => 'An unknown error occurred',
			),
		);
		$this->route( 'POST', 'https://graph.facebook.com/', $this->answer( 500, $graph_error ), 1 );
		try {
			( new Publisher_Facebook() )->publish( $credentials, $this->post() );
			$this->fail( 'No exception.' );
		} catch ( Publish_Exception $e ) {
			$this->assertTrue( $e->outcome_unknown, 'A 5xx on /feed may come after the post was made.' );
		}
		$this->route( 'POST', 'https://graph.facebook.com/', $this->answer( 400, $graph_error ), 1 );
		try {
			( new Publisher_Facebook() )->publish( $credentials, $this->post() );
			$this->fail( 'No exception.' );
		} catch ( Publish_Exception $e ) {
			$this->assertTrue( $e->review );
			$this->assertFalse( $e->outcome_unknown );
		}
	}

	public function test_a_missing_picture_stops_every_publisher_for_review(): void {
		$picture = $this->picture();
		wp_delete_file( (string) get_attached_file( $picture ) );
		$post        = $this->post(
			array(
				'media' => array(
					array(
						'id'  => $picture,
						'alt' => '',
					),
				),
			)
		);
		$credentials = array(
			'server'       => 'https://site.example',
			'identifier'   => 'editor',
			'app_password' => 'abcd efgh',
			'access_token' => 'token',
			'page_id'      => '42',
			'author_urn'   => 'urn:li:person:abc',
		);
		foreach ( array( new Publisher_Fediverse(), new Publisher_Facebook(), new Publisher_LinkedIn(), new Publisher_WordPress() ) as $publisher ) {
			try {
				$publisher->publish( $credentials, $post );
				$this->fail( get_class( $publisher ) . ': posted without the picture.' );
			} catch ( Publish_Exception $e ) {
				$this->assertTrue( $e->review, get_class( $publisher ) );
				$this->assertStringContainsString( 'missing from the media library', $e->getMessage() );
			}
		}
		$this->assertSame( array(), $this->requests, 'Nothing was sent anywhere.' );
	}

	public function test_a_429_is_a_rate_limit_with_its_wait(): void {
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->answer( 429, 'Slow down', array( 'retry-after' => '60' ) ) );
		try {
			( new Publisher_Fediverse() )->publish(
				array(
					'server'       => 'https://social.example',
					'access_token' => 'secret-token',
				),
				$this->post()
			);
			$this->fail( 'No exception.' );
		} catch ( Publish_Exception $e ) {
			$this->assertTrue( $e->rate_limited );
			$this->assertSame( 60, $e->retry_after );
			$this->assertFalse( $e->outcome_unknown );
			$this->assertStringNotContainsString( 'secret-token', $e->getMessage() );
		}
	}

	public function test_a_redirect_is_not_followed_and_names_the_address(): void {
		$this->route( 'POST', 'https://social.example/api/v1/statuses', $this->answer( 301, '', array( 'location' => 'https://elsewhere.example/api/v1/statuses' ) ) );
		try {
			( new Publisher_Fediverse() )->publish(
				array(
					'server'       => 'https://social.example',
					'access_token' => 'secret-token',
				),
				$this->post()
			);
			$this->fail( 'No exception.' );
		} catch ( Publish_Exception $e ) {
			$this->assertStringContainsString( 'https://elsewhere.example', $e->getMessage() );
		}
		$this->assertCount( 1, $this->requests );
	}

	public function test_an_http_server_address_is_refused_before_any_request(): void {
		$this->expectException( Publish_Exception::class );
		( new Publisher_Fediverse() )->publish(
			array(
				'server'       => 'http://social.example',
				'access_token' => 'secret-token',
			),
			$this->post()
		);
	}

	// Bluesky.

	public function test_bluesky_link_facets_use_utf8_byte_offsets(): void {
		$prefix = 'Café ☕ ';
		$url    = 'https://example.com/é';
		$facets = Publisher_Bluesky::link_facets( $prefix . $url . '. Done' );
		$this->assertCount( 1, $facets );
		$this->assertSame( strlen( $prefix ), $facets[0]['index']['byteStart'] );
		$this->assertSame( strlen( $prefix ) + strlen( $url ), $facets[0]['index']['byteEnd'] );
		$this->assertSame( $url, $facets[0]['features'][0]['uri'] );
		$this->assertSame( 'app.bsky.richtext.facet#link', $facets[0]['features'][0]['$type'] );
	}

	public function test_bluesky_tag_facets_skip_links(): void {
		$text   = 'Grüße 👋🏽 #Wörter and https://x.example/#anchor';
		$facets = Publisher_Bluesky::tag_facets( $text, Publisher_Bluesky::link_facets( $text ) );
		$this->assertCount( 1, $facets );
		$start = strlen( 'Grüße 👋🏽 ' );
		$this->assertSame( $start, $facets[0]['index']['byteStart'] );
		$this->assertSame( $start + strlen( '#Wörter' ), $facets[0]['index']['byteEnd'] );
		$this->assertSame( 'Wörter', $facets[0]['features'][0]['tag'] );
	}

	public function test_bluesky_mention_spans(): void {
		$text  = '👩🏽‍💻 Hi @alice.example, write to me@mail.example or @bob';
		$spans = Publisher_Bluesky::mention_spans( $text );
		$this->assertCount( 1, $spans );
		$this->assertSame( 'alice.example', $spans[0]['handle'] );
		$this->assertSame( strlen( '👩🏽‍💻 Hi ' ), $spans[0]['start'] );
		$this->assertSame( strlen( '👩🏽‍💻 Hi @alice.example' ), $spans[0]['end'] );
	}

	public function test_bluesky_publish_sends_facets_language_and_pictures(): void {
		$picture = $this->picture( 'Yellow flowers' );
		$this->route(
			'POST',
			'https://bsky.social/xrpc/com.atproto.server.createSession',
			$this->answer(
				200,
				array(
					'did'       => 'did:plc:me',
					'accessJwt' => 'jwt-token',
				)
			)
		);
		$this->route( 'GET', 'https://bsky.social/xrpc/com.atproto.identity.resolveHandle?handle=alice.example', $this->answer( 200, array( 'did' => 'did:plc:alice' ) ) );
		$this->route( 'GET', 'https://bsky.social/xrpc/com.atproto.identity.resolveHandle', $this->answer( 400, array( 'error' => 'InvalidRequest' ) ) );
		$this->route( 'POST', 'https://bsky.social/xrpc/com.atproto.repo.uploadBlob', $this->answer( 200, array( 'blob' => array( '$type' => 'blob' ) ) ) );
		$this->route(
			'POST',
			'https://bsky.social/xrpc/com.atproto.repo.createRecord',
			$this->answer(
				200,
				array(
					'uri' => 'at://did:plc:me/app.bsky.feed.post/3abc',
					'cid' => 'bafy',
				)
			)
		);
		$text   = 'Ça va 🙂 @alice.example @ghost.example #Fête';
		$result = ( new Publisher_Bluesky() )->publish(
			array(
				'identifier'   => 'me.example',
				'app_password' => 'app-pass',
			),
			$this->post(
				array(
					'text'     => $text,
					'language' => 'fr',
					'media'    => array(
						array(
							'id'  => $picture,
							'alt' => 'Yellow flowers',
						),
					),
				)
			)
		);
		$this->assertSame( 'https://bsky.app/profile/did:plc:me/post/3abc', $result['remote_url'] );
		$this->assertSame( 'at://did:plc:me/app.bsky.feed.post/3abc', $result['remote_id'] );
		$this->assertSame( 'bafy', $result['remote_cid'] );

		$create = $this->requests_to( 'POST', 'https://bsky.social/xrpc/com.atproto.repo.createRecord' );
		$this->assertCount( 1, $create );
		$this->assertSame( 'Bearer jwt-token', $create[0]['args']['headers']['Authorization'] );
		$record = json_decode( $create[0]['args']['body'], true )['record'];
		$this->assertSame( $text, $record['text'] );
		$this->assertSame( array( 'fr' ), $record['langs'] );
		$this->assertSame( 'app.bsky.embed.images', $record['embed']['$type'] );
		$this->assertSame( 'Yellow flowers', $record['embed']['images'][0]['alt'] );
		$types = array_map( static fn( array $f ): string => $f['features'][0]['$type'], $record['facets'] );
		$this->assertSame( array( 'app.bsky.richtext.facet#mention', 'app.bsky.richtext.facet#tag' ), $types );
		$this->assertSame( strlen( 'Ça va 🙂 ' ), $record['facets'][0]['index']['byteStart'] );
		$this->assertSame( 'did:plc:alice', $record['facets'][0]['features'][0]['did'] );
		$this->assertCount( 1, $this->requests_to( 'POST', 'https://bsky.social/xrpc/com.atproto.server.createSession' ) );
	}

	public function test_bluesky_link_card_without_pictures(): void {
		$this->route(
			'POST',
			'https://pds.example/xrpc/com.atproto.server.createSession',
			$this->answer(
				200,
				array(
					'did'       => 'did:plc:me',
					'accessJwt' => 'jwt',
				)
			)
		);
		$this->route(
			'POST',
			'https://pds.example/xrpc/com.atproto.repo.createRecord',
			$this->answer(
				200,
				array(
					'uri' => 'at://did:plc:me/app.bsky.feed.post/1',
					'cid' => 'c',
				)
			)
		);
		( new Publisher_Bluesky() )->publish(
			array(
				'identifier'   => 'me',
				'app_password' => 'p',
				'server'       => 'https://pds.example/',
			),
			$this->post(
				array(
					'link' => array(
						'url'         => 'https://example.com/article',
						'title'       => 'An article',
						'description' => 'About things',
						'image_id'    => 0,
					),
				)
			)
		);
		$record = json_decode( $this->requests_to( 'POST', 'https://pds.example/xrpc/com.atproto.repo.createRecord' )[0]['args']['body'], true )['record'];
		$this->assertSame( 'app.bsky.embed.external', $record['embed']['$type'] );
		$this->assertSame( 'https://example.com/article', $record['embed']['external']['uri'] );
		$this->assertSame( 'An article', $record['embed']['external']['title'] );
	}

	public function test_bluesky_reply_threads_under_the_post(): void {
		$this->route(
			'POST',
			'https://bsky.social/xrpc/com.atproto.server.createSession',
			$this->answer(
				200,
				array(
					'did'       => 'did:plc:me',
					'accessJwt' => 'jwt',
				)
			)
		);
		$this->route(
			'POST',
			'https://bsky.social/xrpc/com.atproto.repo.createRecord',
			$this->answer(
				200,
				array(
					'uri' => 'at://did:plc:me/app.bsky.feed.post/2',
					'cid' => 'c2',
				)
			)
		);
		( new Publisher_Bluesky() )->reply(
			array(
				'identifier'   => 'me',
				'app_password' => 'p',
			),
			array(
				'remote_id'  => 'at://did:plc:me/app.bsky.feed.post/1',
				'remote_cid' => 'c1',
			),
			'More here'
		);
		$record = json_decode( $this->requests_to( 'POST', 'https://bsky.social/xrpc/com.atproto.repo.createRecord' )[0]['args']['body'], true )['record'];
		$this->assertSame( 'at://did:plc:me/app.bsky.feed.post/1', $record['reply']['root']['uri'] );
		$this->assertSame( 'c1', $record['reply']['parent']['cid'] );
	}

	// LinkedIn, Facebook, WordPress sites.

	public function test_linkedin_escapes_little_text(): void {
		$this->assertSame( 'Hi \\@bob \\(test\\) #tag a\\#b \\_x\\_', Publisher_LinkedIn::escape_little_text( 'Hi @bob (test) #tag a#b _x_' ) );
	}

	public function test_linkedin_publish_reads_the_urn_and_sends_the_version(): void {
		$this->route( 'POST', 'https://api.linkedin.com/rest/posts', $this->answer( 201, '', array( 'x-restli-id' => 'urn:li:share:123' ) ) );
		$credentials = array(
			'access_token' => 'li-token',
			'author_urn'   => 'urn:li:person:abc',
		);
		$result      = ( new Publisher_LinkedIn() )->publish( $credentials, $this->post( array( 'text' => 'Hello (world)' ) ) );
		$this->assertSame( 'urn:li:share:123', $result['remote_id'] );
		$this->assertSame( 'https://www.linkedin.com/feed/update/urn%3Ali%3Ashare%3A123/', $result['remote_url'] );
		$request = $this->requests_to( 'POST', 'https://api.linkedin.com/rest/posts' )[0];
		$this->assertSame( Publisher_LinkedIn::API_VERSION, $request['args']['headers']['LinkedIn-Version'] );
		$body = json_decode( $request['args']['body'], true );
		$this->assertSame( 'urn:li:person:abc', $body['author'] );
		$this->assertSame( 'Hello \\(world\\)', $body['commentary'] );

		$version = static fn(): string => '202612';
		add_filter( 'flaghoist_outbound_linkedin_api_version', $version );
		( new Publisher_LinkedIn() )->publish( $credentials, $this->post() );
		remove_filter( 'flaghoist_outbound_linkedin_api_version', $version );
		$this->assertSame( '202612', $this->requests_to( 'POST', 'https://api.linkedin.com/rest/posts' )[1]['args']['headers']['LinkedIn-Version'] );
	}

	public function test_facebook_reads_errors_in_a_200_answer(): void {
		$this->route(
			'POST',
			'https://graph.facebook.com/',
			$this->answer(
				200,
				array(
					'error' => array(
						'code'    => 32,
						'message' => 'Page request limit reached',
					),
				)
			)
		);
		try {
			( new Publisher_Facebook() )->publish(
				array(
					'access_token' => 'page-token',
					'page_id'      => '42',
				),
				$this->post()
			);
			$this->fail( 'No exception.' );
		} catch ( Publish_Exception $e ) {
			$this->assertTrue( $e->rate_limited );
			$this->assertStringContainsString( 'Page request limit reached', $e->getMessage() );
			$this->assertStringNotContainsString( 'page-token', $e->getMessage() );
		}
	}

	public function test_facebook_publish_with_the_api_version_filter(): void {
		$this->route( 'POST', 'https://graph.facebook.com/v99.0/42/feed', $this->answer( 200, array( 'id' => '42_7' ) ) );
		$version = static fn(): string => 'v99.0';
		add_filter( 'flaghoist_outbound_facebook_api_version', $version );
		$result  = ( new Publisher_Facebook() )->publish(
			array(
				'access_token' => 'page-token',
				'page_id'      => '42',
			),
			$this->post()
		);
		remove_filter( 'flaghoist_outbound_facebook_api_version', $version );
		$this->assertSame( '42_7', $result['remote_id'] );
		$this->assertSame( 'Hello', $this->requests[0]['args']['body']['message'] );
	}

	public function test_wordpress_site_gets_blocks_with_an_application_password(): void {
		$this->route(
			'POST',
			'https://site.example/wp-json/wp/v2/posts',
			$this->answer(
				201,
				array(
					'id'   => 77,
					'guid' => array( 'rendered' => 'https://site.example/?p=77' ),
					'link' => 'https://site.example/hello/',
				)
			)
		);
		$result  = ( new Publisher_WordPress() )->publish(
			array(
				'server'       => 'https://site.example',
				'identifier'   => 'editor',
				'app_password' => 'abcd efgh',
			),
			$this->post(
				array(
					'text'  => "First <b>\n\nSecond",
					'title' => 'A title',
				)
			)
		);
		$request = $this->requests[0];
		$this->assertSame( 'Basic ' . base64_encode( 'editor:abcd efgh' ), $request['args']['headers']['Authorization'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Basic authentication.
		$body = json_decode( $request['args']['body'], true );
		$this->assertSame( 'A title', $body['title'] );
		$this->assertSame( 'publish', $body['status'] );
		$this->assertSame( 2, substr_count( $body['content'], '<!-- wp:paragraph -->' ) );
		$this->assertStringContainsString( '&lt;b&gt;', $body['content'] );
		$this->assertSame( 'https://site.example/?p=77', $result['remote_id'], 'Unique on every site, unlike the post number.' );
		$this->assertSame( 'https://site.example/hello/', $result['remote_url'] );
	}

	public function test_wordpress_site_without_a_guid_is_known_by_its_address(): void {
		$this->route(
			'POST',
			'https://site.example/wp-json/wp/v2/posts',
			$this->answer(
				201,
				array(
					'id'   => 77,
					'link' => 'https://site.example/hello/',
				)
			)
		);
		$result = ( new Publisher_WordPress() )->publish(
			array(
				'server'       => 'https://site.example',
				'identifier'   => 'editor',
				'app_password' => 'abcd efgh',
			),
			$this->post()
		);
		$this->assertSame( 'https://site.example/hello/', $result['remote_id'] );
	}

	public function test_wordpress_site_retry_reuses_the_pictures_already_uploaded(): void {
		$first       = $this->picture( 'One' );
		$second      = $this->picture( 'Two' );
		$variant     = $this->variant( $this->broadcast( 'Pictures' ), $this->account() );
		$credentials = array(
			'server'       => 'https://site.example',
			'identifier'   => 'editor',
			'app_password' => 'abcd efgh',
		);
		$post        = $this->post(
			array(
				'media'      => array(
					array(
						'id'  => $first,
						'alt' => 'One',
					),
					array(
						'id'  => $second,
						'alt' => 'Two',
					),
				),
				'variant_id' => $variant,
			)
		);
		$this->route(
			'POST',
			'https://site.example/wp-json/wp/v2/media',
			$this->answer(
				201,
				array(
					'id'         => 501,
					'source_url' => 'https://site.example/one.jpg',
				)
			),
			1
		);
		$this->route( 'POST', 'https://site.example/wp-json/wp/v2/media', $this->answer( 500, 'Disk full' ), 1 );
		try {
			( new Publisher_WordPress() )->publish( $credentials, $post );
			$this->fail( 'No exception.' );
		} catch ( Publish_Exception $e ) {
			$this->assertStringContainsString( 'HTTP 500', $e->getMessage() );
		}

		$this->route(
			'POST',
			'https://site.example/wp-json/wp/v2/media',
			$this->answer(
				201,
				array(
					'id'         => 502,
					'source_url' => 'https://site.example/two.jpg',
				)
			),
			1
		);
		$this->route(
			'POST',
			'https://site.example/wp-json/wp/v2/posts',
			$this->answer(
				201,
				array(
					'id'   => 77,
					'link' => 'https://site.example/hello/',
				)
			)
		);
		( new Publisher_WordPress() )->publish( $credentials, $post );

		$this->assertCount( 3, $this->requests_to( 'POST', 'https://site.example/wp-json/wp/v2/media' ), 'The first picture went up once: two tries, three uploads.' );
		$body = json_decode( $this->requests_to( 'POST', 'https://site.example/wp-json/wp/v2/posts' )[0]['args']['body'], true );
		$this->assertSame( 501, $body['featured_media'] );
		$this->assertStringContainsString( 'wp-image-502', $body['content'] );
		$this->assertFalse( metadata_exists( 'post', $variant, Variants::META_REMOTE_MEDIA ), 'Forgotten once the post went out.' );
	}
}
