<?php
/**
 * AI suggestions: hidden without a provider, the prompts, the answers (through the short-circuit filter, so no
 * provider is needed), and the routes that use them.
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Outbound\Ai;
use Flaghoist\Outbound\Broadcasts;
use Flaghoist\Outbound\Variants;

/**
 * AI tests.
 */
class AiTest extends Outbound_TestCase {

	public function set_up(): void {
		parent::set_up();
		// Core's AI Client is never asked here: no provider in the tests, and no request leaves.
		add_filter( 'wp_supports_ai', '__return_false' );
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Calls a route of the plugin.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route under the namespace.
	 * @param array<string, mixed> $params Parameters.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/flaghoist-outbound/v1' . $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Answers every prompt with a fixed text, and records the prompts.
	 *
	 * @param string $answer Answer.
	 * @return ArrayObject<int, string> Filled with the prompts as they come.
	 */
	private function answer_with( string $answer ): ArrayObject {
		$prompts = new ArrayObject();
		add_filter( 'flaghoist_outbound_ai_available', '__return_true' );
		add_filter(
			'flaghoist_outbound_ai_pre_result',
			static function ( $result, $prompt ) use ( $answer, $prompts ) {
				$prompts[] = $prompt;
				return $answer;
			},
			10,
			2
		);
		return $prompts;
	}

	public function test_hidden_when_ai_is_switched_off(): void {
		add_filter( 'wp_supports_ai', '__return_false' );
		$this->assertFalse( Ai::available() );
		add_filter( 'flaghoist_outbound_ai_available', '__return_true' );
		$this->assertTrue( Ai::available() );
	}

	public function test_the_rewrite_prompt_keeps_mentions_and_the_limit(): void {
		$prompt = Ai::rewrite_prompt( 'Hello {{contact:12}}', 'Bluesky', 300 );
		$this->assertStringContainsString( 'reads well on Bluesky', $prompt );
		$this->assertStringContainsString( 'Stay within 300 characters.', $prompt );
		$this->assertStringContainsString( '{{contact:123|first}}', $prompt );
		$this->assertStringEndsWith( "Original text:\nHello {{contact:12}}", $prompt );
		$this->assertStringNotContainsString( 'Stay within', Ai::rewrite_prompt( 'Hello', 'WordPress', 0 ) );
	}

	public function test_the_translation_prompt_names_the_language(): void {
		$prompt = Ai::translate_prompt( 'Hello', 'fr' );
		$this->assertStringContainsString( 'into ', $prompt );
		$this->assertStringContainsString( 'fr', $prompt );
		if ( function_exists( 'locale_get_display_name' ) ) {
			$this->assertSame( 'French (fr)', Ai::language_name( 'fr' ) );
		}
	}

	public function test_an_answer_is_cleaned_text(): void {
		$this->answer_with( "  Bonjour {{contact:5}}  \n" );
		$this->assertSame( 'Bonjour {{contact:5}}', Ai::translate( 'Hello {{contact:5}}', 'fr' ) );
	}

	public function test_without_a_provider_the_answer_is_an_error(): void {
		add_filter( 'flaghoist_outbound_ai_available', '__return_false' );
		$result = Ai::rewrite( 'Hello', 'Bluesky' );
		$this->assertWPError( $result );
		$this->assertSame( 'flaghoist_outbound_ai_unavailable', $result->get_error_code() );
	}

	public function test_a_suggestion_mentioning_someone_new_is_refused(): void {
		$this->answer_with( 'Merci {{contact:21}} et {{contact:12|first}}' );
		$result = Ai::rewrite( 'Thanks {{contact:12}}', 'Bluesky' );
		$this->assertWPError( $result, 'A model that turns one contact into another would name a different person.' );
		$this->assertSame( 'flaghoist_outbound_ai_new_mention', $result->get_error_code() );
		$this->assertWPError( Ai::translate( 'Thanks {{contact:12}}', 'fr' ) );
		$this->assertSame( 'Merci {{contact:21}} et {{contact:12|first}}', Ai::translate( 'Thanks {{contact:21}} and {{contact:12}}', 'fr' ), 'The same people: kept.' );
	}

	public function test_mentions_left_out_by_a_suggestion_are_named(): void {
		$ann = $this->contact( 'Ann Example' );
		$this->assertSame( array( 'Ann Example' ), Ai::lost_mentions( 'Hi {{contact:' . $ann . '}}', 'Salut' ) );
		$this->assertSame( array(), Ai::lost_mentions( 'Hi {{contact:' . $ann . '}}', 'Salut {{contact:' . $ann . '|first}}' ) );
	}

	public function test_the_routes_say_whether_ai_is_offered_and_suggest(): void {
		$this->user();
		add_filter( 'flaghoist_outbound_ai_available', '__return_false' );
		$this->assertFalse( $this->call( 'GET', '/ai' )->get_data()['available'] );
		$refused = $this->call(
			'POST',
			'/ai',
			array(
				'mode'     => 'translate',
				'text'     => 'Hello',
				'language' => 'fr',
			)
		);
		$this->assertSame( 404, $refused->get_status() );
		remove_all_filters( 'flaghoist_outbound_ai_available' );

		$prompts   = $this->answer_with( 'Shorter text' );
		$account   = $this->account(
			array(
				'label'      => 'Me on Bluesky',
				'handle'     => 'me.bsky.social',
				'network_id' => $this->bluesky(),
			)
		);
		$broadcast = $this->broadcast( 'Hello' );
		$variant   = $this->variant( $broadcast, $account );
		$ann       = $this->contact( 'Ann Example' );

		$response = $this->call(
			'POST',
			'/ai',
			array(
				'mode'       => 'rewrite',
				'text'       => 'A long text with {{contact:' . $ann . '}}',
				'variant_id' => $variant,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Shorter text', $response->get_data()['text'] );
		$this->assertSame( array( 'Ann Example' ), $response->get_data()['lost'] );
		$this->assertStringContainsString( 'Stay within 300 characters.', $prompts[0] );
		// A suggestion saves nothing.
		$this->assertSame( 'Hello', get_post_field( 'post_content', $variant ) );
	}

	public function test_a_translation_that_cannot_be_made_says_why_and_asks_the_ai_nothing(): void {
		$this->user();
		$account   = $this->account(
			array(
				'label'      => 'Me on Bluesky',
				'handle'     => 'me.bsky.social',
				'network_id' => $this->bluesky(),
			)
		);
		$broadcast = $this->broadcast( 'Hello' );
		$this->variant( $broadcast, $account );
		// Someone who may use Outbound, but may not read a colleague's draft.
		$this->outbound_user( 'author' );
		$prompts = $this->answer_with( 'Bonjour' );

		$response = $this->call(
			'POST',
			'/broadcasts/' . $broadcast . '/translations',
			array(
				'language' => 'fr',
				'use_ai'   => true,
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'flaghoist_outbound_no_variants', $response->get_data()['code'] );
		$this->assertStringContainsString( 'no variant you can translate from', $response->get_data()['message'] );
		$this->assertCount( 0, $prompts, 'The AI was not asked.' );
	}

	public function test_a_translation_can_start_with_the_ai_text(): void {
		$this->user();
		$this->answer_with( 'Bonjour' );
		$account   = $this->account(
			array(
				'label'      => 'Me on Bluesky',
				'handle'     => 'me.bsky.social',
				'network_id' => $this->bluesky(),
			)
		);
		$broadcast = $this->broadcast( 'Hello' );
		$this->variant( $broadcast, $account );

		$response = $this->call(
			'POST',
			'/broadcasts/' . $broadcast . '/translations',
			array(
				'language' => 'fr',
				'use_ai'   => true,
			)
		);
		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['ai'] );
		$new = Broadcasts::get( $data['broadcast']['id'] );
		$this->assertNotNull( $new );
		$this->assertSame( 'Bonjour', $new['text'] );
		foreach ( Variants::of_broadcast( $new['id'] ) as $variant ) {
			$this->assertSame( 'Bonjour', get_post_field( 'post_content', $variant ) );
			$this->assertSame( '1', get_post_meta( $variant, Variants::META_AI, true ) );
		}
	}
}
