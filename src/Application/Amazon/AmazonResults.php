<?php
/**
 * What an Amazon search or lookup answers, shaped for REST and for abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Amazon;

use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Amazon\CatalogItem;
use Affibloom\Domain\Amazon\Marketplace;
use Affibloom\Domain\Amazon\SearchPage;

/**
 * What an Amazon search or lookup answers (Phase A, Task AG43), in one place so the Amazon tab's REST route and the
 * abilities answer the same words: a search result as the tab draws it, a page of them, and one item as the lookup gives
 * it, from Amazon or from the stored copy.
 */
final class AmazonResults {

	/**
	 * A page of search results: its items, the page and whether another follows.
	 *
	 * @param SearchPage $found   What Amazon gave.
	 * @param string     $country The searched store's code.
	 * @return array{items: list<array{asin: string, title: string, image: string, price: string, url: string}>, page: int, has_more: bool}
	 */
	public static function page( SearchPage $found, string $country ): array {
		$store = Marketplace::host( $country );

		return array(
			'items'    => array_map( static fn( CatalogItem $item ): array => self::search_item( $item, $store ), $found->items ),
			'page'     => $found->page,
			'has_more' => $found->has_more(),
		);
	}

	/**
	 * A search result as the tab draws it. The image and the product page are kept only when they are https links
	 * (Lasso's tab shows no other); the product page falls back to the ASIN's page on the searched store (Task GF2).
	 *
	 * @param CatalogItem $item  The result.
	 * @param string      $store The searched store's host, for an item without its page.
	 * @return array{asin: string, title: string, image: string, price: string, url: string}
	 */
	public static function search_item( CatalogItem $item, string $store ): array {
		$asin = strtoupper( $item->asin );

		return array(
			'asin'  => $asin,
			'title' => '' === $item->title ? $asin : $item->title,
			'image' => str_starts_with( $item->image, 'https://' ) ? $item->image : '',
			'price' => $item->price,
			'url'   => str_starts_with( $item->url, 'https://' ) ? $item->url : 'https://' . $store . '/dp/' . $asin,
		);
	}

	/**
	 * One item as Amazon gave it, in the lookup's words.
	 *
	 * @param CatalogItem $item    What Amazon gave.
	 * @param string      $country The store asked.
	 * @return array<string, mixed>
	 */
	public static function live( CatalogItem $item, string $country ): array {
		$detail = trim( $item->availability->type . ( '' !== $item->availability->type && '' !== $item->availability->message ? ': ' : '' ) . $item->availability->message );

		return array(
			'asin'            => strtoupper( $item->asin ),
			'country'         => $country,
			'title'           => $item->title,
			'image'           => $item->image,
			'price'           => $item->price,
			'currency'        => $item->currency,
			'savings'         => $item->savings,
			'savings_percent' => $item->savings_percent,
			'basis'           => $item->basis,
			'in_stock'        => $item->availability->in_stock,
			'availability'    => $detail,
			'features'        => $item->features,
			'url'             => $item->url,
		);
	}

	/**
	 * One item as the store kept it (what the Extension API's amazon_product gives), in the lookup's words.
	 *
	 * @param AmazonProduct $product The stored row.
	 * @return array<string, mixed>
	 */
	public static function stored( AmazonProduct $product ): array {
		return array(
			'asin'            => $product->asin,
			'country'         => $product->country,
			'title'           => $product->name,
			'image'           => $product->image,
			'price'           => $product->price,
			'currency'        => $product->currency,
			'savings'         => $product->savings_amount,
			'savings_percent' => $product->savings_percent,
			'basis'           => $product->savings_basis,
			'in_stock'        => ! $product->out_of_stock,
			'availability'    => '',
			'features'        => $product->features,
			'url'             => $product->base_url,
			'last_updated'    => $product->last_updated,
			'stored_source'   => $product->source,
		);
	}
}
