<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Logs\Logger;
use Affibloom\Application\Products\ProductNotFound;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\AgentLog;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Jobs\JobSlots;
use Affibloom\Application\Upgrade\UpgradeLock;
use Affibloom\Domain\Amazon\RequestLog;
use Affibloom\Interface\Abilities\RateGuard;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\InMemoryRequestLedger;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\TestCase;
use Closure;
use RuntimeException;
use WP_Error;

/**
 * Phase A, Task AG2: the Runner holds the confirmation rule and the error mapping between WordPress and an ability.
 */
final class RunnerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\Functions\when( '__' )->returnArg();
	}

	/** The write abilities' output schema: what a preview and `execute` may answer. */
	private const OUTPUT = array(
		'type'                 => 'object',
		'additionalProperties' => false,
		'properties'           => array(
			'done'         => array( 'type' => 'boolean' ),
			'would_remove' => array( 'type' => 'integer' ),
			'dry_run'      => array( 'type' => 'boolean' ),
		),
	);

	private static function ability( Closure $permission, Closure $execute ): Ability {
		return new Ability( 'affibloom/get-thing', 'Get thing', 'Gets a thing.', Category::System, Annotations::read(), array(), array(), $permission, $execute );
	}

	public function test_an_ability_runs_with_no_switch_option_at_all(): void {
		// No option is read: there is no agent switch, so a fresh site with no Affibloom option runs an ability.
		\Brain\Monkey\Functions\expect( 'get_option' )->never();
		\Brain\Monkey\Functions\expect( 'get_site_option' )->never();
		$ability = self::ability( static fn(): bool => true, static fn(): array => array( 'ok' => true ) );

		$this->assertSame( array( 'ok' => true ), ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array() ) );
	}

	public function test_it_returns_the_abilitys_answer(): void {
		$received = null;
		$ability  = self::ability(
			static fn(): bool => true,
			static function ( array $input ) use ( &$received ): array {
				$received = $input;
				return array( 'ok' => true );
			}
		);
		$execute  = ( new Runner( AgentLogTest::silent() ) )->execute( $ability );

		$this->assertSame( array( 'ok' => true ), $execute( null ) );
		$this->assertSame( array(), $received );
		$execute( array( 'a' => 1 ) );
		$this->assertSame( array( 'a' => 1 ), $received );
	}

	public function test_a_thrown_error_becomes_affibloom_failed(): void {
		$ability = self::ability(
			static fn(): bool => true,
			static function (): array {
				throw new RuntimeException( 'db gone' );
			}
		);

		$result = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_failed', $result->get_error_code() );
		$this->assertSame( array( 'status' => 500 ), $result->get_error_data() );
		$this->assertStringNotContainsString( 'db gone', $result->get_error_message() );
	}

	public function test_an_ability_failure_reaches_the_agent_with_its_code_and_status(): void {
		$ability = self::ability(
			static fn(): bool => true,
			static function (): array {
				throw new AbilityFailure( 'affibloom_not_found', 'This group does not exist.', 404, array( 'id' => 7 ) );
			}
		);

		$result = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_not_found', $result->get_error_code() );
		$this->assertSame( 'This group does not exist.', $result->get_error_message() );
		$this->assertSame(
			array(
				'id'     => 7,
				'status' => 404,
			),
			$result->get_error_data()
		);
	}

	public function test_an_ability_failure_is_logged_as_a_refusal(): void {
		$lines   = array();
		$log     = new AgentLog(
			new class( $lines ) implements Logger {
				public function __construct( private array &$lines ) {}
				public function write( LogType $type, string $message, bool $force = false ): void {
					$this->lines[] = $message;
				}
			},
			static fn(): string => 'admin',
			static fn(): bool => true
		);
		$ability = self::ability(
			static fn(): bool => true,
			static function (): array {
				throw new AbilityFailure( 'affibloom_not_found', 'This group does not exist.', 404 );
			}
		);

		( new Runner( $log ) )->execute( $ability )( array() );

		$this->assertSame( array( 'admin affibloom/get-thing refused affibloom_not_found' ), $lines );
	}

	public function test_permit_passes_the_input_through(): void {
		$seen    = null;
		$ability = self::ability(
			static function ( array $input ) use ( &$seen ): bool {
				$seen = $input;
				return array() === $input;
			},
			static fn(): array => array()
		);
		$permit  = ( new Runner( AgentLogTest::silent() ) )->permit( $ability );

		$this->assertTrue( $permit( null ) );
		$this->assertFalse( $permit( array( 'x' => 1 ) ) );
		$this->assertSame( array( 'x' => 1 ), $seen );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function inputs(): array {
		return array(
			'null'        => array( null ),
			'empty array' => array( array() ),
			'string'      => array( 'x' ),
			'integer'     => array( 5 ),
			'false'       => array( false ),
			'object'      => array( new \stdClass() ),
		);
	}

	/**
	 * @dataProvider inputs
	 *
	 * @param mixed $input What the caller passed.
	 */
	public function test_an_input_that_is_not_filled_runs_with_an_empty_array( mixed $input ): void {
		$received = 'unset';
		$ability  = self::ability(
			static fn(): bool => true,
			static function ( array $in ) use ( &$received ): array {
				$received = $in;
				return array();
			}
		);

		$result = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( $input );

		$this->assertSame( array(), $result );
		$this->assertSame( array(), $received );
	}

	public function test_a_call_with_no_argument_runs(): void {
		$ability = self::ability( static fn(): bool => true, static fn(): array => array( 'ok' => 1 ) );

		$this->assertSame( array( 'ok' => 1 ), ( new Runner( AgentLogTest::silent() ) )->execute( $ability )() );
	}

	public function test_a_php_error_is_also_hidden(): void {
		$ability = self::ability(
			static fn(): bool => true,
			static function (): array {
				throw new \TypeError( 'secret detail' );
			}
		);

		$result = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array() );

		$this->assertSame( 'affibloom_failed', $result->get_error_code() );
		$this->assertStringNotContainsString( 'secret', $result->get_error_message() );
	}

	public function test_a_user_without_the_settings_capability_is_refused(): void {
		\Brain\Monkey\Functions\expect( 'current_user_can' )->once()->with( 'affibloom_settings' )->andReturn( false );
		$ability = ( new \Affibloom\Interface\Abilities\Definitions\SystemAbilities( static fn() => throw new \LogicException( 'no' ) ) )->abilities()[0];

		$this->assertFalse( ( new Runner( AgentLogTest::silent() ) )->permit( $ability )( null ) );
	}

	/**
	 * A write with the given policy; `$writes` counts how often `execute` ran, `$previews` how often `preview` did.
	 *
	 * @param Confirm      $policy The confirm policy.
	 * @param Closure|null $check  The `confirm_check`.
	 * @param Closure|null $preview The `preview`.
	 */
	private static function write( Confirm $policy, ?Closure $check, ?Closure $preview, int &$writes, string $key = 'would_remove' ): Ability {
		return new Ability(
			'affibloom/set-things',
			'Set things',
			'Sets things.',
			Category::System,
			new Annotations( false, false, false, false ),
			array(),
			array(),
			static fn(): bool => true,
			static function () use ( &$writes ): array {
				++$writes;
				return array( 'done' => true );
			},
			array(),
			array(),
			$policy,
			$check,
			$key,
			$preview
		);
	}

	public function test_a_dry_run_calls_preview_and_never_execute(): void {
		$writes   = 0;
		$previews = 0;
		$ability  = self::write(
			Confirm::Always,
			null,
			static function ( array $input ) use ( &$previews ): array {
				++$previews;
				return array( 'would_remove' => 3 );
			},
			$writes
		);

		$answer = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array( 'dry_run' => true ) );

		$this->assertSame(
			array(
				'would_remove' => 3,
				'dry_run'      => true,
			),
			$answer
		);
		$this->assertSame( array(), OutputSchema::violations( self::OUTPUT, $answer ) );
		$this->assertSame( 1, $previews );
		$this->assertSame( 0, $writes );
	}

	public function test_a_dry_run_needs_no_confirm(): void {
		foreach ( array( Confirm::Always, Confirm::When ) as $policy ) {
			$writes  = 0;
			$ability = self::write( $policy, static fn(): array => array( array( 'id' => 1 ) ), static fn(): array => array( 'would_remove' => 1 ), $writes );

			$answer = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array( 'dry_run' => true ) );

			$this->assertIsArray( $answer );
			$this->assertTrue( $answer['dry_run'] );
			$this->assertSame( array(), OutputSchema::violations( self::OUTPUT, $answer ) );
			$this->assertSame( 0, $writes );
		}
	}

	public function test_dry_run_wins_over_confirm(): void {
		$writes  = 0;
		$ability = self::write( Confirm::Always, null, static fn(): array => array( 'would_remove' => 2 ), $writes );

		$answer = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )(
			array(
				'dry_run' => true,
				'confirm' => true,
			)
		);

		$this->assertSame( 0, $writes );
		$this->assertSame( array(), OutputSchema::violations( self::OUTPUT, $answer ) );
		$this->assertTrue( $answer['dry_run'] );
	}

	public function test_a_dry_run_is_logged_as_ok_with_its_detail(): void {
		$lines   = array();
		$log     = new AgentLog(
			new class( $lines ) implements Logger {
				public function __construct( private array &$lines ) {}
				public function write( LogType $type, string $message, bool $force = false ): void {
					$this->lines[] = $message;
				}
			},
			static fn(): string => 'admin',
			static fn(): bool => true
		);
		$writes  = 0;
		$ability = self::write( Confirm::Always, null, static fn(): array => array(), $writes );

		( new Runner( $log ) )->execute( $ability )( array( 'dry_run' => true ) );

		$this->assertSame( array( 'admin affibloom/set-things ok dry_run' ), $lines );
	}

	public function test_always_without_confirm_writes_nothing(): void {
		foreach ( array( array(), array( 'confirm' => false ), array( 'confirm' => null ), array( 'dry_run' => false ) ) as $input ) {
			$writes  = 0;
			$ability = self::write( Confirm::Always, null, null, $writes );

			$result = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( $input );

			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'affibloom_confirm_required', $result->get_error_code() );
			$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
			$this->assertSame( 0, $writes );
		}
	}

	public function test_always_with_confirm_true_runs(): void {
		$writes  = 0;
		$ability = self::write( Confirm::Always, null, null, $writes );

		$this->assertSame( array( 'done' => true ), ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array( 'confirm' => true ) ) );
		$this->assertSame( 1, $writes );
	}

	public function test_always_refusal_carries_the_preview_figures(): void {
		$writes  = 0;
		$ability = self::write( Confirm::Always, null, static fn(): array => array( 'would_change' => 42 ), $writes );

		$result = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array() );

		$this->assertSame( 'affibloom_confirm_required', $result->get_error_code() );
		$this->assertSame(
			array(
				'would_change' => 42,
				'status'       => 400,
			),
			$result->get_error_data()
		);
		$this->assertSame( 0, $writes );
	}

	public function test_when_with_an_empty_list_needs_no_confirm(): void {
		$writes  = 0;
		$ability = self::write( Confirm::When, static fn(): array => array(), null, $writes );

		$this->assertSame( array( 'done' => true ), ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array() ) );
		$this->assertSame( 1, $writes );
	}

	public function test_when_refusal_lists_the_items_and_writes_nothing(): void {
		$writes  = 0;
		$items   = array(
			array( 'id' => 7 ),
			array( 'id' => 9 ),
		);
		$ability = self::write( Confirm::When, static fn(): array => $items, null, $writes, 'would_change' );

		$result = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array() );

		$this->assertSame( 'affibloom_confirm_required', $result->get_error_code() );
		$this->assertSame(
			array(
				'would_change' => $items,
				'status'       => 400,
			),
			$result->get_error_data()
		);
		$this->assertSame( 0, $writes );
	}

	public function test_when_with_confirm_true_runs_without_asking_the_check(): void {
		$writes  = 0;
		$ability = self::write(
			Confirm::When,
			static function (): array {
				throw new \LogicException( 'not asked' );
			},
			null,
			$writes
		);

		$this->assertSame( array( 'done' => true ), ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array( 'confirm' => true ) ) );
	}

	public function test_a_dry_run_without_a_preview_is_refused_and_writes_nothing(): void {
		// The schema leaves dry_run out of an ability with no preview, so the Runner should never see it. If it does, it refuses
		// with a 400 and runs nothing, rather than writing for a caller who asked only to look.
		foreach ( array( Confirm::Never, Confirm::Always ) as $policy ) {
			$writes  = 0;
			$ability = self::write( $policy, null, null, $writes );

			$result = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )(
				array(
					'dry_run' => true,
					'confirm' => true,
				)
			);

			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'affibloom_invalid_input', $result->get_error_code() );
			$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
			$this->assertSame( 0, $writes );
		}
	}

	public function test_a_dry_run_that_is_not_a_boolean_is_refused_and_writes_nothing(): void {
		foreach ( array( 'true', 'false', 1, 0, array() ) as $value ) {
			$writes  = 0;
			$ability = self::write( Confirm::Never, null, static fn(): array => array(), $writes );

			$result = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array( 'dry_run' => $value ) );

			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'affibloom_invalid_input', $result->get_error_code() );
			$this->assertSame( 'dry_run and confirm must be JSON true or false.', $result->get_error_message() );
			$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
			$this->assertSame( 0, $writes );
		}
	}

	public function test_a_confirm_that_is_not_a_boolean_is_refused_and_writes_nothing(): void {
		foreach ( array( 'true', 'false', 1, 0, array( 'x' ) ) as $value ) {
			foreach ( array( Confirm::Always, Confirm::When ) as $policy ) {
				$writes  = 0;
				$ability = self::write( $policy, static fn(): array => array( array( 'id' => 1 ) ), null, $writes );

				$result = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array( 'confirm' => $value ) );

				$this->assertInstanceOf( WP_Error::class, $result );
				$this->assertSame( 'affibloom_invalid_input', $result->get_error_code() );
				$this->assertSame( 'dry_run and confirm must be JSON true or false.', $result->get_error_message() );
				$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
				$this->assertSame( 0, $writes );
			}
		}
	}

	public function test_a_policy_never_ignores_destructive_and_runs(): void {
		$writes  = 0;
		$ability = new Ability(
			'affibloom/set-things',
			'Set things',
			'Sets things.',
			Category::System,
			new Annotations( false, true, false, false ),
			array(),
			self::OUTPUT,
			static fn(): bool => true,
			static function () use ( &$writes ): array {
				++$writes;
				return array( 'done' => true );
			}
		);

		$this->assertSame( array( 'done' => true ), ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array() ) );
		$this->assertSame( 1, $writes );
	}

	public function test_a_throwing_confirm_check_runs_nothing_and_answers_failed(): void {
		$writes  = 0;
		$ability = self::write(
			Confirm::When,
			static function (): array {
				throw new RuntimeException( 'check broke' );
			},
			null,
			$writes
		);

		$result = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_failed', $result->get_error_code() );
		$this->assertSame( 0, $writes );
	}

	public function test_a_throwing_preview_on_an_always_refusal_runs_nothing(): void {
		$writes  = 0;
		$ability = self::write(
			Confirm::Always,
			null,
			static function (): array {
				throw new RuntimeException( 'preview broke' );
			},
			$writes
		);

		$result = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_failed', $result->get_error_code() );
		$this->assertSame( 0, $writes );
	}

	public function test_a_plain_invalid_argument_answers_failed_and_is_logged_with_its_class(): void {
		$lines   = array();
		$log     = new AgentLog(
			new class( $lines ) implements Logger {
				public function __construct( private array &$lines ) {}
				public function write( LogType $type, string $message, bool $force = false ): void {
					$this->lines[] = $message;
				}
			},
			static fn(): string => 'admin',
			static fn(): bool => true
		);
		$ability = self::ability(
			static fn(): bool => true,
			static function (): array {
				throw new \InvalidArgumentException( 'name: required' );
			}
		);

		$result = ( new Runner( $log ) )->execute( $ability )( array() );

		$this->assertSame( 'affibloom_failed', $result->get_error_code() );
		$this->assertSame( array( 'status' => 500 ), $result->get_error_data() );
		$this->assertSame( array( 'admin affibloom/get-thing error InvalidArgumentException: name: required' ), $lines );
	}

	public function test_an_exception_the_rest_layer_answers_keeps_its_code_and_status(): void {
		$ability = self::ability(
			static fn(): bool => true,
			static function (): array {
				throw new ProductNotFound();
			}
		);

		$result = ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( array() );

		$this->assertSame( 'affibloom_not_found', $result->get_error_code() );
		$this->assertSame( array( 'status' => 404 ), $result->get_error_data() );
	}

	/**
	 * A quota-spending write with a preview.
	 *
	 * @param bool $background Whether the ability is background work.
	 * @param int  $writes     Counts runs of `execute`.
	 */
	private static function spender( bool $background, int &$writes ): Ability {
		return new Ability(
			'affibloom/spend-things',
			'Spend things',
			'Spends quota.',
			Category::System,
			new Annotations( false, false, false, true ),
			array(),
			array(),
			static fn(): bool => true,
			static function () use ( &$writes ): array {
				++$writes;
				return array( 'done' => true );
			},
			array(),
			array(),
			Confirm::Never,
			null,
			'would_remove',
			static fn(): array => array( 'would_remove' => 1 ),
			true,
			$background
		);
	}

	/**
	 * A runner whose guard sees this much quota left today and these job slots.
	 *
	 * @param int  $left Item calls left today.
	 * @param bool $busy Both background slots held, with the limit on.
	 */
	private static function guarded( int $left, bool $busy = false ): Runner {
		$ledger = new InMemoryRequestLedger( new RequestLog( gmdate( 'Y-m-d', 1797588000 ), GuardedCatalog::DAILY_LIMIT - $left, 0.0, 0 ) );
		$lock   = new class( $busy ) implements UpgradeLock {
			public function __construct( private bool $held ) {}
			public function acquire(): bool {
				return ! $this->held;
			}
			public function release(): void {}
			public function is_held(): bool {
				return $this->held;
			}
		};
		$guard  = new RateGuard(
			new GuardedCatalog( new FakeAmazonCatalog(), $ledger, static fn(): float => 1797588000.0 ),
			new JobSlots( array( $lock, $lock ), new InMemorySettingsRepository( array( 'process_limit' => true ) ) )
		);

		return new Runner( AgentLogTest::silent(), static fn(): RateGuard => $guard );
	}

	public function test_a_background_spender_at_the_reserve_is_refused_and_execute_is_not_called(): void {
		$writes = 0;

		$result = self::guarded( GuardedCatalog::RESERVE )->execute( self::spender( true, $writes ) )( array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_quota_low', $result->get_error_code() );
		$this->assertSame( array( 'status' => 429 ), $result->get_error_data() );
		$this->assertSame( 0, $writes );
	}

	public function test_an_interactive_spender_at_the_reserve_runs(): void {
		$writes = 0;

		$result = self::guarded( GuardedCatalog::RESERVE )->execute( self::spender( false, $writes ) )( array() );

		$this->assertSame( array( 'done' => true ), $result );
		$this->assertSame( 1, $writes );
	}

	public function test_busy_job_slots_refuse_and_execute_is_not_called(): void {
		$writes = 0;

		$result = self::guarded( GuardedCatalog::DAILY_LIMIT, true )->execute( self::spender( true, $writes ) )( array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_busy', $result->get_error_code() );
		$this->assertSame( array( 'status' => 429 ), $result->get_error_data() );
		$this->assertSame( 0, $writes );
	}

	public function test_a_dry_run_skips_the_guard(): void {
		$writes = 0;

		$result = self::guarded( 0, true )->execute( self::spender( true, $writes ) )( array( 'dry_run' => true ) );

		$this->assertSame(
			array(
				'would_remove' => 1,
				'dry_run'      => true,
			),
			$result
		);
		$this->assertSame( 0, $writes );
	}

	public function test_an_ability_that_spends_no_quota_is_never_guarded(): void {
		$writes = 0;

		$result = self::guarded( 0, true )->execute( self::write( Confirm::Never, null, null, $writes ) )( array() );

		$this->assertSame( array( 'done' => true ), $result );
		$this->assertSame( 1, $writes );
	}

	public function test_a_refusal_is_asked_after_confirm_is_settled(): void {
		$writes  = 0;
		$ability = new Ability(
			'affibloom/spend-things',
			'Spend things',
			'Spends quota.',
			Category::System,
			new Annotations( false, true, false, true ),
			array(),
			array(),
			static fn(): bool => true,
			static function () use ( &$writes ): array {
				++$writes;
				return array( 'done' => true );
			},
			array(),
			array(),
			Confirm::Always,
			null,
			'would_remove',
			null,
			true,
			true
		);

		$result = self::guarded( 0 )->execute( $ability )( array() );

		$this->assertSame( 'affibloom_confirm_required', $result->get_error_code() );
		$this->assertSame( 0, $writes );
	}

	public function test_the_guard_is_built_only_when_a_spender_runs(): void {
		$built  = 0;
		$writes = 0;
		$runner = new Runner(
			AgentLogTest::silent(),
			static function () use ( &$built ): RateGuard {
				++$built;
				throw new RuntimeException( 'not needed' );
			}
		);
		$runner->execute( self::write( Confirm::Never, null, null, $writes ) )( array() );
		$runner->permit( self::spender( true, $writes ) )( array() );
		$runner->execute( self::spender( true, $writes ) )( array( 'dry_run' => true ) );

		$this->assertSame( 0, $built );
	}

	public function test_a_spender_without_a_guard_is_refused_and_execute_is_not_called(): void {
		$writes = 0;

		$result = ( new Runner( AgentLogTest::silent() ) )->execute( self::spender( false, $writes ) )( array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_failed', $result->get_error_code() );
		$this->assertSame( array( 'status' => 503 ), $result->get_error_data() );
		$this->assertSame( 0, $writes );
	}
}
