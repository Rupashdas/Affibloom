<?php
/**
 * What the Dashboard's list was asked for.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Dashboard;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Domain\Product\ListOrder;
use Affibloom\Domain\Product\Placement;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Domain\Product\TableFilter;

/**
 * The Dashboard list's arguments, as the screen, its REST route and the list-products ability read them (Phase A, Task
 * AG10): each value typed, anything unknown the default, a group that is gone all groups, and the opportunity-count sort
 * outside its tab the default order.
 */
final class DashboardFilters {

	/**
	 * Builds the filters; use from_input().
	 *
	 * @param SearchTerm  $term      The search.
	 * @param LinkKind    $link_kind The link-type filter.
	 * @param int         $group     0 for all groups, -1 for products in none, else a group that exists.
	 * @param int         $post_id   One product only; 0 for all.
	 * @param string      $tab       The alert tab as asked (AlertListing sorts out an unknown one).
	 * @param ListOrder   $order     The sort the tab allows.
	 * @param ListOrder   $asked     The sort that was asked for.
	 * @param Placement   $placement The Placements filter.
	 * @param TableFilter $tables    The Comparison table filter.
	 * @param int         $page      The page, from 1.
	 * @param int         $per_page  Products a page.
	 */
	public function __construct(
		public readonly SearchTerm $term,
		public readonly LinkKind $link_kind,
		public readonly int $group,
		public readonly int $post_id,
		public readonly string $tab,
		public readonly ListOrder $order,
		public readonly ListOrder $asked,
		public readonly Placement $placement,
		public readonly TableFilter $tables,
		public readonly int $page,
		public readonly int $per_page,
	) {}

	/**
	 * The filters for values that are already cleaned (the search by sanitize_text_field, keys by sanitize_key).
	 *
	 * The page size is taken as given: the screen and the route pass the one PerPage chose, the ability its own; a missing
	 * one, or one below 1, is the default page size.
	 *
	 * @param array<string, mixed> $raw    s, link_type, group, post_id, filter, orderby, order, placements, comparison_table, paged, per_page.
	 * @param GroupService         $groups Tells whether a group still exists.
	 */
	public static function from_input( array $raw, GroupService $groups ): self {
		$text  = static fn( string $key ): string => is_scalar( $raw[ $key ] ?? null ) ? (string) $raw[ $key ] : '';
		$whole = static fn( string $key ): int => abs( (int) $text( $key ) );
		$tab   = $text( 'filter' );
		$asked = ListOrder::from_input( $text( 'orderby' ), $text( 'order' ) );

		return new self(
			SearchTerm::from_input( $text( 's' ) ),
			LinkKind::from_input( $text( 'link_type' ) ),
			// A group that is gone (a bookmark, a saved view) falls back to all groups (F23 edge case 5).
			$groups->choose_filter( (int) $text( 'group' ) ),
			$whole( 'post_id' ),
			$tab,
			// F19 R5 (Task O8): the opportunity count sorts the Opportunities tab only; elsewhere the default, said so.
			$asked->for_tab( $tab ),
			$asked,
			Placement::from_input( $text( 'placements' ) ),
			TableFilter::from_input( $text( 'comparison_table' ) ),
			max( 1, $whole( 'paged' ) ),
			0 < $whole( 'per_page' ) ? $whole( 'per_page' ) : ProductService::PER_PAGE_DEFAULT
		);
	}
}
