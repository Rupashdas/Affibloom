<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\LinkHealth\AlertDismissal;
use Affibloom\Application\LinkHealth\AlertDismissals;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Rest\ProductAlertsController;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG33: what POST /products/{id}/alerts/dismiss answers and stores, pinned before dismiss-product-alert was
 * built on the same service (AlertDismissal). The same tests pass before and after.
 */
final class ProductAlertsControllerTest extends TestCase {

	private const NOW = 1797588000;

	private InMemoryProductRepository $products;

	/** @var array<string, int> The closed bars: "id:bar" => until. */
	private array $closed = array();

	/** @var list<string> What the bars were asked to close, so a refused call is seen to close nothing. */
	private array $writes = array();

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		Functions\when( '__' )->returnArg();
	}

	private function controller(): ProductAlertsController {
		$test       = $this;
		$dismissals = new class( $test ) implements AlertDismissals {
			public function __construct( private ProductAlertsControllerTest $test ) {}
			public function until( int $product_id, string $bar ): int {
				return $this->test->closed( "$product_id:$bar" );
			}
			public function close( int $product_id, string $bar, int $until ): void {
				$this->test->close( "$product_id:$bar", $until );
			}
		};
		$alerts     = new AlertDismissal( $dismissals, $this->products, static fn(): int => self::NOW );

		return new ProductAlertsController( $alerts, $this->products );
	}

	public function closed( string $key ): int {
		return $this->closed[ $key ] ?? 0;
	}

	public function close( string $key, int $until ): void {
		$this->closed[ $key ] = $until;
		$this->writes[]       = $key;
	}

	private function product(): int {
		return (int) $this->products->save( Product::draft( 'Shoe', AffiliateUrl::from_string( 'https://www.example.com/shoe' ), Settings::from_array( array() ) ) )->id;
	}

	private function dismiss( int $id, string $type ): WP_REST_Response|WP_Error {
		return $this->controller()->dismiss( new WP_REST_Request( array( 'id' => $id, 'type' => $type ) ) );
	}

	public function test_a_bar_is_closed_for_seven_days_and_the_time_is_answered(): void {
		$id = $this->product();

		$broken = $this->dismiss( $id, 'broken' );
		$stock  = $this->dismiss( $id, 'out-of-stock' );

		$this->assertInstanceOf( WP_REST_Response::class, $broken );
		$this->assertSame( array( 'dismiss_until' => self::NOW + 7 * 86400 ), $broken->get_data()['data'] );
		$this->assertSame( array( 'dismiss_until' => self::NOW + 7 * 86400 ), $stock->get_data()['data'] );
		$this->assertSame( array( "$id:broken" => self::NOW + 7 * 86400, "$id:out-of-stock" => self::NOW + 7 * 86400 ), $this->closed );
	}

	public function test_another_type_is_400_and_closes_nothing(): void {
		$id = $this->product();

		foreach ( array( 'nope', 'out_of_stock', '' ) as $type ) {
			$response = $this->dismiss( $id, $type );
			$this->assertInstanceOf( WP_Error::class, $response );
			$this->assertSame( 'affibloom_invalid_alert_type', $response->get_error_code() );
			$this->assertSame( 400, $response->get_error_data()['status'] );
		}
		$this->assertSame( array(), $this->writes );
	}

	public function test_a_product_that_is_not_published_is_404_and_closes_nothing(): void {
		$trashed = $this->product();
		$this->products->trash( $trashed );

		foreach ( array( 999, $trashed ) as $id ) {
			$response = $this->dismiss( $id, 'broken' );
			$this->assertInstanceOf( WP_Error::class, $response );
			$this->assertSame( 'affibloom_product_not_found', $response->get_error_code() );
			$this->assertSame( 404, $response->get_error_data()['status'] );
		}
		$this->assertSame( array(), $this->writes );
	}

	public function test_the_type_is_checked_before_the_product(): void {
		$response = $this->dismiss( 999, 'nope' );

		$this->assertSame( 'affibloom_invalid_alert_type', $response->get_error_code() );
	}
}
