<?php
/**
 * Optional AI suggestions through WordPress's own AI Client (`wp_ai_client_prompt()`): a rewrite of a variant's text for
 * its network, or a translation. Outbound never sees or keeps a provider's credentials (core's Connectors do), and the
 * feature stays hidden when the site has no provider able to write text. A suggestion is only ever put in a field for
 * the person to check; nothing is saved or sent by itself.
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
 * Prompts and the AI Client.
 */
final class Ai {

	/** How the prompts describe the mention tokens (part of the prompt, which is in English: not translatable). */
	private const TOKEN_RULE = 'Important: the text may contain tokens shaped exactly like {{contact:123}} or {{contact:123|first}} (curly braces, the word "contact", a colon, digits, sometimes "|first"). Leave every such token completely unchanged, character for character, in whatever position makes grammatical sense; never translate, rephrase or remove them.';

	/**
	 * Whether suggestions can be asked for: AI is not switched off here and a configured provider can write text.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		$available = false;
		if ( wp_supports_ai() ) {
			try {
				$available = (bool) wp_ai_client_prompt( 'Hello' )->is_supported_for_text_generation();
			} catch ( \Throwable $e ) {
				$available = false;
			}
		}
		/**
		 * Filters whether Outbound offers AI suggestions and translations.
		 *
		 * @param bool $available Whether core's AI Client has a provider able to write text.
		 */
		return (bool) apply_filters( 'flaghoist_outbound_ai_available', $available );
	}

	/**
	 * The prompt asking for a rewrite for one network.
	 *
	 * @param string $text          Text with tokens.
	 * @param string $network_label Network name.
	 * @param int    $char_limit    Character limit, 0 for none.
	 * @return string
	 */
	public static function rewrite_prompt( string $text, string $network_label, int $char_limit = 0 ): string {
		$limit = $char_limit > 0 ? sprintf( ' Stay within %d characters.', $char_limit ) : '';
		return sprintf(
			"Rewrite the following social media post so it reads well on %1\$s, keeping the same meaning and overall tone.%2\$s\n\n%3\$s\n\nReturn only the rewritten text itself, with no commentary, quotation marks or explanation.\n\nOriginal text:\n%4\$s",
			'' !== $network_label ? $network_label : 'a social network',
			$limit,
			self::TOKEN_RULE,
			$text
		);
	}

	/**
	 * The prompt asking for a translation.
	 *
	 * @param string $text     Text with tokens.
	 * @param string $language Language code (fr, pt-br...).
	 * @return string
	 */
	public static function translate_prompt( string $text, string $language ): string {
		return sprintf(
			"Translate the following social media post into %1\$s. Keep the tone and meaning; adapt idioms naturally rather than translating word for word.\n\n%2\$s\n\nReturn only the translated text itself, with no commentary, quotation marks or explanation.\n\nOriginal text:\n%3\$s",
			self::language_name( $language ),
			self::TOKEN_RULE,
			$text
		);
	}

	/**
	 * A language's English name for a prompt ("French (fr)"), or the code when PHP cannot name it.
	 *
	 * @param string $language Language code.
	 * @return string
	 */
	public static function language_name( string $language ): string {
		$code = str_replace( '-', '_', $language );
		$name = function_exists( 'locale_get_display_name' ) ? (string) locale_get_display_name( $code, 'en' ) : '';
		return '' !== $name && strtolower( $name ) !== strtolower( $code ) ? sprintf( '%1$s (%2$s)', $name, $language ) : $language;
	}

	/**
	 * A rewrite of a text for one network.
	 *
	 * @param string $text          Text with tokens.
	 * @param string $network_label Network name.
	 * @param int    $char_limit    Character limit, 0 for none.
	 * @return string|WP_Error
	 */
	public static function rewrite( string $text, string $network_label, int $char_limit = 0 ) {
		return self::checked( $text, self::run( self::rewrite_prompt( $text, $network_label, $char_limit ), 0.7 ) );
	}

	/**
	 * A translation of a text.
	 *
	 * @param string $text     Text with tokens.
	 * @param string $language Language code.
	 * @return string|WP_Error
	 */
	public static function translate( string $text, string $language ) {
		return self::checked( $text, self::run( self::translate_prompt( $text, $language ), 0.3 ) );
	}

	/**
	 * Refuses a suggestion that mentions a contact the text did not (a model that turns `{{contact:12}}` into
	 * `{{contact:21}}` would name another real person, in public).
	 *
	 * @param string          $before The text sent.
	 * @param string|WP_Error $after  The suggestion.
	 * @return string|WP_Error
	 */
	private static function checked( string $before, $after ) {
		if ( ! is_string( $after ) || ! array_diff( Mentions::contact_ids( $after ), Mentions::contact_ids( $before ) ) ) {
			return $after;
		}
		return new WP_Error( 'flaghoist_outbound_ai_new_mention', __( 'The suggestion mentioned someone the text did not, so it was left out. Try again.', 'flaghoist-outbound' ) );
	}

	/**
	 * Runs a prompt and returns its text.
	 *
	 * @param string $prompt      Prompt.
	 * @param float  $temperature Temperature.
	 * @return string|WP_Error
	 */
	private static function run( string $prompt, float $temperature ) {
		if ( '' === trim( $prompt ) ) {
			return new WP_Error( 'flaghoist_outbound_ai_empty', __( 'There is no text to work on.', 'flaghoist-outbound' ) );
		}
		/**
		 * Short-circuits a prompt: return a string (or a WP_Error) to answer it without the AI Client.
		 *
		 * @param string|WP_Error|null $result      Null to ask the AI Client.
		 * @param string               $prompt      Prompt.
		 * @param float                $temperature Temperature.
		 */
		$result = apply_filters( 'flaghoist_outbound_ai_pre_result', null, $prompt, $temperature );
		if ( null === $result ) {
			if ( ! self::available() ) {
				return self::unavailable();
			}
			try {
				$result = wp_ai_client_prompt( $prompt )->using_temperature( $temperature )->generate_text();
			} catch ( \Throwable $e ) {
				$result = new WP_Error( 'flaghoist_outbound_ai_failed', __( 'The AI provider did not answer. Try again later.', 'flaghoist-outbound' ) );
			}
		}
		if ( $result instanceof WP_Error ) {
			return $result;
		}
		$text = trim( is_string( $result ) ? $result : '' );
		if ( '' === $text ) {
			return new WP_Error( 'flaghoist_outbound_ai_failed', __( 'The AI provider gave no text. Try again later.', 'flaghoist-outbound' ) );
		}
		return Broadcasts::clean_text( $text );
	}

	/**
	 * The error when no provider is set up.
	 *
	 * @return WP_Error
	 */
	public static function unavailable(): WP_Error {
		return new WP_Error( 'flaghoist_outbound_ai_unavailable', __( 'No AI provider is set up on this site (Settings, Connectors).', 'flaghoist-outbound' ) );
	}

	/**
	 * The names of the contacts mentioned in a text that a suggestion left out (their token is gone).
	 *
	 * @param string $before Text sent.
	 * @param string $after  Suggestion.
	 * @return string[]
	 */
	public static function lost_mentions( string $before, string $after ): array {
		$lost = array_diff( Mentions::contact_ids( $before ), Mentions::contact_ids( $after ) );
		return array_values( array_filter( array_map( array( Contacts::class, 'name' ), $lost ) ) );
	}
}
