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
use Affibloom\Domain\Product\Product;

/**
 * What an Amazon search or lookup answers (Phase A, Task AG43), in one place so the Amazon tab's REST route and the
 * abilities answer the same words: a search result as the tab draws it, a page of them, and one item as the lookup gives
 * it, from Amazon or from the stored copy. Task AG44 adds what a Refresh answers and the words of its refusals and of a
 * bulk sync's, which the product page's REST routes and the abilities share.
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
			'monetized_url'   => $product->monetized_url,
			'is_prime'        => $product->is_prime,
		);
	}

	/**
	 * What Validate is given, cleaned as the Product Data API card's route has always cleaned it (Task AG45): the Credential ID
	 * and the Secret are kept as typed (CredentialsService trims them: any character may be part of a secret), the Partner tag
	 * and the Version are plain text, and the country is a key. Anything that is not text counts as empty.
	 *
	 * @param array<string, mixed> $params The typed values by name: credential_id, secret, partner_tag, version and country.
	 * @return array{input: array{credential_id: string, secret: string, partner_tag: string, version: string}, country: string}
	 */
	public static function credentials_input( array $params ): array {
		$text = static fn( string $key ): string => is_string( $params[ $key ] ?? null ) ? $params[ $key ] : '';

		return array(
			'input'   => array(
				'credential_id' => $text( 'credential_id' ),
				'secret'        => $text( 'secret' ),
				'partner_tag'   => sanitize_text_field( $text( 'partner_tag' ) ),
				'version'       => sanitize_text_field( $text( 'version' ) ),
			),
			'country' => sanitize_key( $text( 'country' ) ),
		);
	}

	/**
	 * What a Refresh answers: the product's name and image link as they now stand, its features, and the Amazon data stored
	 * for it (price, stock, time of the fetch).
	 *
	 * @param Product       $product The product after the refresh.
	 * @param AmazonProduct $data    Amazon's data stored for it.
	 * @param bool          $renamed Whether Amazon's title replaced a placeholder name.
	 * @return array{name: string, renamed: bool, image_url: string, features: list<string>, price: string, out_of_stock: bool, last_updated: string}
	 */
	public static function refresh( Product $product, AmazonProduct $data, bool $renamed ): array {
		return array(
			'name'         => $product->name,
			'renamed'      => $renamed,
			'image_url'    => $product->image_url,
			'features'     => $product->features,
			'price'        => $data->price,
			'out_of_stock' => $data->out_of_stock,
			'last_updated' => $data->last_updated,
		);
	}

	/**
	 * The error code, HTTP status and words for a refused Refresh, in Lasso's words where it has them (R35): 404 no such
	 * product, 422 not an Amazon product with an ASIN, 409 no usable credentials, 502 Amazon failed (with the error's kind)
	 * or gave no image.
	 *
	 * @param RefreshFailed $refused Why.
	 * @return array{code: string, status: int, message: string}
	 */
	public static function refresh_refusal( RefreshFailed $refused ): array {
		[ $status, $message ] = match ( $refused->reason ) {
			RefreshFailed::NOT_FOUND      => array( 404, __( 'This product no longer exists.', 'affibloom' ) ),
			RefreshFailed::NOT_AMAZON     => array( 422, __( 'Refresh is for Amazon products with an ASIN.', 'affibloom' ) ),
			RefreshFailed::NOT_CONFIGURED => array( 409, __( 'Needs the Amazon API', 'affibloom' ) ),
			/* translators: %s: Amazon's error code, such as NotFound. */
			RefreshFailed::FAILED         => array( 502, sprintf( __( 'Amazon fetch failed (%s).', 'affibloom' ), $refused->kind ) ),
			default                       => array( 502, __( 'Could not fetch Amazon product image.', 'affibloom' ) ),
		};

		return array(
			'code'    => 'affibloom_' . $refused->reason,
			'status'  => $status,
			'message' => $message,
		);
	}

	/**
	 * The error code, HTTP status and words for a bulk sync that cannot start, in Lasso's words (R42): 409 while one runs or
	 * without credentials, 400 when nothing is pending.
	 *
	 * @param BulkSyncRefused $refused Why.
	 * @return array{code: string, status: int, message: string}
	 */
	public static function bulk_sync_refusal( BulkSyncRefused $refused ): array {
		[ $status, $message ] = match ( $refused->reason ) {
			BulkSyncRefused::RUNNING => array( 409, __( 'Bulk Amazon sync is already running.', 'affibloom' ) ),
			BulkSyncRefused::NOTHING => array( 400, __( 'No Amazon links need syncing.', 'affibloom' ) ),
			default                  => array( 409, __( 'Needs the Amazon API', 'affibloom' ) ),
		};

		return array(
			'code'    => 'affibloom_bulk_sync_' . $refused->reason,
			'status'  => $status,
			'message' => $message,
		);
	}
}
