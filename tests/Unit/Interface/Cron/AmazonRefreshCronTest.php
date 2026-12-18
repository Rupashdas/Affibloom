<?php
namespace Affibloom\Tests\Unit\Interface\Cron;

use Affibloom\Application\Amazon\PriceRefreshService;
use Affibloom\Interface\Cron\AmazonRefreshCron;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use ReflectionClass;

/**
 * Phase A, Task AG50 (characterization, written before RunNow called the service): the scheduled Amazon refresh's events.
 * The hourly event and the background passes call the service directly, behind no lock, no job slot and no CPU guard
 * (the service keeps the quota reserve and its own one-run-an-hour rule); the hourly event is scheduled only while
 * "Update Amazon pricing daily" is on, its first run an hour away.
 */
final class AmazonRefreshCronTest extends TestCase {

	private function cron( bool $on ): array {
		$class   = new ReflectionClass( PriceRefreshService::class );
		$service = $class->newInstanceWithoutConstructor();
		$class->getProperty( 'settings' )->setValue( $service, new InMemorySettingsRepository( array( 'update_pricing_daily' => $on ) ) );

		return array( new AmazonRefreshCron( $service ), $service );
	}

	public function test_the_hourly_event_ticks_and_the_pass_event_processes(): void {
		list( $cron, $service ) = $this->cron( true );
		$hooked                 = array();
		Functions\when( 'add_action' )->alias(
			static function ( string $hook, $callback ) use ( &$hooked ): bool {
				$hooked[ $hook ] = $callback;

				return true;
			}
		);

		$cron->register();

		self::assertSame( array( $service, 'tick' ), $hooked['affibloom_amazon_refresh'] );
		self::assertSame( array( $service, 'process' ), $hooked['affibloom_amazon_refresh_pass'] );
		self::assertSame( array( $cron, 'schedule' ), $hooked['init'] );
	}

	public function test_switched_on_it_schedules_the_hourly_event_an_hour_ahead_once(): void {
		list( $cron )   = $this->cron( true );
		$before         = time();
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_clear_scheduled_hook' )->never();
		Functions\expect( 'wp_schedule_event' )->once()->with( \Mockery::on( static fn( int $at ): bool => $at >= $before + 3600 && $at <= time() + 3600 ), 'hourly', 'affibloom_amazon_refresh' );

		$cron->schedule();
	}

	public function test_an_event_that_is_already_scheduled_is_left_alone_while_on_and_cleared_when_off(): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( 1797588000 );
		Functions\expect( 'wp_schedule_event' )->never();
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( 'affibloom_amazon_refresh' );

		list( $on )  = $this->cron( true );
		list( $off ) = $this->cron( false );
		$on->schedule();
		$off->schedule();
	}

	public function test_switched_off_with_nothing_scheduled_it_does_nothing(): void {
		list( $off ) = $this->cron( false );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_schedule_event' )->never();
		Functions\expect( 'wp_clear_scheduled_hook' )->never();

		$off->schedule();
	}
}
