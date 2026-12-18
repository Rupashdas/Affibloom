<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Application\Products\BulkAddService;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Product\BulkRun;
use Affibloom\Domain\Product\BulkRunRepository;
use Affibloom\Interface\Rest\BulkAddController;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG31: what POST /products/bulk answers, pinned before the start-bulk-add ability was built on the same
 * service. The REST route is unchanged; its quiet limits are the reason the ability refuses what REST drops.
 */
final class BulkAddControllerStartTest extends TestCase {

	private ?BulkRun $run = null;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
	}

	private function controller(): BulkAddController {
		$run      = &$this->run;
		$runs     = new class( $run ) implements BulkRunRepository {
			public function __construct( private ?BulkRun &$run ) {}
			public function get(): ?BulkRun {
				return $this->run;
			}
			public function save( BulkRun $run ): void {
				$this->run = $run;
			}
		};
		$job      = new class() implements BackgroundJob {
			public function dispatch( int $delay = 0 ): void {}
		};
		$settings = new InMemorySettingsRepository();
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );
		$products = new ProductService( new InMemoryProductRepository(), $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );

		return new BulkAddController( new BulkAddService( $products, $runs, $job, static fn(): float => 1_800_000_000.0 ) );
	}

	private function start( array $urls ): WP_REST_Response|WP_Error {
		return $this->controller()->start( new WP_REST_Request( array( 'urls' => $urls ) ) );
	}

	public function test_it_starts_a_run_and_answers_202_with_the_total(): void {
		$response = $this->start( array( 'https://a.example/1', 'https://a.example/2' ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( array( 'data' => array( 'total' => 2 ) ), $response->get_data() );
	}

	public function test_a_run_that_is_going_answers_409(): void {
		$this->start( array( 'https://a.example/1' ) );

		$response = $this->start( array( 'https://a.example/2' ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'affibloom_bulk_running', $response->get_error_code() );
		$this->assertSame( 409, $response->get_error_data()['status'] );
	}

	public function test_only_the_first_ten_links_are_kept_and_the_rest_are_dropped_quietly(): void {
		$urls = array();
		for ( $i = 1; $i <= 12; ++$i ) {
			$urls[] = 'https://a.example/' . $i;
		}

		$response = $this->start( $urls );

		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( 10, $response->get_data()['data']['total'] );
		$this->assertSame( array_slice( $urls, 0, 10 ), $this->run->pending );
	}

	public function test_blank_lines_are_dropped_and_links_are_trimmed_before_the_cap(): void {
		$response = $this->start( array( '', '  https://a.example/1  ', '   ', 'https://a.example/2' ) );

		$this->assertSame( 2, $response->get_data()['data']['total'] );
		$this->assertSame( array( 'https://a.example/1', 'https://a.example/2' ), $this->run->pending );
	}

	public function test_a_line_that_is_not_a_link_still_counts_and_is_skipped_later(): void {
		$response = $this->start( array( 'not a link', 'https://a.example/1' ) );

		$this->assertSame( 2, $response->get_data()['data']['total'] );
	}

	public function test_nothing_to_add_answers_422_on_urls(): void {
		$response = $this->start( array( '', '  ' ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'affibloom_invalid_field', $response->get_error_code() );
		$this->assertSame( 422, $response->get_error_data()['status'] );
		$this->assertSame( array( 'urls' ), array_keys( $response->get_error_data()['fields'] ) );
	}
}
