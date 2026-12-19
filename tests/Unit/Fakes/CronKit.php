<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Application\Jobs\CpuGuard;
use Affibloom\Application\Jobs\JobSlots;
use Affibloom\Application\LinkHealth\AmazonProductCheck;
use Affibloom\Application\LinkHealth\LinkCheckService;
use Affibloom\Application\LinkHealth\LinkStatusChecker;
use Affibloom\Application\Monetize\AmazonImport;
use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\LinkHealth\CheckPass;
use Affibloom\Domain\LinkHealth\CheckPassRepository;
use Affibloom\Domain\LinkHealth\CheckResult;
use Affibloom\Infrastructure\WordPress\AmazonImportSchedule;
use Affibloom\Interface\Cron\AmazonImportCron;
use Affibloom\Interface\Cron\LinkCheckCron;
use Affibloom\Interface\Cron\LinkIndexCron;
use DateTimeImmutable;

/**
 * The cron classes' guards (lock, Processes Execute Limit, CPU guard) over fakes, with what each did recorded (Phase A,
 * Task AG50). The cron tests build their module here, so how a cron is wired can change without its tests.
 */
final class CronKit {

	public const NOW = 1797588000;

	/** @var array<string, mixed> The options the cron wrote (`get_option` and `update_option` are stubbed to this). */
	public array $options = array();

	/** The lock of the job under test. */
	public RecordingLock $lock;

	/** The geni.us clean-up's own lock (shared by the cron body and the manual pass). */
	public RecordingLock $genius_lock;

	/** @var list<int> The products the geni.us clean-up queued a later retry below (its lock was held). */
	public array $genius_later = array();

	/** @var list<RecordingLock> The two job slots. */
	public array $slots;

	/** The server's load in percent. */
	public ?float $load = 5.0;

	public InMemorySettingsRepository $settings;

	/** @var list<int> The delays of every batch the cron queued. */
	public array $dispatched = array();

	/** @var array<int, string> The products the link check covers, by ID. */
	public array $destinations = array( 7 => 'https://shop.example/a' );

	/** How many links the link check asked about. */
	public int $checked = 0;

	/** Whether the product API is set up (the link check then asks Amazon about Amazon products). */
	public bool $amazon_configured = false;

	/** The link check's pass, as the repository holds it. */
	public CheckPass $pass;

	/** The link index over fakes. */
	public LinkIndexKit $index;

	/** Whether the Amazon import's run throws once it has a link to work on. */
	public bool $import_throws = false;

	/** The Amazon import's queue and what the import did. */
	public InMemoryLinkLocations $import_rows;

	/** @param array<string, mixed> $settings Changes to the settings. */
	public function __construct( array $settings = array() ) {
		$this->lock        = new RecordingLock();
		$this->genius_lock = new RecordingLock();
		$this->slots       = array( new RecordingLock(), new RecordingLock() );
		$this->settings    = new InMemorySettingsRepository( $settings + array( 'cpu_threshold' => 80 ) );
		$this->pass        = CheckPass::from_array( null );
		$this->index       = new LinkIndexKit();
		$this->import_rows = new InMemoryLinkLocations();
		$this->amazon      = new FakeAmazonCatalog();
	}

	/** The server is busier than the threshold. */
	public function busy(): void {
		$this->load = 95.0;
	}

	/** Both job slots are taken (with "Processes Execute Limit" on). */
	public function slots_full(): void {
		$this->settings->stored = $this->settings->stored->with( array( 'process_limit' => true ) );
		foreach ( $this->slots as $slot ) {
			$slot->held_by_other = true;
		}
	}

	private function job(): BackgroundJob {
		return new class( $this ) implements BackgroundJob {
			public function __construct( private CronKit $kit ) {}

			public function dispatch( int $delay = 0 ): void {
				$this->kit->dispatched[] = $delay;
			}
		};
	}

	private function cpu(): CpuGuard {
		return new CpuGuard( fn(): ?float => $this->load, $this->settings );
	}

	private function job_slots(): JobSlots {
		return new JobSlots( $this->slots, $this->settings );
	}

	public function link_check_service(): LinkCheckService {
		$kit    = $this;
		$status = new class( $kit ) implements LinkStatusChecker {
			public function __construct( private CronKit $kit ) {}

			public function status( string $url ): CheckResult {
				++$this->kit->checked;

				return CheckResult::ok();
			}
		};
		$passes = new class( $kit ) implements CheckPassRepository {
			public function __construct( private CronKit $kit ) {}

			public function get(): CheckPass {
				return $this->kit->pass;
			}

			public function save( CheckPass $pass ): void {
				$this->kit->pass = $pass;
			}
		};
		$amazon = new class( $kit ) implements AmazonProductCheck {
			public function __construct( private CronKit $kit ) {}

			public function is_configured(): bool {
				return $this->kit->amazon_configured;
			}

			public function status( string $asin, string $country ): CheckResult {
				return CheckResult::not_executed();
			}
		};

		return new LinkCheckService( new InMemoryLinkIssues( $this->destinations ), $passes, $status, $amazon, $this->job(), $this->settings, static fn(): DateTimeImmutable => new DateTimeImmutable( '@' . self::NOW ), static function ( int $id, string $url, string $type ): void {} );
	}

	public function link_check_cron(): LinkCheckCron {
		return new LinkCheckCron( $this->link_check_service(), $this->job(), $this->run_now() );
	}

	public function link_index_cron(): LinkIndexCron {
		return new LinkIndexCron( $this->index->rebuild(), $this->index_state(), $this->job(), $this->settings, $this->run_now() );
	}

	private function index_state(): \Affibloom\Domain\LinkIndex\RebuildStateRepository {
		return new class( $this->index ) implements \Affibloom\Domain\LinkIndex\RebuildStateRepository {
			public function __construct( private LinkIndexKit $kit ) {}

			public function get(): \Affibloom\Domain\LinkIndex\RebuildState {
				return $this->kit->state;
			}

			public function save( \Affibloom\Domain\LinkIndex\RebuildState $state ): void {
				$this->kit->state = $state;
			}
		};
	}

	public function amazon_import_cron(): AmazonImportCron {
		return new AmazonImportCron( new AmazonImportSchedule(), $this->run_now(), $this->settings );
	}

	public function genius_cleanup_cron( \Affibloom\Domain\Product\ProductRepository $products, \Affibloom\Application\Products\GeniusCleanupSchedule $schedule ): \Affibloom\Interface\Cron\GeniusCleanupCron {
		$this->genius_products = $products;

		return new \Affibloom\Interface\Cron\GeniusCleanupCron( $this->run_now( null, null, $schedule ) );
	}

	public function click_retention_cron( \Affibloom\Domain\Clicks\ClickStore $store ): \Affibloom\Interface\Cron\ClickRetentionCron {
		$this->clock = time();

		return new \Affibloom\Interface\Cron\ClickRetentionCron( $this->run_now( null, $store ) );
	}

	public function log_hooks( \Affibloom\Application\Logs\LogFiles $files ): \Affibloom\Interface\Hooks\LogHooks {
		$this->clock = time();

		return new \Affibloom\Interface\Hooks\LogHooks( \Mockery::mock( \Affibloom\Application\Logs\Logger::class ), $this->run_now( $files ) );
	}
	// What RunNow needs besides the pieces above.

	/** @var array<string, list<list<mixed>>> What WP-Cron has queued, by hook. */
	public array $queued = array();

	/** The time RunNow sees. */
	public int $clock = self::NOW;

	/** @var list<string> What the geni.us schedule was told. */
	public array $genius_told = array();

	/** @var list<string> The click days `delete_before` was told. */
	public array $clicks_deleted = array();

	/** The click rows older than the cut-off. */
	public int $old_clicks = 4;

	/** @var list<string> The log files older than 14 days. */
	public array $old_logs = array( '2026_11_01_amazon-ab12.log', '2026_11_02_amazon-ab12.log' );

	/** How many times the logs were pruned. */
	public int $pruned = 0;

	/** @var list<array{asin: string, country: string, link: string}> The rows the price refresh finds due. */
	public array $price_due = array();

	public ?\Affibloom\Domain\Amazon\RefreshRun $price_run = null;

	public FakeAmazonCatalog $amazon;

	/** The geni.us products, newest first. */
	public \Mockery\MockInterface $genius_products;

	public function price_refresh( bool $configured = true ): \Affibloom\Application\Amazon\PriceRefreshService {
		$credentials  = $configured ? new \Affibloom\Domain\Amazon\Credentials( 'id', 'secret', 'tag-20', '3.1' ) : new \Affibloom\Domain\Amazon\Credentials();
		$data         = new \Affibloom\Application\Amazon\AmazonDataService( new InMemoryCredentials( $credentials ), $this->amazon, new InMemoryAmazonProducts(), new InMemoryProductRepository() );
		$kit          = $this;
		$due          = new class( $kit ) implements \Affibloom\Domain\Amazon\DueAmazonData {
			public function __construct( private CronKit $kit ) {}

			public function count( string $before, bool $used_only = false ): int {
				return count( $this->kit->price_due );
			}

			public function due( string $before, int $limit, bool $used_only = false ): array {
				return array_slice( $this->kit->price_due, 0, $limit );
			}
		};
		$runs         = new class( $kit ) implements \Affibloom\Domain\Amazon\RefreshRunRepository {
			public function __construct( private CronKit $kit ) {}

			public function get(): ?\Affibloom\Domain\Amazon\RefreshRun {
				return $this->kit->price_run;
			}

			public function save( ?\Affibloom\Domain\Amazon\RefreshRun $run ): void {
				$this->kit->price_run = $run;
			}
		};

		return new \Affibloom\Application\Amazon\PriceRefreshService(
			$due,
			$runs,
			$this->job(),
			$data,
			$this->settings,
			new \Affibloom\Application\Amazon\GuardedCatalog( $this->amazon, new InMemoryRequestLedger(), static fn(): float => (float) self::NOW, static function ( float $seconds ): void {} ),
			static fn(): float => (float) self::NOW,
			static function ( int $seconds ): void {}
		);
	}

	public function run_now( ?\Affibloom\Application\Logs\LogFiles $logs = null, ?\Affibloom\Domain\Clicks\ClickStore $clicks = null, ?\Affibloom\Application\Products\GeniusCleanupSchedule $genius_schedule = null ): \Affibloom\Application\Jobs\RunNow {
		$kit      = $this;
		$schedule = $genius_schedule ?? new class( $kit ) implements \Affibloom\Application\Products\GeniusCleanupSchedule {
			public function __construct( private CronKit $kit ) {}

			public function next( int $before ): void {
				$this->kit->genius_told[] = 'next ' . $before;
			}

			public function cancel(): void {
				$this->kit->genius_told[] = 'cancel';
			}
		};
		$events   = new class( $kit ) implements \Affibloom\Application\Jobs\QueuedEvents {
			public function __construct( private CronKit $kit ) {}

			public function queued( string $hook ): array {
				if ( isset( $this->kit->queued[ $hook ] ) ) {
					return $this->kit->queued[ $hook ];
				}

				return false !== wp_next_scheduled( $hook ) ? array( array() ) : array();
			}
		};
		$store    = $clicks ?? new class( $kit ) implements \Affibloom\Domain\Clicks\ClickStore, \Affibloom\Domain\Clicks\ClickCount {
			public function __construct( private CronKit $kit ) {}

			public function add( string $day, int $product_id, int $post_id, int $location, \Affibloom\Domain\Clicks\Button $button ): void {}

			public function totals_since( string $day, array $product_ids ): array {
				return array();
			}

			public function total_since( string $day ): int {
				return 0;
			}

			public function by_location( string $day, array $location_ids ): array {
				return array();
			}

			public function delete_before( string $day ): void {
				$this->kit->clicks_deleted[] = $day;
			}

			public function count_before( string $day ): int {
				return $this->kit->old_clicks;
			}
		};
		$files    = $logs ?? new class( $kit ) implements \Affibloom\Application\Logs\LogFiles {
			public function __construct( private CronKit $kit ) {}

			public function newest( \Affibloom\Domain\Logs\LogType $type ): string {
				return '';
			}

			public function newest_file( \Affibloom\Domain\Logs\LogType $type ): string {
				return '';
			}

			public function expired( int $now ): array {
				return $this->kit->old_logs;
			}

			public function prune( int $now ): int {
				++$this->kit->pruned;

				return count( $this->kit->old_logs );
			}
		};
		$this->genius_products ??= \Mockery::mock( \Affibloom\Domain\Product\ProductRepository::class );
		$products = ( new \ReflectionClass( ProductService::class ) )->newInstanceWithoutConstructor();
		$import   = $this->import_service();

		return new \Affibloom\Application\Jobs\RunNow(
			$this->settings,
			$this->cpu(),
			$this->job_slots(),
			$events,
			$import,
			$this->lock,
			$this->import_state(),
			$this->price_refresh(),
			$this->link_check_service(),
			$this->lock,
			$this->pass_repository(),
			$this->index->rebuild(),
			$this->index_state(),
			$this->lock,
			$this->job(),
			new \Affibloom\Application\Products\GeniusCleanupService( $this->genius_products, $products, $schedule ),
			$schedule,
			$this->genius_lock,
			function ( int $before ): void {
				$this->genius_later[] = $before;
			},
			new \Affibloom\Application\Clicks\ClickRetention( $store ),
			$store instanceof \Affibloom\Domain\Clicks\ClickCount ? $store : new class() implements \Affibloom\Domain\Clicks\ClickCount {
				public function count_before( string $day ): int {
					return 0;
				}
			},
			$files,
			'affibloom_link_index_batch',
			'affibloom_genius_cleanup',
			static fn(): string => '2026-12-19',
			fn(): int => $this->clock
		);
	}


	private function import_service(): AmazonImport {
		$products = new InMemoryProductRepository();
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $this->settings );
		$service  = new ProductService( $products, $resolver, $this->settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );

		return new AmazonImport( $this->import_rows, $service, $products );
	}

	private function import_state(): \Affibloom\Application\Monetize\AmazonImportState {
		return new class( $this ) implements \Affibloom\Application\Monetize\AmazonImportState {
			public function __construct( private CronKit $kit ) {}

			public function get(): array {
				return (array) ( $this->kit->options[ AmazonImportCron::STATE ] ?? array() );
			}

			public function save( array $state ): void {
				$this->kit->options[ AmazonImportCron::STATE ] = $state;
			}

			public function still_on(): bool {
				if ( $this->kit->import_throws ) {
					throw new \LogicException( 'storage' );
				}

				return $this->kit->settings->get()->bool( 'auto_monetize_amazon' );
			}
		};
	}

	private function pass_repository(): CheckPassRepository {
		return new class( $this ) implements CheckPassRepository {
			public function __construct( private CronKit $kit ) {}

			public function get(): CheckPass {
				return $this->kit->pass;
			}

			public function save( CheckPass $pass ): void {
				$this->kit->pass = $pass;
			}
		};
	}
}
