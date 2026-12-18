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
 * Phase A, Task AG25: what GET /amazon/bulk-sync answers, pinned before its failure messages moved into AmazonStatus.
 */
final class AmazonControllerTest extends TestCase {

	private const NOW = 1_700_000_000;

	/** @var list<int> The products the banner would offer. */
	private array $pending = array();

	private ?BulkSyncRun $run = null;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
	}

	private function controller(): AmazonController {
		$test     = $this;
		$settings = new InMemorySettingsRepository( array( 'tracking_id' => 'vbvault-20' ) );
		$credit   = new InMemoryCredentials();
		$catalog  = new FakeAmazonCatalog();
		$library  = new InMemoryProductRepository();
		$data     = new AmazonDataService( $credit, $catalog, new InMemoryAmazonProducts(), $library );
		$pending  = new class( $test ) implements PendingAmazonSync {
			public function __construct( private AmazonControllerTest $test ) {}
			public function ids( int $limit = 0 ): array {
				return $this->test->pending_ids();
			}
		};
		$runs     = new class( $test ) implements BulkSyncRunRepository {
			public function __construct( private AmazonControllerTest $test ) {}
			public function get(): ?BulkSyncRun {
				return $this->test->stored_run();
			}
			public function save( BulkSyncRun $run ): void {}
		};
		$none     = new class() implements BannerDismissals {
			public function get( int $user ): string {
				return '';
			}
			public function set( int $user, string $fingerprint ): void {}
		};
		$job      = new class() implements BackgroundJob {
			public function dispatch( int $delay = 0 ): void {}
		};
		$sync     = new BulkSyncService( $pending, $runs, $none, $job, $data, $library, new LinkNormaliser( new LinkResolver( new FakePageFetcher( array() ) ), $settings ), $settings, static fn(): float => (float) self::NOW, static function ( int $seconds ): void {} );

		return new AmazonController( new CredentialsService( $credit, $catalog, $settings ), $data, $sync, new AmazonSearchService( $data, $catalog, $settings, Mockery::mock( SearchResults::class ) ) );
	}

	/** @return list<int> */
	public function pending_ids(): array {
		return $this->pending;
	}

	public function stored_run(): ?BulkSyncRun {
		return $this->run;
	}

	public function test_bulk_sync_status_answer_and_reasons(): void {
		$this->pending = array( 4, 9 );
		$this->run     = BulkSyncRun::from_array(
			array(
				'pending'      => array( 7 ),
				'total'        => 8,
				'counts'       => array(
					'succeeded' => 1,
					'skipped'   => 1,
					'failed'    => 6,
				),
				'failures'     => array(
					array(
						'id'     => 1,
						'reason' => 'invalid',
					),
					array(
						'id'     => 2,
						'reason' => 'unresolved',
					),
					array(
						'id'     => 3,
						'reason' => 'not_found',
					),
					array(
						'id'     => 4,
						'reason' => 'incomplete',
					),
					array(
						'id'     => 5,
						'reason' => 'unverified',
					),
					array(
						'id'     => 6,
						'reason' => 'anything else',
					),
				),
				'started_at'   => self::NOW - 60,
				'completed_at' => '',
			)
		);

		$data = $this->controller()->bulk_sync_status()->get_data()['data'];

		$this->assertSame( array( 'running', 'percent', 'total', 'counts', 'failures', 'completed', 'pending' ), array_keys( $data ) );
		$this->assertTrue( $data['running'] );
		$this->assertSame( 88, $data['percent'] );
		$this->assertSame( 8, $data['total'] );
		$this->assertSame(
			array(
				'succeeded' => 1,
				'skipped'   => 1,
				'failed'    => 6,
			),
			$data['counts']
		);
		$this->assertFalse( $data['completed'] );
		$this->assertSame( 2, $data['pending'] );
		$this->assertSame(
			array(
				array(
					'id'      => 1,
					'message' => 'Invalid product ID.',
				),
				array(
					'id'      => 2,
					'message' => 'Could not resolve Amazon ASIN.',
				),
				array(
					'id'      => 3,
					'message' => 'Amazon product not found.',
				),
				array(
					'id'      => 4,
					'message' => 'Amazon sync returned incomplete product data.',
				),
				array(
					'id'      => 5,
					'message' => 'Amazon sync failed to verify persisted product data.',
				),
				array(
					'id'      => 6,
					'message' => 'Amazon sync failed.',
				),
			),
			$data['failures']
		);
	}

	public function test_with_no_run_the_status_is_idle_and_complete_looking(): void {
		$this->pending = array( 3 );

		$data = $this->controller()->bulk_sync_status()->get_data()['data'];

		$this->assertSame( false, $data['running'] );
		$this->assertSame( 100, $data['percent'] );
		$this->assertSame( 0, $data['total'] );
		$this->assertSame( array(), $data['failures'] );
		$this->assertFalse( $data['completed'] );
		$this->assertSame( 1, $data['pending'] );
	}
}
