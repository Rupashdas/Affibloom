<?php
namespace Affibloom\Tests\Unit\Application\Jobs;

use Affibloom\Application\Jobs\BackgroundTaskStatus;
use Affibloom\Application\Jobs\QueuedEvents;
use Affibloom\Tests\Unit\Fakes\RecordingLock;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG50: where every background queue stands, from what WP-Cron holds and what each job keeps. A read: it
 * runs, schedules and clears nothing.
 */
final class BackgroundTaskStatusTest extends TestCase {

	/** @var array<string, list<list<mixed>>> What WP-Cron holds. */
	private array $queued = array();

	private RecordingLock $lock;

	/** @var list<string> The hooks asked about. */
	private array $asked = array();

	private function status( array $readers = array() ): BackgroundTaskStatus {
		$test         = $this;
		$this->lock   = new RecordingLock();
		$events       = new class( $test ) implements QueuedEvents {
			public function __construct( private BackgroundTaskStatusTest $test ) {}

			public function queued( string $hook ): array {
				return $this->test->queued_for( $hook );
			}
		};

		return new BackgroundTaskStatus( $events, 'affibloom_genius_cleanup', 'affibloom_auto_detect', $this->lock, $readers );
	}

	/**
	 * @param string $hook The hook.
	 * @return list<list<mixed>>
	 */
	public function queued_for( string $hook ): array {
		$this->asked[] = $hook;

		return $this->queued[ $hook ] ?? array();
	}

	public function test_the_geni_us_clean_up_is_idle_until_a_run_is_queued_and_then_waiting(): void {
		self::assertSame(
			array(
				'name'  => 'geni_us_cleanup',
				'state' => 'idle',
			),
			$this->status()->geni_us_cleanup()
		);

		$this->queued['affibloom_genius_cleanup'] = array( array( 30 ) );

		self::assertSame(
			array(
				'name'  => 'geni_us_cleanup',
				'state' => 'waiting',
			),
			$this->status()->geni_us_cleanup()
		);
	}

	public function test_auto_detect_is_running_while_its_lock_is_held_waiting_while_a_run_is_queued_and_idle_otherwise(): void {
		$status = $this->status();
		self::assertSame( 'idle', $status->auto_detect()['state'] );

		$this->queued['affibloom_auto_detect'] = array( array() );
		self::assertSame( 'waiting', $status->auto_detect()['state'] );

		$this->lock->held_by_other = true;
		self::assertSame( array( 'name' => 'auto_detect', 'state' => 'running' ), $status->auto_detect() );
	}

	public function test_every_queue_is_listed_with_its_state_and_what_is_pending(): void {
		$status = $this->status(
			array(
				'amazon_import' => static fn(): array => array(
					'running' => true,
					'pending' => 6,
				),
				'link_index'    => static fn(): array => array(
					'running' => false,
					'waiting' => true,
				),
				'price_refresh' => static fn(): array => array( 'running' => false ),
			)
		);

		self::assertSame(
			array(
				array(
					'name'    => 'amazon_import',
					'state'   => 'running',
					'pending' => 6,
				),
				array(
					'name'  => 'link_index',
					'state' => 'waiting',
				),
				array(
					'name'  => 'price_refresh',
					'state' => 'idle',
				),
				array(
					'name'  => 'geni_us_cleanup',
					'state' => 'idle',
				),
				array(
					'name'  => 'auto_detect',
					'state' => 'idle',
				),
			),
			$status->queues()
		);
	}

	public function test_reading_the_queues_changes_nothing(): void {
		$this->status()->queues();

		self::assertSame( array( 'affibloom_genius_cleanup', 'affibloom_auto_detect' ), $this->asked );
		self::assertSame( array( 0, 0 ), array( $this->lock->acquired, $this->lock->released ), 'The lock was only looked at' );
	}
}
