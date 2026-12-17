<?php
/**
 * The product page's offer to save a link's tracking ID.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Products;

use Affibloom\Domain\Amazon\AmazonUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;

/**
 * Lasso's amazon-url-detected notice (Task 14D): on an Amazon product's page when the site has no tracking ID, the
 * link's tag to offer ('' when it has none, and the notice links to Settings → Amazon instead).
 */
final class TrackingOffer {

	/** The Settings tab the notice sends the reader to. */
	public const SETTINGS_TAB = 'amazon';

	/**
	 * The offer.
	 *
	 * @param Product $product  The product.
	 * @param string  $site_tag The site's tracking ID.
	 * @return array{tag: string, settings_tab: string}|null Null when there is nothing to offer.
	 */
	public static function for( Product $product, string $site_tag ): ?array {
		if ( ProductType::Amazon !== $product->type || '' !== $site_tag ) {
			return null;
		}
		$amazon = AmazonUrl::from( $product->url );

		return array(
			'tag'          => null === $amazon ? '' : $amazon->tag(),
			'settings_tab' => self::SETTINGS_TAB,
		);
	}
}
