<?php
/**
 * Placeholder product names.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Domain\Product;

/**
 * Placeholders: no name, the default title "Add a Link Title" or its slug,
 * the default Amazon name "Amazon" (deviation 146). A product named so takes the new Amazon product's name when its
 * Primary URL moves to another ASIN, even with "Keep title when URL replaced" on (F1 requirements 9, S8).
 */
final class PlaceholderName {

	private const NAMES = array( 'Add a Link Title', 'Amazon' );

	private const SLUG = 'add-a-link-title';

	/**
	 * Whether the name is one of the placeholders. Names compare exactly, as with `===`; the slug without case,
	 * since the name is lower-cased before comparing it with sanitize_title( the default title ).
	 *
	 * @param string $name A product name.
	 */
	public static function is( string $name ): bool {
		$name = trim( $name );

		return '' === $name || in_array( $name, self::NAMES, true ) || self::SLUG === strtolower( $name );
	}
}
