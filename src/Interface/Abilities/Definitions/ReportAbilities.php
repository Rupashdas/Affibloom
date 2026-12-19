<?php
/**
 * The report abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Dashboard\DashboardFilters;
use Affibloom\Application\Dashboard\DashboardQuery;
use Affibloom\Application\Dashboard\SavedViewInput;
use Affibloom\Application\Dashboard\SavedViewService;
use Affibloom\Application\Dashboard\ViewNotFound;
use Affibloom\Application\Exports\CsvBuilder;
use Affibloom\Application\LinkHealth\IssueLinksExport;
use Affibloom\Application\Opportunities\ContentExport;
use Affibloom\Application\Opportunities\OpportunityQueryBuilder;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Shell\JobBoard;
use Affibloom\Domain\Clicks\ImportedClicks;
use Affibloom\Domain\Dashboard\SavedView;
use Affibloom\Domain\Dashboard\SavedViews;
use Affibloom\Domain\Export\SpreadsheetCell;
use Affibloom\Domain\LinkHealth\AlertListing;
use Affibloom\Domain\Opportunity\CsvRow;
use Affibloom\Domain\Opportunity\OpportunityQuery;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Domain\Product\ListOrder;
use Affibloom\Domain\Product\Placement;
use Affibloom\Domain\Product\TableFilter;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\HiddenHosts;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Reversibility;
use Affibloom\Interface\Abilities\Schemas;
use Affibloom\Interface\HostAccess;
use Closure;

/**
 * Reading the Dashboard's figures (Phase A design 5.6; Tasks AG10 and AG11): the library at a glance, the clicks, the
 * editor's saved views and the running jobs; and the Dashboard's broken and out-of-stock lists and the CSV exports as data
 * (Task AG18).
 */
final class ReportAbilities implements AbilityDefinitions {

	/** The ability's names for the two Dashboard lists, and the tab each one reads. */
	private const TABS = array(
		'broken'       => AlertListing::BROKEN,
		'out_of_stock' => AlertListing::OUT_OF_STOCK,
	);

	/** What export-data can write. */
	private const DATASETS = array( 'products', 'broken-links', 'out-of-stock', 'content-opportunities' );

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): DashboardQuery   $dashboard Builds the query when an ability runs.
	 * @param Closure(): int              $now       The time now, as a Unix time.
	 * @param Closure(): ClickReport      $clicks    The clicks of the last 30 days.
	 * @param Closure(): ImportedClicks   $imported  The clicks brought in from another plugin.
	 * @param Closure(): SavedViewService $views     The editor's saved Dashboard views.
	 * @param Closure(): JobBoard         $jobs      The running background jobs.
	 * @param Closure(): IssueLinksExport $issues    The broken and out-of-stock lists as rows.
	 * @param Closure(): ContentExport    $content   The Content Opportunities export.
	 * @param Closure(): CsvBuilder       $csv       The products export.
	 * @param Closure(): HiddenHosts      $hidden    Builds the set of posts the acting user may not read when an ability runs.
	 */
	public function __construct(
		private Closure $dashboard,
		private Closure $now,
		private Closure $clicks,
		private Closure $imported,
		private Closure $views,
		private Closure $jobs,
		private Closure $issues,
		private Closure $content,
		private Closure $csv,
		private Closure $hidden,
	) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->get_dashboard_summary(), $this->get_click_report(), $this->list_saved_views(), $this->list_jobs(), $this->list_link_issues(), $this->export_data(), $this->save_view(), $this->delete_view() );
	}

	/**
	 * The tabs' counts as list-products and get-dashboard-summary answer them.
	 *
	 * @return array<string, mixed>
	 */
	public static function counts_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'broken'        => array( 'type' => 'integer' ),
				'out_of_stock'  => array( 'type' => 'integer' ),
				'opportunities' => array( 'type' => 'integer' ),
				'warm_up'       => array( 'type' => 'boolean' ),
				'amazon_api'    => array( 'type' => 'boolean' ),
			),
			'required'   => array( 'broken', 'out_of_stock', 'opportunities', 'warm_up', 'amazon_api' ),
		);
	}

	/**
	 * The get-dashboard-summary ability.
	 */
	private function get_dashboard_summary(): Ability {
		$int = array( 'type' => 'integer' );

		return new Ability(
			'affibloom/get-dashboard-summary',
			__( 'Get the Dashboard summary', 'affibloom' ),
			__( 'The Dashboard\'s tiles for the whole library: library (how many products), counts (products with broken links, out of stock, and with link opportunities; warm_up is true while the first link checks may still change them; amazon_api is true when Amazon product checks are connected), clicks_30d (all clicks in the last 30 days) and jobs (the background jobs running now, each with name, done, total and a text line). Read-only: it reads stored state, never starts or nudges a background job, and asks Amazon for nothing. Use list-products for the rows.', 'affibloom' ),
			Category::Reports,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'library'    => $int,
					'counts'     => self::counts_schema(),
					'clicks_30d' => $int,
					'jobs'       => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'name'  => array( 'type' => 'string' ),
								'done'  => $int,
								'total' => $int,
								'line'  => array( 'type' => 'string' ),
							),
							'required'   => array( 'name', 'done', 'total', 'line' ),
						),
					),
				),
				'required'   => array( 'library', 'counts', 'clicks_30d', 'jobs' ),
			),
			Permissions::products(),
			fn(): array => ( $this->dashboard )()->summary( ( $this->now )() )
		);
	}

	/**
	 * The get-click-report ability.
	 */
	private function get_click_report(): Ability {
		$int = array( 'type' => 'integer' );
		$ids = static fn( string $what ): array => array(
			'type'        => 'array',
			'maxItems'    => 50,
			'items'       => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'default'     => array(),
			'description' => $what,
		);

		return new Ability(
			'affibloom/get-click-report',
			__( 'Get the click report', 'affibloom' ),
			__( 'Clicks on affiliate links in the last 30 days (days is 30): total is every published product\'s clicks. Ask for up to 50 product_ids to get products, keyed by product id, each with clicks (every click in the last 30 days, the imported ones included) and imported (the part of clicks that was brought in from another plugin, counted for 30 days after the import; never add it to clicks), and up to 50 location_ids (from list-product-locations) to get locations, keyed by location id, with clicks. Read-only and by id: it names no post. An id that has no clicks answers 0. Use list-products for each product\'s clicks_30d on a page.', 'affibloom' ),
			Category::Reports,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'product_ids'  => $ids( __( 'Products to report on, by id.', 'affibloom' ) ),
					'location_ids' => $ids( __( 'Link locations to report on, by id.', 'affibloom' ) ),
				),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'days'      => $int,
					'total'     => $int,
					'products'  => array(
						'type'                 => 'object',
						'additionalProperties' => array(
							'type'       => 'object',
							'properties' => array(
								'clicks'   => array(
									'type'        => 'integer',
									'description' => __( 'Every click in the last 30 days, the imported ones included.', 'affibloom' ),
								),
								'imported' => array(
									'type'        => 'integer',
									'description' => __( 'The part of clicks that came from an import; already counted in clicks, never add it.', 'affibloom' ),
								),
							),
							'required'   => array( 'clicks', 'imported' ),
						),
					),
					'locations' => array(
						'type'                 => 'object',
						'additionalProperties' => $int,
					),
				),
				'required'   => array( 'days', 'total', 'products', 'locations' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$now      = ( $this->now )();
				$clicks   = ( $this->clicks )();
				$imported = ( $this->imported )();
				$products = array();
				foreach ( $clicks->totals_for( self::ids( $input['product_ids'] ?? null ), $now ) as $id => $count ) {
					$products[ $id ] = array(
						'clicks'   => $count,
						'imported' => $imported->imported( $id ),
					);
				}

				return array(
					'days'      => 30,
					'total'     => $clicks->total( $now ),
					'products'  => Schemas::map( $products ),
					'locations' => Schemas::map( $clicks->by_location( self::ids( $input['location_ids'] ?? null ), $now ) ),
				);
			},
			array( 'ext:Api::imported_clicks' )
		);
	}

	/**
	 * The list-saved-views ability.
	 */
	private function list_saved_views(): Ability {
		$text = array( 'type' => 'string' );
		$int  = array( 'type' => 'integer' );
		$view = array(
			'type'       => 'object',
			'properties' => array(
				'id'      => $text,
				'name'    => $text,
				'filters' => array(
					'type'       => 'object',
					'properties' => array(
						's'                => $text,
						'link_type'        => $text,
						'per_page'         => $int,
						'group'            => $int,
						'filter'           => $text,
						'placements'       => $text,
						'orderby'          => $text,
						'order'            => $text,
						'comparison_table' => $text,
					),
					'required'   => array( 's', 'link_type', 'per_page', 'group', 'filter', 'placements', 'orderby', 'order', 'comparison_table' ),
				),
			),
			'required'   => array( 'id', 'name', 'filters' ),
		);

		return new Ability(
			'affibloom/list-saved-views',
			__( 'List saved Dashboard views', 'affibloom' ),
			__( 'The Dashboard views the acting user has saved (at most 30), in the order they were added. Each has an id, a name and the filters it applies: s (search), link_type, per_page, group (0 all, -1 in no group, else a group id), filter (the alert tab), placements, orderby, order and comparison_table; the same values list-products takes. Only this user\'s own views are answered. Read-only.', 'affibloom' ),
			Category::Reports,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'views' => array(
						'type'  => 'array',
						'items' => $view,
					),
				),
				'required'   => array( 'views' ),
			),
			Permissions::products(),
			fn(): array => array(
				'views' => array_map(
					static fn( SavedView $view ): array => $view->to_stored(),
					( $this->views )()->list( get_current_user_id() )->all()
				),
			),
			array( 'ext:Api::views' )
		);
	}

	/**
	 * The save-view ability (Task AG36), through the same SavedViewInput and SavedViewService as the Dashboard's Save as.
	 */
	private function save_view(): Ability {
		return new Ability(
			'affibloom/save-view',
			__( 'Save a Dashboard view', 'affibloom' ),
			__( 'Saves a Dashboard view for the acting user: a name and the filters the Dashboard list takes (search, link_type, group, placements, comparison_table, filter, orderby with order, and per_page of 10, 25 or 50, 10 when left out on a new view). Without id it adds a new view, and name is required without an id (a 400, code affibloom_invalid_input). With an id from list-saved-views it changes only what you send: a key you leave out keeps what the view had, and an empty value clears a filter (search: "" removes the search). An id the user has no view under is a 404 (code affibloom_not_found) and nothing is saved. Views belong to one user: nobody can read, change or delete another user\'s view. A user may keep at most 30. The name is trimmed and may be at most 80 characters: an empty name or one over 80 characters is refused before the ability runs with a 400 (code ability_invalid_input); a name of only spaces, or one that is still over 80 characters once cleaned, is refused with 422 (code affibloom_invalid_field, message under name), and so is a 31st view (the same code, message under views); nothing is saved. A group id that no longer exists is saved as all groups (0). Unlike the Dashboard screen it does not change the page size the Dashboard remembers for the user. Answers the id of the view.', 'affibloom' ),
			Category::Reports,
			new Annotations( false, false, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'name'     => array(
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => SavedViews::NAME_LIMIT,
						'description' => __( 'What the view\'s pill says, 1 to 80 characters.', 'affibloom' ),
					),
					'id'       => array(
						'type'        => 'string',
						'pattern'     => '^[a-z0-9_-]{1,64}$',
						'maxLength'   => 64,
						'description' => __( 'The id of one of the user\'s views, from list-saved-views, to change it, sending only the keys to change (lower-case letters, digits, - and _). Leave it out to add a new view.', 'affibloom' ),
					),
					'per_page' => array(
						'type'        => 'integer',
						'enum'        => ProductService::PER_PAGE_OPTIONS,
						'default'     => ProductService::PER_PAGE_DEFAULT,
						'description' => __( 'Products per page in the view: 10, 25 or 50.', 'affibloom' ),
					),
				) + ProductAbilities::filter_properties(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'id' => array( 'type' => 'string' ),
				),
				'required'   => array( 'id' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$user   = get_current_user_id();
				$id     = is_string( $input['id'] ?? null ) ? $input['id'] : '';
				$stored = '' === $id ? null : $this->stored_view( $user, $id );
				if ( null === $stored && ! is_string( $input['name'] ?? null ) ) {
					throw Errors::invalid_input( __( 'name is required when no id is sent.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				// An id sent changes only the keys sent: the stored view, in the route's names, with the sent keys laid over it.
				$sent = array_merge( null === $stored ? array() : self::as_input( $stored ), $input );
				if ( array_key_exists( 'search', $input ) ) {
					$sent['s'] = $input['search'];
				}
				$asked    = $input['per_page'] ?? ( $stored->per_page ?? 0 );
				$per_page = is_int( $asked ) && ( null !== $stored || in_array( $asked, ProductService::PER_PAGE_OPTIONS, true ) ) ? $asked : ProductService::PER_PAGE_DEFAULT;
				$choose   = ( $this->dashboard )()->choose_group( ... );
				// A group sent is checked; a stored one is kept as it is.
				$group = null === $stored || array_key_exists( 'group', $input ) ? $choose : static fn(): int => $stored->group;
				$view  = ( new SavedViewInput( $group ) )->view( $sent, $per_page );
				( $this->views )()->save( $user, $view );

				return array( 'id' => $view->id );
			},
			array( 'rest:POST /dashboard/views', 'ext:Api::save_view' )
		);
	}

	/**
	 * The acting user's view with this ID.
	 *
	 * @param int    $user The user's ID.
	 * @param string $id   The view's ID.
	 * @throws ViewNotFound When the user has no view with this ID.
	 */
	private function stored_view( int $user, string $id ): SavedView {
		foreach ( ( $this->views )()->list( $user )->all() as $view ) {
			if ( $view->id === $id ) {
				return $view;
			}
		}

		throw new ViewNotFound();
	}

	/**
	 * A stored view as SavedViewInput reads it: the route's names for the values.
	 *
	 * @param SavedView $view The view.
	 * @return array<string, string|int>
	 */
	private static function as_input( SavedView $view ): array {
		$stored = $view->to_stored();

		return array(
			'name'             => $stored['name'],
			's'                => $stored['filters']['s'],
			'link_type'        => $stored['filters']['link_type'],
			'group'            => $stored['filters']['group'],
			'filter'           => $stored['filters']['filter'],
			'placements'       => $stored['filters']['placements'],
			'orderby'          => $stored['filters']['orderby'],
			'order'            => $stored['filters']['order'],
			'comparison_table' => $stored['filters']['comparison_table'],
		);
	}

	/**
	 * The delete-view ability (Task AG36).
	 */
	private function delete_view(): Ability {
		return new Ability(
			'affibloom/delete-view',
			__( 'Delete a Dashboard view', 'affibloom' ),
			__( 'Deletes one of the acting user\'s saved Dashboard views, as the pill\'s x does. No product or group is touched. Without confirm: true the call is refused with a 400 and deletes nothing. An id the user has no view under, including another user\'s view, is a 404 (code affibloom_not_found) and nothing is changed. Answers the id it deleted.', 'affibloom' ),
			Category::Reports,
			new Annotations( false, true, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'      => array(
						'type'        => 'string',
						'pattern'     => '^[A-Za-z0-9_-]{1,64}$',
						'maxLength'   => 64,
						'description' => __( 'The id of one of the user\'s views, from list-saved-views.', 'affibloom' ),
					),
					'confirm' => Schemas::confirm(),
				),
				'required'             => array( 'id' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'id' => array( 'type' => 'string' ),
				),
				'required'   => array( 'id' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$id = is_string( $input['id'] ?? null ) ? $input['id'] : '';
				( $this->views )()->delete( get_current_user_id(), $id );

				return array( 'id' => $id );
			},
			array( 'rest:DELETE /dashboard/views/(?P<id>[A-Za-z0-9_-]{1,64})' ),
			array(),
			Confirm::Always,
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The list-jobs ability.
	 */
	private function list_jobs(): Ability {
		$int = array( 'type' => 'integer' );

		return new Ability(
			'affibloom/list-jobs',
			__( 'List running background jobs', 'affibloom' ),
			__( 'The background jobs running now (bulk add, the link index, the link check), each with name, done, total and a text line, and their count. Read-only: it reads stored state, never starts or nudges a job. An empty list means nothing is running.', 'affibloom' ),
			Category::Reports,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'count' => $int,
					'jobs'  => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'name'  => array( 'type' => 'string' ),
								'done'  => $int,
								'total' => $int,
								'line'  => array( 'type' => 'string' ),
							),
							'required'   => array( 'name', 'done', 'total', 'line' ),
						),
					),
				),
				'required'   => array( 'count', 'jobs' ),
			),
			Permissions::products(),
			function (): array {
				$jobs = ( $this->jobs )()->rows();

				return array(
					'count' => count( $jobs ),
					'jobs'  => $jobs,
				);
			},
			array( 'rest:GET /jobs' )
		);
	}


	/**
	 * The list-link-issues ability.
	 */
	private function list_link_issues(): Ability {
		$text    = array( 'type' => 'string' );
		$columns = array_fill_keys( IssueLinksExport::COLUMNS, $text );

		return new Ability(
			'affibloom/list-link-issues',
			__( 'List products with broken or out-of-stock links', 'affibloom' ),
			__( 'The Dashboard\'s broken-links or out-of-stock list, one page at a time, as the Export CSV button writes it: every row is a product with the 24 columns of the WP All Import file under their names (title, slug, categories, fields, custom_redirect, custom_thumbnail, buy_btn_text, open_new_tab, enable_nofollow, second_btn_url, second_btn_text, open_new_tab2, enable_nofollow2, custom_theme, badge_text, price, show_price, affiliate_desc, disclosure_text, show_disclosure, enable_sponsored, amazon_asin, alert_status, location_count). Switches are "1" or "0"; fields is each custom field as "type >> name >> value", joined by "||"; alert_status is "Broken (<code>)", "Out of stock", "Checked" or "". filter says which list (broken or out_of_stock). The Dashboard filters are search (name, link or button link), link_type, group (0 all, -1 in no group, otherwise a group id), placements and comparison_table; orderby alert with order sorts by the alert, as the list does. Read-only: it reads the last link checks and asks nobody for a fresh one. Use list-products for the Dashboard\'s own rows, and export-data for the same rows as a CSV.', 'affibloom' ),
			Category::Reports,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'filter' => array(
						'type'        => 'string',
						'enum'        => array_keys( self::TABS ),
						'description' => __( 'Which list: products with broken links, or out of stock.', 'affibloom' ),
					),
				) + self::dashboard_filter_properties( array( '', ListOrder::ALERT ) ) + Schemas::paging( 10, 50 ),
				'required'             => array( 'filter' ),
			),
			Schemas::page_of(
				array(
					'type'       => 'object',
					'properties' => $columns,
					'required'   => IssueLinksExport::COLUMNS,
				),
				'items',
				array( 'filter' => $text )
			),
			Permissions::products(),
			function ( array $input ): array {
				return $this->link_issues( $input );
			}
		);
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.Missing -- the Errors factories build the AbilityFailure the tag names.
	/**
	 * What list-link-issues answers.
	 *
	 * @param array<string, mixed> $input The validated input.
	 * @return array<string, mixed>
	 * @throws AbilityFailure When the list is not one of the two (400).
	 */
	private function link_issues( array $input ): array {
		$asked = is_string( $input['filter'] ?? null ) ? $input['filter'] : '';
		$tab   = self::TABS[ $asked ] ?? null;
		if ( null === $tab ) {
			throw Errors::invalid_input( __( 'The filter must be broken or out_of_stock.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}
		[ $page, $per_page ] = self::paging( $input );

		return array( 'filter' => $asked ) + ( $this->issues )()->page( $this->filters( $input, $tab ), $tab, $page, $per_page );
	}

	/**
	 * The export-data ability.
	 */
	private function export_data(): Ability {
		$int  = array( 'type' => 'integer' );
		$text = array( 'type' => 'string' );

		return new Ability(
			'affibloom/export-data',
			__( 'Export data', 'affibloom' ),
			__( 'One page of what the Export CSV buttons write, as json (items, one object per row) or csv (the file\'s text with its header row on every page). dataset: products (every published product with every field, as the library export writes it), broken-links and out-of-stock (the Dashboard lists, with the 24 WP All Import columns; see list-link-issues), content-opportunities (one row per unmonetized anchor of the posts Content Opportunities lists, with post_title, post_url, post_id, post_type, post_categories, post_modified, content_link_clicks, anchor_text, anchor_context, destination_url, link_domain, link_type, display_type, link_location_id, unmonetized_link_count and the suggested product). Filters: the Dashboard\'s (search, link_type, group, placements, comparison_table, orderby alert, order) for the two Dashboard lists; the Content list\'s (search, orderby, order, show, content_type, category, min_clicks) for content-opportunities; products takes none. Page with page and per_page (1 to 50, 10 by default); total counts the rows of all pages. In csv, cells a spreadsheet would run as a formula start with a tab, as in the download. A content-opportunities row in a post you may not read keeps its place and ids but leaves out the post\'s title, address, categories, modified date and click count and the link\'s address, domain, type, text and suggested product title. Read-only: it reads stored state and asks nobody for anything. Use list-products, list-link-issues or list-opportunities to read rows without a file.', 'affibloom' ),
			Category::Reports,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'dataset'      => array(
						'type'        => 'string',
						'enum'        => self::DATASETS,
						'description' => __( 'What to export.', 'affibloom' ),
					),
					'format'       => array(
						'type'        => 'string',
						'enum'        => array( 'json', 'csv' ),
						'default'     => 'json',
						'description' => __( 'json answers items; csv answers the file\'s text.', 'affibloom' ),
					),
					'show'         => array(
						'type'        => 'string',
						'enum'        => array( 'all', 'unmonetized' ),
						'description' => __( 'content-opportunities only: all posts, or only those with unmonetized links.', 'affibloom' ),
					),
					'content_type' => array(
						'type'        => 'string',
						'enum'        => array( 'post', 'page' ),
						'description' => __( 'content-opportunities only: posts or pages.', 'affibloom' ),
					),
					'category'     => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'content-opportunities only: a category, by id.', 'affibloom' ),
					),
					'min_clicks'   => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => __( 'content-opportunities only: posts whose links drew at least this many clicks in the last 30 days.', 'affibloom' ),
					),
				) + self::dashboard_filter_properties( array_merge( array( '', ListOrder::ALERT ), array_keys( OpportunityQuery::COLUMNS[ OpportunityQuery::CONTENT ] ) ) ) + Schemas::paging( 10, 50 ),
				'required'             => array( 'dataset' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'dataset'  => $text,
					'format'   => $text,
					'items'    => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => self::item_properties(),
						),
					),
					'csv'      => $text,
					'total'    => $int,
					'page'     => $int,
					'per_page' => $int,
					'pages'    => $int,
				),
				'required'   => array( 'dataset', 'format', 'total', 'page', 'per_page', 'pages' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				return $this->export( $input );
			},
			array( 'rest:GET /products/export', 'rest:GET /dashboard/export', 'rest:GET /opportunities/content/export' )
		);
	}

	/**
	 * What export-data answers.
	 *
	 * @param array<string, mixed> $input The validated input.
	 * @return array<string, mixed>
	 * @throws AbilityFailure When the sort is not one the dataset has (400).
	 */
	private function export( array $input ): array {
		$text                = static fn( string $key ): string => is_string( $input[ $key ] ?? null ) ? $input[ $key ] : '';
		$dataset             = $text( 'dataset' );
		$format              = 'csv' === $text( 'format' ) ? 'csv' : 'json';
		[ $page, $per_page ] = self::paging( $input );
		$orderby             = $text( 'orderby' );

		if ( 'products' === $dataset ) {
			$builder = ( $this->csv )();
			$answer  = $builder->product_page( $page, $per_page );
			$header  = array_keys( $answer['items'][0] ?? array() );
			if ( array() === $header && $answer['total'] > 0 ) {
				$header = array_keys( $builder->product_page( 1, 1 )['items'][0] ?? array() );
			}
			$cells = static fn( array $item ): array => array_map( array( CsvBuilder::class, 'cell' ), array_values( $item ) );
		} elseif ( 'content-opportunities' === $dataset ) {
			$columns = OpportunityQuery::COLUMNS[ OpportunityQuery::CONTENT ];
			if ( '' !== $orderby && ! isset( $columns[ $orderby ] ) ) {
				/* translators: %s: the columns this list sorts by. */
				throw Errors::invalid_input( sprintf( __( 'This dataset cannot be sorted by that column. It sorts by: %s.', 'affibloom' ), implode( ', ', array_keys( $columns ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
			}
			$order = $text( 'order' );
			$order = '' !== $orderby && '' === $order ? $columns[ $orderby ] : $order;
			// A post the user may not read is left out of the query itself (as in list-opportunities), so the search and the total cannot probe it. The list is published posts only.
			$query           = OpportunityQueryBuilder::query( OpportunityQuery::CONTENT, sanitize_text_field( $text( 'search' ) ), $orderby, $order, 1, 0, ( $this->hidden )()->ids( true ) );
			$filter          = OpportunityQueryBuilder::filter( $text( 'show' ), $text( 'content_type' ), max( 0, (int) ( $input['category'] ?? 0 ) ), max( 0, (int) ( $input['min_clicks'] ?? 0 ) ) );
			$answer          = ( $this->content )()->page( $query, $filter, ( $this->now )(), $page, $per_page );
			$answer['items'] = self::unnamed( $answer['items'] );
			$header          = CsvRow::HEADERS;
			$cells           = static fn( array $item ): array => array_map( array( SpreadsheetCell::class, 'guard' ), array_values( $item ) );
		} else {
			if ( '' !== $orderby && ListOrder::ALERT !== $orderby ) {
				throw Errors::invalid_input( __( 'This dataset can only be sorted by alert.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
			}
			$tab    = 'broken-links' === $dataset ? AlertListing::BROKEN : AlertListing::OUT_OF_STOCK;
			$answer = ( $this->issues )()->page( $this->filters( $input, $tab ), $tab, $page, $per_page );
			$header = IssueLinksExport::COLUMNS;
			$cells  = static fn( array $item ): array => array_map( array( SpreadsheetCell::class, 'guard' ), array_values( $item ) );
		}

		$out = array(
			'dataset' => $dataset,
			'format'  => $format,
		);
		if ( 'csv' === $format ) {
			$out['csv'] = CsvBuilder::csv( array_merge( array( $header ), array_map( $cells, $answer['items'] ) ) );
		} else {
			$out['items'] = $answer['items'];
		}

		return $out + array(
			'total'    => $answer['total'],
			'page'     => $answer['page'],
			'per_page' => $answer['per_page'],
			'pages'    => $answer['pages'],
		);
	}

	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.Missing

	/**
	 * Content rows with everything that describes the post or its link blank (name, address, categories, modified date,
	 * clicks, anchor, destination, domain, link type and the suggested product's title) where the acting user cannot read
	 * the post. The row and its IDs stay, so the counts and the paging stay right. The downloads the REST routes send are not changed by this.
	 *
	 * @param list<array<string, string>> $rows The rows, under the file's headers.
	 * @return list<array<string, string>>
	 */
	private static function unnamed( array $rows ): array {
		$read = array();
		foreach ( $rows as $i => $row ) {
			$post = (int) ( $row['post_id'] ?? 0 );
			if ( $post < 1 ) {
				continue;
			}
			$read[ $post ] ??= HostAccess::can_read( $post );
			if ( ! $read[ $post ] ) {
				foreach ( array( 'post_title', 'post_url', 'post_categories', 'post_modified', 'content_link_clicks', 'anchor_text', 'anchor_context', 'destination_url', 'link_domain', 'link_type', 'suggested_product_title' ) as $key ) {
					$rows[ $i ][ $key ] = '';
				}
			}
		}

		return $rows;
	}

	/**
	 * The page and the page size asked for.
	 *
	 * @param array<string, mixed> $input The validated input.
	 * @return array{int, int}
	 */
	private static function paging( array $input ): array {
		return array( max( 1, (int) ( $input['page'] ?? 1 ) ), min( 50, max( 1, (int) ( $input['per_page'] ?? 10 ) ) ) );
	}

	/**
	 * The Dashboard's filters for a list's input, read the way list-products reads them.
	 *
	 * @param array<string, mixed> $input The validated input.
	 * @param string               $tab   AlertListing's broken or out-of-stock tab.
	 */
	private function filters( array $input, string $tab ): DashboardFilters {
		$text = static fn( string $key ): string => is_string( $input[ $key ] ?? null ) ? $input[ $key ] : '';

		return ( $this->dashboard )()->filters(
			array(
				's'                => trim( sanitize_text_field( $text( 'search' ) ) ),
				'link_type'        => $text( 'link_type' ),
				'group'            => (int) ( $input['group'] ?? 0 ),
				'filter'           => $tab,
				'orderby'          => $text( 'orderby' ),
				'order'            => $text( 'order' ),
				'placements'       => $text( 'placements' ),
				'comparison_table' => $text( 'comparison_table' ),
			)
		);
	}

	/**
	 * The Dashboard filters a list takes, as list-products spells them.
	 *
	 * @param list<string> $sorts The columns orderby may name.
	 * @return array<string, array<string, mixed>>
	 */
	private static function dashboard_filter_properties( array $sorts ): array {
		$values = static fn( array $cases ): array => array_map( static fn( $option ): string => $option->value, $cases );

		return array(
			'search'           => array(
				'type'        => 'string',
				'maxLength'   => 200,
				'description' => __( 'Part of a name or link; spaces match anything.', 'affibloom' ),
			),
			'link_type'        => array(
				'type'        => 'string',
				'enum'        => $values( LinkKind::cases() ),
				'default'     => '',
				'description' => __( 'Only Amazon products ("amazon"), only other merchants ("non_amazon"), or all ("").', 'affibloom' ),
			),
			'group'            => array(
				'type'        => 'integer',
				'minimum'     => -1,
				'default'     => 0,
				'description' => __( '0 for all products, -1 for products in no group, otherwise a group id.', 'affibloom' ),
			),
			'placements'       => array(
				'type'        => 'string',
				'enum'        => $values( Placement::cases() ),
				'default'     => '',
				'description' => __( 'Products used in posts, or not used anywhere; "" for all.', 'affibloom' ),
			),
			'comparison_table' => array(
				'type'        => 'string',
				'enum'        => $values( TableFilter::cases() ),
				'default'     => '',
				'description' => __( 'Products in a comparison table, or in none; "" for all.', 'affibloom' ),
			),
			'orderby'          => array(
				'type'        => 'string',
				'enum'        => $sorts,
				'default'     => '',
				'description' => __( 'The column to sort by; "" for the default order. The Dashboard lists sort by alert only; content-opportunities by its own columns.', 'affibloom' ),
			),
			'order'            => array(
				'type'        => 'string',
				'enum'        => array( '', ListOrder::ASC, ListOrder::DESC ),
				'default'     => '',
				'description' => __( 'asc or desc, with orderby.', 'affibloom' ),
			),
		);
	}

	/**
	 * Every key a row of any dataset can have (a row has the keys of its dataset only): a product's fields as the library
	 * export writes them, the 24 columns of a Dashboard list, the 18 of the Content list.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function item_properties(): array {
		$int    = array( 'type' => 'integer' );
		$text   = array( 'type' => 'string' );
		$bool   = array( 'type' => 'boolean' );
		$list   = static fn( array $item ): array => array(
			'type'  => 'array',
			'items' => $item,
		);
		$object = static fn( array $properties ): array => array(
			'type'       => 'object',
			'properties' => $properties,
			'required'   => array_keys( $properties ),
		);

		return array(
			'id'                   => $int,
			'name'                 => $text,
			'url'                  => $text,
			'type'                 => $text,
			'asin'                 => $text,
			'button_text'          => $text,
			'new_tab'              => $bool,
			'nofollow'             => $bool,
			'buttons'              => $list(
				$object(
					array(
						'url'      => $text,
						'text'     => $text,
						'new_tab'  => $bool,
						'nofollow' => $bool,
					)
				)
			),
			'primary_position'     => $int,
			'theme'                => $text,
			'image_url'            => $text,
			'image_id'             => $int,
			'badge'                => $text,
			// A product's switch is a boolean (show_price may be null); the Dashboard lists' column of the same name is "1", "0" or "".
			'show_price'           => array( 'type' => array( 'boolean', 'string', 'null' ) ),
			'show_disclosure'      => array( 'type' => array( 'boolean', 'string' ) ),
			'show_features'        => $bool,
			'sponsored'            => $bool,
			'prime'                => $bool,
			'cloak'                => $bool,
			'detect_opportunities' => $bool,
			'public_link'          => $text,
			'groups'               => $list(
				$object(
					array(
						'id'   => $int,
						'name' => $text,
					)
				)
			),
		) + array_fill_keys( array_merge( IssueLinksExport::COLUMNS, CsvRow::HEADERS, array( 'description', 'disclosure', 'price', 'slug' ) ), $text );
	}

	/**
	 * The positive, distinct ids in a list an agent gave.
	 *
	 * @param mixed $raw The input value.
	 * @return list<int>
	 */
	private static function ids( mixed $raw ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', is_array( $raw ) ? $raw : array() ), static fn( int $id ): bool => $id > 0 ) ) );
	}
}
