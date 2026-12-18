<?php
/**
 * The Dashboard's list and summary, read.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Dashboard;

use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\LinkHealth\LinkIssueQuery;
use Affibloom\Application\Locations\LocationCounts;
use Affibloom\Application\Opportunities\OpportunityService;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Shell\JobBoard;
use Affibloom\Domain\LinkHealth\AlertListing;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Domain\Product\ListOrder;
use Affibloom\Domain\Product\Placement;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Domain\Product\TableFilter;
use Closure;

/**
 * What the Dashboard screen, its REST route and the AI abilities read (Phase A, Task AG10). It only reads: the page size
 * is chosen by the caller (PerPage remembers it in user meta, which stays with the screen and the route), and no
 * background job is woken.
 */
final class DashboardQuery {

	/**
	 * Builds the query.
	 *
	 * @param ProductService                             $products      The product library.
	 * @param GroupService                               $groups        The Groups column and the Group filter.
	 * @param Closure(list<Product>): array<int, string> $links_of      Each product's public link by ID.
	 * @param LinkIssueQuery                             $alerts        The Alert column, its sort and the tabs.
	 * @param LocationCounts                             $locations     The Locations column.
	 * @param ClickReport                                $clicks        The Clicks column.
	 * @param OpportunityService                         $opportunities The Alert column's lightbulb.
	 * @param JobBoard|null                              $jobs          The running background jobs (the summary's).
	 */
	public function __construct(
		private ProductService $products,
		private GroupService $groups,
		private Closure $links_of,
		private LinkIssueQuery $alerts,
		private LocationCounts $locations,
		private ClickReport $clicks,
		private OpportunityService $opportunities,
		private ?JobBoard $jobs = null,
	) {}

	/**
	 * The filters for cleaned request values.
	 *
	 * @param array<string, mixed> $raw See DashboardFilters::from_input().
	 */
	public function filters( array $raw ): DashboardFilters {
		return DashboardFilters::from_input( $raw, $this->groups );
	}

	/**
	 * The Group filter to save in a view for a value: all groups (0) and "Not in Groups" (-1) as they are, a group's ID only
	 * while the group exists, else all groups.
	 *
	 * @param int $value The asked-for filter.
	 */
	public function choose_group( int $value ): int {
		return $this->groups->choose_filter( $value );
	}

	/**
	 * One page of the list with each row's columns.
	 *
	 * @param DashboardFilters $f   What was asked for.
	 * @param int              $now Now, as a Unix time.
	 */
	public function rows( DashboardFilters $f, int $now ): DashboardRows {
		$listing = $this->alerts->listing( $f->order->direction_of( ListOrder::ALERT ), $f->tab );
		$page    = $this->products->list( $f->term, $f->link_kind, $f->page, $f->per_page, $f->group, $f->post_id, $listing, $f->placement, $f->order, $f->tables );
		$ids     = array_map( static fn( $product ): int => (int) $product->id, $page->items );

		return new DashboardRows(
			$page,
			$ids,
			$this->alerts->for_products( $ids ),
			$this->groups->for_products( $ids ),
			( $this->links_of )( $page->items ),
			$this->locations->of( $ids ),
			$this->locations->known(),
			$this->clicks->totals_for( $ids, $now ),
			$this->opportunities->per_product( $ids, AlertListing::OPPORTUNITIES === $listing->tab ),
			$listing,
			$f->order,
			$f->asked !== $f->order,
			// Every answer carries the library's size, as Lasso's carries its counts (Task 13I; F19 D18).
			$this->products->count(),
			// The tabs' counts follow the search and the filters (Task 31B; F11 R24).
			$this->alerts->counts( $f->term, $f->link_kind, $f->group, $f->post_id, $f->placement, $f->tables )
		);
	}

	/**
	 * The Dashboard's tiles, whole library: its size, the tabs' counts, the last 30 days' clicks and the jobs running.
	 * The jobs are read from their stored state; nothing is woken. Notices stay with the admin layer.
	 *
	 * @param int $now Now, as a Unix time.
	 * @return array{library: int, counts: array{broken: int, out_of_stock: int, opportunities: int, warm_up: bool, amazon_api: bool}, clicks_30d: int, jobs: list<array{name: string, done: int, total: int, line: string}>}
	 */
	public function summary( int $now ): array {
		return array(
			'library'    => $this->products->count(),
			'counts'     => $this->alerts->counts( SearchTerm::from_input( '' ), LinkKind::All, 0, 0, Placement::Any, TableFilter::Any ),
			'clicks_30d' => $this->clicks->total( $now ),
			'jobs'       => null === $this->jobs ? array() : $this->jobs->rows(),
		);
	}
}
