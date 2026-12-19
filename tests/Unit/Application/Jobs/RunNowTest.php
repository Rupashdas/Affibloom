<?php
namespace Affibloom\Tests\Unit\Application\Jobs;

use Affibloom\Application\Clicks\ClickRetention;
use Affibloom\Application\Jobs\CpuGuard;
use Affibloom\Application\Jobs\RunNow;
use Affibloom\Domain\Amazon\RefreshRun;
use Affibloom\Domain\LinkHealth\CheckPass;
use Affibloom\Domain\LinkIndex\RebuildState;
use Affibloom\Tests\Unit\Fakes\CronKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use InvalidArgumentException;

/**
 * Phase A, Task AG50: one bounded pass of a background job, and the two clean-ups, now. Each pass runs under the lock,
 * the CPU guard and the job slots of its cron handler (the characterization tests in tests/Unit/Interface/Cron pin
 * those), and a refusal to start is an answer, not an error.
 */
final class RunNowTest extends TestCase {

	private CronKit $kit;

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new CronKit( array( 'auto_monetize_amazon' => true, 'update_pricing_daily' => true, 'keep_genius_formatting' => false ) );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
	}

	private function now(): RunNow {
		return $this->kit->run_now();
	}

	// The tasks.

	public function test_an_unknown_task_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );

		$this->now()->pass( 'rebuild_everything' );
	}

	public function test_the_two_lists_name_the_seven_tasks(): void {
		self::assertSame( array( 'amazon_import', 'price_refresh', 'link_check_pass', 'link_index_daily', 'genius_cleanup' ), RunNow::PASSES );
		self::assertSame( array( 'click_retention', 'log_prune' ), RunNow::CLEANUPS );
	}

	// amazon_import.

	public function test_the_amazon_import_pass_runs_one_batch_under_the_lock_and_answers_its_figures(): void {
		$this->kit->import_rows->amazon = array( array( 'asin' => 'B00TEST123', 'country' => 'us', 'domain' => 'amazon.com', 'tag' => '' ) );

		$answer = $this->now()->pass( 'amazon_import' );

		self::assertSame(
			array(
				'task'     => 'amazon_import',
				'ran'      => true,
				'progress' => array(
					'running'   => false,
					'total'     => 1,
					'completed' => 1,
					'made'      => 1,
				),
			),
			$answer
		);
		self::assertSame( array( 1, 1 ), array( $this->kit->lock->acquired, $this->kit->lock->released ) );
	}

	public function test_the_amazon_import_pass_answers_locked_when_another_run_holds_the_lock(): void {
		$this->kit->lock->held_by_other = true;
		$this->kit->import_rows->amazon = array( array( 'asin' => 'B00TEST123', 'country' => 'us', 'domain' => 'amazon.com', 'tag' => '' ) );

		$answer = $this->now()->pass( 'amazon_import' );

		self::assertSame( array( 'amazon_import', false, 'locked' ), array( $answer['task'], $answer['ran'], $answer['reason'] ) );
		self::assertSame( array(), $this->kit->import_rows->tied );
		self::assertSame( 0, $this->kit->lock->released );
	}

	public function test_the_amazon_import_pass_answers_off_while_auto_monetization_is_off(): void {
		$kit    = new CronKit( array( 'auto_monetize_amazon' => false ) );
		$answer = $kit->run_now()->pass( 'amazon_import' );

		self::assertSame( array( false, 'off' ), array( $answer['ran'], $answer['reason'] ) );
		self::assertSame( 0, $kit->lock->acquired, 'It does not even ask for the lock' );
	}

	public function test_an_import_run_that_throws_is_not_left_marked_as_running(): void {
		$this->kit->import_rows->amazon = array( array( 'asin' => 'B00TEST123', 'country' => 'us', 'domain' => 'amazon.com', 'tag' => '' ) );
		$this->kit->import_throws       = true;

		try {
			$this->now()->pass( 'amazon_import' );
			self::fail( 'The exception should come through' );
		} catch ( \LogicException $e ) {
			self::assertFalse( $this->kit->options['affibloom_amazon_import_batch']['running'] ?? null );
			self::assertSame( array( 1, 1 ), array( $this->kit->lock->acquired, $this->kit->lock->released ) );
		}
	}

	// price_refresh.

	public function test_the_price_refresh_pass_starts_a_run_when_none_goes(): void {
		$this->kit->price_due = array( array( 'asin' => 'B0AAAAAAAA', 'country' => 'us', 'link' => 'https://www.amazon.com/dp/B0AAAAAAAA' ) );

		$answer = $this->now()->pass( 'price_refresh' );

		self::assertTrue( $answer['ran'] );
		self::assertSame( array( array( 'B0AAAAAAAA' ) ), $this->kit->amazon->batches, 'The due row was asked for (the fake, never Amazon)' );
		self::assertSame( array( 'enabled', 'running', 'remaining', 'started_at' ), array_keys( $answer['progress'] ) );
	}

	public function test_the_price_refresh_pass_leaves_a_run_that_is_going_to_its_cron_event(): void {
		$this->kit->price_run = new RefreshRun( array( array( 'asin' => 'B0BBBBBBBB', 'country' => 'us', 'link' => 'l' ) ), CronKit::NOW );
		$this->kit->price_due = array( array( 'asin' => 'B0AAAAAAAA', 'country' => 'us', 'link' => 'l' ) );

		$answer = $this->now()->pass( 'price_refresh' );

		self::assertSame( array( false, RunNow::RUNNING ), array( $answer['ran'], $answer['reason'] ), 'A manual pass would overlap the pass event' );
		self::assertSame( array(), $this->kit->amazon->batches, 'Nothing was worked on, nothing started' );
		self::assertTrue( $answer['progress']['running'] );
	}

	public function test_the_price_refresh_pass_answers_off_while_the_daily_update_is_off(): void {
		$kit    = new CronKit( array( 'update_pricing_daily' => false ) );
		$kit->price_due = array( array( 'asin' => 'B0AAAAAAAA', 'country' => 'us', 'link' => 'l' ) );

		$answer = $kit->run_now()->pass( 'price_refresh' );

		self::assertSame( array( false, 'off' ), array( $answer['ran'], $answer['reason'] ) );
		self::assertSame( array(), $kit->amazon->batches );
	}

	// link_check_pass.

	public function test_the_link_check_pass_starts_todays_pass_and_runs_one_batch_under_the_lock(): void {
		$this->kit->pass = CheckPass::from_array( null );

		$answer = $this->now()->pass( 'link_check_pass' );

		self::assertSame(
			array(
				'task'     => 'link_check_pass',
				'ran'      => true,
				'progress' => array(
					'date'      => '2026-12-19',
					'total'     => 1,
					'checked'   => 1,
					'remaining' => 0,
				),
			),
			$answer
		);
		self::assertSame( 1, $this->kit->checked );
		self::assertSame( array( 1, 1 ), array( $this->kit->lock->acquired, $this->kit->lock->released ) );
	}

	public function test_the_link_check_pass_answers_locked_and_starts_nothing_while_a_batch_holds_the_lock(): void {
		$this->kit->pass                = CheckPass::from_array( null );
		$this->kit->lock->held_by_other = true;

		$answer = $this->now()->pass( 'link_check_pass' );

		self::assertSame( array( false, 'locked' ), array( $answer['ran'], $answer['reason'] ) );
		self::assertSame( '', $this->kit->pass->date, 'The pass was not started' );
		self::assertSame( 0, $this->kit->checked );
	}

	public function test_the_link_check_pass_waits_for_a_busy_server_and_for_taken_slots(): void {
		$this->kit->pass = CheckPass::from_array( null );
		$this->kit->busy();
		$busy = $this->now()->pass( 'link_check_pass' );

		self::assertSame( array( false, 'busy' ), array( $busy['ran'], $busy['reason'] ) );

		$kit       = new CronKit();
		$kit->pass = CheckPass::from_array( null );
		$kit->slots_full();
		$full = $kit->run_now()->pass( 'link_check_pass' );

		self::assertSame( array( false, 'slots_full' ), array( $full['ran'], $full['reason'] ) );
		self::assertSame( array( 0, 0 ), array( $this->kit->checked, $kit->checked ) );
		self::assertSame( array( 1, 1 ), array( $kit->lock->acquired, $kit->lock->released ), 'The lock goes back' );
	}

	public function test_the_cron_batch_methods_answer_what_stopped_them(): void {
		$this->kit->pass = new CheckPass( '2026-12-19', 1, 0, array( 7 ) );
		self::assertSame( RunNow::RAN, $this->now()->link_check_batch() );

		$this->kit->lock->held_by_other = true;
		self::assertSame( RunNow::LOCKED, $this->now()->link_check_batch() );
		self::assertSame( RunNow::LOCKED, $this->now()->link_index_batch() );

		$this->kit->lock->held_by_other = false;
		$this->kit->busy();
		self::assertSame( RunNow::BUSY, $this->now()->link_index_batch() );
		self::assertSame( CpuGuard::BUSY_WAIT, 60 );
	}

	// link_index_daily.

	public function test_the_link_index_daily_pass_restarts_a_running_rebuild_that_lost_its_batch(): void {
		$this->kit->index->rebuild()->start();
		$this->kit->index->dispatched = 0;

		$answer = $this->now()->pass( 'link_index_daily' );

		self::assertSame( array( 'link_index_daily', true ), array( $answer['task'], $answer['ran'] ) );
		self::assertSame( array( 0 ), $this->kit->dispatched );
		self::assertSame( array( 'status' => RebuildState::RUNNING, 'done' => 0, 'total' => 2 ), $answer['progress'] );
	}

	public function test_the_link_index_daily_pass_takes_no_lock_and_ignores_a_busy_server(): void {
		$this->kit->busy();
		$this->kit->lock->held_by_other = true;

		$answer = $this->now()->pass( 'link_index_daily' );

		self::assertTrue( $answer['ran'] );
		self::assertSame( array(), $this->kit->dispatched, 'No rebuild runs: nothing to restart' );
		self::assertSame( 'idle', $answer['progress']['status'] );
	}

	// genius_cleanup.

	public function test_the_geni_us_pass_does_one_run_from_the_newest_and_says_how_many_it_went_through(): void {
		$this->kit->genius_products = \Mockery::mock( \Affibloom\Domain\Product\ProductRepository::class );
		$this->kit->genius_products->shouldReceive( 'genius_ids' )->once()->with( 0, 10 )->andReturn( array( 12, 11 ) );
		$this->kit->genius_products->shouldReceive( 'get' )->andReturn( null );

		$answer = $this->now()->pass( 'genius_cleanup' );

		self::assertSame( array( 'task' => 'genius_cleanup', 'ran' => true, 'progress' => array( 'handled' => 2, 'next_run_queued' => false ) ), $answer );
		self::assertSame( array(), $this->kit->genius_told );
	}

	public function test_the_geni_us_pass_takes_over_a_queued_run_so_the_chain_is_not_doubled(): void {
		$this->kit->queued['affibloom_genius_cleanup'] = array( array( 30 ) );
		$this->kit->genius_products                    = \Mockery::mock( \Affibloom\Domain\Product\ProductRepository::class );
		$this->kit->genius_products->shouldReceive( 'genius_ids' )->once()->with( 30, 10 )->andReturn( array( 29, 28, 27, 26, 25, 24, 23, 22, 21, 20 ) );
		$this->kit->genius_products->shouldReceive( 'get' )->andReturn( null );

		$answer = $this->now()->pass( 'genius_cleanup' );

		self::assertSame( array( 'cancel', 'next 20' ), $this->kit->genius_told, 'The waiting run is cleared, the next one queued below the lowest product done' );
		self::assertSame( array( 10, true ), array( $answer['progress']['handled'], $answer['progress']['next_run_queued'] ) );
	}

	public function test_the_geni_us_pass_answers_locked_while_a_run_holds_the_lock_and_touches_nothing(): void {
		$this->kit->genius_lock->held_by_other        = true;
		$this->kit->queued['affibloom_genius_cleanup'] = array( array( 30 ) );
		$this->kit->genius_products                    = \Mockery::mock( \Affibloom\Domain\Product\ProductRepository::class );
		$this->kit->genius_products->shouldNotReceive( 'genius_ids' );

		$answer = $this->now()->pass( 'genius_cleanup' );

		self::assertSame( array( 'genius_cleanup', false, 'locked' ), array( $answer['task'], $answer['ran'], $answer['reason'] ) );
		self::assertSame( array( 'handled' => 0, 'next_run_queued' => true ), $answer['progress'] );
		self::assertSame( array(), $this->kit->genius_told, 'The waiting run was not taken over' );
		self::assertSame( 0, $this->kit->genius_lock->released, 'A lock it did not take is not released' );
	}

	public function test_a_manual_pass_that_starts_while_the_cron_run_goes_is_locked_out_and_a_cron_run_that_starts_during_a_pass_comes_back(): void {
		$kit   = $this->kit;
		$inner = array();

		$kit->genius_products = \Mockery::mock( \Affibloom\Domain\Product\ProductRepository::class );
		$now                  = $this->now();
		$kit->genius_products->shouldReceive( 'genius_ids' )->once()->andReturnUsing(
			function () use ( $now, &$inner ): array {
				// The cron run is going: WP-Cron has removed its event, so nothing is queued, and a pass by hand comes in.
				$inner = $now->pass( 'genius_cleanup' );

				return array();
			}
		);
		$kit->genius_products->shouldReceive( 'get' )->andReturn( null );

		$now->genius_cleanup( 50 );

		self::assertSame( array( false, 'locked' ), array( $inner['ran'], $inner['reason'] ) );
		self::assertSame( array(), $kit->genius_told, 'The pass by hand started no second chain' );
		self::assertSame( array( 1, 1 ), array( $kit->genius_lock->acquired, $kit->genius_lock->released ) );

		// The other way round: the pass by hand holds the lock, and the cron run does not lose the chain.
		$kit->genius_lock->held_by_other = true;
		$now->genius_cleanup( 50 );
		self::assertSame( array( 50 ), $kit->genius_later, 'It queued itself again, below the same product' );
		self::assertSame( 1, $kit->genius_lock->acquired, 'The held lock was not taken' );
	}

	public function test_a_cron_run_that_finds_the_lock_free_runs_as_it_always_did(): void {
		$this->kit->genius_products = \Mockery::mock( \Affibloom\Domain\Product\ProductRepository::class );
		$this->kit->genius_products->shouldReceive( 'genius_ids' )->once()->with( 70, 10 )->andReturn( array( 69, 68 ) );
		$this->kit->genius_products->shouldReceive( 'get' )->andReturn( null );

		self::assertSame( 2, $this->now()->genius_cleanup( 70 ) );
		self::assertSame( array(), $this->kit->genius_later );
		self::assertFalse( $this->kit->genius_lock->taken, 'The lock is given back' );
	}

	public function test_the_lock_is_given_back_when_a_run_throws(): void {
		$this->kit->genius_products = \Mockery::mock( \Affibloom\Domain\Product\ProductRepository::class );
		$this->kit->genius_products->shouldReceive( 'genius_ids' )->andThrow( new \LogicException( 'storage' ) );

		try {
			$this->now()->genius_cleanup( 0 );
			self::fail( 'The exception should come through' );
		} catch ( \LogicException $e ) {
			self::assertFalse( $this->kit->genius_lock->taken );
		}
	}

	public function test_a_pass_by_hand_that_throws_puts_the_taken_over_run_back(): void {
		$this->kit->queued['affibloom_genius_cleanup'] = array( array( 30 ) );
		$this->kit->genius_products                    = \Mockery::mock( \Affibloom\Domain\Product\ProductRepository::class );
		$this->kit->genius_products->shouldReceive( 'genius_ids' )->once()->with( 30, 10 )->andThrow( new \LogicException( 'storage' ) );

		try {
			$this->now()->pass( 'genius_cleanup' );
			self::fail( 'The exception should come through' );
		} catch ( \LogicException $e ) {
			self::assertSame( array( 'cancel', 'next 30' ), $this->kit->genius_told, 'The chain is not lost' );
			self::assertFalse( $this->kit->genius_lock->taken );
		}
	}

	public function test_a_pass_by_hand_leaves_one_run_queued_when_a_second_one_appeared_meanwhile(): void {
		$kit                                      = $this->kit;
		$kit->genius_products                     = \Mockery::mock( \Affibloom\Domain\Product\ProductRepository::class );
		$kit->genius_products->shouldReceive( 'genius_ids' )->once()->andReturnUsing(
			static function () use ( $kit ): array {
				// The run's own next() and a cron run that came back both queued one.
				$kit->queued['affibloom_genius_cleanup'] = array( array( 50 ), array( 41 ) );

				return array( 49, 48, 47, 46, 45, 44, 43, 42, 41, 40 );
			}
		);
		$kit->genius_products->shouldReceive( 'get' )->andReturn( null );

		$this->now()->pass( 'genius_cleanup' );

		self::assertSame( array( 'next 40', 'cancel', 'next 41' ), $kit->genius_told, 'The run queued its own, then the lowest one was kept' );
	}

	public function test_the_geni_us_pass_answers_off_while_keep_geni_us_formatting_is_on(): void {
		$kit    = new CronKit( array( 'keep_genius_formatting' => true ) );
		$answer = $kit->run_now()->pass( 'genius_cleanup' );

		self::assertSame( array( false, 'off' ), array( $answer['ran'], $answer['reason'] ) );
		self::assertSame( array(), $kit->genius_told );
	}

	// The clean-ups.

	public function test_the_click_clean_up_deletes_rows_older_than_400_days_and_says_how_many(): void {
		$answer = $this->now()->cleanup( 'click_retention' );

		self::assertSame( array( 'deleted' => 4 ), $answer );
		self::assertSame( array( ClickRetention::cutoff( CronKit::NOW ) ), $this->kit->clicks_deleted );
	}

	public function test_the_log_clean_up_prunes_the_logs_and_says_how_many_files_went(): void {
		$answer = $this->now()->cleanup( 'log_prune' );

		self::assertSame( array( 'deleted' => 2 ), $answer );
		self::assertSame( 1, $this->kit->pruned );
	}

	public function test_the_counts_read_only_and_list_the_log_files(): void {
		$clicks = $this->now()->cleanup_count( 'click_retention' );
		$logs   = $this->now()->cleanup_count( 'log_prune' );

		self::assertSame( array( 'would_delete' => 4 ), $clicks );
		self::assertSame( array( 'would_delete' => 2, 'files' => array( '2026_11_01_amazon-ab12.log', '2026_11_02_amazon-ab12.log' ) ), $logs );
		self::assertSame( array( array(), 0 ), array( $this->kit->clicks_deleted, $this->kit->pruned ), 'Nothing was deleted' );
	}

	public function test_a_clean_up_that_is_not_one_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );

		$this->now()->cleanup( 'amazon_import' );
	}
}
