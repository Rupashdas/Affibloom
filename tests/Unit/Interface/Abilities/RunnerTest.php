<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Logs\Logger;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\AgentLog;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Tests\Unit\TestCase;
use Closure;
use RuntimeException;
use WP_Error;

/**
 * Phase A, Task AG2: the Runner holds the agent switch and the error mapping between WordPress and an ability.
 */
final class RunnerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\Functions\when( '__' )->returnArg();
	}

	private static function agents( bool $on ): AgentSwitch {
		return new class( $on ) implements AgentSwitch {
			public function __construct( private bool $on ) {}
			public function on(): bool {
				return $this->on;
			}
		};
	}

	private static function ability( Closure $permission, Closure $execute ): Ability {
		return new Ability( 'affibloom/get-thing', 'Get thing', 'Gets a thing.', Category::System, Toolset::Admin, Annotations::read(), array(), array(), $permission, $execute );
	}

	public function test_agents_off_refuses_before_the_service(): void {
		$ability = self::ability(
			static fn(): bool => true,
			function (): array {
				$this->fail( 'The service ran with agents off.' );
			}
		);

		$result = ( new Runner( self::agents( false ), AgentLogTest::silent() ) )->execute( $ability )( array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_agents_off', $result->get_error_code() );
		$this->assertSame( array( 'status' => 403 ), $result->get_error_data() );
		$this->assertStringContainsString( 'Settings', $result->get_error_message() );
		$this->assertStringContainsString( 'AI agents', $result->get_error_message() );
	}

	public function test_agents_on_returns_the_abilitys_answer(): void {
		$received = null;
		$ability  = self::ability(
			static fn(): bool => true,
			static function ( array $input ) use ( &$received ): array {
				$received = $input;
				return array( 'ok' => true );
			}
		);
		$execute  = ( new Runner( self::agents( true ), AgentLogTest::silent() ) )->execute( $ability );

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

		$result = ( new Runner( self::agents( true ), AgentLogTest::silent() ) )->execute( $ability )( array() );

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

		$result = ( new Runner( self::agents( true ), AgentLogTest::silent() ) )->execute( $ability )( array() );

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

		( new Runner( self::agents( true ), $log ) )->execute( $ability )( array() );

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
		$permit  = ( new Runner( self::agents( false ), AgentLogTest::silent() ) )->permit( $ability );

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

		$result = ( new Runner( self::agents( true ), AgentLogTest::silent() ) )->execute( $ability )( $input );

		$this->assertSame( array(), $result );
		$this->assertSame( array(), $received );
	}

	public function test_a_call_with_no_argument_runs(): void {
		$ability = self::ability( static fn(): bool => true, static fn(): array => array( 'ok' => 1 ) );

		$this->assertSame( array( 'ok' => 1 ), ( new Runner( self::agents( true ), AgentLogTest::silent() ) )->execute( $ability )() );
	}

	public function test_a_php_error_is_also_hidden(): void {
		$ability = self::ability(
			static fn(): bool => true,
			static function (): array {
				throw new \TypeError( 'secret detail' );
			}
		);

		$result = ( new Runner( self::agents( true ), AgentLogTest::silent() ) )->execute( $ability )( array() );

		$this->assertSame( 'affibloom_failed', $result->get_error_code() );
		$this->assertStringNotContainsString( 'secret', $result->get_error_message() );
	}

	public function test_a_user_without_the_settings_capability_is_refused(): void {
		\Brain\Monkey\Functions\expect( 'current_user_can' )->once()->with( 'affibloom_settings' )->andReturn( false );
		$ability = ( new \Affibloom\Interface\Abilities\Definitions\SystemAbilities( static fn() => throw new \LogicException( 'no' ) ) )->abilities()[0];

		$this->assertFalse( ( new Runner( self::agents( true ), AgentLogTest::silent() ) )->permit( $ability )( null ) );
	}

	public function test_permit_does_not_consult_the_switch(): void {
		$ability = self::ability( static fn(): bool => true, static fn(): array => array() );
		$agents  = new class() implements AgentSwitch {
			public function on(): bool {
				throw new \LogicException( 'permit read the switch' );
			}
		};

		$this->assertTrue( ( new Runner( $agents, AgentLogTest::silent() ) )->permit( $ability )( array() ) );
	}
}
