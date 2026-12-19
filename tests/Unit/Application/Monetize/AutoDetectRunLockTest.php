<?php
namespace Affibloom\Tests\Unit\Application\Monetize;

use Affibloom\Application\Monetize\AffiliateDetector;
use Affibloom\Application\Monetize\AutoDetectRun;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Monetize\NetworkRegistry;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryDetectedLinks;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\Fakes\RenewableRecordingLock;
use PHPUnit\Framework\TestCase;

/**
 * Item 8: a run renews its lock between links and stops when the lock is no longer its own.
 */
final class AutoDetectRunLockTest extends TestCase {

	private InMemoryDetectedLinks $detected;

	private AutoDetectRun $run;

	private RenewableRecordingLock $lock;

	protected function setUp(): void {
		$this->detected = new InMemoryDetectedLinks();
		$settings       = new InMemorySettingsRepository();
		$resolver       = new LinkResolver( new FakePageFetcher() );
		$links          = new LinkNormaliser( $resolver, $settings );
		$service        = new ProductService( new InMemoryProductRepository(), $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$detector       = new AffiliateDetector( NetworkRegistry::from_array( require dirname( __DIR__, 4 ) . '/resources/networks.php' ), $this->detected, $service );
		$this->lock     = new RenewableRecordingLock();
		$this->run      = new AutoDetectRun( $detector, $this->lock, $settings );
		foreach ( array( 'jR4ZQP', 'QYX4zz', 'abc123', 'def456' ) as $i => $code ) {
			$this->detected->rows[ $i + 1 ] = array(
				'url'     => 'https://mizunousa.sjv.io/' . $code,
				'network' => 'x',
				'product' => 0,
			);
		}
	}

	public function test_the_lock_is_renewed_before_each_link(): void {
		$answer = $this->run->run();

		$this->assertSame( 4, $answer['created'] );
		$this->assertSame( 4, $this->lock->renewals );
		$this->assertSame( 1, $this->lock->released );
	}

	public function test_the_run_stops_when_the_lock_is_no_longer_its_own_and_leaves_the_rest(): void {
		$this->lock->lost_after = 2;

		$answer = $this->run->run();

		$this->assertSame( 2, $answer['created'] );
		$this->assertSame( 0, $this->detected->rows[3]['product'] );
		$this->assertSame( 0, $this->detected->rows[4]['product'] );
		$this->assertSame( 1, $this->lock->released, 'release is still asked; the lock itself only removes its own.' );
	}
}
