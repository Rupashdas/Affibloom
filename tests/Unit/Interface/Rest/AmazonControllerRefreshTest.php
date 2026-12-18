<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\AmazonSearchService;
use Affibloom\Application\Amazon\BannerDismissals;
use Affibloom\Application\Amazon\BulkSyncService;
use Affibloom\Application\Amazon\CatalogError;
use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Amazon\SearchResults;
use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Domain\Amazon\Availability;
use Affibloom\Domain\Amazon\BulkSyncRun;
use Affibloom\Domain\Amazon\BulkSyncRunRepository;
use Affibloom\Domain\Amazon\CatalogItem;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\PendingAmazonSync;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Rest\AmazonController;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use Mockery;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG44: what POST /products/{id}/amazon/refresh and POST /amazon/bulk-sync answer (every success and every
 * refusal, with its code, status and words), pinned before the refresh shaping and the error maps moved into
 * AmazonResults. Amazon is FakeAmazonCatalog; the credentials are made-up values.
 */
final class AmazonControllerRefreshTest extends TestCase {

	private const NOW = 1_700_000_000;

	private FakeAmazonCatalog $catalog;

	private InMemoryCredentials $credentials;

	private InMemoryAmazonProducts $rows;

	private InMemoryProductRepository $library;

	/** @var list<int> The products bulk sync would offer. */
	public array $pending = array();

	public ?BulkSyncRun $run = null;

	/** @var int Wakes of the background job. */
	public int $dispatched = 0;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		$this->catalog     = new FakeAmazonCatalog();
		$this->credentials = new InMemoryCredentials( new Credentials( 'test-id', 'test-secret', 'tag-20', '3.1' ) );
		$this->rows        = new InMemoryAmazonProducts();
		$this->library     = new InMemoryProductRepository();
		$this->pending     = array();
		$this->run         = null;
		$this->dispatched  = 0;
	}

	private function controller(): AmazonController {
		$test     = $this;
		$settings = new InMemorySettingsRepository( array( 'tracking_id' => 'vbvault-20' ) );
		$data     = new AmazonDataService( $this->credentials, $this->catalog, $this->rows, $this->library );
		$pending  = new class( $test ) implements PendingAmazonSync {
			public function __construct( private AmazonControllerRefreshTest $test ) {}
			public function ids( int $limit = 0 ): array {
				return $limit > 0 ? array_slice( $this->test->pending, 0, $limit ) : $this->test->pending;
			}
		};
		$runs     = new class( $test ) implements BulkSyncRunRepository {
			public function __construct( private AmazonControllerRefreshTest $test ) {}
			public function get(): ?BulkSyncRun {
				return $this->test->run;
			}
			public function save( BulkSyncRun $run ): void {
				$this->test->run = $run;
			}
		};
		$none     = new class() implements BannerDismissals {
			public function get( int $user ): string {
				return '';
			}
			public function set( int $user, string $fingerprint ): void {}
		};
		$job      = new class( $test ) implements BackgroundJob {
			public function __construct( private AmazonControllerRefreshTest $test ) {}
			public function dispatch( int $delay = 0 ): void {
				++$this->test->dispatched;
			}
		};
		$sync     = new BulkSyncService( $pending, $runs, $none, $job, $data, $this->library, new LinkNormaliser( new LinkResolver( new FakePageFetcher( array() ) ), $settings ), $settings, static fn(): float => (float) self::NOW, static function ( int $seconds ): void {} );

		return new AmazonController( new CredentialsService( $this->credentials, $this->catalog, $settings ), $data, $sync, new AmazonSearchService( $data, $this->catalog, $settings, Mockery::mock( SearchResults::class ) ) );
	}

	private function amazon_product( string $name = 'My own words', string $asin = 'B0STUBITEM' ): int {
		$draft = Product::draft( $name, AffiliateUrl::from_string( "https://www.amazon.com/dp/$asin?tag=vbvault-20" ), Settings::from_array( array() ) )->with(
			array(
				'type'           => ProductType::Amazon,
				'asin'           => $asin,
				'amazon_country' => 'us',
				'image_url'      => 'https://example.com/old.jpg',
			)
		);

		return (int) $this->library->save( $draft )->id;
	}

	private function item( string $image = 'https://m.media-amazon.com/images/I/1.jpg', string $title = 'A kettle', array $features = array( 'Fast', 'Quiet' ) ): void {
		$this->catalog->items['B0STUBITEM'] = new CatalogItem( 'B0STUBITEM', $title, $image, '$9.99', 'USD', '', 0, '', Availability::from_listing( 'IN_STOCK', 'In Stock' ), $features, 'https://www.amazon.com/dp/B0STUBITEM' );
	}

	private function refresh( int $id ): WP_REST_Response|WP_Error {
		return $this->controller()->refresh( new WP_REST_Request( array( 'id' => $id ) ) );
	}

	private function assertError( WP_REST_Response|WP_Error $answer, string $code, int $status, string $message ): void {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( array( 'status' => $status ), $answer->get_error_data() );
		$this->assertSame( $message, $answer->get_error_message() );
	}

	// Refresh.

	public function test_a_refresh_answers_the_name_the_image_the_features_and_the_stored_data(): void {
		$this->item();
		$id = $this->amazon_product( 'Amazon' );

		$answer = $this->refresh( $id );

		$this->assertInstanceOf( WP_REST_Response::class, $answer );
		$this->assertSame( 200, $answer->status );
		$data = $answer->get_data()['data'];
		$this->assertSame( array( 'name', 'renamed', 'image_url', 'features', 'price', 'out_of_stock', 'last_updated' ), array_keys( $data ) );
		$this->assertSame( 'A kettle', $data['name'] );
		$this->assertTrue( $data['renamed'] );
		$this->assertSame( 'https://m.media-amazon.com/images/I/1.jpg', $data['image_url'] );
		$this->assertSame( array( 'Fast', 'Quiet' ), $data['features'] );
		$this->assertSame( '$9.99', $data['price'] );
		$this->assertFalse( $data['out_of_stock'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $data['last_updated'] );
		$this->assertSame( $data['last_updated'], $this->rows->find( 'B0STUBITEM', 'us' )?->last_updated );
	}

	public function test_a_refresh_keeps_an_editors_name(): void {
		$this->item();

		$data = $this->refresh( $this->amazon_product( 'My own words' ) )->get_data()['data'];

		$this->assertSame( 'My own words', $data['name'] );
		$this->assertFalse( $data['renamed'] );
	}

	public function test_an_unknown_product_is_404(): void {
		$this->assertError( $this->refresh( 999 ), 'affibloom_not_found', 404, 'This product no longer exists.' );
	}

	public function test_a_product_that_is_not_an_amazon_product_with_an_asin_is_422(): void {
		$other = (int) $this->library->save( Product::draft( 'Shop', AffiliateUrl::from_string( 'https://shop.example/x' ), Settings::from_array( array() ) ) )->id;
		$this->assertError( $this->refresh( $other ), 'affibloom_not_amazon', 422, 'Refresh is for Amazon products with an ASIN.' );

		$no_asin = (int) $this->library->save( Product::draft( 'Search', AffiliateUrl::from_string( 'https://www.amazon.com/s?k=kettle' ), Settings::from_array( array() ) )->with( array( 'type' => ProductType::Amazon ) ) )->id;
		$this->assertError( $this->refresh( $no_asin ), 'affibloom_not_amazon', 422, 'Refresh is for Amazon products with an ASIN.' );
		$this->assertSame( 0, $this->catalog->asked );
	}

	public function test_without_credentials_or_with_refused_ones_it_is_409_and_asks_amazon_nothing(): void {
		$this->item();
		$id                        = $this->amazon_product();
		$this->credentials->stored = new Credentials();
		$this->assertError( $this->refresh( $id ), 'affibloom_amazon_not_configured', 409, 'Needs the Amazon API' );

		$this->credentials->stored  = new Credentials( 'test-id', 'test-secret', 'tag-20', '3.1' );
		$this->credentials->refusal = new \Affibloom\Domain\Amazon\Refusal( 'HTTP 401, invalid_client', '2026-12-19 10:00:00' );
		$this->assertError( $this->refresh( $id ), 'affibloom_amazon_not_configured', 409, 'Needs the Amazon API' );
		$this->assertSame( 0, $this->catalog->asked );
	}

	public function test_an_amazon_error_is_502_with_its_kind_and_nothing_changes(): void {
		$id = $this->amazon_product();

		$this->assertError( $this->refresh( $id ), 'affibloom_amazon_failed', 502, 'Amazon fetch failed (NotFound).' );

		$this->catalog->throttled = 30;
		$this->assertError( $this->refresh( $id ), 'affibloom_amazon_failed', 502, 'Amazon fetch failed (Throttled).' );

		$this->catalog->throttled  = 0;
		$this->catalog->item_error = CatalogError::API_ERROR;
		$this->assertError( $this->refresh( $id ), 'affibloom_amazon_failed', 502, 'Amazon fetch failed (' . CatalogError::API_ERROR . ').' );
		$this->assertSame( 'https://example.com/old.jpg', $this->library->get( $id )?->image_url );
		$this->assertSame( array(), $this->rows->rows );
	}

	public function test_an_item_with_no_image_is_502_and_nothing_is_stored_or_changed(): void {
		$this->item( '' );
		$id = $this->amazon_product( 'Amazon' );

		$this->assertError( $this->refresh( $id ), 'affibloom_amazon_no_image', 502, 'Could not fetch Amazon product image.' );

		$this->assertSame( array(), $this->rows->rows, 'An item with no image link is not complete, so no row is stored' );
		$product = $this->library->get( $id );
		$this->assertSame( 'https://example.com/old.jpg', $product?->image_url );
		$this->assertSame( 'Amazon', $product?->name, 'Not renamed' );
		$this->assertSame( array(), $product?->features, 'Features untouched' );
	}

	public function test_an_item_with_an_http_image_stores_its_row_but_is_502_and_leaves_the_product(): void {
		$this->item( 'http://insecure.example/1.jpg' );
		$id = $this->amazon_product( 'Amazon' );

		$this->assertError( $this->refresh( $id ), 'affibloom_amazon_no_image', 502, 'Could not fetch Amazon product image.' );

		$this->assertSame( 'A kettle', $this->rows->find( 'B0STUBITEM', 'us' )?->name, 'The complete row is stored first' );
		$product = $this->library->get( $id );
		$this->assertSame( 'https://example.com/old.jpg', $product?->image_url );
		$this->assertSame( 'Amazon', $product?->name );
	}

	// Bulk sync.

	public function test_starting_a_bulk_sync_is_202_with_the_runs_status(): void {
		$this->pending = array( 4, 9 );

		$answer = $this->controller()->bulk_sync_start();

		$this->assertInstanceOf( WP_REST_Response::class, $answer );
		$this->assertSame( 202, $answer->status );
		$data = $answer->get_data()['data'];
		$this->assertSame( array( 'running', 'percent', 'total', 'counts', 'failures', 'completed', 'pending' ), array_keys( $data ) );
		$this->assertTrue( $data['running'] );
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( 2, $data['pending'] );
		$this->assertSame( array( 4, 9 ), $this->run?->pending );
		$this->assertGreaterThan( 0, $this->dispatched );
	}

	public function test_bulk_sync_refusals_are_409_409_and_400(): void {
		$this->pending = array( 4 );
		$this->run     = BulkSyncRun::start( array( 4 ), self::NOW - 60 );
		$this->assertError( $this->controller()->bulk_sync_start(), 'affibloom_bulk_sync_running', 409, 'Bulk Amazon sync is already running.' );

		$this->run                 = null;
		$this->credentials->stored = new Credentials();
		$this->assertError( $this->controller()->bulk_sync_start(), 'affibloom_bulk_sync_not_configured', 409, 'Needs the Amazon API' );

		$this->credentials->stored = new Credentials( 'test-id', 'test-secret', 'tag-20', '3.1' );
		$this->pending             = array();
		$this->assertError( $this->controller()->bulk_sync_start(), 'affibloom_bulk_sync_nothing', 400, 'No Amazon links need syncing.' );
		$this->assertNull( $this->run, 'Nothing was started' );
	}
}
