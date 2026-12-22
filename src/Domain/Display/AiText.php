<?php
/**
 * Where a prompt's stored text is kept.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Domain\Display;

/**
 * An AI text's key (F30 R40, D14): the format (`html` or `text`) and the hash of the trimmed prompt, the same key shape as the
 * older transients (`<format><md5(serialize(prompt))>`), so cached texts can move over
 * (Task 26).
 */
final class AiText {

	/**
	 * The formats asked for; `html` when the shortcode names none or another.
	 */
	public const FORMATS = array( 'html', 'text' );

	/**
	 * The key of a prompt's text.
	 *
	 * @param string $prompt The shortcode's `prompt`.
	 * @param string $format The shortcode's `format`.
	 */
	public static function key( string $prompt, string $format ): string {
		$format = in_array( $format, self::FORMATS, true ) ? $format : 'html';

		return $format . md5( serialize( trim( $prompt ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The key shape is kept for older cached texts.
	}
}
