<?php
namespace Affibloom\Tests\Unit\Application\Jobs;

use Affibloom\Application\Jobs\DueJobs;
use Affibloom\Application\Jobs\DueJobsRun;
use Affibloom\Application\Jobs\ScheduledEvents;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG42: the answer of POST /jobs/run-due and of run-due-jobs, as {status, message, ran}: where WP-Cron works
 * nothing runs; where it does not, the due Affibloom events run inline.
 */
final class DueJobsRunTest extends TestCase {

	private function events(): ScheduledEvents {
		return new class() implements ScheduledEvents {
			/** @var list<string> */
			public array $ran = array();

			public function due( array $hooks, int $now ): array {
				$due = array();
				foreach ( $hooks as $i => $hook ) {
					$due[] = array(
						'hook' => $hook,
						'time' => $i + 1,
						'args' => array(),
					);
				}

				return $due;
			}

			public function run( array $event ): void {
				$this->ran[] = $event['hook'];
			}
		};
	}

	private function due( ScheduledEvents $events, int $setting = 3 ): DueJobs {
		return new DueJobs( $events, array( 'a', 'b', 'c' ), new InMemorySettingsRepository( array( 'manual_process_limit' => $setting ) ) );
	}

	public function test_where_cron_works_it_answers_status_true_and_runs_nothing(): void {
		$events = $this->events();
		$run    = new DueJobsRun( $this->due( $events ), static fn(): bool => true );

		self::assertSame(
			array(
				'status'  => true,
				'message' => 'Cron is working well.',
			),
			$run->run( 100 )
		);
		self::assertSame( array(), $events->ran );
	}

	public function test_where_cron_is_broken_it_runs_the_due_events_and_names_them(): void {
		$events = $this->events();
		$run    = new DueJobsRun( $this->due( $events ), static fn(): bool => false );

		self::assertSame(
			array(
				'status'  => false,
				'message' => 'WP cron is disabled',
				'ran'     => array( 'a', 'b', 'c' ),
			),
			$run->run( 100 )
		);
		self::assertSame( array( 'a', 'b', 'c' ), $events->ran );
	}

	public function test_a_limit_runs_fewer_and_never_more_than_the_setting_allows(): void {
		$events = $this->events();
		$run    = new DueJobsRun( $this->due( $events, 2 ), static fn(): bool => false );

		self::assertSame( array( 'a' ), $run->run( 100, 1 )['ran'] );
		self::assertSame( array( 'a', 'b' ), $run->run( 100, 3 )['ran'], 'The setting is the ceiling' );
	}

	public function test_without_the_runner_or_the_health_check_cron_counts_as_working(): void {
		$events = $this->events();

		self::assertTrue( ( new DueJobsRun( null, static fn(): bool => false ) )->run( 100 )['status'] );
		self::assertTrue( ( new DueJobsRun( $this->due( $events ), null ) )->run( 100 )['status'] );
		self::assertSame( array(), $events->ran );
	}

	public function test_the_health_check_is_asked_before_anything_runs_and_once(): void {
		$asked = 0;
		$run   = new DueJobsRun(
			$this->due( $this->events() ),
			static function () use ( &$asked ): bool {
				++$asked;

				return true;
			}
		);

		$run->run( 100 );

		self::assertSame( 1, $asked );
	}
}
