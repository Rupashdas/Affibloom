<?php
/**
 * The Dashboard: Lasso's main list of products.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Admin;

use Affibloom\Interface\PublicLinks;
use Affibloom\Application\Dashboard\DashboardFilters;
use Affibloom\Application\Dashboard\DashboardQuery;
use Affibloom\Application\Dashboard\SavedViewService;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\LinkHealth\LinkIssueQuery;
use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Locations\LocationCounts;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Opportunities\OpportunityService;
use Affibloom\Interface\Template;
use Affibloom\Application\Shell\TourState;

/**
 * The Dashboard: Lasso's main list of products. The page prints the first list; Task 13D's REST route refreshes
 * it in place after that, through the same partial.
 */
final class DashboardScreen {

	/**
	 * F19 R5's words when an address sorts by the opportunity count outside its tab (Task O8); the route says the same.
	 */
	public static function opportunity_sort_notice(): string {
		return __( 'Sorting by Opportunities is only available on the Opportunities tab. Showing All Links sorted by Last Updated instead.', 'affibloom' );
	}

	/**
	 * Builds the screen.
	 *
	 * @param Template           $template Template renderer.
	 * @param ProductService     $products The product library.
	 * @param PerPage            $per_page How many products this editor sees at a time.
	 * @param SavedViewService   $views    This editor's saved views (Task 13E).
	 * @param Notice             $notice   The toast after a redirect: "Product deleted." (Task 17A).
	 * @param GroupService       $groups   The Groups column, the Group filter and the pickers (Tasks G3, G5).
	 * @param PublicLinks        $links    The rows' public links (F24 R14; Task CL7).
	 * @param LinkIssueQuery     $alerts The Alert column, its sort and the alert tabs (F11, Tasks 31A, 31B).
	 * @param LocationCounts     $locations The Locations column (F12 L1-L3; Task 36A).
	 * @param ClickReport        $clicks    The Clicks column (F12 R10, D8; Task 34A).
	 * @param OpportunityService $opportunities The Alert column's lightbulb (F22 R52-R54; Task O8).
	 * @param TourState|null     $tour          Whether the first-visit tour is still due (F38 R59; Task ON8).
	 */
	public function __construct(
		private Template $template,
		private ProductService $products,
		private PerPage $per_page,
		private SavedViewService $views,
		private Notice $notice,
		private GroupService $groups,
		private PublicLinks $links,
		private LinkIssueQuery $alerts,
		private LocationCounts $locations,
		private ClickReport $clicks,
		private OpportunityService $opportunities,
		private ?TourState $tour = null,
	) {}

	/**
	 * Prints the page. WordPress has already checked the capability (Capabilities::PRODUCTS, in AdminMenu).
	 */
	public function render(): void {
		$per_page = $this->per_page->choose( AdminRequest::int( 'per_page', 0 ) );
		$filters  = DashboardFilters::from_input(
			array(
				's'                => AdminRequest::text( 's' ),
				'link_type'        => AdminRequest::key( 'link_type', '' ),
				'group'            => AdminRequest::text( 'group' ),
				'post_id'          => AdminRequest::int( 'post_id', 0 ),
				'filter'           => AdminRequest::key( 'filter', '' ),
				'orderby'          => AdminRequest::key( 'orderby', '' ),
				'order'            => AdminRequest::key( 'order', '' ),
				'placements'       => AdminRequest::key( 'placements', '' ),
				'comparison_table' => AdminRequest::key( 'comparison_table', '' ),
				'paged'            => AdminRequest::int( 'paged', 1 ),
				'per_page'         => $per_page,
			),
			$this->groups
		);
		$rows     = $this->query()->rows( $filters, time() );
		$products = $rows->page;
		$term     = $filters->term;
		$group    = $filters->group;
		$one      = $filters->post_id;
		$alerts   = $rows->listing;
		$order    = $rows->order;

		$this->template->render(
			'admin/dashboard',
			array(
				// F38 R59 (Task ON8): the tour, until someone ends it with Done or Skip.
				'tour'          => null !== $this->tour && ! $this->tour->done(),
				'products'      => $products,
				'term'          => $term->text(),
				'link_kind'     => $filters->link_kind,
				'group'         => $group,
				'placement'     => $filters->placement,
				'tables'        => $filters->tables,
				'order'         => $order,
				'group_list'    => $this->groups->all(),
				'groups_of'     => $rows->groups_of,
				'links_of'      => $rows->links_of,
				'views'         => $this->views->list( get_current_user_id() ),
				'url'           => DashboardUrl::to( $term->text(), $filters->link_kind, 1, $per_page, $group, $one, $alerts, $filters->placement, $order, $filters->tables ),
				// Every list argument but the page, for the GET forms' hidden inputs (Task 13F).
				'args'          => DashboardUrl::args( $term->text(), $filters->link_kind, 1, $per_page, $group, $one, $alerts, $filters->placement, $order, $filters->tables ),
				'alerts_of'     => $rows->alerts_of,
				'listing'       => $alerts,
				// The Locations column (Task 36A): each row's count, and whether a 0 is known yet (the clock).
				'locations'     => $rows->locations,
				'known'         => $rows->known,
				'clicks'        => $rows->clicks,
				// The Alert column's lightbulb (F22 R52-R54; Task O8): posts on the Opportunities tab, rows elsewhere.
				'opportunities' => $rows->opportunities,
				'clicks_30'     => $this->clicks->total( time() ),
				'counts'        => $rows->counts,
				'library'       => $rows->library,
				'notice'        => $rows->sort_downgraded ? self::opportunity_sort_notice() : $this->notice->message(),
			)
		);
	}

	/**
	 * The list's reads, over this screen's own services (the REST route builds the same).
	 */
	private function query(): DashboardQuery {
		return new DashboardQuery( $this->products, $this->groups, $this->links->of( ... ), $this->alerts, $this->locations, $this->clicks, $this->opportunities );
	}
}
