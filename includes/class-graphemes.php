<?php
/**
 * Counts characters the way people see them (grapheme clusters: an emoji with a skin tone is one), as AT Protocol
 * networks count their limit. Falls back to code points when PHP's intl extension is missing.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Character counter.
 */
final class Graphemes {

	/**
	 * Length of a text.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	public static function count( string $text ): int {
		if ( function_exists( 'grapheme_strlen' ) ) {
			$count = grapheme_strlen( $text );
			if ( is_int( $count ) ) {
				return $count;
			}
		}
		return mb_strlen( $text, 'UTF-8' );
	}
}
