<?php
namespace Affibloom\Tests\Unit\Extension;

use Affibloom\Domain\Clicks\ImportedClicks;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Extension\ClickAccess;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use InvalidArgumentException;

/**
 * Staging audit 2026-11-30: a migration gives a product another plugin's 30-day clicks as one row dated today, which a
 * second import replaces, and reads the figure back.
 */
final class ClickAccessTest extends TestCase {

	public function test_a_figure_is_imported_dated_today_replaced_and_read_back(): void {
		$store  = new class() implements ImportedClicks {
			/** @var array<int, array{0: int, 1: string}> */
			public array $rows = array();
			public function imported( int $product_id ): int {
				return $this->rows[ $product_id ][0] ?? 0;
			}
			public function import( int $product_id, int $clicks, string $day ): void {
				unset( $this->rows[ $product_id ] );
				if ( $clicks > 0 ) {
					$this->rows[ $product_id ] = array( $clicks, $day );
				}
			}
		};
		$products = new InMemoryProductRepository();
		$seven    = (int) $products->save( Product::draft( 'Seven', AffiliateUrl::from_string( 'https://a.example/7' ), Settings::from_array( array() ) ) )->id;
		$eight    = (int) $products->save( Product::draft( 'Eight', AffiliateUrl::from_string( 'https://a.example/8' ), Settings::from_array( array() ) ) )->id;
		$access   = new ClickAccess( $store, $products, static fn (): string => '2026-11-30' );

		$access->import( $seven, 42 );
		$access->import( $seven, 40 );
		$access->import( $eight, 0 );

		self::assertSame( array( $seven => array( 40, '2026-11-30' ) ), $store->rows );
		self::assertSame( 40, $access->imported( $seven ) );
		self::assertSame( 0, $access->imported( $eight ) );
	}

	public function test_a_negative_figure_is_refused(): void {
		Functions\when( 'esc_html' )->returnArg();
		$products = new InMemoryProductRepository();
		$id       = $products->save( Product::draft( 'Seven', AffiliateUrl::from_string( 'https://a.example/7' ), Settings::from_array( array() ) ) )->id;
		$access   = new ClickAccess(
			new class() implements ImportedClicks {
				public function imported( int $product_id ): int {
					return 0;
				}
				public function import( int $product_id, int $clicks, string $day ): void {}
			},
			$products
		);

		$this->expectException( InvalidArgumentException::class );
		$access->import( (int) $id, -1 );
	}

	/** Task AG54: an ID that is no Affibloom product is refused, and nothing is stored. */
	public function test_an_id_that_is_no_product_is_refused(): void {
		Functions\when( 'esc_html' )->returnArg();
		$store  = new class() implements ImportedClicks {
			/** @var array<int, int> */
			public array $rows = array();
			public function imported( int $product_id ): int {
				return $this->rows[ $product_id ] ?? 0;
			}
			public function import( int $product_id, int $clicks, string $day ): void {
				$this->rows[ $product_id ] = $clicks;
			}
		};
		$access = new ClickAccess( $store, new InMemoryProductRepository() );

		try {
			$access->import( 555, 7 );
			self::fail( 'Not refused.' );
		} catch ( InvalidArgumentException $refused ) {
			self::assertSame( 'No product 555.', $refused->getMessage() );
		}
		self::assertSame( array(), $store->rows );
	}
}
