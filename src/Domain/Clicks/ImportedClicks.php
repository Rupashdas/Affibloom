<?php
/**
 * Clicks a product was given from another plugin's figures.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Domain\Clicks;

/**
 * A product's imported click figure (staging audit 2026-11-30): another plugin's total for the last 30 days, kept as
 * one dated row apart from the readers' clicks, so the Clicks (30 days) figures carry it while it is in the window and
 * a second import replaces it instead of adding to it.
 */
interface ImportedClicks {

	/**
	 * The product's imported clicks; 0 when it has none.
	 *
	 * @param int $product_id The product.
	 */
	public function imported( int $product_id ): int;

	/**
	 * Replaces the product's imported clicks with this figure, dated this day; 0 removes them.
	 *
	 * @param int    $product_id The product.
	 * @param int    $clicks     The figure.
	 * @param string $day        The UTC day, "Y-m-d".
	 */
	public function import( int $product_id, int $clicks, string $day ): void;
}
