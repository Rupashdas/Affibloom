<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\AmazonSearchService;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Amazon\CatalogItem;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\InvalidField;
use Affibloom\Infrastructure\WordPress\WpSlugConflicts;
use Affibloom\Interface\Rest\ProductResource;
use Affibloom\Interface\Rest\ProductsController;
use Affibloom\Tests\Unit\Domain\Amazon\CatalogItemTest;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySearchResults;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG31: what POST /products answers (a link, and the Amazon tab's selections), pinned before the logic moved
 * out of the controller into ProductAdd. The same tests pass before and after the move.
 */
final class ProductsControllerCreateTest extends TestCase {

	private InMemoryProductRepository $products;

	private InMemorySearchResults $results;

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$this->results  = new InMemorySearchResults();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( mixed ...$args ): string => is_array( $args[0] ) ? $args[1] . '?' . urldecode( http_build_query( $args[0] ) ) : $args[2] . '&' . $args[0] . '=' . $args[1] );
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $title ), '-' ) ) );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
	}

	private function controller(): ProductsController {
		$settings = new InMemorySettingsRepository( array( 'default_country' => 'us' ) );
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );
		$amazon   = new FakeAmazonCatalog();
		$data     = new AmazonDataService( new InMemoryCredentials( new Credentials( 'id', 'secret', 'tag-20', '3.1' ) ), $amazon, new InMemoryAmazonProducts(), $this->products );
		$service  = new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, $data );
		$search   = new AmazonSearchService( $data, $amazon, $settings, $this->results );

		return new ProductsController( $service, new ProductResource(), new GroupService( new InMemoryGroupRepository(), $this->products ), $search, new WpSlugConflicts() );
	}

	/** The person was shown these search results. */
	private function shown( string ...$asins ): void {
		$items = array();
		foreach ( $asins as $asin ) {
			$item          = CatalogItemTest::recorded( 'getItems-ok.json' );
			$item['asin']  = $asin;
			$items[]       = CatalogItem::from_creators( $item );
		}
		$this->results->remember( 7, $items );
	}

	private function post( array $params ): WP_REST_Response|WP_Error {
		return $this->controller()->create( new WP_REST_Request( $params + array( 'url' => '', 'selections' => array() ) ) );
	}

	public function test_a_new_link_answers_201(): void {
		$response = $this->post( array( 'url' => 'https://www.example.com/boots' ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data()['data'];
		$this->assertSame( 100, $data['id'] );
		$this->assertArrayNotHasKey( 'duplicate', $data );
		$this->assertSame( 'https://site.test/wp-admin/admin.php?page=affibloom-product&id=100', $data['redirect_to'] );
		$this->assertCount( 1, $this->products->saved );
	}

	public function test_a_known_link_answers_200_duplicate(): void {
		$this->post( array( 'url' => 'https://www.example.com/boots' ) );

		$response = $this->post( array( 'url' => 'https://www.example.com/boots' ) );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data()['data'];
		$this->assertSame( 100, $data['id'] );
		$this->assertTrue( $data['duplicate'] );
		$this->assertStringEndsWith( '&is_duplicate=1', $data['redirect_to'] );
		$this->assertCount( 1, $this->products->saved );
	}

	public function test_an_empty_link_answers_422_with_the_field(): void {
		$response = $this->post( array( 'url' => '  ' ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'affibloom_invalid_field', $response->get_error_code() );
		$this->assertSame( 422, $response->get_error_data()['status'] );
		$this->assertSame( array( 'url' ), array_keys( $response->get_error_data()['fields'] ) );
	}

	public function test_selections_add_each_one_and_answer_201_with_the_ids(): void {
		$this->shown( 'B0SELECT01', 'B0SELECT02' );

		$response = $this->post( array( 'selections' => array( 'B0SELECT01', 'B0SELECT02' ) ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( array( 100, 101 ), $response->get_data()['data']['ids'] );
		$this->assertSame( 'https://site.test/wp-admin/admin.php?page=affibloom', $response->get_data()['data']['redirect_to'] );
	}

	public function test_a_selection_that_is_not_a_search_result_is_400_and_adds_nothing(): void {
		$this->shown( 'B0SELECT01' );

		$response = $this->post( array( 'selections' => array( 'B0SELECT01', 'B0NOTSHOWN' ) ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'affibloom_invalid_selection', $response->get_error_code() );
		$this->assertSame( 400, $response->get_error_data()['status'] );
		$this->assertSame( array(), $this->products->saved );
	}

	public function test_selections_keep_earlier_adds_when_one_fails(): void {
		$this->shown( 'B0SELECT01', 'B0SELECT02', 'B0SELECT03' );
		// The second new product is refused by the rules; the first is already stored, and the third is never tried.
		$this->products->failure = new InvalidField( 'url', 'invalid_url' );
		$this->products->fail_at = 2;

		$response = $this->post( array( 'selections' => array( 'B0SELECT01', 'B0SELECT02', 'B0SELECT03' ) ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'affibloom_invalid_field', $response->get_error_code() );
		$this->assertSame( 422, $response->get_error_data()['status'] );
		$this->assertSame( array( 'url' ), array_keys( $response->get_error_data()['fields'] ) );
		$this->assertCount( 1, $this->products->saved );
	}

	public function test_an_empty_selection_falls_back_to_the_link_and_is_422(): void {
		// The route's schema gives an empty list when none is sent, so the link is used: here an empty one, refused as a link
		// (the plan's "400" is the unknown-selection answer above).
		$response = $this->post( array( 'selections' => array() ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'affibloom_invalid_field', $response->get_error_code() );
	}
}
