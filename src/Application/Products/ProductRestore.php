<?php
/**
 * Bringing trashed products back.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Products;

use Affibloom\Domain\Product\ProductRepository;

/**
 * Restore for the restore-products ability (Task AG32): each trashed Affibloom product goes back to the library,
 * published, with the slug it had and everything stored on it. It acts only on trashed products: a published or retired
 * one, another post type and an ID that does not exist are skipped with a reason. It checks no capability; the ability's
 * permission check does that.
 */
final class ProductRestore {

	/**
	 * Builds the service.
	 *
	 * @param ProductRepository $products Product storage.
	 */
	public function __construct( private ProductRepository $products ) {}

	/**
	 * Restores each trashed product among the IDs, once each, in the order given.
	 *
	 * @param list<int> $ids The products' IDs.
	 * @return array{restored: list<int>, skipped: list<array{id: int, reason: string}>} A skipped ID has `not_a_product` (no
	 *         such product, or another post type) or `not_trashed` (published or retired, or the storage refused it).
	 */
	public function restore( array $ids ): array {
		$restored = array();
		$skipped  = array();
		foreach ( array_values( array_unique( $ids ) ) as $id ) {
			if ( ! $this->products->is_product( $id ) ) {
				$skipped[] = array(
					'id'     => $id,
					'reason' => 'not_a_product',
				);
			} elseif ( $this->products->untrash( $id ) ) {
				$restored[] = $id;
			} else {
				$skipped[] = array(
					'id'     => $id,
					'reason' => 'not_trashed',
				);
			}
		}

		return array(
			'restored' => $restored,
			'skipped'  => $skipped,
		);
	}
}
