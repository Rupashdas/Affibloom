<?php
/**
 * The report abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Dashboard\DashboardQuery;
use Affibloom\Application\Dashboard\SavedViewService;
use Affibloom\Application\Shell\JobBoard;
use Affibloom\Domain\Clicks\ImportedClicks;
use Affibloom\Domain\Dashboard\SavedView;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Toolset;
use Closure;

/**
 * Reading the Dashboard's figures (Phase A design 5.6; Tasks AG10 and AG11): the library at a glance, the clicks, the
 * editor's saved views and the running jobs.
 */
final class ReportAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): DashboardQuery   $dashboard Builds the query when an ability runs.
	 * @param Closure(): int              $now       The time now, as a Unix time.
	 * @param Closure(): ClickReport      $clicks    The clicks of the last 30 days.
	 * @param Closure(): ImportedClicks   $imported  The clicks brought in from another plugin.
	 * @param Closure(): SavedViewService $views     The editor's saved Dashboard views.
	 * @param Closure(): JobBoard         $jobs      The running background jobs.
	 */
	public function __construct(
		private Closure $dashboard,
		private Closure $now,
		private Closure $clicks,
		private Closure $imported,
		private Closure $views,
		private Closure $jobs,
	) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->get_dashboard_summary(), $this->get_click_report(), $this->list_saved_views(), $this->list_jobs() );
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
			Toolset::Main,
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
			Toolset::Main,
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
					'products'  => $products,
					'locations' => $clicks->by_location( self::ids( $input['location_ids'] ?? null ), $now ),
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
			Toolset::Main,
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
	 * The list-jobs ability.
	 */
	private function list_jobs(): Ability {
		$int = array( 'type' => 'integer' );

		return new Ability(
			'affibloom/list-jobs',
			__( 'List running background jobs', 'affibloom' ),
			__( 'The background jobs running now (bulk add, the link index, the link check), each with name, done, total and a text line, and their count. Read-only: it reads stored state, never starts or nudges a job. An empty list means nothing is running.', 'affibloom' ),
			Category::Reports,
			Toolset::Main,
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
	 * The positive, distinct ids in a list an agent gave.
	 *
	 * @param mixed $raw The input value.
	 * @return list<int>
	 */
	private static function ids( mixed $raw ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', is_array( $raw ) ? $raw : array() ), static fn( int $id ): bool => $id > 0 ) ) );
	}
}
