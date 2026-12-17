<?php
/**
 * The report abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Dashboard\DashboardQuery;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Toolset;
use Closure;

/**
 * Reading the Dashboard's figures (Phase A design 5.6; Task AG10): the library at a glance.
 */
final class ReportAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): DashboardQuery $dashboard Builds the query when an ability runs.
	 * @param Closure(): int            $now       The time now, as a Unix time.
	 */
	public function __construct( private Closure $dashboard, private Closure $now ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->get_dashboard_summary() );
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
}
