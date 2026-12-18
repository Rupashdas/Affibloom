<?php
/**
 * Closing a product page's issue bar.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\LinkHealth;

use Affibloom\Application\Products\ProductNotFound;
use Affibloom\Domain\Product\ProductRepository;
use Closure;
use InvalidArgumentException;

/**
 * Closes a product page's broken or out-of-stock bar (F11 R29, D17): for 7 days, or until a time the caller gives. The
 * product may have any status, but must be an Affibloom product. It checks no capability: the product page's route and the
 * dismiss-product-alert ability check who may edit the product, and the Extension API is a trusted code API.
 */
final class AlertDismissal {

	/** How long a bar stays closed when no time is given: 7 days. */
	private const DISMISS_FOR = 7 * 86400;

	/**
	 * Builds the service.
	 *
	 * @param AlertDismissals   $dismissals The closed bars.
	 * @param ProductRepository $products   The products, to tell a product from any other post.
	 * @param Closure(): int    $now        The time now, a Unix time.
	 */
	public function __construct( private AlertDismissals $dismissals, private ProductRepository $products, private Closure $now ) {}

	/**
	 * Closes the bar.
	 *
	 * @param int      $product The product.
	 * @param string   $type    AlertDismissals::BROKEN or AlertDismissals::OUT_OF_STOCK.
	 * @param int|null $until   Until when, a Unix time; null for 7 days from now.
	 * @return int Until when the bar stays closed.
	 * @throws InvalidArgumentException When the type is not a bar.
	 * @throws ProductNotFound          When the ID is not an Affibloom product (any status).
	 */
	public function dismiss( int $product, string $type, ?int $until = null ): int {
		if ( ! in_array( $type, array( AlertDismissals::BROKEN, AlertDismissals::OUT_OF_STOCK ), true ) ) {
			throw new InvalidArgumentException( 'type: invalid' );
		}
		if ( ! $this->products->is_product( $product ) ) {
			throw new ProductNotFound( 'No product.' );
		}
		$until ??= ( $this->now )() + self::DISMISS_FOR;
		$this->dismissals->close( $product, $type, $until );

		return $until;
	}
}
