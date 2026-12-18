<?php
namespace Affibloom\Tests\Unit\Interface\Cron;

use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Domain\LinkIndex\RebuildState;
use Affibloom\Domain\LinkIndex\RebuildStateRepository;
use Affibloom\Interface\Cron\LinkIndexCron;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use ReflectionClass;

/**
 * Task 37A, finding S4: the catch-up runs on admin_init, which WordPress also fires for a visitor's admin-ajax.php and
 * admin-post.php requests. It is the administrator's page load moving their rebuild on (Task 35F), so a request
 * without Affibloom's capability runs no batch and reads nothing.
 */
final class LinkIndexCronTest extends TestCase {

	public function test_a_request_without_the_capability_runs_no_batch(): void {
		Functions\expect( 'current_user_can' )->once()->with( 'affibloom_products' )->andReturn( false );
		Functions\expect( 'wp_next_scheduled' )->never();
		// Built without its parts: any use of one (the state, the job, the settings) would fail the test.
		$cron = ( new ReflectionClass( LinkIndexCron::class ) )->newInstanceWithoutConstructor();

		$cron->catch_up();

		self::assertTrue( true, 'returned before touching the queue' );
	}

	/**
	 * Staging, 2026-12-02: the first batch's cron request died, leaving the rebuild "running" with no batch queued;
	 * with WP-Cron on, nothing brought it back before the daily pass. An administrator's page load now does, once.
	 */
	public function test_a_lost_chain_gets_its_batch_back_with_wp_cron_on(): void {
		self::assertFalse( defined( 'DISABLE_WP_CRON' ), 'WP-Cron is on in this test' );
		Functions\when( 'current_user_can' )->justReturn( true );
		$queued = false;
		Functions\when( 'wp_next_scheduled' )->alias( static function () use ( &$queued ) {
			return $queued ? time() : false;
		} );
		$job  = new class( $queued ) implements BackgroundJob {
			public int $dispatched = 0;
			/** @param bool $queued Whether a batch waits. */
			public function __construct( private bool &$queued ) {}
			public function dispatch( int $delay = 0 ): void {
				++$this->dispatched;
				$this->queued = true;
			}
		};
		$cron = self::cron( new RebuildState( RebuildState::RUNNING, RebuildState::FULL, 0, 200, '2026-12-01 21:37:43' ), $job );

		$cron->catch_up();
		$cron->catch_up();

		self::assertSame( 1, $job->dispatched, 'one batch queued, then the chain is whole' );

		$idle = self::cron( new RebuildState(), $job );
		$queued = false;
		$idle->catch_up();
		self::assertSame( 1, $job->dispatched, 'no rebuild running: nothing queued' );
	}

	/**
	 * Phase A, Task AG49 (characterization): the start hook begins a background rebuild, and a second start while one runs
	 * changes nothing. (The batches are pinned by LinkIndexerTest.)
	 */
	public function test_the_start_hook_starts_a_rebuild_once(): void {
		$kit  = new \Affibloom\Tests\Unit\Fakes\LinkIndexKit();
		$cron = ( new ReflectionClass( LinkIndexCron::class ) )->newInstanceWithoutConstructor();
		( new ReflectionClass( LinkIndexCron::class ) )->getProperty( 'rebuild' )->setValue( $cron, $kit->rebuild() );

		$cron->start();
		self::assertSame( array( RebuildState::RUNNING, 2, 1 ), array( $kit->state->status, $kit->state->total, $kit->dispatched ) );
		$cron->start();
		self::assertSame( 1, $kit->dispatched, 'A second start while one runs queues nothing' );
		self::assertSame( array(), $kit->rows->calls, 'Starting indexes no post' );
	}

	/**
	 * The module with only the parts the catch-up uses.
	 *
	 * @param RebuildState  $state The rebuild's state.
	 * @param BackgroundJob $job   The batch's job.
	 */
	private static function cron( RebuildState $state, BackgroundJob $job ): LinkIndexCron {
		$repo = new class( $state ) implements RebuildStateRepository {
			public function __construct( private RebuildState $state ) {}
			public function get(): RebuildState {
				return $this->state;
			}
			public function save( RebuildState $state ): void {
				$this->state = $state;
			}
		};
		$class = new ReflectionClass( LinkIndexCron::class );
		$cron  = $class->newInstanceWithoutConstructor();
		$class->getProperty( 'state' )->setValue( $cron, $repo );
		$class->getProperty( 'job' )->setValue( $cron, $job );

		return $cron;
	}
}
