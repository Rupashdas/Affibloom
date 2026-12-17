<?php
/**
 * The Dashboard without page reloads: the list (affibloom/v1/dashboard/products) and saved views
 * (affibloom/v1/dashboard/views).
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Rest;

use Affibloom\Domain\Product\TableFilter;
use Affibloom\Interface\PublicLinks;
use Affibloom\Application\Dashboard\DashboardFilters;
use Affibloom\Application\Dashboard\DashboardQuery;
use Affibloom\Application\Dashboard\SavedViewService;
use Affibloom\Application\Dashboard\ViewNotFound;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\LinkHealth\LinkIssueQuery;
use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Locations\LocationCounts;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Dashboard\SavedView;
use Affibloom\Domain\Dashboard\SavedViews;
use Affibloom\Domain\InvalidField;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Application\Opportunities\OpportunityService;
use Affibloom\Domain\LinkHealth\AlertListing;
use Affibloom\Domain\Product\ListOrder;
use Affibloom\Domain\Product\Placement;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Interface\Admin\Capabilities;
use Affibloom\Interface\Admin\DashboardScreen;
use Affibloom\Interface\Admin\DashboardUrl;
use Affibloom\Interface\Admin\PerPage;
use Affibloom\Interface\Messages;
use Affibloom\Interface\Template;
use Affibloom\Module;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The Dashboard without page reloads, as Lasso's list is an AJAX view (`lasso_report_urls`) and its saved views
 * are saved and deleted in place.
 *
 * Responses carry markup rendered by the same partials the page prints (Task 13D), so markup and escaping stay
 * in PHP and the script holds no second copy of a row or a pill. The list response also carries the screen's own
 * address for the list, which the script pushes into the browser's history.
 */
final class DashboardController implements Module {

	/** The link-type values a request may send: Lasso's. */
	private const LINK_TYPES = array( '', 'amazon', 'non_amazon' );

	/**
	 * Builds the controller.
	 *
	 * @param ProductService     $products The product library.
	 * @param PerPage            $per_page How many products this editor sees at a time.
	 * @param SavedViewService   $views    This editor's saved views (Task 13E).
	 * @param Template           $template Renders the partials.
	 * @param GroupService       $groups   The Groups column and the Group filter (Task G5).
	 * @param PublicLinks        $links    The rows' public links (F24 R14; Task CL7).
	 * @param LinkIssueQuery     $alerts The Alert column, its sort and the alert tabs (F11, Tasks 31A, 31B).
	 * @param LocationCounts     $locations The Locations column (F12 L1-L3; Task 36A).
	 * @param ClickReport        $clicks    The Clicks column (F12 R10, D8; Task 34A).
	 * @param OpportunityService $opportunities The Alert column's lightbulb (F22 R52-R54; Task O8).
	 */
	public function __construct(
		private ProductService $products,
		private PerPage $per_page,
		private SavedViewService $views,
		private Template $template,
		private GroupService $groups,
		private PublicLinks $links,
		private LinkIssueQuery $alerts,
		private LocationCounts $locations,
		private ClickReport $clicks,
		private OpportunityService $opportunities,
	) {}

	/**
	 * Hooks into WordPress.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Registers the routes.
	 */
	public function routes(): void {
		$list = array(
			's'                => array(
				'type'    => 'string',
				'default' => '',
			),
			'link_type'        => array(
				'type'    => 'string',
				'enum'    => self::LINK_TYPES,
				'default' => '',
			),
			// The Group filter (Task G5): 0 all groups, -1 "Not in Groups", else a group's ID.
			'group'            => array(
				'type'    => 'integer',
				'minimum' => -1,
				'default' => 0,
			),
			// The Placements filter (Task 36D): '', has_placements, no_placements.
			'placements'       => array(
				'type'    => 'string',
				'enum'    => array_map( static fn( Placement $placement ): string => $placement->value, Placement::cases() ),
				'default' => '',
			),
			// The Comparison table filter (F25 R59, Task T16): '', in_table, not_in_table.
			'comparison_table' => array(
				'type'    => 'string',
				'enum'    => array_map( static fn( TableFilter $tables ): string => $tables->value, TableFilter::cases() ),
				'default' => '',
			),
			// 0 asks for the size this editor chose last (PerPage).
			'per_page'         => array(
				'type'    => 'integer',
				'minimum' => 0,
				'default' => 0,
			),
		);

		register_rest_route(
			ProductsController::NAMESPACE,
			'/dashboard/products',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'products' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $list + self::alert_args() + array(
						'paged'   => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						// Lasso's `?post_id=` (Task 13F; F19 D24): one product, 0 for all. Not kept in a saved view, as in Lasso.
						'post_id' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
			)
		);

		register_rest_route(
			ProductsController::NAMESPACE,
			'/dashboard/views',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_view' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $list + self::alert_args() + array(
						'name' => array(
							'type'     => 'string',
							'required' => true,
						),
						// An existing view's ID replaces it; none adds a new view.
						'id'   => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				),
			)
		);

		register_rest_route(
			ProductsController::NAMESPACE,
			'/dashboard/views/(?P<id>[A-Za-z0-9_-]{1,64})',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_view' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
	}

	/**
	 * The list's header sort (F19 D8; Task 13K; any other value is a 400) and the alert tab (Task 31B).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function alert_args(): array {
		return array(
			'orderby' => array(
				'type'    => 'string',
				'enum'    => array( '', ListOrder::ALERT, ListOrder::LOCATIONS, ListOrder::CLICKS, ListOrder::OPPORTUNITY_COUNT ),
				'default' => '',
			),
			'order'   => array(
				'type'    => 'string',
				'enum'    => array( '', ListOrder::ASC, ListOrder::DESC ),
				'default' => '',
			),
			'filter'  => array(
				'type'    => 'string',
				'enum'    => array_merge( array( '' ), AlertListing::TABS ),
				'default' => '',
			),
		);
	}

	/**
	 * Only people who manage products see the list or keep views, as on the screen itself.
	 */
	public function can_manage(): bool {
		return current_user_can( Capabilities::PRODUCTS );
	}

	/**
	 * GET /dashboard/products: one page of the list, as the screen would print it.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request Request with s, link_type, paged and per_page.
	 */
	public function products( WP_REST_Request $request ): WP_REST_Response {
		$per_page = $this->per_page->choose( absint( $request->get_param( 'per_page' ) ) );
		$filters  = DashboardFilters::from_input(
			array(
				's'                => sanitize_text_field( (string) $request->get_param( 's' ) ),
				'link_type'        => (string) $request->get_param( 'link_type' ),
				'group'            => (int) $request->get_param( 'group' ),
				'post_id'          => absint( $request->get_param( 'post_id' ) ),
				'filter'           => (string) $request->get_param( 'filter' ),
				'orderby'          => (string) $request->get_param( 'orderby' ),
				'order'            => (string) $request->get_param( 'order' ),
				'placements'       => (string) $request->get_param( 'placements' ),
				'comparison_table' => (string) $request->get_param( 'comparison_table' ),
				'paged'            => absint( $request->get_param( 'paged' ) ),
				'per_page'         => $per_page,
			),
			$this->groups
		);
		$rows     = $this->query()->rows( $filters, time() );
		$list     = $rows->page;
		$term     = $filters->term;
		$group    = $filters->group;
		$one      = $filters->post_id;
		$alerts   = $rows->listing;
		$order    = $rows->order;

		return new WP_REST_Response(
			array(
				'data' => array(
					'html'             => $this->template->fetch(
						'admin/partials/product-list',
						array(
							'products'      => $list,
							'term'          => $term->text(),
							'url'           => DashboardUrl::to( $term->text(), $filters->link_kind, 1, $per_page, $group, $one, $alerts, $filters->placement, $order, $filters->tables ),
							'args'          => DashboardUrl::args( $term->text(), $filters->link_kind, 1, $per_page, $group, $one, $alerts, $filters->placement, $order, $filters->tables ),
							'alerts_of'     => $rows->alerts_of,
							'listing'       => $alerts,
							'order'         => $order,
							'groups_of'     => $rows->groups_of,
							'links_of'      => $rows->links_of,
							'locations'     => $rows->locations,
							'known'         => $rows->known,
							'clicks'        => $rows->clicks,
							'opportunities' => $rows->opportunities,
						)
					),
					'term'             => $term->text(),
					'link_type'        => $filters->link_kind->value,
					'group'            => $group,
					'placements'       => $filters->placement->value,
					'comparison_table' => $filters->tables->value,
					'page'             => $list->current(),
					'per_page'         => $per_page,
					'total'            => $list->total,
					// Every answer carries the library's size, as Lasso's carries its counts, so the Products tile and
					// the search placeholder follow a delete, a revive or a quick edit at once (Task 13I; F19 D18).
					'library'          => $rows->library,
					'post_id'          => $one,
					'orderby'          => $order->column,
					'order'            => $order->direction,
					'filter'           => $alerts->tab,
					'notice'           => $rows->sort_downgraded ? DashboardScreen::opportunity_sort_notice() : '',
					// The tabs' counts follow the search and the filters (Task 31B; F11 R24).
					'alerts'           => $rows->counts,
					'url'              => DashboardUrl::to( $term->text(), $filters->link_kind, $list->current(), $per_page, $group, $one, $alerts, $filters->placement, $order, $filters->tables ),
				),
			)
		);
	}

	/**
	 * The list's reads, over this controller's own services (the screen builds the same).
	 */
	private function query(): DashboardQuery {
		return new DashboardQuery( $this->products, $this->groups, $this->links->of( ... ), $this->alerts, $this->locations, $this->clicks, $this->opportunities );
	}

	/**
	 * POST /dashboard/views: Lasso's "Save as". A name Lasso would refuse, or a 31st view, is a 422 with the field's
	 * message (the API contract's `data.fields`).
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request Request with name, id, s, link_type and per_page.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_view( WP_REST_Request $request ) {
		$id   = sanitize_key( (string) $request->get_param( 'id' ) );
		$view = new SavedView(
			'' !== $id ? $id : wp_generate_uuid4(),
			sanitize_text_field( (string) $request->get_param( 'name' ) ),
			SearchTerm::from_input( sanitize_text_field( (string) $request->get_param( 's' ) ) )->text(),
			LinkKind::from_input( (string) $request->get_param( 'link_type' ) ),
			$this->per_page->choose( absint( $request->get_param( 'per_page' ) ) ),
			$this->groups->choose_filter( (int) $request->get_param( 'group' ) ),
			(string) $request->get_param( 'filter' ),
			Placement::from_input( (string) $request->get_param( 'placements' ) ),
			// F19 R10 (Task O8): a view keeps the opportunity count only with the Opportunities tab.
			ListOrder::from_input( (string) $request->get_param( 'orderby' ), (string) $request->get_param( 'order' ) )->for_tab( (string) $request->get_param( 'filter' ) ),
			TableFilter::from_input( (string) $request->get_param( 'comparison_table' ) )
		);

		try {
			$views = $this->views->save( get_current_user_id(), $view );
		} catch ( InvalidField $error ) {
			return new WP_Error(
				'affibloom_invalid_field',
				Messages::for_reason( $error->reason ),
				array(
					'status' => 422,
					'fields' => array( $error->field => Messages::for_reason( $error->reason ) ),
				)
			);
		}

		return $this->views_response( $views, $view );
	}

	/**
	 * DELETE /dashboard/views/{id}: the pill's ×, after Lasso's "Delete saved view?". The editor's links are not
	 * touched.
	 *
	 * A view that is not there is a 404 with Lasso's words, "Saved view not found." (Task 13J; F19 D14; Lasso answers
	 * 400, REST's status for a missing resource is 404).
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request Request with the view's ID in the path.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_view( WP_REST_Request $request ) {
		try {
			$views = $this->views->delete( get_current_user_id(), (string) $request->get_param( 'id' ) );
		} catch ( ViewNotFound $missing ) {
			return new WP_Error( 'affibloom_not_found', Messages::for_reason( 'view_not_found' ), array( 'status' => 404 ) );
		}

		return $this->views_response( $views, null );
	}

	/**
	 * The saved-view bar as the page would print it, with the view just saved marked as the one in use.
	 *
	 * @param SavedViews     $views  The editor's views.
	 * @param SavedView|null $active The view just saved, or null.
	 */
	private function views_response( SavedViews $views, ?SavedView $active ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'data' => array(
					'html' => $this->template->fetch(
						'admin/partials/saved-views',
						array(
							'views'     => $views,
							'term'      => null === $active ? '' : $active->term,
							'link_kind' => null === $active ? LinkKind::All : $active->link_kind,
							'per_page'  => null === $active ? 0 : $active->per_page,
							'group'     => null === $active ? 0 : $active->group,
							'filter'    => null === $active ? '' : $active->filter,
							'placement' => null === $active ? Placement::Any : $active->placement,
							'tables'    => null === $active ? TableFilter::Any : $active->tables,
							'order'     => null === $active ? new ListOrder() : $active->order,
							'group_ids' => array_map( static fn( $group ): int => $group->id, $this->groups->all() ),
						)
					),
					'id'   => null === $active ? '' : $active->id,
				),
			)
		);
	}
}
