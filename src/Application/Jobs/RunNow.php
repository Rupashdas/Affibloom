<?php
/**
 * One bounded pass of a background job, or a clean-up, run now.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Jobs;

use Affibloom\Application\Amazon\PriceRefreshService;
use Affibloom\Application\Clicks\ClickRetention;
use Affibloom\Application\LinkHealth\LinkCheckService;
use Affibloom\Application\LinkIndex\LinkIndexRebuild;
use Affibloom\Application\Logs\LogFiles;
use Affibloom\Application\Monetize\AmazonImport;
use Affibloom\Application\Monetize\AmazonImportState;
use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Application\Products\GeniusCleanupSchedule;
use Affibloom\Application\Products\GeniusCleanupService;
use Affibloom\Application\Upgrade\UpgradeLock;
use Affibloom\Domain\Clicks\ClickCount;
use Affibloom\Domain\LinkHealth\CheckPassRepository;
use Affibloom\Domain\LinkIndex\RebuildStateRepository;
use Affibloom\Domain\Settings\SettingsRepository;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * The guarded bodies of Affibloom's background jobs (Phase A, Task AG50), shared by the cron handlers and the
 * `run-background-task` and `run-cleanup-task` abilities, so a pass run by hand is the pass the cron runs, behind the same
 * lock, "Processes Execute Limit" slots and CPU guard:
 *
 * - the Amazon import: its lock (a run per five minutes; no slot, no CPU guard);
 * - the link check's batch and the link index's batch: their 60-second locks, the CPU guard and a job slot;
 * - the scheduled Amazon refresh and the link index's daily pass: no guard of their own (the refresh keeps the quota
 *   reserve and its one-run-an-hour rule inside the service), so none is added here; a pass by hand does not work on a
 *   refresh run that is going, which its own cron event goes on with.
 *
 * - the geni.us clean-up: one run at a time behind a lock of its own, shared by the cron body and a pass by hand;
 *
 * A pass that cannot start answers why (`locked`, `busy`, `slots_full`, `running` or `off`) and changes nothing. The two clean-ups
 * (click rows over 400 days, logs over 14 days) delete, and `cleanup_count` is the separate read that says how much.
 */
final class RunNow {

	/** The background tasks `pass()` runs. */
	public const PASSES = array( 'amazon_import', 'price_refresh', 'link_check_pass', 'link_index_daily', 'genius_cleanup' );

	/** The clean-ups `cleanup()` runs. */
	public const CLEANUPS = array( 'click_retention', 'log_prune' );

	/** Links an Amazon import run takes (the batch size). */
	public const IMPORT_BATCH = 100;

	/** A guarded batch ran. */
	public const RAN = 'ran';

	/** Another batch holds the job's lock. */
	public const LOCKED = 'locked';

	/** The server is busier than the CPU threshold. */
	public const BUSY = 'busy';

	/** "Processes Execute Limit" is on and both slots are taken. */
	public const SLOTS_FULL = 'slots_full';

	/** The job's own run is going (the scheduled Amazon refresh): a pass by hand would overlap it, so it is left to cron. */
	public const RUNNING = 'running';

	/**
	 * Builds the runner.
	 *
	 * @param SettingsRepository     $settings         The site's settings.
	 * @param CpuGuard               $cpu              Whether the server is too busy.
	 * @param JobSlots               $slots            Processes Execute Limit.
	 * @param QueuedEvents           $events           What WP-Cron has queued (read only).
	 * @param AmazonImport           $import           The Amazon import.
	 * @param UpgradeLock            $import_lock      One import run at a time.
	 * @param AmazonImportState      $import_state     The import's batch figures.
	 * @param PriceRefreshService    $refresh          The scheduled Amazon refresh.
	 * @param LinkCheckService       $checks           The link check.
	 * @param UpgradeLock            $check_lock       One link check batch at a time.
	 * @param CheckPassRepository    $passes           The day's pass.
	 * @param LinkIndexRebuild       $rebuild          The link index's rebuild.
	 * @param RebuildStateRepository $index_state      Where the rebuild stands.
	 * @param UpgradeLock            $index_lock       One link index batch at a time.
	 * @param BackgroundJob          $index_job        Schedules a link index batch.
	 * @param GeniusCleanupService   $genius           The geni.us clean-up job.
	 * @param GeniusCleanupSchedule  $genius_schedule  When its next run is.
	 * @param UpgradeLock            $genius_lock      One geni.us clean-up run at a time (cron body and pass by hand).
	 * @param Closure(int): void     $genius_later     Queues a cron run below that product a short time later.
	 * @param ClickRetention         $retention        The 400-day rule.
	 * @param ClickCount             $clicks           Counts the rows it would remove.
	 * @param LogFiles               $logs             The stored logs.
	 * @param string                 $index_batch_hook The link index's batch event.
	 * @param string                 $genius_hook      The geni.us clean-up's event.
	 * @param Closure(): string      $today            The site day, "Y-m-d".
	 * @param Closure(): int         $now              The time now, as a Unix time.
	 */
	public function __construct(
		private SettingsRepository $settings,
		private CpuGuard $cpu,
		private JobSlots $slots,
		private QueuedEvents $events,
		private AmazonImport $import,
		private UpgradeLock $import_lock,
		private AmazonImportState $import_state,
		private PriceRefreshService $refresh,
		private LinkCheckService $checks,
		private UpgradeLock $check_lock,
		private CheckPassRepository $passes,
		private LinkIndexRebuild $rebuild,
		private RebuildStateRepository $index_state,
		private UpgradeLock $index_lock,
		private BackgroundJob $index_job,
		private GeniusCleanupService $genius,
		private GeniusCleanupSchedule $genius_schedule,
		private UpgradeLock $genius_lock,
		private Closure $genius_later,
		private ClickRetention $retention,
		private ClickCount $clicks,
		private LogFiles $logs,
		private string $index_batch_hook,
		private string $genius_hook,
		private Closure $today,
		private Closure $now,
	) {}

	/**
	 * One bounded pass of a background task.
	 *
	 * @param string $task One of PASSES.
	 * @return array{task: string, ran: bool, reason?: string, progress: array<string, mixed>}
	 * @throws InvalidArgumentException For a task that is not one of PASSES.
	 */
	public function pass( string $task ): array {
		return match ( $task ) {
			'amazon_import'    => $this->amazon_import(),
			'price_refresh'    => $this->price_refresh(),
			'link_check_pass'  => $this->link_check_pass(),
			'link_index_daily' => $this->link_index_daily(),
			'genius_cleanup'   => $this->genius_cleanup_pass(),
			default            => throw new InvalidArgumentException( 'Not a background task.' ),
		};
	}

	/**
	 * One Amazon import run, while Auto-Monetization is on, behind the import's lock: products for up to 100 Amazon links,
	 * the batch's figures kept for the status block. It stops after the current link when the setting goes off.
	 *
	 * @return array{task: string, ran: bool, reason?: string, progress: array<string, mixed>}
	 */
	public function amazon_import(): array {
		if ( ! $this->settings->get()->bool( 'auto_monetize_amazon' ) ) {
			return $this->answer( 'amazon_import', false, 'off', $this->import_figures() );
		}
		if ( ! $this->import_lock->acquire() ) {
			return $this->answer( 'amazon_import', false, self::LOCKED, $this->import_figures() );
		}
		$this->import_state->save( array( 'running' => true ) + $this->import_state->get() );
		$finished = false;
		try {
			$batch    = $this->import->run(
				self::IMPORT_BATCH,
				fn(): bool => $this->import_state->still_on(),
				function ( int $done, int $total ): void {
					// "Current batch: x / y" while the run goes (R29, R31; Task AM4).
					$this->import_state->save(
						array(
							'running'   => true,
							'total'     => $total,
							'completed' => $done,
						)
					);
				}
			);
			$finished = true;
		} finally {
			$this->import_lock->release();
			if ( ! $finished ) {
				// The run threw: it is not running any more (only this exception path stores anything new).
				$this->import_state->save( array( 'running' => false ) + $this->import_state->get() );
			}
		}
		$this->import_state->save(
			array(
				'running'   => false,
				'total'     => $batch['queued'],
				'completed' => $batch['done'],
			)
		);

		return $this->answer( 'amazon_import', true, null, $this->import_figures() + array( 'made' => $batch['made'] ) );
	}

	/**
	 * One link check batch, as its cron event runs it: behind the 60-second lock, the CPU guard and a job slot.
	 *
	 * @return string RAN, LOCKED, BUSY or SLOTS_FULL.
	 */
	public function link_check_batch(): string {
		return $this->guarded( $this->check_lock, array( $this->checks, 'run_batch' ) );
	}

	/**
	 * One link index batch, as its cron event runs it: behind the 60-second lock, the CPU guard and a job slot.
	 *
	 * @return string RAN, LOCKED, BUSY or SLOTS_FULL.
	 */
	public function link_index_batch(): string {
		return $this->guarded( $this->index_lock, array( $this->rebuild, 'next_batch' ) );
	}

	/**
	 * The link index's daily pass: rows of posts that are no longer indexed go, posts changed in the last day are indexed,
	 * and a running rebuild whose chain broke gets its batch back. It takes no lock, slot or CPU check, as its cron event.
	 *
	 * @return array{task: string, ran: bool, reason?: string, progress: array<string, mixed>}
	 */
	public function link_index_daily(): array {
		$this->rebuild->daily();
		if ( $this->index_state->get()->running() && array() === $this->events->queued( $this->index_batch_hook ) ) {
			$this->index_job->dispatch();
		}

		return $this->answer( 'link_index_daily', true, null, $this->rebuild_figures() );
	}

	/**
	 * One geni.us clean-up run, as its cron event runs it, below the product the queued run waits on (0 for the newest):
	 * the products whose Primary URL is a geni.us link are saved again, ten at a time; ten of them queue the next run.
	 * It runs behind the clean-up's lock, which a pass by hand also takes. When that lock is held (only a pass by hand
	 * holds it while the event runs, because WP-Cron has already removed the event) the run does not go on without it and
	 * does not lose the chain: it queues itself again, below the same product, a minute later (as the link check does on
	 * a busy server).
	 *
	 * @param int $before Go on below this product ID; 0 starts from the newest.
	 * @return int How many products the run went through (0 when it was put off).
	 */
	public function genius_cleanup( int $before ): int {
		$before = max( 0, $before );
		if ( ! $this->genius_lock->acquire() ) {
			( $this->genius_later )( $before );

			return 0;
		}
		try {
			return $this->genius->run( $before );
		} finally {
			$this->genius_lock->release();
		}
	}

	/**
	 * Deletes what a clean-up task covers, and says how many.
	 *
	 * @param string $task One of CLEANUPS.
	 * @return array{deleted: int} Rows of click days, or log files.
	 * @throws InvalidArgumentException For a task that is not one of CLEANUPS.
	 */
	public function cleanup( string $task ): array {
		$now = ( $this->now )();
		if ( 'click_retention' === $task ) {
			$count = $this->clicks->count_before( ClickRetention::cutoff( $now ) );
			$this->retention->run( $now );

			return array( 'deleted' => $count );
		}
		if ( 'log_prune' === $task ) {
			return array( 'deleted' => $this->logs->prune( $now ) );
		}

		throw new InvalidArgumentException( 'Not a clean-up task.' );
	}

	/**
	 * What a clean-up would delete, and nothing deleted: the same cut-off as `cleanup()`, read only (a COUNT of the click
	 * rows, the log files listed).
	 *
	 * @param string $task One of CLEANUPS.
	 * @return array{would_delete: int, files?: list<string>} `files` names the logs, for log_prune.
	 * @throws InvalidArgumentException For a task that is not one of CLEANUPS.
	 */
	public function cleanup_count( string $task ): array {
		$now = ( $this->now )();
		if ( 'click_retention' === $task ) {
			return array( 'would_delete' => $this->clicks->count_before( ClickRetention::cutoff( $now ) ) );
		}
		if ( 'log_prune' === $task ) {
			$files = $this->logs->expired( $now );

			return array(
				'would_delete' => count( $files ),
				'files'        => $files,
			);
		}

		throw new InvalidArgumentException( 'Not a clean-up task.' );
	}

	/**
	 * The scheduled Amazon refresh, while "Update Amazon pricing daily" is on: the hourly event's start when no run goes
	 * (the service keeps the quota reserve); while a run goes it answers `ran: false, reason: running` and leaves the run to
	 * its cron pass event.
	 *
	 * @return array{task: string, ran: bool, reason?: string, progress: array<string, mixed>}
	 */
	private function price_refresh(): array {
		if ( ! $this->refresh->enabled() ) {
			return $this->answer( 'price_refresh', false, 'off', $this->refresh->status() );
		}
		if ( $this->refresh->status()['running'] ) {
			// Its pass event goes on with the run; a pass by hand beside it could ask for the same rows twice.
			return $this->answer( 'price_refresh', false, self::RUNNING, $this->refresh->status() );
		}
		$this->refresh->tick();

		return $this->answer( 'price_refresh', true, null, $this->refresh->status() );
	}

	/**
	 * Starts today's link check pass when it has not started, and runs one batch of it, behind the batch's lock, the CPU
	 * guard and a job slot. Nothing is started when the batch cannot run.
	 *
	 * @return array{task: string, ran: bool, reason?: string, progress: array<string, mixed>}
	 */
	private function link_check_pass(): array {
		$status = $this->guarded(
			$this->check_lock,
			function (): void {
				$this->checks->start_pass( ( $this->today )() );
				$this->checks->run_batch();
			}
		);

		return $this->answer( 'link_check_pass', self::RAN === $status, self::RAN === $status ? null : $status, $this->pass_figures() );
	}

	/**
	 * One geni.us clean-up run, from the newest product or from where the queued run waits (that run is taken over, so
	 * the chain is not doubled), while "Keep Geni.us Formatting" is off, behind the clean-up's lock: while a run holds it
	 * (a cron run that WP-Cron has already taken off the queue) the answer is `locked` and nothing is changed. When the
	 * run throws, the run that was taken over is put back; and when a second queued run turned up meanwhile (a cron run
	 * that found the lock held), only the one lowest down stays.
	 *
	 * @return array{task: string, ran: bool, reason?: string, progress: array<string, mixed>}
	 * @throws Throwable Whatever the run threw, after the taken-over run is queued again.
	 */
	private function genius_cleanup_pass(): array {
		if ( $this->settings->get()->bool( 'keep_genius_formatting' ) ) {
			return $this->answer(
				'genius_cleanup',
				false,
				'off',
				array(
					'handled'         => 0,
					'next_run_queued' => false,
				)
			);
		}
		if ( ! $this->genius_lock->acquire() ) {
			return $this->answer(
				'genius_cleanup',
				false,
				self::LOCKED,
				array(
					'handled'         => 0,
					'next_run_queued' => array() !== $this->events->queued( $this->genius_hook ),
				)
			);
		}
		try {
			$waiting = $this->events->queued( $this->genius_hook );
			$before  = 0;
			if ( array() !== $waiting ) {
				$before = max( 0, (int) ( $waiting[0][0] ?? 0 ) );
				$this->genius_schedule->cancel();
			}
			try {
				$handled = $this->genius->run( $before );
			} catch ( Throwable $failed ) {
				if ( array() !== $waiting ) {
					$this->genius_schedule->next( $before );
				}

				throw $failed;
			}
			$this->keep_one_genius_run();
		} finally {
			$this->genius_lock->release();
		}

		return $this->answer(
			'genius_cleanup',
			true,
			null,
			array(
				'handled'         => $handled,
				'next_run_queued' => GeniusCleanupService::PER_RUN === $handled,
			)
		);
	}

	/**
	 * Two queued clean-up runs are two chains: keeps the one that goes on below the lowest product.
	 */
	private function keep_one_genius_run(): void {
		$queued = $this->events->queued( $this->genius_hook );
		if ( count( $queued ) < 2 ) {
			return;
		}
		$lowest = min( array_map( static fn( array $args ): int => max( 0, (int) ( $args[0] ?? 0 ) ), $queued ) );
		$this->genius_schedule->cancel();
		$this->genius_schedule->next( $lowest );
	}

	/**
	 * Runs work behind a job's lock, the CPU guard and a job slot.
	 *
	 * @param UpgradeLock       $lock The job's lock.
	 * @param callable(): mixed $work The batch.
	 * @return string RAN, LOCKED, BUSY or SLOTS_FULL.
	 */
	private function guarded( UpgradeLock $lock, callable $work ): string {
		if ( ! $lock->acquire() ) {
			return self::LOCKED;
		}
		try {
			if ( $this->cpu->busy() ) {
				return self::BUSY;
			}

			return $this->slots->run( $work ) ? self::RAN : self::SLOTS_FULL;
		} finally {
			$lock->release();
		}
	}

	/**
	 * An answer.
	 *
	 * @param string               $task     The task.
	 * @param bool                 $ran      Whether the pass ran.
	 * @param string|null          $reason   Why it did not.
	 * @param array<string, mixed> $progress Where the job stands.
	 * @return array{task: string, ran: bool, reason?: string, progress: array<string, mixed>}
	 */
	private function answer( string $task, bool $ran, ?string $reason, array $progress ): array {
		$answer = array(
			'task' => $task,
			'ran'  => $ran,
		);
		if ( null !== $reason ) {
			$answer['reason'] = $reason;
		}
		$answer['progress'] = $progress;

		return $answer;
	}

	/**
	 * The Amazon import's stored batch figures.
	 *
	 * @return array{running: bool, total: int, completed: int}
	 */
	private function import_figures(): array {
		$state = $this->import_state->get();

		return array(
			'running'   => (bool) ( $state['running'] ?? false ),
			'total'     => (int) ( $state['total'] ?? 0 ),
			'completed' => (int) ( $state['completed'] ?? 0 ),
		);
	}

	/**
	 * The link check pass's figures.
	 *
	 * @return array{date: string, total: int, checked: int, remaining: int}
	 */
	private function pass_figures(): array {
		$pass = $this->passes->get();

		return array(
			'date'      => $pass->date,
			'total'     => $pass->total,
			'checked'   => $pass->checked,
			'remaining' => count( $pass->queue ),
		);
	}

	/**
	 * The link index rebuild's figures.
	 *
	 * @return array{status: string, done: int, total: int}
	 */
	private function rebuild_figures(): array {
		$state = $this->index_state->get();

		return array(
			'status' => $state->status,
			'done'   => $state->done,
			'total'  => $state->total,
		);
	}
}
