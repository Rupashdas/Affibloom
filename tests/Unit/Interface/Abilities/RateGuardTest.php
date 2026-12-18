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

	/** The guard's clock, which a test moves. */
	private static int $clock = self::NOW;

	/** The signed-in user. */
	private int $user = 7;

	/** @var array<string, mixed> The transients, by name. */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();
		self::$clock      = self::NOW;
		$this->user       = 7;
		$this->transients = array();
		Functions\when( '__' )->returnArg();
		Functions\when( '_n' )->alias( static fn( string $one, string $many, int $count ): string => 1 === $count ? $one : $many );
		Functions\when( 'get_current_user_id' )->alias( fn(): int => $this->user );
		Functions\when( 'get_transient' )->alias( fn( string $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $name, $value ): bool {
				$this->transients[ $name ] = $value;

				return true;
			}
		);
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
			new JobSlots( array( self::lock( $busy ), self::lock( $busy ) ), new InMemorySettingsRepository( array( 'process_limit' => $limit ) ) ),
			static fn(): int => self::$clock
		);
	}

	public function test_background_work_stops_at_the_reserve(): void {
		$refusal = self::guard( GuardedCatalog::RESERVE )->check( true, true );

		$this->assertNotNull( $refusal );
		$this->assertSame( 'affibloom_quota_low', $refusal->error_code );
		$this->assertSame( 429, $refusal->status );
	}

	public function test_background_work_stops_below_the_reserve(): void {
		$this->assertSame( 'affibloom_quota_low', self::guard( 0 )->check( true, true )?->error_code );
	}

	public function test_background_work_runs_one_call_above_the_reserve(): void {
		$this->assertNull( self::guard( GuardedCatalog::RESERVE + 1 )->check( true, true ) );
	}

	public function test_an_interactive_spender_is_refused_at_the_reserve(): void {
		$refusal = self::guard( GuardedCatalog::RESERVE )->check( true, false );

		$this->assertNotNull( $refusal );
		$this->assertSame( 'affibloom_quota_low', $refusal->error_code );
		$this->assertSame( 429, $refusal->status );
		$this->assertSame( 'affibloom_quota_low', self::guard( 0 )->check( true, false )?->error_code );
	}

	public function test_an_interactive_spender_runs_one_call_above_the_reserve(): void {
		$this->assertNull( self::guard( GuardedCatalog::RESERVE + 1 )->check( true, false ) );
	}

	public function test_a_call_that_may_not_spend_quota_runs_at_the_reserve(): void {
		// An update-product call that changes no link: its spends_quota_when is false, so the Runner asks with $spends_quota false.
		$this->assertNull( self::guard( GuardedCatalog::RESERVE )->check( false, false ) );
		$this->assertNull( self::guard( 0 )->check( false, false ) );
	}

	public function test_full_job_slots_refuse_background_work_with_429_busy(): void {
		$refusal = self::guard( GuardedCatalog::DAILY_LIMIT, true )->check( true, true );

		$this->assertNotNull( $refusal );
		$this->assertSame( 'affibloom_busy', $refusal->error_code );
		$this->assertSame( 429, $refusal->status );
	}

	public function test_the_quota_is_said_before_the_slots(): void {
		$this->assertSame( 'affibloom_quota_low', self::guard( 0, true )->check( true, true )?->error_code );
	}

	public function test_busy_slots_do_not_stop_a_person(): void {
		$this->assertNull( self::guard( GuardedCatalog::DAILY_LIMIT, true )->check( true, false ) );
	}

	public function test_with_the_limit_off_the_slots_are_never_full(): void {
		$this->assertNull( self::guard( GuardedCatalog::DAILY_LIMIT, true, false )->check( true, true ) );
	}

	public function test_a_new_day_has_the_whole_quota_again(): void {
		$ledger = new InMemoryRequestLedger( new RequestLog( '2020-01-01', GuardedCatalog::DAILY_LIMIT, 0.0, 0 ) );
		$guard  = new RateGuard( new GuardedCatalog( new FakeAmazonCatalog(), $ledger, static fn(): float => (float) self::NOW ), new JobSlots( array(), new InMemorySettingsRepository() ), static fn(): int => self::$clock );

		$this->assertNull( $guard->check( true, true ) );
	}

	public function test_thirty_calls_are_allowed_and_the_next_is_refused_with_retry_after(): void {
		$guard = self::guard( GuardedCatalog::DAILY_LIMIT );
		for ( $i = 0; $i < 30; ++$i ) {
			$this->assertNull( $guard->check( false, false ), "call $i" );
		}
		self::$clock += 20;

		$refusal = $guard->check( false, false );

		$this->assertNotNull( $refusal );
		$this->assertSame( 'affibloom_rate_limited', $refusal->error_code );
		$this->assertSame( 429, $refusal->status );
		$this->assertSame( array( 'retry_after' => 40 ), $refusal->data );
		$this->assertStringContainsString( '40', $refusal->getMessage() );
	}

	public function test_the_window_ends_sixty_seconds_after_the_first_call(): void {
		$guard = self::guard( GuardedCatalog::DAILY_LIMIT );
		for ( $i = 0; $i < 30; ++$i ) {
			$guard->check( false, false );
		}
		self::$clock += 59;
		$this->assertSame( 1, $guard->check( false, false )?->data['retry_after'] );

		self::$clock += 1;
		$this->assertNull( $guard->check( false, false ) );
		// A new window: the count starts again.
		for ( $i = 0; $i < 29; ++$i ) {
			$this->assertNull( $guard->check( false, false ) );
		}
		$this->assertSame( 'affibloom_rate_limited', $guard->check( false, false )?->error_code );
	}

	public function test_two_users_have_separate_counts(): void {
		$guard = self::guard( GuardedCatalog::DAILY_LIMIT );
		for ( $i = 0; $i < 30; ++$i ) {
			$guard->check( false, false );
		}
		$this->assertSame( 'affibloom_rate_limited', $guard->check( false, false )?->error_code );

		$this->user = 8;
		$this->assertNull( $guard->check( false, false ) );
	}

	public function test_a_refused_call_does_not_move_the_window(): void {
		$guard = self::guard( GuardedCatalog::DAILY_LIMIT );
		for ( $i = 0; $i < 30; ++$i ) {
			$guard->check( false, false );
		}
		self::$clock += 30;
		$this->assertSame( 30, $guard->check( false, false )?->data['retry_after'] );
		self::$clock += 10;
		$this->assertSame( 20, $guard->check( false, false )?->data['retry_after'] );
	}

	public function test_the_rate_limit_comes_before_the_quota_and_a_refused_quota_call_still_counts(): void {
		$guard = self::guard( 0 );
		for ( $i = 0; $i < 30; ++$i ) {
			$this->assertSame( 'affibloom_quota_low', $guard->check( true, false )?->error_code );
		}

		$this->assertSame( 'affibloom_rate_limited', $guard->check( true, false )?->error_code );
	}

	public function test_the_count_is_kept_in_a_transient_per_user(): void {
		self::guard( GuardedCatalog::DAILY_LIMIT )->check( false, false );

		$this->assertSame( array( 'affibloom_ability_rate_7' => array( 'start' => self::NOW, 'count' => 1 ) ), $this->transients );
	}
}
