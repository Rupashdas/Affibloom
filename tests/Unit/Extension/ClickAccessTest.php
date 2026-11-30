<?php
namespace Affibloom\Tests\Unit\Extension;

use Affibloom\Domain\Clicks\ImportedClicks;
use Affibloom\Extension\ClickAccess;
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
		$access = new ClickAccess( $store, static fn (): string => '2026-11-30' );

		$access->import( 7, 42 );
		$access->import( 7, 40 );
		$access->import( 8, 0 );

		self::assertSame( array( 7 => array( 40, '2026-11-30' ) ), $store->rows );
		self::assertSame( 40, $access->imported( 7 ) );
		self::assertSame( 0, $access->imported( 8 ) );
	}

	public function test_a_negative_figure_is_refused(): void {
		Functions\when( 'esc_html' )->returnArg();
		$access = new ClickAccess(
			new class() implements ImportedClicks {
				public function imported( int $product_id ): int {
					return 0;
				}
				public function import( int $product_id, int $clicks, string $day ): void {}
			}
		);

		$this->expectException( InvalidArgumentException::class );
		$access->import( 7, -1 );
	}
}
