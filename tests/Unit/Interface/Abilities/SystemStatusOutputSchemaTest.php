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

	private static function violations( array $schema, mixed $value, string $path ): array {
		$errors = array();
		$types  = array(
			'string'  => 'is_string',
			'boolean' => 'is_bool',
			'integer' => 'is_int',
			'number'  => 'is_numeric',
			'array'   => 'is_array',
			'object'  => 'is_array',
		);
		$type   = $schema['type'];
		if ( ! $types[ $type ]( $value ) ) {
			return array( "{$path}: expected {$type}, got " . get_debug_type( $value ) );
		}
		if ( 'object' === $type ) {
			foreach ( $schema['required'] ?? array() as $key ) {
				if ( ! array_key_exists( $key, $value ) ) {
					$errors[] = "{$path}.{$key}: missing";
				}
			}
			foreach ( $value as $key => $item ) {
				if ( ! isset( $schema['properties'][ $key ] ) ) {
					$errors[] = "{$path}.{$key}: not in the schema";
					continue;
				}
				$errors = array_merge( $errors, self::violations( $schema['properties'][ $key ], $item, "{$path}.{$key}" ) );
			}
		}
		if ( 'array' === $type ) {
			if ( ! array_is_list( $value ) ) {
				$errors[] = "{$path}: not a list";
			}
			foreach ( $value as $i => $item ) {
				$errors = array_merge( $errors, self::violations( $schema['items'], $item, "{$path}[{$i}]" ) );
			}
		}

		return $errors;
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
		$this->assertSame( array(), self::violations( $ability->output_schema, $answer, '$' ) );
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), array_keys( $answer ) );
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), $ability->output_schema['required'] );
	}

	public function test_the_checker_catches_a_drifted_field(): void {
		$ability             = ( new SystemAbilities( static fn() => SystemStatusTest::status( '8.3.1' ) ) )->abilities()[0];
		$answer              = ( $ability->execute )( array() );
		$answer['tour_done'] = 'yes';
		unset( $answer['setup'] );
		$answer['extra'] = 1;

		$this->assertCount( 3, self::violations( $ability->output_schema, $answer, '$' ) );
	}
}
