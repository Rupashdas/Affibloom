<?php
/**
 * Finding a published product by its id, link, slug or ASIN.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Products;

use Affibloom\Domain\Amazon\Marketplace;
use Affibloom\Domain\InvalidField;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductRepository;
use Closure;

/**
 * The ways a product is named from outside: by id, by its link (the add flow's key), by its slug (or an old one) and by
 * an Amazon item. Published products only. The Extension API and `get-product` share it (Phase A, Task AG7).
 */
final class ProductLookup {

	/**
	 * Builds the lookup.
	 *
	 * @param ProductService         $service         Reads by id.
	 * @param ProductRepository      $products        The rest.
	 * @param Closure(): string|null $default_country The site's default store when an ASIN comes without one.
	 */
	public function __construct( private ProductService $service, private ProductRepository $products, private ?Closure $default_country = null ) {}

	/**
	 * The product a key names; the first of id, url, slug and asin that is given.
	 *
	 * @param array{id?: int, url?: string, slug?: string, asin?: string, country?: string} $key How the product is named.
	 */
	public function find( array $key ): ?Product {
		if ( isset( $key['id'] ) ) {
			return $this->service->get( (int) $key['id'] );
		}
		if ( isset( $key['url'] ) ) {
			return $this->with_link( $key['url'] );
		}
		if ( isset( $key['slug'] ) ) {
			return $this->at_slug( $key['slug'] );
		}
		if ( isset( $key['asin'] ) ) {
			return $this->amazon( $key['asin'], $key['country'] ?? '' );
		}

		return null;
	}

	/**
	 * The product whose Primary URL is this link, by the add flow's key (case, a trailing slash and "&amp;" aside).
	 *
	 * @param string $url The link.
	 */
	private function with_link( string $url ): ?Product {
		try {
			$key = AffiliateUrl::from_string( $url )->key();
		} catch ( InvalidField ) {
			return null;
		}

		return $this->products->find_by_url_key( $key );
	}

	/**
	 * The product that answers at a slug, as its slug or an old one.
	 *
	 * @param string $slug The slug.
	 */
	private function at_slug( string $slug ): ?Product {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return null;
		}

		return $this->products->find_by_slug( $slug ) ?? $this->products->find_by_old_slug( $slug );
	}

	/**
	 * An Amazon product by ASIN and store; the site's default store when none is given.
	 *
	 * @param string $asin    The ASIN.
	 * @param string $country The store's country code, or ''.
	 */
	private function amazon( string $asin, string $country ): ?Product {
		$asin    = strtoupper( trim( $asin ) );
		$country = strtolower( trim( $country ) );
		if ( '' === $country ) {
			$default = null === $this->default_country ? '' : ( $this->default_country )();
			$country = Marketplace::is_country( $default ) ? $default : Marketplace::DEFAULT_COUNTRY;
		}

		return '' === $asin || ! Marketplace::is_country( $country ) ? null : $this->products->find_amazon( $asin, $country );
	}
}
