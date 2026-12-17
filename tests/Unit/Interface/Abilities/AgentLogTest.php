<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Logs\Logger;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Interface\Abilities\AgentLog;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Tests\Unit\TestCase;
use Closure;
use RuntimeException;

/**
 * Phase A, Task AG3: every agent call leaves a line in the agent log, whether or not general logging is on.
 */
final class AgentLogTest extends TestCase {

	/** @var list<array{LogType, string, bool}> */
	public array $lines = array();

	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\Functions\when( '__' )->returnArg();
	}

	/** A log that writes nothing, for tests of other things. */
	public static function silent(): AgentLog {
		return new AgentLog(
			new class() implements Logger {
				public function write( LogType $type, string $message, bool $force = false ): void {}
			},
			static fn(): string => 'admin',
			static fn(): bool => true
		);
	}

	private function log( string $user = 'admin', bool $signed_in = true ): AgentLog {
		$test = $this;
		return new AgentLog(
			new class( $test ) implements Logger {
				public function __construct( private AgentLogTest $test ) {}
				public function write( LogType $type, string $message, bool $force = false ): void {
					$this->test->lines[] = array( $type, $message, $force );
				}
			},
			static fn(): string => $user,
			static fn(): bool => $signed_in
		);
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
		return new Ability( 'affibloom/get-system-status', 'Get system status', 'Gets it.', Category::System, Toolset::Admin, Annotations::read(), array(), array(), $permission, $execute );
	}

	public function test_a_success_is_logged(): void {
		$runner  = new Runner( self::agents( true ), $this->log() );
		$ability = self::ability( static fn(): bool => true, static fn(): array => array() );

		$runner->execute( $ability )( array( 'secret' => 'input' ) );

		$this->assertSame( array( array( LogType::Agent, 'admin affibloom/get-system-status ok', true ) ), $this->lines );
	}

	public function test_a_refusal_is_logged(): void {
		$runner  = new Runner( self::agents( true ), $this->log( 'editor' ) );
		$ability = self::ability( static fn(): bool => false, static fn(): array => array() );

		$this->assertFalse( $runner->permit( $ability )( null ) );

		$this->assertSame( array( array( LogType::Agent, 'editor affibloom/get-system-status refused permission', true ) ), $this->lines );
	}

	public function test_a_granted_permission_is_not_logged(): void {
		$runner  = new Runner( self::agents( true ), $this->log() );
		$ability = self::ability( static fn(): bool => true, static fn(): array => array() );

		$this->assertTrue( $runner->permit( $ability )( null ) );

		$this->assertSame( array(), $this->lines );
	}

	public function test_a_signed_out_refusal_is_not_logged(): void {
		$runner  = new Runner( self::agents( true ), $this->log( 'unknown', false ) );
		$ability = self::ability( static fn(): bool => false, static fn(): array => array() );

		$this->assertFalse( $runner->permit( $ability )( null ) );

		$this->assertSame( array(), $this->lines );
	}

	public function test_a_signed_out_granted_permission_is_not_logged(): void {
		$runner  = new Runner( self::agents( true ), $this->log( 'unknown', false ) );
		$ability = self::ability( static fn(): bool => true, static fn(): array => array() );

		$this->assertTrue( $runner->permit( $ability )( null ) );

		$this->assertSame( array(), $this->lines );
	}

	public function test_a_failure_is_logged_with_its_reason(): void {
		$runner  = new Runner( self::agents( true ), $this->log() );
		$ability = self::ability(
			static fn(): bool => true,
			static function (): array {
				throw new RuntimeException( 'db gone' );
			}
		);

		$result = $runner->execute( $ability )( array() );

		$this->assertSame( array( array( LogType::Agent, 'admin affibloom/get-system-status error RuntimeException: db gone', true ) ), $this->lines );
		$this->assertStringNotContainsString( 'db gone', $result->get_error_message() );
	}

	public function test_agents_off_is_logged(): void {
		$runner  = new Runner( self::agents( false ), $this->log() );
		$ability = self::ability( static fn(): bool => true, static fn(): array => array() );

		$runner->execute( $ability )( array() );

		$this->assertSame( array( array( LogType::Agent, 'admin affibloom/get-system-status refused affibloom_agents_off', true ) ), $this->lines );
	}

	private static function destructive( Closure $execute ): Ability {
		$schema = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'default'              => array(),
			'properties'           => array( 'confirm' => array( 'type' => 'boolean' ) ),
			'required'             => array( 'confirm' ),
		);
		return new Ability( 'affibloom/delete-thing', 'Delete thing', 'Deletes it.', Category::System, Toolset::Admin, new Annotations( false, true, false, false ), $schema, array(), static fn(): bool => true, $execute );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function unconfirmed(): array {
		return array(
			'false'         => array( array( 'confirm' => false ) ),
			'missing'       => array( array() ),
			'string "true"' => array( array( 'confirm' => 'true' ) ),
			'one'           => array( array( 'confirm' => 1 ) ),
		);
	}

	/**
	 * @dataProvider unconfirmed
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_a_destructive_ability_without_confirm_true_is_refused_and_logged( array $input ): void {
		$ran     = false;
		$ability = self::destructive(
			static function () use ( &$ran ): array {
				$ran = true;
				return array();
			}
		);

		$result = ( new Runner( self::agents( true ), $this->log() ) )->execute( $ability )( $input );

		$this->assertFalse( $ran );
		$this->assertSame( 'affibloom_confirm_required', $result->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
		$this->assertStringContainsString( '"confirm": true', $result->get_error_message() );
		$this->assertSame( array( array( LogType::Agent, 'admin affibloom/delete-thing refused affibloom_confirm_required', true ) ), $this->lines );
	}

	public function test_a_destructive_ability_with_confirm_true_runs(): void {
		$ability = self::destructive( static fn(): array => array( 'deleted' => 1 ) );

		$this->assertSame( array( 'deleted' => 1 ), ( new Runner( self::agents( true ), $this->log() ) )->execute( $ability )( array( 'confirm' => true ) ) );
		$this->assertSame( array( array( LogType::Agent, 'admin affibloom/delete-thing ok', true ) ), $this->lines );
	}

	public function test_agents_off_is_checked_before_confirm(): void {
		$result = ( new Runner( self::agents( false ), $this->log() ) )->execute( self::destructive( static fn(): array => array() ) )( array() );

		$this->assertSame( 'affibloom_agents_off', $result->get_error_code() );
	}

	public function test_a_read_ability_needs_no_confirm(): void {
		$ability = self::ability( static fn(): bool => true, static fn(): array => array( 'a' => 1 ) );

		$this->assertSame( array( 'a' => 1 ), ( new Runner( self::agents( true ), $this->log() ) )->execute( $ability )( array() ) );
	}

	private function failing_log(): AgentLog {
		return new AgentLog(
			new class() implements Logger {
				public function write( LogType $type, string $message, bool $force = false ): void {
					throw new RuntimeException( 'disk full' );
				}
			},
			static fn(): string => 'admin',
			static fn(): bool => true
		);
	}

	public function test_a_failing_log_write_does_not_change_the_result(): void {
		$runner  = new Runner( self::agents( true ), $this->failing_log() );
		$ability = self::ability( static fn(): bool => true, static fn(): array => array( 'a' => 1 ) );

		$this->assertSame( array( 'a' => 1 ), $runner->execute( $ability )( array() ) );
		$this->assertTrue( $runner->permit( $ability )( null ) );

		$denied = self::ability( static fn(): bool => false, static fn(): array => array() );
		$this->assertFalse( $runner->permit( $denied )( null ) );
	}

	public function test_a_long_reason_is_cut_and_whitespace_collapsed(): void {
		$this->log()->record( 'affibloom/x', 'error', str_repeat( "ab \n\t ", 400 ) );

		$line   = $this->lines[0][1];
		$detail = substr( $line, strlen( 'admin affibloom/x error ' ) );
		$this->assertSame( 300 + 1, mb_strlen( $detail ) );
		$this->assertStringEndsWith( '…', $detail );
		$this->assertStringNotContainsString( '  ', $detail );
	}

	public function test_a_short_reason_is_not_cut(): void {
		$this->log()->record( 'affibloom/x', 'error', 'a   b' );

		$this->assertSame( 'admin affibloom/x error a b', $this->lines[0][1] );
	}

	public function test_line_breaks_in_a_reason_or_login_cannot_start_a_new_line(): void {
		$this->log( "ad\nmin" )->record( 'affibloom/x', 'error', "Boom\r\nforged admin affibloom/x ok" );

		$this->assertStringNotContainsString( "\n", $this->lines[0][1] );
		$this->assertStringNotContainsString( "\r", $this->lines[0][1] );
		$this->assertSame( 'ad min affibloom/x error Boom forged admin affibloom/x ok', $this->lines[0][1] );
	}
}
