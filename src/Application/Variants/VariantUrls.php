<?php
/**
 * The address each variant gives out.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Variants;

use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Variant\Variant;
use Affibloom\Domain\Variant\VariantKind;
use Affibloom\Domain\Variant\VariantUrl;

/**
 * Each variant's name, key and the address it gives out (F27 R8, R9), under the product's kind now (R23): the rows the
 * Variants tab prints and the product an agent reads (Phase A, Task AG7).
 */
final class VariantUrls {

	/**
	 * The rows.
	 *
	 * @param Product       $product  The product.
	 * @param list<Variant> $variants Its variants.
	 * @param string        $home     The site's home address.
	 * @return list<array{id: int, name: string, key: string, url: string}>
	 */
	public static function rows( Product $product, array $variants, string $home ): array {
		$kind = VariantKind::of( $product );
		$rows = array();
		foreach ( $variants as $variant ) {
			$rows[] = array(
				'id'   => $variant->id,
				'name' => $variant->name,
				'key'  => $variant->key,
				'url'  => VariantUrl::of( $kind, $variant->key, $home, $product->url->value() ),
			);
		}

		return $rows;
	}
}
