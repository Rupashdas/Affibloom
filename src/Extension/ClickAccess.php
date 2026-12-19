<?php
/**
 * What the extension API may do with imported click figures.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Extension;

use Affibloom\Domain\Clicks\ImportedClicks;
use Affibloom\Domain\Product\ProductRepository;
use Closure;
use InvalidArgumentException;

/**
 * What the extension API may do with imported click figures (staging audit 2026-11-30): give a product another plugin's
 * clicks of the last 30 days as one row dated today, so the Dashboard's Clicks columns show them for the next 30 days,
 * and read that figure back so a second run changes nothing.
 */
final class ClickAccess {

	/**
	 * Builds the access.
	 *
	 * @param ImportedClicks           $clicks   The imported figures.
	 * @param ProductRepository        $products The products, to know an ID is one.
	 * @param (Closure(): string)|null $today    Today's UTC day, "Y-m-d"; gmdate's when null.
	 */
	public function __construct( private ImportedClicks $clicks, private ProductRepository $products, private ?Closure $today = null ) {}

	/**
	 * The product's imported clicks; 0 when it has none.
	 *
	 * @param int $product The product.
	 */
	public function imported( int $product ): int {
		return $this->clicks->imported( $product );
	}

	/**
	 * Replaces the product's imported clicks, dated today; 0 removes them.
	 *
	 * @param int $product The product.
	 * @param int $clicks  The figure.
	 * @throws InvalidArgumentException When the figure is negative, or the ID is not an Affibloom product (any status: the
	 *                                  Migrator gives trashed and retired products their clicks too).
	 */
	public function import( int $product, int $clicks ): void {
		if ( $product <= 0 || $clicks < 0 ) {
			throw new InvalidArgumentException( esc_html( "clicks: invalid ($product, $clicks)" ) );
		}
		if ( ! $this->products->is_product( $product ) ) {
			throw new InvalidArgumentException( esc_html( "No product $product." ) );
		}
		$this->clicks->import( $product, $clicks, null === $this->today ? gmdate( 'Y-m-d' ) : ( $this->today )() );
	}
}
