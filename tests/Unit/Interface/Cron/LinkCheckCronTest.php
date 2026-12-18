<?php
namespace Affibloom\Tests\Unit\Interface\Cron;

use Affibloom\Interface\Cron\LinkCheckCron;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use ReflectionClass;

/**
 * The link check's catch-up (exit check finding, 2026-11-22) runs on admin_init, which WordPress also fires for a
 * visitor's admin-ajax.php and admin-post.php requests: as the link index's (37A, S4), a request without Affibloom's
 * capability reads nothing and queues nothing.
 */
final class LinkCheckCronTest extends TestCase {

	public function test_a_request_without_the_capability_queues_nothing(): void {
		Functions\expect( 'current_user_can' )->once()->with( 'affibloom_products' )->andReturn( false );
		Functions\expect( 'wp_next_scheduled' )->never();
		// Built without its parts: any use of one (the check, the job) would fail the test.
		$cron = ( new ReflectionClass( LinkCheckCron::class ) )->newInstanceWithoutConstructor();

		$cron->catch_up();

		self::assertTrue( true, 'returned before touching the pass' );
	}

	public function test_the_second_check_is_scheduled_an_hour_ahead_on_the_product_event(): void {
		$scheduled = array();
		Functions\when( 'wp_schedule_single_event' )->alias(
			static function ( int $time, string $hook, array $args = array() ) use ( &$scheduled ): bool {
				$scheduled[] = array( $time, $hook, $args );

				return true;
			}
		);
		$before = time();

		LinkCheckCron::schedule_second_check( 42 );

		self::assertCount( 1, $scheduled );
		self::assertSame( 'affibloom_link_check_product', $scheduled[0][1] );
		self::assertSame( array( 42 ), $scheduled[0][2] );
		self::assertGreaterThanOrEqual( $before + 3600, $scheduled[0][0] );
		self::assertLessThanOrEqual( time() + 3600, $scheduled[0][0] );
	}
}
