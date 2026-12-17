<?php
/**
 * One page of the Dashboard list with everything its columns show.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Dashboard;

use Affibloom\Domain\Group\Group;
use Affibloom\Domain\LinkHealth\AlertListing;
use Affibloom\Domain\LinkHealth\AlertState;
use Affibloom\Domain\Product\ListOrder;
use Affibloom\Domain\Product\ProductPage;

/**
 * The Dashboard's page (Phase A, Task AG10): the products, and for each one its alert, groups, public link, places,
 * clicks and opportunities; with the list's size, the sort it ended up with and the tabs' counts.
 */
final class DashboardRows {

	/**
	 * Builds the rows.
	 *
	 * @param ProductPage                                                                                $page            The page of products.
	 * @param list<int>                                                                                  $ids             Their IDs, in order.
	 * @param array<int, AlertState>                                                                     $alerts_of       Each one's Alert cell.
	 * @param array<int, list<Group>>                                                                    $groups_of       Each one's groups.
	 * @param array<int, string>                                                                         $links_of        Each one's public link.
	 * @param array<int, int>                                                                            $locations       Each one's places.
	 * @param bool                                                                                       $known           Whether those counts are known yet.
	 * @param array<int, int>                                                                            $clicks          Each one's clicks in the last 30 days.
	 * @param array<int, int>                                                                            $opportunities   Each one's opportunity count.
	 * @param AlertListing                                                                               $listing         The Alert sort and tab.
	 * @param ListOrder                                                                                  $order           The sort used.
	 * @param bool                                                                                       $sort_downgraded The sort asked for was not allowed on this tab.
	 * @param int                                                                                        $library         The library's size.
	 * @param array{broken: int, out_of_stock: int, opportunities: int, warm_up: bool, amazon_api: bool} $counts The tabs' counts.
	 */
	public function __construct(
		public readonly ProductPage $page,
		public readonly array $ids,
		public readonly array $alerts_of,
		public readonly array $groups_of,
		public readonly array $links_of,
		public readonly array $locations,
		public readonly bool $known,
		public readonly array $clicks,
		public readonly array $opportunities,
		public readonly AlertListing $listing,
		public readonly ListOrder $order,
		public readonly bool $sort_downgraded,
		public readonly int $library,
		public readonly array $counts,
	) {}
}
