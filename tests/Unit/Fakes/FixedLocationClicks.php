<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Domain\Clicks\Button;
use Affibloom\Domain\Clicks\ClickStore;

/**
 * A click store that knows only each location's clicks, for the Locations tab's tests.
 */
final class FixedLocationClicks implements ClickStore {

	/**
	 * Builds the store.
	 *
	 * @param array<int, int> $clicks Clicks in the last 30 days, by location.
	 */
	public function __construct( private array $clicks = array() ) {}

	public function add( string $day, int $product_id, int $post_id, int $location, Button $button ): void {}

	public function total_since( string $day ): int {
		return 0;
	}

	public function by_location( string $day, array $location_ids ): array {
		return array_intersect_key( $this->clicks, array_flip( $location_ids ) );
	}

	public function delete_before( string $day ): void {}

	public function totals_since( string $day, array $product_ids ): array {
		return array();
	}
}
