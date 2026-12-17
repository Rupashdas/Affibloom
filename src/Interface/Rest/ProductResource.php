<?php
/**
 * Products as REST arrays.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Rest;

use Affibloom\Domain\Group\Group;
use Affibloom\Domain\Product\Product;
use Affibloom\Interface\Products\ProductView;
use Affibloom\Interface\PublicLinks;

/**
 * Products as REST arrays.
 */
final class ProductResource {

	/**
	 * Builds the resource.
	 *
	 * @param PublicLinks|null $links The public link (F24, Task CL3); without it, the destination.
	 */
	public function __construct( private ?PublicLinks $links = null ) {}

	/**
	 * The short form returned after adding.
	 *
	 * @param Product $product A saved product.
	 * @return array{id: int, name: string, url: string}
	 */
	public function summary( Product $product ): array {
		return array(
			'id'   => (int) $product->id,
			'name' => $product->name,
			'url'  => $product->url->value(),
		);
	}

	/**
	 * Every field as stored, for the product page to show what was saved (F1 requirements 9 S15) and for quick edit.
	 *
	 * @param Product     $product A saved product.
	 * @param list<Group> $groups  The groups it is in (F23).
	 * @return array<string, mixed>
	 */
	public function full( Product $product, array $groups = array() ): array {
		return ProductView::fields( $product, $groups, $this->links );
	}
}
