<?php
namespace Affibloom\Tests\Unit\Application\Locations;

use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Locations\LocationService;
use Affibloom\Domain\LinkIndex\LocationHost;
use Affibloom\Domain\LinkIndex\LocationPage;
use Affibloom\Domain\LinkIndex\ProductLocation;
use Affibloom\Tests\Unit\Fakes\FixedLocationClicks;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use PHPUnit\Framework\TestCase;

/**
 * The Locations tab's pages (F12 L5, L8, L9, D23; Task 36B).
 */
final class LocationServiceTest extends TestCase {

	public function test_ten_hosts_a_page_by_title_descending_unless_ascending_is_asked(): void {
		$rows    = new InMemoryLinkLocations();
		$service = new LocationService( $rows );

		$service->page( 7, '  shoes ', '', 0 );
		$service->page( 7, '', 'asc', 2 );
		$service->page( 7, '', 'sideways', 3 );

		self::assertSame(
			array(
				array( 7, 'shoes', 'desc', 1, 10 ),
				array( 7, '', 'asc', 2, 10 ),
				array( 7, '', 'desc', 3, 10 ),
			),
			$rows->asked
		);
	}

	public function test_listing_answers_one_row_per_place_with_its_clicks(): void {
		$rows          = new InMemoryLinkLocations();
		$rows->located = new LocationPage(
			array(
				new LocationHost( 7, 'Best boots', 'publish', 'https://site.test/best-boots/', array( new ProductLocation( 31, 'Text', 'https://www.example.com/boots', 'buy' ), new ProductLocation( 32, 'Image', 'https://www.example.com/boots' ) ) ),
				new LocationHost( 9, 'Socks', 'publish', 'https://site.test/socks/', array( new ProductLocation( 40, 'Grid', 'affibloom/product-box {}' ) ) ),
			),
			12,
			2
		);
		$service       = new LocationService(
			$rows,
			new ClickReport(
				new FixedLocationClicks(
					array(
						31 => 4,
						40 => 1,
					)
				)
			)
		);

		$listing = $service->listing( 5, ' boots ', 'asc', 2, 1_800_000_000 );

		self::assertSame( array( array( 5, 'boots', 'asc', 2, 10 ) ), $rows->asked );
		self::assertSame(
			array(
				array(
					'id'         => 31,
					'post_id'    => 7,
					'title'      => 'Best boots',
					'url'        => 'https://site.test/best-boots/',
					'type'       => 'text',
					'clicks_30d' => 4,
				),
				array(
					'id'         => 32,
					'post_id'    => 7,
					'title'      => 'Best boots',
					'url'        => 'https://site.test/best-boots/',
					'type'       => 'image',
					'clicks_30d' => 0,
				),
				array(
					'id'         => 40,
					'post_id'    => 9,
					'title'      => 'Socks',
					'url'        => 'https://site.test/socks/',
					'type'       => 'grid',
					'clicks_30d' => 1,
				),
			),
			$listing['items']
		);
		self::assertSame( array( 12, 2, 10, 2 ), array( $listing['total'], $listing['page'], $listing['per_page'], $listing['pages'] ) );
		self::assertSame( array( 'items', 'total', 'page', 'per_page', 'pages' ), array_keys( $listing ) );
	}

	public function test_listing_hides_the_title_and_address_of_a_post_the_caller_cannot_read(): void {
		$rows          = new InMemoryLinkLocations();
		$rows->located = new LocationPage(
			array(
				new LocationHost( 7, 'Secret draft', 'draft', 'https://site.test/?p=7', array( new ProductLocation( 31, 'Text', 'https://www.example.com/boots', 'buy' ), new ProductLocation( 32, 'Image', 'https://www.example.com/boots' ) ) ),
				new LocationHost( 9, 'Socks', 'publish', 'https://site.test/socks/', array( new ProductLocation( 40, 'Grid', 'affibloom/product-box {}' ) ) ),
			),
			2,
			1
		);
		$asked         = array();

		$listing = ( new LocationService(
			$rows,
			null,
			static function ( int $post ) use ( &$asked ): bool {
				$asked[] = $post;
				return 9 === $post;
			}
		) )->listing( 5, '', '', 1, 1_800_000_000 );

		self::assertSame( array( 7, 9 ), $asked );
		self::assertSame(
			array(
				array( 31, 7, '', '' ),
				array( 32, 7, '', '' ),
				array( 40, 9, 'Socks', 'https://site.test/socks/' ),
			),
			array_map( static fn( array $row ): array => array( $row['id'], $row['post_id'], $row['title'], $row['url'] ), $listing['items'] )
		);
		self::assertSame( array( 2, 1 ), array( $listing['total'], $listing['pages'] ) );
	}

	public function test_the_page_of_the_tab_hides_a_post_the_caller_cannot_read_and_keeps_its_row(): void {
		$rows          = new InMemoryLinkLocations();
		$rows->located = new LocationPage(
			array(
				new LocationHost( 7, 'Secret draft', 'draft', 'https://site.test/?p=7', array( new ProductLocation( 31, 'Text', 'https://www.example.com/boots', 'buy' ) ) ),
				new LocationHost( 9, 'Socks', 'publish', 'https://site.test/socks/', array( new ProductLocation( 40, 'Grid', 'affibloom/product-box {}' ) ) ),
			),
			12,
			2
		);

		$page = ( new LocationService( $rows, null, static fn( int $post ): bool => 9 === $post ) )->page( 5, '', '', 2 );

		self::assertSame( array( 7, '', '', false ), array( $page->items[0]->id, $page->items[0]->title, $page->items[0]->url, $page->items[0]->readable ) );
		self::assertSame( array( 9, 'Socks', 'https://site.test/socks/', true ), array( $page->items[1]->id, $page->items[1]->title, $page->items[1]->url, $page->items[1]->readable ) );
		self::assertSame( array( 12, 2, 10 ), array( $page->total, $page->current(), $page->per_page ) );
		self::assertCount( 1, $page->items[0]->places );
	}

	public function test_without_a_rule_every_host_is_shown_as_it_is(): void {
		$rows          = new InMemoryLinkLocations();
		$rows->located = new LocationPage( array( new LocationHost( 7, 'Draft', 'draft', 'https://site.test/?p=7', array() ) ), 1, 1 );

		self::assertSame( 'Draft', ( new LocationService( $rows ) )->page( 5, '', '', 1 )->items[0]->title );
	}

	public function test_listing_an_empty_product_is_one_empty_page(): void {
		$listing = ( new LocationService( new InMemoryLinkLocations() ) )->listing( 5, '', '', 1, 1_800_000_000 );

		self::assertSame(
			array(
				'items'    => array(),
				'total'    => 0,
				'page'     => 1,
				'per_page' => 10,
				'pages'    => 1,
			),
			$listing
		);
	}
}
