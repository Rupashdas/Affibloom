<?php
/**
 * How many click rows a day is older than.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Domain\Clicks;

/**
 * Counts the click rows the retention would remove, so a clean-up can say how many before it removes them.
 */
interface ClickCount {

	/**
	 * How many rows are of days before this one.
	 *
	 * @param string $day The first UTC day kept, "Y-m-d".
	 */
	public function count_before( string $day ): int;
}
