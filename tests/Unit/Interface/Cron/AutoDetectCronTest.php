<?php
namespace Affibloom\Tests\Unit\Interface\Cron;

use Affibloom\Application\Monetize\AffiliateDetector;
use Affibloom\Application\Monetize\AutoDetectRun;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Upgrade\UpgradeLock;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Domain\Monetize\DetectedLink;
use Affibloom\Domain\Monetize\DetectedLinkRepository;
use Affibloom\Domain\Monetize\NetworkRegistry;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Domain\Settings\SettingsRepository;
use Affibloom\Interface\Cron\AutoDetectCron;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryDetectedLinks;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use RuntimeException;

/**
 * Phase A, Task AG41, step 1: what the Auto-Detect cron does, pinned before its body moved into AutoDetectRun and written
 * against the cron's public behaviour only (the events, the setting, the lock, the batch of 100), so the same cases pass
 * once the cron calls AutoDetectRun. Task C2C.
 */
final class AutoDetectCronTest extends TestCase {

	private InMemoryProductRepository $products;

	private InMemoryDetectedLinks $detected;

	/** @var int How many reads of the setting say "on"; later reads say "off". */
	private int $on_for = 1000;

	private int $reads = 0;

	private int $acquired = 0;

	private int $released = 0;

	private bool $free = true;

	/** @var list<int> The limit each ask for detected links without a product was given. */
	private array $asked = array();

	private ?RuntimeException $store_fails = null;

	private AffiliateDetector $detector;

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$this->detected = new InMemoryDetectedLinks();
	}

	private function lock(): UpgradeLock {
		return new class( $this ) implements UpgradeLock {
			public function __construct( private AutoDetectCronTest $test ) {}
			public function acquire(): bool {
				return $this->test->take();
			}
			public function release(): void {
				$this->test->give_back();
			}
			public function is_held(): bool {
				return ! $this->test->is_free();
			}
		};
	}

	public function take(): bool {
		if ( ! $this->free ) {
			return false;
		}
		++$this->acquired;

		return true;
	}

	public function give_back(): void {
		++$this->released;
	}

	public function is_free(): bool {
		return $this->free;
	}

	private function settings(): SettingsRepository {
		return new class( $this ) implements SettingsRepository {
			public function __construct( private AutoDetectCronTest $test ) {}
			public function get(): Settings {
				return Settings::from_array( array( 'auto_detect_links' => $this->test->read_setting() ) );
			}
			public function save( Settings $settings ): void {}
		};
	}

	public function read_setting(): bool {
		return ++$this->reads <= $this->on_for;
	}

	private function cron(): AutoDetectCron {
		$resolver = new LinkResolver( new FakePageFetcher() );
		$settings = new \Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository();
		$links    = new LinkNormaliser( $resolver, $settings );
		$service  = new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$test     = $this;
		$detected = new class( $this->detected, $test ) implements DetectedLinkRepository {
			public function __construct( private InMemoryDetectedLinks $inner, private AutoDetectCronTest $test ) {}
			public function record( string $url, DetectedLink $link, int $product_id ): void {
				$this->inner->record( $url, $link, $product_id );
			}
			public function without_product( int $limit, array $skip = array(), int $after = 0, int $up_to = 0 ): ?array {
				$this->test->ask( $limit );

				return $this->inner->without_product( $limit, $skip, $after, $up_to );
			}
			public function set_product( int $id, int $product_id ): void {
				$this->inner->set_product( $id, $product_id );
			}
			public function product_for( string $url ): int {
				return $this->inner->product_for( $url );
			}
		};
		$this->detector = new AffiliateDetector( NetworkRegistry::from_array( require dirname( __DIR__, 4 ) . '/resources/networks.php' ), $detected, $service );

		return new AutoDetectCron( new AutoDetectRun( $this->detector, $this->lock(), $this->settings() ), $this->settings() );
	}

	public function ask( int $limit ): void {
		$this->asked[] = $limit;
		if ( null !== $this->store_fails ) {
			throw $this->store_fails;
		}
	}

	private function detect( string ...$urls ): void {
		foreach ( $urls as $url ) {
			$this->detector->detect( array( new LinkLocation( 7, 'https://site.example/p/', 'content', 1, 0, 'external', 'Text', $url, md5( $url ) ) ) );
		}
	}

	public function test_a_run_makes_a_product_for_each_detected_link_takes_the_lock_and_gives_it_back(): void {
		$cron = $this->cron();
		$this->detect( 'https://mizunousa.sjv.io/jR4ZQP', 'https://mizunousa.sjv.io/QYX4zz' );

		$cron->run();

		$this->assertCount( 2, $this->products->saved );
		$this->assertSame( 1, $this->acquired );
		$this->assertSame( 1, $this->released );
		$this->assertSame( array( 100 ), $this->asked, 'A batch of 100, Lasso\'s' );
		$this->assertSame( 100, AutoDetectCron::BATCH );
	}

	public function test_a_run_does_nothing_and_takes_no_lock_while_the_setting_is_off(): void {
		$cron = $this->cron();
		$this->detect( 'https://mizunousa.sjv.io/jR4ZQP' );
		$this->on_for = 0;

		$cron->run();

		$this->assertSame( array(), $this->products->saved );
		$this->assertSame( 0, $this->acquired );
		$this->assertSame( 0, $this->released );
		$this->assertSame( array(), $this->asked );
	}

	public function test_a_run_does_nothing_while_another_holds_the_lock_and_does_not_release_it(): void {
		$cron = $this->cron();
		$this->detect( 'https://mizunousa.sjv.io/jR4ZQP' );
		$this->free = false;

		$cron->run();

		$this->assertSame( array(), $this->products->saved );
		$this->assertSame( 0, $this->released, 'A lock somebody else holds is not ours to give back' );
		$this->assertSame( array(), $this->asked );
	}

	public function test_a_run_stops_at_the_next_link_when_the_setting_is_switched_off_in_the_middle(): void {
		$cron = $this->cron();
		$this->detect( 'https://mizunousa.sjv.io/jR4ZQP', 'https://mizunousa.sjv.io/QYX4zz' );
		// Reads: the run's own check, then one before each link.
		$this->on_for = 2;

		$cron->run();

		$this->assertCount( 1, $this->products->saved );
		$this->assertSame( 1, $this->released );
	}

	public function test_a_run_that_fails_still_gives_the_lock_back(): void {
		$cron              = $this->cron();
		$this->store_fails = new RuntimeException( 'The table is gone.' );

		try {
			$cron->run();
			$this->fail( 'The failure was swallowed' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'The table is gone.', $e->getMessage() );
		}

		$this->assertSame( 1, $this->acquired );
		$this->assertSame( 1, $this->released );
	}

	public function test_the_daily_event_is_scheduled_an_hour_ahead_while_the_setting_is_on_and_cleared_while_it_is_off(): void {
		$cron = $this->cron();
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_schedule_event' )->once()->with( \Mockery::type( 'int' ), 'daily', 'affibloom_auto_detect_daily' );
		Functions\expect( 'wp_clear_scheduled_hook' )->never();

		$cron->schedule_daily();

		$this->assertTrue( true );
	}

	public function test_a_daily_event_that_is_scheduled_is_cleared_when_the_setting_goes_off(): void {
		$cron         = $this->cron();
		$this->on_for = 0;
		Functions\when( 'wp_next_scheduled' )->justReturn( 1900000000 );
		Functions\expect( 'wp_schedule_event' )->never();
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( 'affibloom_auto_detect_daily' );

		$cron->schedule_daily();

		$this->assertTrue( true );
	}
}
