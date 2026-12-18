<?php
namespace Affibloom\Tests\Unit\Interface\Cron;

use Affibloom\Application\Jobs\CpuGuard;
use Affibloom\Domain\LinkIndex\RebuildState;
use Affibloom\Tests\Unit\Fakes\CronKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG50 (characterization, written before the bodies moved into RunNow): the link index's batch handler
 * and its daily pass. A batch runs behind a 60-second lock, the CPU guard and the job slots; unlike the link check, a
 * held lock, a busy server and two taken slots all put the batch back on the schedule a minute on. The daily pass takes
 * no lock, no slot and no CPU check; it restarts a running rebuild whose chain broke.
 */
final class LinkIndexCronBatchTest extends TestCase {

	private CronKit $kit;

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new CronKit();
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		$this->kit->index->rebuild()->start(); // Two posts to index: 7 and 9.
		$this->kit->index->dispatched = 0;
	}

	public function test_a_batch_takes_the_lock_indexes_the_posts_and_gives_the_lock_back(): void {
		$this->kit->link_index_cron()->batch();

		self::assertSame( array( 7, 9 ), $this->kit->index->indexed );
		self::assertSame( RebuildState::IDLE, $this->kit->index->state->status, 'The run is finished' );
		self::assertSame( array( 1, 1 ), array( $this->kit->lock->acquired, $this->kit->lock->released ) );
		self::assertSame( array(), $this->kit->dispatched, 'Nothing is left: no retry' );
	}

	public function test_a_batch_with_slots_on_holds_one_slot_while_it_runs_and_frees_it(): void {
		$this->kit->settings->stored = $this->kit->settings->stored->with( array( 'process_limit' => true ) );

		$this->kit->link_index_cron()->batch();

		self::assertSame( array( 7, 9 ), $this->kit->index->indexed );
		self::assertSame( array( 1, 1, 0, 0 ), array( $this->kit->slots[0]->acquired, $this->kit->slots[0]->released, $this->kit->slots[1]->acquired, $this->kit->slots[1]->released ) );
	}

	public function test_a_held_lock_puts_the_batch_back_a_minute_on_and_does_not_release_the_lock(): void {
		$this->kit->lock->held_by_other = true;

		$this->kit->link_index_cron()->batch();

		self::assertSame( array(), $this->kit->index->indexed );
		self::assertSame( array( CpuGuard::BUSY_WAIT ), $this->kit->dispatched );
		self::assertSame( 0, $this->kit->lock->released );
	}

	public function test_a_busy_server_puts_the_batch_back_a_minute_on_and_gives_the_lock_back(): void {
		$this->kit->busy();

		$this->kit->link_index_cron()->batch();

		self::assertSame( array(), $this->kit->index->indexed );
		self::assertSame( array( CpuGuard::BUSY_WAIT ), $this->kit->dispatched );
		self::assertSame( array( 1, 1 ), array( $this->kit->lock->acquired, $this->kit->lock->released ) );
	}

	public function test_two_taken_slots_put_the_batch_back_a_minute_on_and_give_the_lock_back(): void {
		$this->kit->slots_full();

		$this->kit->link_index_cron()->batch();

		self::assertSame( array(), $this->kit->index->indexed );
		self::assertSame( array( CpuGuard::BUSY_WAIT ), $this->kit->dispatched );
		self::assertSame( array( 1, 1 ), array( $this->kit->lock->acquired, $this->kit->lock->released ) );
	}

	public function test_the_daily_pass_takes_no_lock_slot_or_cpu_check_and_restarts_a_running_rebuild_with_no_batch_waiting(): void {
		$this->kit->busy();
		$this->kit->slots_full();
		$this->kit->lock->held_by_other = true;

		$this->kit->link_index_cron()->daily();

		self::assertSame( array( 0 ), $this->kit->dispatched, 'The running rebuild lost its chain: one batch is queued at once' );
		self::assertSame( array( 0, 0 ), array( $this->kit->slots[0]->acquired, $this->kit->slots[1]->acquired ) );
		self::assertSame( array(), $this->kit->index->indexed, 'The daily pass indexes only what changed in the last day: nothing here' );
		self::assertSame( array(), $this->kit->index->rows->calls );
	}

	public function test_the_daily_pass_queues_nothing_when_a_batch_waits_or_no_rebuild_runs(): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( 1797588100 );
		$this->kit->link_index_cron()->daily();
		self::assertSame( array(), $this->kit->dispatched, 'A batch waits' );

		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		$this->kit->index->state = new RebuildState();
		$this->kit->link_index_cron()->daily();
		self::assertSame( array(), $this->kit->dispatched, 'No rebuild runs' );
	}
}
