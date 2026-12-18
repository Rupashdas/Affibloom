<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Jobs\JobSlots;
use Affibloom\Application\Upgrade\UpgradeLock;
use Affibloom\Domain\Amazon\RequestLog;
use Affibloom\Interface\Abilities\RateGuard;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\InMemoryRequestLedger;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG31: what the guard reads (the day's quota left, and whether both background slots are held) and which
 * calls it refuses.
 */
final class RateGuardTest extends TestCase {

	private const NOW = 1797588000;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
	}

	private static function lock( bool $held ): UpgradeLock {
		return new class( $held ) implements UpgradeLock {
			public function __construct( private bool $held ) {}
			public function acquire(): bool {
				throw new \LogicException( 'The guard must not take a slot.' );
			}
			public function release(): void {
				throw new \LogicException( 'The guard must not release a slot.' );
			}
			public function is_held(): bool {
				return $this->held;
			}
		};
	}

	/**
	 * @param int  $left  Item calls left today.
	 * @param bool $busy  Both slots held, with the limit on.
	 */
	private static function guard( int $left, bool $busy = false, bool $limit = true ): RateGuard {
		$ledger = new InMemoryRequestLedger( new RequestLog( gmdate( 'Y-m-d', self::NOW ), GuardedCatalog::DAILY_LIMIT - $left, 0.0, 0 ) );

		return new RateGuard(
			new GuardedCatalog( new FakeAmazonCatalog(), $ledger, static fn(): float => (float) self::NOW ),
			new JobSlots( array( self::lock( $busy ), self::lock( $busy ) ), new InMemorySettingsRepository( array( 'process_limit' => $limit ) ) )
		);
	}

	public function test_background_work_stops_at_the_reserve(): void {
		$refusal = self::guard( GuardedCatalog::RESERVE )->check( true );

		$this->assertNotNull( $refusal );
		$this->assertSame( 'affibloom_quota_low', $refusal->error_code );
		$this->assertSame( 429, $refusal->status );
	}

	public function test_background_work_stops_below_the_reserve(): void {
		$this->assertSame( 'affibloom_quota_low', self::guard( 0 )->check( true )?->error_code );
	}

	public function test_background_work_runs_one_call_above_the_reserve(): void {
		$this->assertNull( self::guard( GuardedCatalog::RESERVE + 1 )->check( true ) );
	}

	public function test_a_person_may_use_the_reserve(): void {
		$this->assertNull( self::guard( GuardedCatalog::RESERVE )->check( false ) );
		$this->assertNull( self::guard( 0 )->check( false ) );
	}

	public function test_full_job_slots_refuse_background_work_with_429_busy(): void {
		$refusal = self::guard( GuardedCatalog::DAILY_LIMIT, true )->check( true );

		$this->assertNotNull( $refusal );
		$this->assertSame( 'affibloom_busy', $refusal->error_code );
		$this->assertSame( 429, $refusal->status );
	}

	public function test_the_quota_is_said_before_the_slots(): void {
		$this->assertSame( 'affibloom_quota_low', self::guard( 0, true )->check( true )?->error_code );
	}

	public function test_busy_slots_do_not_stop_a_person(): void {
		$this->assertNull( self::guard( GuardedCatalog::DAILY_LIMIT, true )->check( false ) );
	}

	public function test_with_the_limit_off_the_slots_are_never_full(): void {
		$this->assertNull( self::guard( GuardedCatalog::DAILY_LIMIT, true, false )->check( true ) );
	}

	public function test_a_new_day_has_the_whole_quota_again(): void {
		$ledger = new InMemoryRequestLedger( new RequestLog( '2020-01-01', GuardedCatalog::DAILY_LIMIT, 0.0, 0 ) );
		$guard  = new RateGuard( new GuardedCatalog( new FakeAmazonCatalog(), $ledger, static fn(): float => (float) self::NOW ), new JobSlots( array(), new InMemorySettingsRepository() ) );

		$this->assertNull( $guard->check( true ) );
	}
}
