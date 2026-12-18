<?php
namespace Affibloom\Tests\Unit\Application\LinkHealth;

use Affibloom\Application\LinkHealth\AlertDismissal;
use Affibloom\Application\LinkHealth\AlertDismissals;
use Affibloom\Application\Products\ProductNotFound;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG33: closing a product page's issue bar, for the product page's route, the Extension API and
 * dismiss-product-alert.
 */
final class AlertDismissalTest extends TestCase {

	private const NOW = 1797588000;

	private InMemoryProductRepository $products;

	/** @var array<string, int> The closed bars: "id:bar" => until. */
	private array $closed = array();

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
	}

	private function service(): AlertDismissal {
		$closed = &$this->closed;

		return new AlertDismissal(
			new class( $closed ) implements AlertDismissals {
				/** @param array<string, int> $closed */
				public function __construct( private array &$closed ) {}
				public function until( int $product_id, string $bar ): int {
					return $this->closed[ "$product_id:$bar" ] ?? 0;
				}
				public function close( int $product_id, string $bar, int $until ): void {
					$this->closed[ "$product_id:$bar" ] = $until;
				}
			},
			$this->products,
			static fn(): int => self::NOW
		);
	}

	private function product(): int {
		return (int) $this->products->save( Product::draft( 'Shoe', AffiliateUrl::from_string( 'https://www.example.com/shoe' ), Settings::from_array( array() ) ) )->id;
	}

	public function test_a_bar_closes_for_seven_days_when_no_time_is_given(): void {
		$id = $this->product();

		$until = $this->service()->dismiss( $id, AlertDismissals::BROKEN );

		$this->assertSame( self::NOW + 7 * 86400, $until );
		$this->assertSame( array( "$id:broken" => $until ), $this->closed );
	}

	public function test_a_given_time_is_used_as_it_is_and_given_back(): void {
		$id = $this->product();

		$until = $this->service()->dismiss( $id, AlertDismissals::OUT_OF_STOCK, 1900000000 );

		$this->assertSame( 1900000000, $until );
		$this->assertSame( array( "$id:out-of-stock" => 1900000000 ), $this->closed );
	}

	public function test_a_trashed_or_retired_product_is_still_a_product(): void {
		$id = $this->product();
		$this->products->trash( $id );

		$this->assertSame( 1900000000, $this->service()->dismiss( $id, AlertDismissals::BROKEN, 1900000000 ) );

		$retired = $this->product();
		$this->products->retire( $this->products->get( $retired ), $id );

		$this->assertSame( 1900000001, $this->service()->dismiss( $retired, AlertDismissals::BROKEN, 1900000001 ) );
		$this->assertSame( 1900000001, $this->closed[ "$retired:broken" ] );
	}

	public function test_an_id_that_is_not_a_product_is_refused_and_closes_nothing(): void {
		$this->expectException( ProductNotFound::class );
		try {
			$this->service()->dismiss( 555, AlertDismissals::BROKEN, 1900000000 );
		} finally {
			$this->assertSame( array(), $this->closed );
		}
	}

	public function test_a_type_that_is_not_a_bar_is_refused_before_the_product_is_looked_up_and_closes_nothing(): void {
		foreach ( array( 'nope', 'out_of_stock', '' ) as $type ) {
			try {
				$this->service()->dismiss( 555, $type );
				$this->fail( "$type was accepted" );
			} catch ( InvalidArgumentException $e ) {
				$this->assertSame( 'type: invalid', $e->getMessage() );
			}
		}
		$this->assertSame( array(), $this->closed );
	}
}
