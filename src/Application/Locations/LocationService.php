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
use Affibloom\Domain\LinkIndex\LocationHost;
use Affibloom\Domain\LinkIndex\LocationPage;
use Closure;

/**
 * The pages of a product's Locations tab (F12 L4-L9, D22, D23; Task 36B): ten host posts a page, by title (the usual
 * default is descending; the header's first click asks ascending, L8), with a search that works (the search
 * box filters the list, L9).
 */
final class LocationService {

	/**
	 * Builds the service.
	 *
	 * @param LinkLocationRepository  $rows     The link index.
	 * @param ClickReport|null        $clicks   The clicks per location (Task 34C).
	 * @param Closure(int): bool|null $can_read Whether the reader may see a host post: the one rule for the tab, its REST list and the agents' list. A post they may not see keeps its rows but loses its title, status and address. Null: every post is shown.
	 */
	public function __construct( private LinkLocationRepository $rows, private ?ClickReport $clicks = null, private ?Closure $can_read = null ) {}

	/**
	 * One page of the posts that use the product.
	 *
	 * @param int       $product_id The product.
	 * @param string    $search     What the editor typed.
	 * @param string    $order      'asc', 'desc', or '' for the default (the title descending).
	 * @param int       $page       The page asked for.
	 * @param list<int> $hidden  Hosts to leave out of the query itself (the agents' list), so the search, the sort and the total never see them; none for the tab and its REST list.
	 */
	public function page( int $product_id, string $search, string $order, int $page, array $hidden = array() ): LocationPage {
		$found = $this->rows->product_locations( $product_id, trim( $search ), 'asc' === $order ? 'asc' : 'desc', max( 1, $page ), LocationPage::PER_PAGE, $hidden );
		if ( null === $this->can_read ) {
			return $found;
		}
		$can_read = $this->can_read;

		return new LocationPage(
			array_map( static fn( LocationHost $host ): LocationHost => $can_read( $host->id ) ? $host : $host->hidden(), $found->items ),
			$found->total,
			$found->page,
			$found->per_page
		);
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
	 * @param int       $product_id The product.
	 * @param string    $search     What was typed.
	 * @param string    $order      'asc', 'desc', or '' for the title descending.
	 * @param int       $page       The page asked for.
	 * @param int       $now        Now, as a Unix time.
	 * @param list<int> $hidden  Hosts the reader may not read, left out of the query (as page() takes them).
	 * @return array{items: list<array{id: int, post_id: int, title: string, url: string, type: string, clicks_30d: int}>, total: int, page: int, per_page: int, pages: int}
	 */
	public function listing( int $product_id, string $search, string $order, int $page, int $now, array $hidden = array() ): array {
		$found  = $this->page( $product_id, $search, $order, $page, $hidden );
		$clicks = $this->clicks( $found, $now );
		$items  = array();
		foreach ( $found->items as $host ) {
			foreach ( $host->places as $place ) {
				$items[] = array(
					'id'         => $place->id,
					'post_id'    => $host->id,
					'title'      => $host->title,
					'url'        => $host->url,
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
