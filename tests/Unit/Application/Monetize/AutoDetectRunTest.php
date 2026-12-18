<?php
namespace Affibloom\Tests\Unit\Application\Monetize;

use Affibloom\Application\Monetize\AffiliateDetector;
use Affibloom\Application\Monetize\AutoDetectRun;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Upgrade\UpgradeLock;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Domain\Monetize\NetworkRegistry;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryDetectedLinks;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG41: the Auto-Detect run the cron and `create-products-from-detected-links` share. The cron's own cases
 * (the events, the failure that still releases the lock) are in AutoDetectCronTest; these pin what the run answers.
 */
final class AutoDetectRunTest extends TestCase {

	private InMemoryProductRepository $products;

	private InMemoryDetectedLinks $detected;

	private InMemorySettingsRepository $settings;

	private AffiliateDetector $detector;

	/** @var list<string> What the lock was asked, in order. */
	private array $lock_calls = array();

	private bool $free = true;

	protected function setUp(): void {
		$this->products = new InMemoryProductRepository();
		$this->detected = new InMemoryDetectedLinks();
		$this->settings = new InMemorySettingsRepository();
		$resolver       = new LinkResolver( new FakePageFetcher() );
		$links          = new LinkNormaliser( $resolver, $this->settings );
		$service        = new ProductService( $this->products, $resolver, $this->settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$this->detector = new AffiliateDetector( NetworkRegistry::from_array( require dirname( __DIR__, 4 ) . '/resources/networks.php' ), $this->detected, $service );
	}

	private function run_it(): AutoDetectRun {
		$test = $this;
		$lock = new class( $test ) implements UpgradeLock {
			public function __construct( private AutoDetectRunTest $test ) {}
			public function acquire(): bool {
				return $this->test->lock( 'acquire' );
			}
			public function release(): void {
				$this->test->lock( 'release' );
			}
			public function is_held(): bool {
				return false;
			}
		};

		return new AutoDetectRun( $this->detector, $lock, $this->settings );
	}

	public function lock( string $call ): bool {
		$this->lock_calls[] = $call;

		return 'acquire' !== $call || $this->free;
	}

	private function detect( string ...$urls ): void {
		foreach ( $urls as $url ) {
			$this->detector->detect( array( new LinkLocation( 7, 'https://site.example/p/', 'content', 1, 0, 'external', 'Text', $url, md5( $url ) ) ) );
		}
	}

	public function test_a_run_answers_how_many_products_it_made(): void {
		$this->detect( 'https://mizunousa.sjv.io/jR4ZQP', 'https://mizunousa.sjv.io/QYX4zz' );

		$answer = $this->run_it()->run();

		$this->assertSame(
			array(
				'created' => 2,
				'locked'  => false,
				'off'     => false,
			),
			$answer
		);
		$this->assertSame( array( 'acquire', 'release' ), $this->lock_calls );
		$this->assertCount( 2, $this->products->saved );
	}

	public function test_a_run_with_nothing_to_do_makes_none_and_still_takes_and_gives_back_the_lock(): void {
		$this->assertSame(
			array(
				'created' => 0,
				'locked'  => false,
				'off'     => false,
			),
			$this->run_it()->run()
		);
		$this->assertSame( array( 'acquire', 'release' ), $this->lock_calls );
	}

	public function test_while_the_setting_is_off_nothing_is_made_and_the_lock_is_not_asked_for(): void {
		$this->detect( 'https://mizunousa.sjv.io/jR4ZQP' );
		$this->settings->save( $this->settings->get()->with( array( 'auto_detect_links' => false ) ) );

		$answer = $this->run_it()->run();

		$this->assertSame(
			array(
				'created' => 0,
				'locked'  => false,
				'off'     => true,
			),
			$answer
		);
		$this->assertSame( array(), $this->lock_calls );
		$this->assertSame( array(), $this->products->saved );
	}

	public function test_while_another_run_holds_the_lock_nothing_is_made_and_the_lock_is_not_released(): void {
		$this->detect( 'https://mizunousa.sjv.io/jR4ZQP' );
		$this->free = false;

		$answer = $this->run_it()->run();

		$this->assertSame(
			array(
				'created' => 0,
				'locked'  => true,
				'off'     => false,
			),
			$answer
		);
		$this->assertSame( array( 'acquire' ), $this->lock_calls );
		$this->assertSame( array(), $this->products->saved );
	}

	public function test_the_off_setting_is_told_before_the_lock(): void {
		// Both are true at once: the setting is what the agent should hear about, not a lock it could never take.
		$this->settings->save( $this->settings->get()->with( array( 'auto_detect_links' => false ) ) );
		$this->free = false;

		$this->assertTrue( $this->run_it()->run()['off'] );
		$this->assertFalse( $this->run_it()->run()['locked'] );
	}

	public function test_a_batch_is_a_hundred_links(): void {
		$this->assertSame( 100, AutoDetectRun::BATCH );
	}
}
