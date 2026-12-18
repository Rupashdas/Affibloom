<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\AmazonStatus;
use Affibloom\Application\Amazon\BannerDismissals;
use Affibloom\Application\Amazon\BulkSyncService;
use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Amazon\PriceRefreshService;
use Affibloom\Application\Monetize\AmazonImportStatusService;
use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Domain\Amazon\BulkSyncRun;
use Affibloom\Domain\Amazon\BulkSyncRunRepository;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\DueAmazonData;
use Affibloom\Domain\Amazon\PendingAmazonSync;
use Affibloom\Domain\Amazon\RefreshRun;
use Affibloom\Domain\Amazon\RefreshRunRepository;
use Affibloom\Domain\Amazon\RequestLog;
use Affibloom\Domain\LinkIndex\LinkIndexStats;
use Affibloom\Domain\LinkIndex\LinkLocationRepository;
use Mockery;

/**
 * The parts of AmazonStatus, held in memory and counting every write, wake and request (Phase A, Task AG25).
 */
final class AmazonStatusKit {

	public const NOW = 1_700_000_000;

	public InMemoryCredentials $credentials;
	public InMemoryRequestLedger $ledger;
	public InMemorySettingsRepository $settings;
	public FakeAmazonCatalog $amazon;

	/** @var list<int> */
	public array $pending = array();

	/** How many times the pending set was read. */
	public int $pending_reads   = 0;
	public ?BulkSyncRun $run    = null;
	public ?RefreshRun $refresh = null;

	/** @var array<int, string> */
	public array $dismissed = array();

	/** @var int Wakes, writes and Amazon requests since the kit was built. */
	public int $touched = 0;

	public function __construct( Credentials $stored = new Credentials(), array $settings = array() ) {
		$this->credentials = new InMemoryCredentials( $stored );
		$this->ledger      = new InMemoryRequestLedger( new RequestLog( gmdate( 'Y-m-d', self::NOW ), 100, 0.0, 0 ) );
		$this->settings    = new InMemorySettingsRepository( $settings + array( 'tracking_id' => 'vbvault-20' ) );
		$this->amazon      = new FakeAmazonCatalog();
	}

	public function status(): AmazonStatus {
		$kit     = $this;
		$library = new InMemoryProductRepository();
		$data    = new AmazonDataService( $this->credentials, $this->amazon, new InMemoryAmazonProducts(), $library );
		$clock   = static fn(): float => (float) self::NOW;
		$job     = new class( $kit ) implements BackgroundJob {
			public function __construct( private AmazonStatusKit $kit ) {}
			public function dispatch( int $delay = 0 ): void {
				++$this->kit->touched;
			}
		};
		$pending = new class( $kit ) implements PendingAmazonSync {
			public function __construct( private AmazonStatusKit $kit ) {}
			public function ids( int $limit = 0 ): array {
				++$this->kit->pending_reads;

				return $limit > 0 ? array_slice( $this->kit->pending, 0, $limit ) : $this->kit->pending;
			}
		};
		$runs    = new class( $kit ) implements BulkSyncRunRepository {
			public function __construct( private AmazonStatusKit $kit ) {}
			public function get(): ?BulkSyncRun {
				return $this->kit->run;
			}
			public function save( BulkSyncRun $run ): void {
				++$this->kit->touched;
			}
		};
		$banner  = new class( $kit ) implements BannerDismissals {
			public function __construct( private AmazonStatusKit $kit ) {}
			public function get( int $user ): string {
				return $this->kit->dismissed[ $user ] ?? '';
			}
			public function set( int $user, string $fingerprint ): void {
				++$this->kit->touched;
			}
		};
		$due     = new class() implements DueAmazonData {
			public function count( string $before, bool $used_only = false ): int {
				return 0;
			}
			public function due( string $before, int $limit, bool $used_only = false ): array {
				return array();
			}
		};
		$refresh = new class( $kit ) implements RefreshRunRepository {
			public function __construct( private AmazonStatusKit $kit ) {}
			public function get(): ?RefreshRun {
				return $this->kit->refresh;
			}
			public function save( ?RefreshRun $run ): void {
				++$this->kit->touched;
			}
		};
		$quota   = new GuardedCatalog( $this->amazon, $this->ledger, $clock, static function ( float $seconds ): void {} );
		$sync    = new BulkSyncService( $pending, $runs, $banner, $job, $data, $library, new LinkNormaliser( new LinkResolver( new FakePageFetcher( array() ) ), $this->settings ), $this->settings, $clock, static function ( int $seconds ): void {} );
		$price   = new PriceRefreshService( $due, $refresh, $job, $data, $this->settings, $quota, $clock, static function ( int $seconds ): void {} );
		$rows    = Mockery::mock( LinkLocationRepository::class );
		$rows->shouldReceive( 'amazon_queue_size' )->andReturn( 3 );
		$rows->shouldReceive( 'stats' )->andReturn( new LinkIndexStats( 2, 5 ) );
		$import = new AmazonImportStatusService(
			$rows,
			$library,
			$this->settings,
			$banner,
			static fn(): array => array(
				'running'   => true,
				'total'     => 10,
				'completed' => 4,
			)
		);

		return new AmazonStatus( new CredentialsService( $this->credentials, $this->amazon, $this->settings ), $quota, $sync, $price, $import );
	}
}
