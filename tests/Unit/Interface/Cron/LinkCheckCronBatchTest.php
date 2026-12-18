<?php
namespace Affibloom\Tests\Unit\Interface\Cron;

use Affibloom\Application\Jobs\CpuGuard;
use Affibloom\Domain\LinkHealth\CheckPass;
use Affibloom\Tests\Unit\Fakes\CronKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG50 (characterization, written before the body moved into RunNow): the link check's two handlers. The
 * daily event starts the day's pass and queues its first batch; a batch runs behind a 60-second lock, the CPU guard and
 * the job slots, and a busy server or two taken slots make it wait a minute (a held lock queues nothing).
 */
final class LinkCheckCronBatchTest extends TestCase {

	private CronKit $kit;

	protected function setUp(): void {
		parent::setUp();
		$this->kit       = new CronKit();
		$this->kit->pass = new CheckPass( '2026-12-19', 1, 0, array( 7 ) );
		Functions\when( 'wp_date' )->justReturn( '2026-12-19' );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
	}

	public function test_a_batch_takes_the_lock_checks_the_queue_and_gives_the_lock_back(): void {
		$this->kit->link_check_cron()->batch();

		self::assertSame( 1, $this->kit->checked, 'The queued product was checked' );
		self::assertSame( array( 1, array() ), array( $this->kit->pass->checked, $this->kit->pass->queue ), 'The pass moved on: one checked, none waiting' );
		self::assertSame( array( 1, 1 ), array( $this->kit->lock->acquired, $this->kit->lock->released ) );
		self::assertSame( array(), $this->kit->dispatched, 'The queue is empty: no next batch' );
	}

	public function test_a_batch_with_slots_on_holds_one_slot_while_it_runs_and_frees_it(): void {
		$this->kit->settings->stored = $this->kit->settings->stored->with( array( 'process_limit' => true ) );

		$this->kit->link_check_cron()->batch();

		self::assertSame( 1, $this->kit->checked );
		self::assertSame( array( 1, 1, 0, 0 ), array( $this->kit->slots[0]->acquired, $this->kit->slots[0]->released, $this->kit->slots[1]->acquired, $this->kit->slots[1]->released ) );
	}

	public function test_a_batch_does_nothing_and_queues_nothing_while_another_holds_the_lock(): void {
		$this->kit->lock->held_by_other = true;

		$this->kit->link_check_cron()->batch();

		self::assertSame( 0, $this->kit->checked );
		self::assertSame( array(), $this->kit->dispatched, 'A held lock waits for the next event: no retry is queued' );
		self::assertSame( 0, $this->kit->lock->released, 'Not its lock to release' );
	}

	public function test_a_busy_server_makes_the_batch_wait_a_minute_and_gives_the_lock_back(): void {
		$this->kit->busy();

		$this->kit->link_check_cron()->batch();

		self::assertSame( 0, $this->kit->checked );
		self::assertSame( array( CpuGuard::BUSY_WAIT ), $this->kit->dispatched );
		self::assertSame( array( 1, 1 ), array( $this->kit->lock->acquired, $this->kit->lock->released ) );
	}

	public function test_two_taken_slots_make_the_batch_wait_a_minute_and_give_the_lock_back(): void {
		$this->kit->slots_full();

		$this->kit->link_check_cron()->batch();

		self::assertSame( 0, $this->kit->checked );
		self::assertSame( array( CpuGuard::BUSY_WAIT ), $this->kit->dispatched );
		self::assertSame( array( 1, 1 ), array( $this->kit->lock->acquired, $this->kit->lock->released ) );
	}

	public function test_the_daily_event_starts_todays_pass_and_queues_its_first_batch(): void {
		$this->kit->pass = CheckPass::from_array( null );

		$this->kit->link_check_cron()->start();

		self::assertSame( array( '2026-12-19', 1, 0, array( 7 ) ), array( $this->kit->pass->date, $this->kit->pass->total, $this->kit->pass->checked, $this->kit->pass->queue ) );
		self::assertSame( array( 0 ), $this->kit->dispatched );
		self::assertSame( 0, $this->kit->checked, 'Starting the pass checks nothing' );
		self::assertSame( 0, $this->kit->lock->acquired, 'It takes no lock' );
	}

	public function test_the_daily_event_for_a_pass_that_already_ran_today_gives_a_lost_batch_back_once(): void {
		$this->kit->link_check_cron()->start();
		self::assertSame( array( 0 ), $this->kit->dispatched, 'Work left and no batch waiting: one is queued' );

		$this->kit->dispatched = array();
		Functions\when( 'wp_next_scheduled' )->justReturn( 1797588100 );
		$this->kit->link_check_cron()->start();
		self::assertSame( array(), $this->kit->dispatched, 'A batch is waiting: nothing is queued' );
	}
}
