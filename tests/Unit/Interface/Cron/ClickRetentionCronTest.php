<?php
namespace Affibloom\Tests\Unit\Interface\Cron;

use Affibloom\Tests\Unit\Fakes\CronKit;
use Affibloom\Domain\Clicks\Button;
use Affibloom\Domain\Clicks\ClickStore;
use Affibloom\Interface\Cron\ClickRetentionCron;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG50 (characterization, written before RunNow called the retention): the daily event removes the click
 * rows of days older than 400 days, with no lock, no job slot and no CPU guard, and schedules nothing next.
 */
final class ClickRetentionCronTest extends TestCase {

	private function store(): object {
		return new class() implements ClickStore {
			/** @var list<string> */
			public array $deleted = array();

			public function add( string $day, int $product_id, int $post_id, int $location, Button $button ): void {}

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
				$this->deleted[] = $day;
			}
		};
	}

	public function test_the_daily_event_removes_rows_older_than_four_hundred_days_once(): void {
		$store = $this->store();
		Functions\expect( 'wp_schedule_event' )->never();
		Functions\expect( 'wp_schedule_single_event' )->never();

		( ( new CronKit() )->click_retention_cron( $store ) )->run();

		self::assertSame( array( gmdate( 'Y-m-d', time() - 400 * 86400 ) ), $store->deleted );
	}

	public function test_it_rides_on_the_daily_event(): void {
		$cron   = ( new CronKit() )->click_retention_cron( $this->store() );
		$hooked = array();
		Functions\when( 'add_action' )->alias(
			static function ( string $hook, $callback ) use ( &$hooked ): bool {
				$hooked[ $hook ] = $callback;

				return true;
			}
		);

		$cron->register();

		self::assertSame( array( 'affibloom_daily' => array( $cron, 'run' ) ), $hooked );
	}
}
