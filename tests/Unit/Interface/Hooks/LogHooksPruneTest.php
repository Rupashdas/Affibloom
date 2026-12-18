<?php
namespace Affibloom\Tests\Unit\Interface\Hooks;

use Affibloom\Application\Logs\LogFiles;
use Affibloom\Tests\Unit\Fakes\CronKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Phase A, Task AG50 (characterization, written before RunNow called the prune): the daily event deletes the stored logs
 * older than 14 days, with no lock, no job slot and no CPU guard.
 */
final class LogHooksPruneTest extends TestCase {

	public function test_the_daily_event_prunes_the_logs_as_of_now(): void {
		$files = Mockery::mock( LogFiles::class );
		$files->shouldReceive( 'prune' )->once()->with( Mockery::on( static fn( int $now ): bool => abs( $now - time() ) < 5 ) )->andReturn( 2 );
		$hooks = ( new CronKit() )->log_hooks( $files );

		$hooks->prune();
	}

	public function test_the_prune_rides_on_the_daily_event(): void {
		$hooks  = ( new CronKit() )->log_hooks( Mockery::mock( LogFiles::class ) );
		$hooked = array();
		Functions\when( 'add_action' )->alias(
			static function ( string $hook, $callback ) use ( &$hooked ): bool {
				$hooked[ $hook ][] = $callback;

				return true;
			}
		);

		$hooks->register();

		self::assertContains( array( $hooks, 'prune' ), $hooked['affibloom_daily'] );
	}
}
