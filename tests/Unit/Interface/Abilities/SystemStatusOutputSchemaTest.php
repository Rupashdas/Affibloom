<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Interface\Abilities\Definitions\SystemAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Application\Shell\SystemStatusTest;
use Affibloom\Tests\Unit\TestCase;

/**
 * Phase A, Task AG2: what get-system-status returns matches its own output_schema, key by key and type by type.
 */
final class SystemStatusOutputSchemaTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\Functions\when( '__' )->returnArg();
	}

	public function test_the_answer_matches_the_output_schema(): void {
		$ability = ( new SystemAbilities( static fn() => SystemStatusTest::status( '8.3.1', 'done' ) ) )->abilities()[0];
		$agents  = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};

		$answer = ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $ability )( null );

		$this->assertIsArray( $answer );
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer, '$' ) );
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), array_keys( $answer ) );
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), $ability->output_schema['required'] );
	}

	public function test_the_checker_catches_a_drifted_field(): void {
		$ability             = ( new SystemAbilities( static fn() => SystemStatusTest::status( '8.3.1' ) ) )->abilities()[0];
		$answer              = ( $ability->execute )( array() );
		$answer['tour_done'] = 'yes';
		unset( $answer['setup'] );
		$answer['extra'] = 1;

		$this->assertCount( 3, OutputSchema::violations( $ability->output_schema, $answer, '$' ) );
	}
}
