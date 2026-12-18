<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\AmazonSearchService;
use Affibloom\Application\Amazon\BannerDismissals;
use Affibloom\Application\Amazon\BulkSyncService;
use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Amazon\SearchResults;
use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Domain\Amazon\BulkSyncRun;
use Affibloom\Domain\Amazon\BulkSyncRunRepository;
use Affibloom\Domain\Amazon\PendingAmazonSync;
use Affibloom\Interface\Admin\Capabilities;
use Affibloom\Interface\Admin\SiteStripeNotice;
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

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG52: the two dismiss routes of the Amazon controller, pinned before `dismiss-notice` reuses their
 * services: POST /amazon/bulk-sync/dismiss (this person, until the pending set changes) and POST
 * /notices/sitestripe/dismiss (the whole site), with who may call each.
 */
final class AmazonControllerDismissTest extends TestCase {

	/** @var array<int, string> What each person dismissed. */
	public array $dismissed = array();

	/** @var list<string> The capabilities the acting user holds. */
	private array $granted = array();

	/** @var array<string, mixed> */
	private array $options = array();

	/** @var array<string, array<string, mixed>> The routes registered, by route. */
	private array $routes = array();

	protected function setUp(): void {
		parent::setUp();
		$this->dismissed = array();
		$this->options   = array();
		$this->routes    = array();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_option' )->alias( fn( string $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'register_rest_route' )->alias(
			function ( string $namespace, string $route, array $args ): void {
				unset( $namespace );
				$this->routes[ $route ] = $args;
			}
		);
	}

	private function controller(): AmazonController {
		$test     = $this;
		$settings = new InMemorySettingsRepository( array( 'tracking_id' => 'vbvault-20' ) );
		$credit   = new InMemoryCredentials();
		$catalog  = new FakeAmazonCatalog();
		$library  = new InMemoryProductRepository();
		$data     = new AmazonDataService( $credit, $catalog, new InMemoryAmazonProducts(), $library );
		$pending  = new class() implements PendingAmazonSync {
			public function ids( int $limit = 0 ): array {
				return array( 4, 9 );
			}
		};
		$runs     = new class() implements BulkSyncRunRepository {
			public function get(): ?BulkSyncRun {
				return null;
			}
			public function save( BulkSyncRun $run ): void {}
		};
		$people   = new class( $test ) implements BannerDismissals {
			public function __construct( private AmazonControllerDismissTest $test ) {}
			public function get( int $user ): string {
				return $this->test->dismissed[ $user ] ?? '';
			}
			public function set( int $user, string $fingerprint ): void {
				$this->test->dismissed[ $user ] = $fingerprint;
			}
		};
		$job      = new class() implements BackgroundJob {
			public function dispatch( int $delay = 0 ): void {}
		};
		$this->sync = new BulkSyncService( $pending, $runs, $people, $job, $data, $library, new LinkNormaliser( new LinkResolver( new FakePageFetcher( array() ) ), $settings ), $settings );

		return new AmazonController( new CredentialsService( $credit, $catalog, $settings ), $data, $this->sync, new AmazonSearchService( $data, $catalog, $settings, Mockery::mock( SearchResults::class ) ) );
	}

	public ?BulkSyncService $sync = null;

	public function test_the_bulk_sync_dismiss_route_hides_the_banner_for_the_calling_person_only(): void {
		$response = $this->controller()->bulk_sync_dismiss();

		self::assertSame( 204, $response->get_status() );
		self::assertTrue( $this->sync?->dismissed( 7 ) );
		self::assertFalse( $this->sync?->dismissed( 8 ), 'per person' );
		self::assertSame( array( 7 ), array_keys( $this->dismissed ) );
	}

	public function test_the_sitestripe_dismiss_route_hides_the_notice_for_the_whole_site(): void {
		$response = $this->controller()->sitestripe_dismiss();

		self::assertSame( 204, $response->get_status() );
		self::assertSame( '0', $this->options['affibloom_sitestripe_notice'] );
		self::assertTrue( SiteStripeNotice::dismissed() );
	}

	public function test_the_two_routes_are_open_to_products_and_settings_people_respectively(): void {
		$this->controller()->routes();
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->granted, true ) );

		$bulk = $this->routes['/amazon/bulk-sync/dismiss']['permission_callback'];
		$site = $this->routes[ SiteStripeNotice::DISMISS_ROUTE ]['permission_callback'];

		$this->granted = array( Capabilities::PRODUCTS );
		self::assertSame( array( true, false ), array( (bool) $bulk(), (bool) $site() ) );
		$this->granted = array( Capabilities::SETTINGS );
		self::assertSame( array( false, true ), array( (bool) $bulk(), (bool) $site() ) );
	}
}
