<?php
/**
 * Helpers for the sending tests: platform answers faked with `pre_http_request` (an unexpected request fails the test),
 * e-mails caught with `pre_wp_mail`, automated accounts, and variants scheduled for now.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Outbound\Scheduler;
use Flaghoist\Outbound\Variants;

/**
 * Base test case for sending.
 */
abstract class Sending_TestCase extends Outbound_TestCase {

	/**
	 * Requests made: method, url, args.
	 *
	 * @var array<int, array{method: string, url: string, args: array<string, mixed>}>
	 */
	protected array $requests = array();

	/**
	 * Fake answers: method, url prefix, answer (array, WP_Error or callable( args, url )), times (0: always).
	 *
	 * @var array<int, array{method: string, prefix: string, answer: mixed, times: int}>
	 */
	protected array $routes = array();

	/**
	 * E-mails caught (wp_mail's arguments).
	 *
	 * @var array<int, array<string, mixed>>
	 */
	protected array $mails = array();

	/**
	 * Variants passed to flaghoist_outbound_sent.
	 *
	 * @var int[]
	 */
	protected array $sent_actions = array();

	public function set_up(): void {
		parent::set_up();
		$this->requests     = array();
		$this->routes       = array();
		$this->mails        = array();
		$this->sent_actions = array();
		add_filter( 'pre_http_request', array( $this, 'fake_http' ), 10, 3 );
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
		add_filter( 'flaghoist_outbound_queue_pause', '__return_zero' );
		add_action( 'flaghoist_outbound_sent', array( $this, 'catch_sent' ) );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake_http' ), 10 );
		remove_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10 );
		remove_filter( 'flaghoist_outbound_queue_pause', '__return_zero' );
		remove_action( 'flaghoist_outbound_sent', array( $this, 'catch_sent' ) );
		parent::tear_down();
	}

	/**
	 * Answers a request from the routes (first match wins), or fails it.
	 *
	 * @param mixed                $pre  Short-circuit value.
	 * @param array<string, mixed> $args Request arguments.
	 * @param string               $url  Address.
	 * @return mixed
	 */
	public function fake_http( $pre, $args, $url ) {
		$method           = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$this->requests[] = array(
			'method' => $method,
			'url'    => $url,
			'args'   => $args,
		);
		foreach ( $this->routes as $i => $route ) {
			if ( $route['method'] !== $method || ! str_starts_with( $url, $route['prefix'] ) ) {
				continue;
			}
			if ( $route['times'] > 0 ) {
				--$this->routes[ $i ]['times'];
				if ( 0 === $this->routes[ $i ]['times'] ) {
					unset( $this->routes[ $i ] );
				}
			}
			return is_callable( $route['answer'] ) ? call_user_func( $route['answer'], $args, $url ) : $route['answer'];
		}
		return new WP_Error( 'http_request_failed', 'Unexpected request in a test: ' . $method . ' ' . $url );
	}

	/**
	 * Catches an e-mail.
	 *
	 * @param mixed                $pre  Short-circuit value.
	 * @param array<string, mixed> $atts wp_mail()'s arguments.
	 * @return bool
	 */
	public function catch_mail( $pre, $atts ) {
		$this->mails[] = $atts;
		return true;
	}

	/**
	 * Records flaghoist_outbound_sent.
	 *
	 * @param int $id Variant id.
	 * @return void
	 */
	public function catch_sent( $id ): void {
		$this->sent_actions[] = (int) $id;
	}

	/**
	 * Adds a fake answer.
	 *
	 * @param string $method Method.
	 * @param string $prefix Start of the address.
	 * @param mixed  $answer Response array, WP_Error or callable.
	 * @param int    $times  How many times (0: always).
	 * @return void
	 */
	protected function route( string $method, string $prefix, $answer, int $times = 0 ): void {
		$this->routes[] = array(
			'method' => strtoupper( $method ),
			'prefix' => $prefix,
			'answer' => $answer,
			'times'  => $times,
		);
	}

	/**
	 * A response as the HTTP API returns it.
	 *
	 * @param int                   $code    Status.
	 * @param mixed                 $body    Array (JSON) or string.
	 * @param array<string, string> $headers Headers (lowercase names).
	 * @return array<string, mixed>
	 */
	protected function answer( int $code, $body = array(), array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => is_string( $body ) ? $body : (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $code,
				'message' => get_status_header_desc( $code ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Requests made with a method to an address starting with a prefix.
	 *
	 * @param string $method Method.
	 * @param string $prefix Prefix.
	 * @return array<int, array{method: string, url: string, args: array<string, mixed>}>
	 */
	protected function requests_to( string $method, string $prefix ): array {
		return array_values(
			array_filter(
				$this->requests,
				static fn( array $r ): bool => strtoupper( $method ) === $r['method'] && str_starts_with( $r['url'], $prefix )
			)
		);
	}

	/**
	 * The Fediverse server's answer to a new status.
	 *
	 * @param string $id Status id.
	 * @return array<string, mixed>
	 */
	protected function status_answer( string $id = '109' ): array {
		return $this->answer(
			200,
			array(
				'id'  => $id,
				'uri' => 'https://social.example/users/me/statuses/' . $id,
				'url' => 'https://social.example/@me/' . $id,
			)
		);
	}

	/**
	 * An automated, connected Fediverse account on https://social.example.
	 *
	 * @param array<string, mixed> $publishing Publishing settings to change.
	 * @param array<string, mixed> $secrets    Secrets to change.
	 * @return int
	 */
	protected function fedi_account( array $publishing = array(), array $secrets = array() ): int {
		return $this->account(
			array( 'label' => 'Fedi ' . wp_generate_password( 6, false ) ),
			array_merge(
				array(
					'connection' => 'automated',
					'status'     => 'connected',
				),
				$publishing
			),
			array_merge(
				array(
					'server'       => 'https://social.example',
					'access_token' => 'secret-token',
				),
				$secrets
			)
		);
	}

	/**
	 * A manual account (on a network without a publisher).
	 *
	 * @return int
	 */
	protected function manual_account(): int {
		$network = $this->network(
			array(
				'network_key'  => 'byhand',
				'label'        => 'By Hand',
				'publisher'    => '',
				'handle_style' => 'simple',
				'url_template' => 'https://byhand.example/{handle}',
			)
		);
		return $this->account(
			array(
				'label'      => 'Manual ' . wp_generate_password( 6, false ),
				'handle'     => 'me',
				'network_id' => $network,
			)
		);
	}

	/**
	 * A variant scheduled now.
	 *
	 * @param int                  $account_id Account.
	 * @param string               $text       Text.
	 * @param array<string, mixed> $fields     Variant fields.
	 * @return int
	 */
	protected function scheduled( int $account_id, string $text = 'Hello world', array $fields = array() ): int {
		$id = $this->variant( $this->broadcast( $text ), $account_id, $fields );
		$this->assertTrue( Scheduler::schedule_variant( $id, null ) );
		$this->assertSame( Variants::SCHEDULED, get_post_status( $id ) );
		return $id;
	}

	/**
	 * A picture in the media library (with alt text).
	 *
	 * @param string $alt Alt text.
	 * @return int
	 */
	protected function picture( string $alt = 'A canola field' ): int {
		$id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->assertIsInt( $id );
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		return $id;
	}
}
