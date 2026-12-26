<?php
/**
 * Other timelines: the model (address, projects, password encrypted and bound to its host), the queue after a
 * send, pushing (pictures once with their alt text, then the entry; one push at a time), the waiting mark, failures,
 * retries and replanning, the cross-post group, and Test. Every remote answer is faked with pre_http_request.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Outbound\Log;
use Flaghoist\Outbound\Secrets;
use Flaghoist\Outbound\Variants;
use Flaghoist\Outbound\Walls;

/**
 * @covers \Flaghoist\Outbound\Walls
 */
class WallsTest extends Outbound_TestCase {

	/** The password as core shows it (with spaces). */
	private const PASSWORD = 'abcd EFGH ijkl MNOP qrst UVWX';

	/**
	 * Requests made: [ url, args ].
	 *
	 * @var list<array{0: string, 1: array<string, mixed>}>
	 */
	private array $requests = array();

	/**
	 * Answers by route (the part after /wp-json/), first match wins: [ code, body ] or a WP_Error.
	 *
	 * @var array<string, array{0: int, 1: array<string, mixed>}|WP_Error>
	 */
	private array $answers = array();

	public function set_up(): void {
		parent::set_up();
		$this->requests = array();
		$this->answers  = array(
			'flaghoist-log/v1/incoming' => array(
				201,
				array(
					'id'        => 77,
					'url'       => 'https://wall.example/log/77/',
					'duplicate' => false,
				),
			),
			'wp/v2/media'               => array( 201, array( 'id' => 500 ) ),
		);
		add_filter( 'pre_http_request', array( $this, 'fake_http' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake_http' ), 10 );
		delete_option( Walls::OPTION );
		delete_option( Walls::LAST_ID_OPTION );
		parent::tear_down();
	}

	/**
	 * Answers requests to timelines.
	 *
	 * @param mixed                $pre  Short-circuit value.
	 * @param array<string, mixed> $args Request arguments.
	 * @param string               $url  Address.
	 * @return array<string, mixed>|WP_Error
	 */
	public function fake_http( $pre, array $args, string $url ) {
		$this->requests[] = array( $url, $args );
		$route            = (string) substr( $url, (int) strpos( $url, '/wp-json/' ) + 9 );
		foreach ( $this->answers as $prefix => $answer ) {
			if ( str_starts_with( $route, $prefix ) ) {
				if ( $answer instanceof WP_Error ) {
					return $answer;
				}
				$body = $answer[1];
				if ( 'wp/v2/media' === $prefix ) {
					// Each upload makes a new picture there.
					$body['id'] = 500 + count( $this->requests );
				}
				return array(
					'headers'  => array(),
					'body'     => (string) wp_json_encode( $body ),
					'response' => array(
						'code'    => $answer[0],
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		}
		return new WP_Error( 'http_request_failed', 'Unexpected request.' );
	}

	/**
	 * Requests to a route.
	 *
	 * @param string $route Route prefix after /wp-json/.
	 * @return list<array{0: string, 1: array<string, mixed>}>
	 */
	private function requests_to( string $route ): array {
		return array_values( array_filter( $this->requests, static fn( array $request ): bool => str_contains( $request[0], '/wp-json/' . $route ) ) );
	}

	/**
	 * A timeline for the main project.
	 *
	 * @param array<string, mixed> $data Fields to change.
	 * @return array<string, mixed>
	 */
	private function wall( array $data = array() ): array {
		$wall = Walls::save(
			array_merge(
				array(
					'label'       => 'Public site',
					'url'         => 'https://wall.example/social',
					'username'    => 'admin',
					'password'    => self::PASSWORD,
					'project_ids' => array( $this->project() ),
				),
				$data
			)
		);
		$this->assertIsArray( $wall );
		return $wall;
	}

	/**
	 * A sent variant on the main project's account, with a picture and a link card.
	 *
	 * @param string $status Status after sending.
	 * @return int
	 */
	private function sent_variant( string $status = 'publish' ): int {
		$picture = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$card    = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg' );
		update_post_meta( $picture, '_wp_attachment_image_alt', 'A canola field' );
		$broadcast = $this->broadcast( 'Hello walls' );
		$id        = $this->variant(
			$broadcast,
			$this->account(),
			array(
				'media_ids' => array( $picture ),
				'link'      => array(
					'url'         => 'https://example.com/article',
					'title'       => 'An article',
					'description' => 'About walls',
					'image_id'    => $card,
				),
			)
		);
		wp_update_post(
			array(
				'ID'           => $id,
				'post_status'  => $status,
				'post_content' => '<!-- wp:paragraph --><p>Hello walls</p><!-- /wp:paragraph -->',
			)
		);
		update_post_meta( $id, Log::meta_key( 'remote_id' ), 'https://social.example/objects/1' );
		update_post_meta( $id, Log::meta_key( 'remote_url' ), 'https://social.example/@me/1' );
		update_post_meta( $id, Log::meta_key( 'sent_at' ), '2026-11-10 08:00:00' );
		return $id;
	}

	public function test_a_wall_is_saved_with_a_clean_https_address_and_its_password_encrypted(): void {
		$other = $this->project( 'Other project' );
		$wall  = $this->wall(
			array(
				'url'         => 'Wall.Example/social/',
				'project_ids' => array( $this->project(), $other, $other, 999999 ),
			)
		);
		$this->assertSame( 'https://wall.example/social', $wall['url'] );
		$this->assertSame( array( $this->project(), $other ), $wall['project_ids'], 'Unknown and repeated projects are dropped.' );
		$this->assertTrue( $wall['active'] );
		$this->assertTrue( Walls::has_password( $wall['id'] ) );
		$this->assertStringNotContainsString( 'EFGH', (string) wp_json_encode( get_option( Walls::OPTION ) ), 'The password is never in the option.' );
		$this->assertStringNotContainsString( 'EFGH', (string) get_option( Secrets::option( Walls::secret_name( $wall['id'] ) ) ), 'Nor in plain text in its own.' );

		$http = Walls::save( array( 'url' => 'http://wall.example' ), $wall['id'] );
		$this->assertWPError( $http );
		$this->assertSame( 'flaghoist_outbound_invalid_wall', $http->get_error_code() );
		$this->assertWPError( Walls::save( array( 'label' => '' ), $wall['id'] ), 'A wall needs a name.' );

		$renamed = Walls::save( array( 'label' => 'Renamed' ), $wall['id'] );
		$this->assertIsArray( $renamed );
		$this->assertSame( 'https://wall.example/social', $renamed['url'], 'Fields not given are kept.' );
		$this->assertTrue( Walls::has_password( $wall['id'] ), 'No password given keeps the saved one.' );

		Walls::save( array( 'url' => 'https://WALL.example/other' ), $wall['id'] );
		$this->assertTrue( Walls::has_password( $wall['id'] ), 'Another path on the same host keeps it.' );
		Walls::save( array( 'url' => 'https://wall.example:8443/social' ), $wall['id'] );
		$this->assertFalse( Walls::has_password( $wall['id'] ), 'Another host (or port) without a new password drops it.' );
	}

	public function test_wall_ids_are_never_reused_and_deleting_removes_the_password(): void {
		$first  = $this->wall();
		$second = $this->wall( array( 'label' => 'Second' ) );
		$this->assertTrue( Walls::delete( $second['id'] ) );
		$this->assertFalse( Walls::has_password( $second['id'] ) );
		$this->assertFalse( Walls::delete( $second['id'] ) );
		$third = $this->wall( array( 'label' => 'Third' ) );
		$this->assertSame( $second['id'] + 1, $third['id'] );
		$this->assertNotSame( $first['id'], $third['id'] );
	}

	public function test_for_project_gives_the_active_walls_of_a_project(): void {
		$main   = $this->wall();
		$paused = $this->wall(
			array(
				'label'  => 'Paused',
				'active' => false,
			)
		);
		$this->wall(
			array(
				'label'       => 'Other',
				'project_ids' => array( $this->project( 'Other project' ) ),
			)
		);
		$ids = array_column( Walls::for_project( $this->project() ), 'id' );
		$this->assertSame( array( $main['id'] ), $ids );
		$this->assertNotContains( $paused['id'], $ids );
		$this->assertSame( array(), Walls::for_project( 0 ) );
	}

	public function test_a_send_queues_one_push_per_wall_of_the_project_and_private_variants_stay_here(): void {
		$wall    = $this->wall();
		$other   = $this->wall(
			array(
				'label'       => 'Other',
				'project_ids' => array( $this->project( 'Other project' ) ),
			)
		);
		$variant = $this->sent_variant();
		do_action( 'flaghoist_outbound_sent', $variant );
		$this->assertNotFalse( wp_next_scheduled( Walls::PUSH_HOOK, array( $variant, $wall['id'] ) ) );
		$this->assertFalse( wp_next_scheduled( Walls::PUSH_HOOK, array( $variant, $other['id'] ) ) );
		$this->assertArrayHasKey( $wall['id'], Walls::records( $variant ) );
		$this->assertSame( array(), $this->requests, 'Nothing is sent during the send itself.' );

		$private = $this->sent_variant( 'private' );
		do_action( 'flaghoist_outbound_sent', $private );
		$this->assertFalse( wp_next_scheduled( Walls::PUSH_HOOK, array( $private, $wall['id'] ) ) );
	}

	public function test_a_push_uploads_the_pictures_then_sends_the_entry(): void {
		$wall    = $this->wall();
		$variant = $this->sent_variant();
		$record  = Walls::push_now( $variant, $wall['id'] );

		$this->assertIsArray( $record );
		$this->assertSame( 77, $record['post_id'] );
		$this->assertSame( 'https://wall.example/log/77/', $record['url'] );
		$this->assertSame( '', $record['error'] );
		$this->assertCount( 2, $record['media'], 'The picture and the link card picture.' );
		$this->assertSame( 'publish', get_post_status( $variant ), 'The variant itself is untouched.' );
		$this->assertSame( '', get_post_meta( $variant, Walls::META_FAILING, true ) );

		foreach ( $this->requests as list( $url, $args ) ) {
			$this->assertStringStartsWith( 'https://wall.example/social/wp-json/', $url );
			$this->assertTrue( $args['reject_unsafe_urls'], 'wp_safe_remote_*: an address the owner typed.' );
			$this->assertSame( 0, $args['redirection'], 'No redirect is followed with a password.' );
			$this->assertSame( 'Basic ' . base64_encode( 'admin:abcdEFGHijklMNOPqrstUVWX' ), $args['headers']['Authorization'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication.
		}

		$uploads = $this->requests_to( 'wp/v2/media' );
		$this->assertCount( 2, $uploads, 'One request per picture: the alt text goes with the upload.' );
		$this->assertSame( 'image/jpeg', $uploads[0][1]['headers']['Content-Type'] );
		$this->assertStringStartsWith( 'attachment; filename="canola', $uploads[0][1]['headers']['Content-Disposition'] );
		$this->assertSame( file_get_contents( DIR_TESTDATA . '/images/canola.jpg' ), $uploads[0][1]['body'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a test file.
		$this->assertSame( 'https://wall.example/social/wp-json/wp/v2/media?alt_text=A%20canola%20field', $uploads[0][0] );
		$this->assertSame( 'https://wall.example/social/wp-json/wp/v2/media', $uploads[1][0], 'No alt text, no argument.' );

		$incoming = $this->requests_to( 'flaghoist-log/v1/incoming' );
		$this->assertCount( 1, $incoming );
		$item = json_decode( $incoming[0][1]['body'], true );
		$this->assertSame( 'fedi', $item['network_key'] );
		$this->assertSame( 'me@social.example', $item['handle'] );
		$this->assertSame( '<!-- wp:paragraph --><p>Hello walls</p><!-- /wp:paragraph -->', $item['content_html'] );
		$this->assertSame( '2026-11-10T08:00:00Z', $item['published_gmt'] );
		$this->assertSame( 'https://social.example/objects/1', $item['remote_post_id'] );
		$this->assertSame( 'https://social.example/@me/1', $item['remote_post_url'] );
		$this->assertSame( Walls::group( Variants::broadcast_of( $variant ) ), $item['group'] );
		$this->assertSame( 'publish', $item['status'] );
		$picture = Log::media_ids( $variant )[0];
		$this->assertSame( array( $record['media'][ $picture ] ), $item['media_ids'], 'The wall’s picture ids, not this site’s.' );
		$card = (int) get_post_meta( $variant, Log::meta_key( 'link_image_id' ), true );
		$this->assertSame( $record['media'][ $card ], $item['link']['image_id'] );
		$this->assertSame( 'https://example.com/article', $item['link']['url'] );

		$this->requests = array();
		$this->assertSame( 77, Walls::push_now( $variant, $wall['id'] )['post_id'] ?? 0 );
		$this->assertSame( array(), $this->requests, 'A post already there is never sent again.' );
	}

	public function test_a_failure_is_recorded_retried_with_back_off_and_pictures_are_not_uploaded_twice(): void {
		$wall                                       = $this->wall();
		$variant                                    = $this->sent_variant();
		$this->answers['flaghoist-log/v1/incoming'] = array( 503, array( 'message' => 'Down for maintenance' ) );
		$before                                     = time();
		$record                                     = Walls::push_now( $variant, $wall['id'] );

		$this->assertIsArray( $record );
		$this->assertSame( 0, $record['post_id'] );
		$this->assertSame( 1, $record['tries'] );
		$this->assertStringContainsString( 'Down for maintenance', $record['error'] );
		$this->assertSame( 'publish', get_post_status( $variant ), 'A failure never touches the variant.' );
		$this->assertSame( '1', get_post_meta( $variant, Walls::META_FAILING, true ) );
		$next = wp_next_scheduled( Walls::PUSH_HOOK, array( $variant, $wall['id'] ) );
		$this->assertIsInt( $next );
		$this->assertGreaterThanOrEqual( $before + 300, $next );
		$this->assertCount( 1, Walls::failures() );

		unset( $this->answers['flaghoist-log/v1/incoming'] );
		$this->answers  = array_merge(
			array(
				'flaghoist-log/v1/incoming' => array(
					200,
					array(
						'id'        => 90,
						'url'       => 'https://wall.example/log/90/',
						'duplicate' => true,
					),
				),
			),
			$this->answers
		);
		$this->requests = array();
		do_action( Walls::PUSH_HOOK, $variant, $wall['id'] );
		$this->assertCount( 1, $this->requests, 'Only the entry: the pictures were already there.' );
		$records = Walls::records( $variant );
		$this->assertSame( 90, $records[ $wall['id'] ]['post_id'], 'A duplicate answer is success.' );
		$this->assertSame( '', get_post_meta( $variant, Walls::META_FAILING, true ) );
		$this->assertSame( array(), Walls::failures() );
	}

	public function test_a_refusal_waits_for_retry_and_tries_stop_at_five(): void {
		$wall                                       = $this->wall();
		$variant                                    = $this->sent_variant();
		$this->answers['flaghoist-log/v1/incoming'] = array(
			422,
			array(
				'code'    => 'flaghoist_log_no_matching_account',
				'message' => 'This timeline has no account @me@social.example on the network “fedi”.',
			),
		);
		$record                                     = Walls::push_now( $variant, $wall['id'] );
		$this->assertStringContainsString( 'no account @me@social.example', (string) ( $record['error'] ?? '' ) );
		$this->assertFalse( wp_next_scheduled( Walls::PUSH_HOOK, array( $variant, $wall['id'] ) ), 'A refusal is not retried by itself.' );

		$this->assertSame( 1, Walls::retry( $wall['id'] ) );
		$this->assertNotFalse( wp_next_scheduled( Walls::PUSH_HOOK, array( $variant, $wall['id'] ) ) );
		$this->assertSame( 0, Walls::records( $variant )[ $wall['id'] ]['tries'], 'Retry starts the tries over.' );

		$this->answers['flaghoist-log/v1/incoming'] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		for ( $try = 1; $try <= Walls::MAX_TRIES; $try++ ) {
			Walls::push_now( $variant, $wall['id'] );
		}
		$this->assertSame( Walls::MAX_TRIES, Walls::records( $variant )[ $wall['id'] ]['tries'] );
		$this->assertFalse( wp_next_scheduled( Walls::PUSH_HOOK, array( $variant, $wall['id'] ) ), 'No more tries after five.' );
	}

	public function test_errors_name_the_host_and_never_the_password(): void {
		$wall                         = $this->wall();
		$variant                      = $this->sent_variant();
		$this->answers['wp/v2/media'] = new WP_Error( 'http_request_failed', 'Could not resolve host' );
		$record                       = Walls::push_now( $variant, $wall['id'] );
		$this->assertStringContainsString( 'wall.example', (string) ( $record['error'] ?? '' ) );
		$this->assertStringNotContainsString( 'EFGH', (string) get_post_meta( $variant, Variants::META_WALLS, true ) );
		$this->answers['wp/v2/media']               = array( 401, array( 'code' => 'incorrect_password' ) );
		$this->answers['flaghoist-log/v1/incoming'] = array( 401, array() );
		$refused                                    = Walls::push_now( $variant, $wall['id'] );
		$this->assertStringContainsString( 'refused the user name or application password', (string) ( $refused['error'] ?? '' ) );
	}

	public function test_a_paused_wall_or_one_without_password_sends_nothing(): void {
		$wall    = $this->wall( array( 'active' => false ) );
		$variant = $this->sent_variant();
		$this->assertNull( Walls::push_now( $variant, $wall['id'] ) );
		$this->assertSame( array(), $this->requests );

		Walls::save( array( 'active' => true ), $wall['id'] );
		Secrets::delete( Walls::secret_name( $wall['id'] ) );
		$record = Walls::push_now( $variant, $wall['id'] );
		$this->assertSame( 'No application password is saved for this timeline.', $record['error'] ?? '' );
		$this->assertSame( array(), $this->requests );
	}

	public function test_the_group_tells_sites_of_one_network_apart(): void {
		$here = Walls::group( 42 );
		$this->assertSame( 'outbound-' . md5( home_url( '/' ) ) . '-42', $here );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9._:-]{1,190}$/', $here, 'Log’s pattern for a group.' );
		$site = self::factory()->blog->create( array( 'path' => '/fr/' ) );
		switch_to_blog( $site );
		$there = Walls::group( 42 );
		restore_current_blog();
		$this->assertNotSame( $here, $there, 'Same host, same broadcast id, another site: another group.' );
	}

	public function test_the_mark_stays_until_the_entry_is_there_and_waiting_pushes_are_planned_again(): void {
		$wall    = $this->wall();
		$variant = $this->sent_variant();
		do_action( 'flaghoist_outbound_sent', $variant );
		$this->assertSame( '1', get_post_meta( $variant, Walls::META_FAILING, true ), 'Waiting counts: not there yet.' );

		// Deactivation drops every event; nothing else would plan it again.
		wp_unschedule_hook( Walls::PUSH_HOOK );
		$this->assertSame( 1, Walls::reschedule_pending() );
		$this->assertNotFalse( wp_next_scheduled( Walls::PUSH_HOOK, array( $variant, $wall['id'] ) ) );
		$this->assertSame( 0, Walls::reschedule_pending(), 'A push already planned is not planned twice.' );

		// A refusal waits for Retry, even after a reactivation.
		$this->answers['flaghoist-log/v1/incoming'] = array( 422, array( 'message' => 'No such account there.' ) );
		Walls::push_now( $variant, $wall['id'] );
		$this->assertSame( '1', get_post_meta( $variant, Walls::META_FAILING, true ) );
		$this->assertSame( 0, Walls::reschedule_pending() );

		// Retry clears the error before the push runs: the mark stays, so it can still be found.
		$this->assertSame( 1, Walls::retry( $wall['id'] ) );
		$this->assertSame( '1', get_post_meta( $variant, Walls::META_FAILING, true ) );

		// A timeline paused while a push waited: planned again when it comes back.
		Walls::save( array( 'active' => false ), $wall['id'] );
		wp_unschedule_hook( Walls::PUSH_HOOK );
		$this->assertNull( Walls::push_now( $variant, $wall['id'] ) );
		Walls::save( array( 'active' => true ), $wall['id'] );
		$this->assertNotFalse( wp_next_scheduled( Walls::PUSH_HOOK, array( $variant, $wall['id'] ) ) );

		unset( $this->answers['flaghoist-log/v1/incoming'] );
		$this->answers = array_merge( array( 'flaghoist-log/v1/incoming' => array( 201, array( 'id' => 78 ) ) ), $this->answers );
		$this->assertSame( 78, Walls::push_now( $variant, $wall['id'] )['post_id'] ?? 0 );
		$this->assertSame( '', get_post_meta( $variant, Walls::META_FAILING, true ) );

		// A deleted timeline's record never keeps the mark.
		$gone  = $this->wall( array( 'label' => 'Gone soon' ) );
		$other = $this->sent_variant();
		do_action( 'flaghoist_outbound_sent', $other );
		$this->assertTrue( Walls::delete( $gone['id'] ) );
		$this->assertSame( 78, Walls::push_now( $other, $wall['id'] )['post_id'] ?? 0 );
		$this->assertSame( '', get_post_meta( $other, Walls::META_FAILING, true ) );
	}

	public function test_one_push_of_a_variant_to_a_wall_at_a_time(): void {
		global $wpdb;
		$wall    = $this->wall();
		$variant = $this->sent_variant();
		$lock    = Walls::lock_name( $variant, $wall['id'] );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- another run's lock.
			$wpdb->options,
			array(
				'option_name'  => $lock,
				'option_value' => (string) ( time() - 60 ),
				'autoload'     => 'off',
			)
		);
		$this->assertNull( Walls::push_now( $variant, $wall['id'] ), 'Another push of it is running.' );
		$this->assertSame( array(), $this->requests );

		$wpdb->update( $wpdb->options, array( 'option_value' => (string) ( time() - 16 * MINUTE_IN_SECONDS ) ), array( 'option_name' => $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a lock left by a run that died.
		$record = Walls::push_now( $variant, $wall['id'] );
		$this->assertSame( 77, $record['post_id'] ?? 0, 'A stale lock is taken over.' );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $lock ) ), 'Released after the push.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the lock row itself.

		$this->answers['flaghoist-log/v1/incoming'] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		$failed                                     = $this->sent_variant();
		Walls::push_now( $failed, $wall['id'] );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Walls::lock_name( $failed, $wall['id'] ) ) ), 'Released after a failure too.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the lock row itself.
	}

	public function test_delays_double_and_stop_at_an_hour(): void {
		$this->assertSame( 300, Walls::delay( 1 ) );
		$this->assertSame( 600, Walls::delay( 2 ) );
		$this->assertSame( 2400, Walls::delay( 4 ) );
		$this->assertSame( HOUR_IN_SECONDS, Walls::delay( 10 ) );
	}

	public function test_test_says_which_accounts_have_a_match_there(): void {
		$wall                                       = $this->wall();
		$matched                                    = $this->account();
		$missing                                    = $this->account(
			array(
				'label'  => 'Bluesky',
				'handle' => 'me.example',
			)
		);
		$this->answers['flaghoist-log/v1/incoming'] = array(
			200,
			array(
				'api'      => 1,
				'version'  => '0.2.0',
				'accounts' => array(
					array(
						'network_key' => 'fedi',
						'handle'      => 'ME@social.example',
						'label'       => 'Me',
					),
				),
			),
		);
		$result                                     = Walls::test( $wall['id'] );
		$this->assertIsArray( $result );
		$this->assertSame( '0.2.0', $result['version'] );
		$this->assertSame( array( $matched ), array_column( $result['matched'], 'id' ) );
		$this->assertSame( array( $missing ), array_column( $result['missing'], 'id' ) );
		$this->assertSame( 'GET', $this->requests[0][1]['method'] );

		$this->answers['flaghoist-log/v1/incoming'] = array(
			404,
			array(
				'code'    => 'rest_no_route',
				'message' => 'No route was found matching the URL and request method.',
			),
		);
		$old                                        = Walls::test( $wall['id'] );
		$this->assertWPError( $old );
		$this->assertStringContainsString( 'no Flaghoist Log 0.2.0', $old->get_error_message() );
	}
}
