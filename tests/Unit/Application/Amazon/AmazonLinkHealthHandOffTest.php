<?php
namespace Affibloom\Tests\Unit\Application\Amazon;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\CatalogError;
use Affibloom\Application\Amazon\LinkHealth;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Amazon\CatalogItem;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Tests\Unit\Domain\Amazon\CatalogItemTest;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use PHPUnit\Framework\TestCase;

/**
 * Each fetch tells link health what Amazon said (C1 R55-R57, D11, AC13; Task C1H).
 */
final class AmazonLinkHealthHandOffTest extends TestCase {

	/** @var list<string> */
	private array $told = array();

	public function test_the_hourly_refresh_reports_in_stock_out_of_stock_and_not_found(): void {
		$amazon      = new FakeAmazonCatalog();
		$in          = CatalogItemTest::recorded( 'live-B000IXRCTQ-all.json' );
		$out         = $in;
		$in['asin']  = 'B0INSTOCK1';
		$out['asin'] = 'B0OUTSTOCK';
		$out['offersV2']['listings'][0]['availability']['type'] = 'OUT_OF_STOCK';
		$amazon->items['B0INSTOCK1']                            = CatalogItem::from_creators( $in );
		$amazon->items['B0OUTSTOCK']                            = CatalogItem::from_creators( $out );
		$test   = $this;
		$health = new class( $test ) implements LinkHealth {
			public function __construct( private AmazonLinkHealthHandOffTest $test ) {}

			public function found( string $asin, string $country, bool $in_stock ): void {
				$this->test->tell( "{$asin} {$country} " . ( $in_stock ? 'in' : 'out' ) );
			}

			public function not_found( string $asin, string $country ): void {
				$this->test->tell( "{$asin} {$country} gone" );
			}
		};
		$data   = new AmazonDataService( new InMemoryCredentials( new Credentials( 'id', 'secret', 'tag-20', '3.1' ) ), $amazon, new InMemoryAmazonProducts(), new InMemoryProductRepository(), $health );

		foreach ( array( 'B0INSTOCK1', 'B0OUTSTOCK', 'B0GONE0001' ) as $asin ) {
			self::assertTrue( $data->refresh_row( $asin, 'us', 'https://www.amazon.com/dp/' . $asin ) );
		}

		self::assertSame( array( 'B0INSTOCK1 us in', 'B0OUTSTOCK us out', 'B0GONE0001 us gone' ), $this->told );
	}

	public function test_an_item_amazon_will_not_give_is_asked_again_in_a_day_and_not_reported_gone(): void {
		$amazon                      = new FakeAmazonCatalog();
		$amazon->items['B0HIDDEN01'] = new CatalogError( CatalogError::NOT_ACCESSIBLE, 'The ItemId B0HIDDEN01 is not accessible through the Creators API.' );
		$test                        = $this;
		$health                      = new class( $test ) implements LinkHealth {
			public function __construct( private AmazonLinkHealthHandOffTest $test ) {}

			public function found( string $asin, string $country, bool $in_stock ): void {
				$this->test->tell( "{$asin} found" );
			}

			public function not_found( string $asin, string $country ): void {
				$this->test->tell( "{$asin} gone" );
			}
		};
		$rows                        = new InMemoryAmazonProducts();
		$rows->save( new AmazonProduct( 'B0HIDDEN01', 'us', 'Ball', '$5.00', 'USD', 'https://www.amazon.com/dp/B0HIDDEN01', 'https://www.amazon.com/dp/B0HIDDEN01?tag=t-20', 'https://m.media-amazon.com/images/I/x.jpg', false, '', 0, '', array(), 'imported', '2026-11-29 10:00:00' ) );
		$data = new AmazonDataService( new InMemoryCredentials( new Credentials( 'id', 'secret', 'tag-20', '3.1' ) ), $amazon, $rows, new InMemoryProductRepository(), $health );

		$data->prefetch( array( array( 'asin' => 'B0HIDDEN01', 'country' => 'us' ) ) );
		self::assertTrue( $data->refresh_row( 'B0HIDDEN01', 'us', 'https://www.amazon.com/dp/B0HIDDEN01' ) );

		self::assertSame( array(), $this->told );
		self::assertNotSame( '2026-11-29 10:00:00', $rows->find( 'B0HIDDEN01', 'us' )->last_updated, 'touched: not due for 24 hours' );
	}

	public function tell( string $what ): void {
		$this->told[] = $what;
	}
}
