<?php
/**
 * A variants list as the Variants tab cleans it.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Variants;

use Affibloom\Domain\Variant\VariantKind;

/**
 * Cleans a product's variants list before VariantService checks it (F27 R3): names go through wp_kses_post and are
 * trimmed, keys are trimmed and normalised for the product's kind (sanitize_title for a permalink, sanitize_text_field for
 * a tracking ID). The Variants tab's route, the Extension API and the set-product-variants ability all clean the same way.
 */
final class VariantInput {

	/**
	 * The rows, cleaned; a row's missing `name` or `key` is the empty string.
	 *
	 * @param list<array{name?: string, key?: string}> $rows The list as sent.
	 * @param VariantKind                              $kind The product's kind now.
	 * @return list<array{name: string, key: string}>
	 */
	public static function clean( array $rows, VariantKind $kind ): array {
		$clean = array();
		foreach ( $rows as $row ) {
			$key     = trim( (string) ( $row['key'] ?? '' ) );
			$clean[] = array(
				'name' => trim( wp_kses_post( (string) ( $row['name'] ?? '' ) ) ),
				'key'  => VariantKind::Permalink === $kind ? sanitize_title( $key ) : sanitize_text_field( $key ),
			);
		}

		return $clean;
	}
}
