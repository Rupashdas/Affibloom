<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Jobs\DueJobs;
use Affibloom\Application\Jobs\ScheduledEvents;
use Affibloom\Application\Shell\JobBoard;
use Affibloom\Infrastructure\WordPress\WpCronHealth;
use Affibloom\Interface\Rest\JobsController;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG42: what POST /jobs/run-due answers, pinned before the answer moved into DueJobsRun. Where WP-Cron
 * works the poll stops ("Cron is working well."); where it does not, the due Affibloom events run inline.
 */
final class JobsControllerWriteTest extends TestCase {

	private function events(): ScheduledEvents {
		return new class() implements ScheduledEvents {
			/** @var list<string> */
			public array $ran = array();

			public function due( array $hooks, int $now ): array {
				$due = array();
				foreach ( array( 'affibloom_daily', 'other_plugin_job', 'affibloom_link_check_batch' ) as $i => $hook ) {
					if ( in_array( $hook, $hooks, true ) ) {
						$due[] = array(
							'hook' => $hook,
							'time' => $i + 1,
							'args' => array(),
						);
					}
				}

				return $due;
			}

			public function run( array $event ): void {
				$this->ran[] = $event['hook'];
			}
		};
	}

	private function controller( ScheduledEvents $events, string $cron, int $limit = 3 ): JobsController {
		Functions\when( 'get_transient' )->justReturn( $cron );

		return new JobsController(
			new JobBoard( array() ),
			new DueJobs( $events, array( 'affibloom_daily', 'affibloom_link_check_batch' ), new InMemorySettingsRepository( array( 'manual_process_limit' => $limit ) ) ),
			new WpCronHealth()
		);
	}

	public function test_where_wp_cron_works_the_poll_stops_and_nothing_runs(): void {
		$events = $this->events();

		$response = $this->controller( $events, 'yes' )->run_due();

		self::assertSame( 200, $response->get_status() );
		self::assertSame(
			array(
				'status'  => true,
				'message' => 'Cron is working well.',
			),
			$response->get_data()
		);
		self::assertSame( array(), $events->ran );
	}

	public function test_where_wp_cron_is_broken_the_due_events_run_inline_oldest_first(): void {
		$events = $this->events();

		$response = $this->controller( $events, 'no' )->run_due();

		self::assertSame( 200, $response->get_status() );
		self::assertSame(
			array(
				'status'  => false,
				'message' => 'WP cron is disabled',
				'ran'     => array( 'affibloom_daily', 'affibloom_link_check_batch' ),
			),
			$response->get_data()
		);
		self::assertSame( array( 'affibloom_daily', 'affibloom_link_check_batch' ), $events->ran, 'Another plugin\'s event is left to WP-Cron' );
	}

	public function test_the_manual_limit_caps_what_runs(): void {
		$events = $this->events();

		$response = $this->controller( $events, 'no', 1 )->run_due();

		self::assertSame( array( 'affibloom_daily' ), $response->get_data()['ran'] );
	}

	public function test_a_controller_built_without_the_runner_says_cron_works(): void {
		$response = ( new JobsController( new JobBoard( array() ) ) )->run_due();

		self::assertSame(
			array(
				'status'  => true,
				'message' => 'Cron is working well.',
			),
			$response->get_data()
		);
	}
}
