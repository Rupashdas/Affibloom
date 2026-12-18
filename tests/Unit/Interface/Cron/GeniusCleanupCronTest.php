<?php
namespace Affibloom\Tests\Unit\Interface\Cron;

use Affibloom\Application\Products\GeniusCleanupSchedule;
use Affibloom\Tests\Unit\Fakes\CronKit;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Interface\Cron\GeniusCleanupCron;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Phase A, Task AG50 (characterization, written before RunNow called the service): the geni.us clean-up's event runs the
 * job below the product ID it carries, with no lock, no job slot and no CPU guard; a full run of ten queues the next run
 * itself, a short one ends the chain.
 */
final class GeniusCleanupCronTest extends TestCase {

	/** @var list<string> What the schedule was told. */
	private array $schedule = array();

	private function cron( ProductRepository $products ): GeniusCleanupCron {
		$test     = $this;
		$schedule = new class( $test ) implements GeniusCleanupSchedule {
			public function __construct( private GeniusCleanupCronTest $test ) {}

			public function next( int $before ): void {
				$this->test->told( 'next ' . $before );
			}

			public function cancel(): void {
				$this->test->told( 'cancel' );
			}
		};

		return ( new CronKit() )->genius_cleanup_cron( $products, $schedule );
	}

	/** @param string $what What the schedule was told. */
	public function told( string $what ): void {
		$this->schedule[] = $what;
	}

	public function test_the_event_runs_the_job_below_the_product_it_carries(): void {
		$products = Mockery::mock( ProductRepository::class );
		$products->shouldReceive( 'genius_ids' )->once()->with( 120, 10 )->andReturn( array( 90, 80 ) );
		$products->shouldReceive( 'get' )->andReturn( null );

		$this->cron( $products )->run( 120 );

		self::assertSame( array(), $this->schedule, 'A short run ends the chain' );
	}

	public function test_a_run_of_ten_queues_the_next_run_below_the_lowest_product_it_did(): void {
		$products = Mockery::mock( ProductRepository::class );
		$products->shouldReceive( 'genius_ids' )->once()->with( 0, 10 )->andReturn( array( 50, 49, 48, 47, 46, 45, 44, 43, 42, 41 ) );
		$products->shouldReceive( 'get' )->times( 10 )->andReturn( null );

		$this->cron( $products )->run();

		self::assertSame( array( 'next 41' ), $this->schedule );
	}

	public function test_an_argument_that_is_not_a_positive_number_starts_from_the_newest(): void {
		foreach ( array( 'abc', -5, null, '' ) as $argument ) {
			$products = Mockery::mock( ProductRepository::class );
			$products->shouldReceive( 'genius_ids' )->once()->with( 0, 10 )->andReturn( array() );

			$this->cron( $products )->run( $argument );
		}

		self::assertSame( array(), $this->schedule );
	}

	public function test_it_hooks_the_event_and_asks_for_no_lock_slot_or_guard(): void {
		$cron     = $this->cron( Mockery::mock( ProductRepository::class ) );
		$hooked   = array();
		Functions\when( 'add_action' )->alias(
			static function ( string $hook, $callback ) use ( &$hooked ): bool {
				$hooked[ $hook ] = $callback;

				return true;
			}
		);

		$cron->register();

		self::assertSame( array( 'affibloom_genius_cleanup' ), array_keys( $hooked ) );
		self::assertSame( array( $cron, 'run' ), $hooked['affibloom_genius_cleanup'] );
		self::assertSame( array( 'affibloom_genius_cleanup' ), GeniusCleanupCron::HOOKS );
	}
}
