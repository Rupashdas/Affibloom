<?php
/**
 * A product's Locations tab.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Locations;

use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Domain\LinkIndex\LinkLocationRepository;
use Affibloom\Domain\LinkIndex\LocationPage;
use Closure;

/**
 * The pages of a product's Locations tab (F12 L4-L9, D22, D23; Task 36B): ten host posts a page, by title (Lasso's
 * default is descending; the header's first click asks ascending, L8), with a search that works (Lasso ignores its
 * box, L9).
 */
final class LocationService {

	/**
	 * Builds the service.
	 *
	 * @param LinkLocationRepository $rows   The link index.
	 * @param ClickReport|null       $clicks The clicks per location (Task 34C).
	 */
	public function __construct( private LinkLocationRepository $rows, private ?ClickReport $clicks = null ) {}

	/**
	 * One page of the posts that use the product.
	 *
	 * @param int    $product_id The product.
	 * @param string $search     What the editor typed.
	 * @param string $order      'asc', 'desc', or '' for Lasso's default (the title descending).
	 * @param int    $page       The page asked for.
	 */
	public function page( int $product_id, string $search, string $order, int $page ): LocationPage {
		return $this->rows->product_locations( $product_id, trim( $search ), 'asc' === $order ? 'asc' : 'desc', max( 1, $page ), LocationPage::PER_PAGE );
	}

	/**
	 * Each place's clicks in the last 30 days on this page (F12 AC13, Locations D25; Task 34C).
	 *
	 * @param LocationPage $page The page.
	 * @param int          $now  Now, as a Unix time.
	 * @return array<int, int> By location ID.
	 */
	public function clicks( LocationPage $page, int $now ): array {
		return null === $this->clicks ? array() : $this->clicks->by_location( $page->place_ids(), $now );
	}

	/**
	 * One page of the places that use the product, a row to a place, each with its clicks (what an agent reads; the tab
	 * itself draws the same page from page() and clicks()).
	 *
	 * @param int                $product_id The product.
	 * @param string             $search     What was typed.
	 * @param string             $order      'asc', 'desc', or '' for the title descending.
	 * @param int                $page       The page asked for.
	 * @param int                $now        Now, as a Unix time.
	 * @param Closure(int): bool $can_read Whether the caller may read a host post; a post they may not has no title and no address in the answer (its rows stay, so the totals and pages are right).
	 * @return array{items: list<array{id: int, post_id: int, title: string, url: string, type: string, clicks_30d: int}>, total: int, page: int, per_page: int, pages: int}
	 */
	public function listing( int $product_id, string $search, string $order, int $page, int $now, Closure $can_read ): array {
		$found  = $this->page( $product_id, $search, $order, $page );
		$clicks = $this->clicks( $found, $now );
		$items  = array();
		foreach ( $found->items as $host ) {
			$readable = $can_read( $host->id );
			foreach ( $host->places as $place ) {
				$items[] = array(
					'id'         => $place->id,
					'post_id'    => $host->id,
					'title'      => $readable ? $host->title : '',
					'url'        => $readable ? $host->url : '',
					'type'       => $place->kind(),
					'clicks_30d' => $clicks[ $place->id ] ?? 0,
				);
			}
		}

		return array(
			'items'    => $items,
			'total'    => $found->total,
			'page'     => $found->current(),
			'per_page' => $found->per_page,
			'pages'    => $found->pages(),
		);
	}
}
