<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Interface\Abilities\AbilitiesModule;
use Affibloom\Interface\Abilities\Definitions\DisplayAbilities;
use Affibloom\Interface\Abilities\Catalog;
use Affibloom\Interface\Abilities\Definitions\SystemAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use LogicException;

/**
 * Phase A, Task AG2: the module that hands the catalog to WordPress's Abilities API.
 */
final class AbilitiesModuleTest extends TestCase {

	private static function catalog(): Catalog {
		return new Catalog( array( new SystemAbilities( static fn() => throw new LogicException( 'not in this test' ) ) ) );
	}

	private static function runner(): Runner {
		return new Runner(
			new class() implements AgentSwitch {
				public function on(): bool {
					return false;
				}
			},
			AgentLogTest::silent()
		);
	}

	public function test_registers_categories_then_abilities(): void {
		Functions\when( '__' )->returnArg();
		$category = array();
		$ability  = array();
		Functions\expect( 'wp_register_ability_category' )->once()->andReturnUsing(
			static function ( string $slug, array $args ) use ( &$category ): void {
				$category = array( $slug, $args );
			}
		);
		Functions\expect( 'wp_register_ability' )->once()->andReturnUsing(
			static function ( string $name, array $args ) use ( &$ability ): void {
				$ability = array( $name, $args );
			}
		);

		( new AbilitiesModule( self::catalog(), self::runner(), static fn(): bool => true ) )->register();

		$this->assertTrue( has_action( 'wp_abilities_api_categories_init' ) );
		$this->assertTrue( has_action( 'wp_abilities_api_init' ) );
		( new AbilitiesModule( self::catalog(), self::runner(), static fn(): bool => true ) )->register_categories();
		( new AbilitiesModule( self::catalog(), self::runner(), static fn(): bool => true ) )->register_abilities();

		$this->assertSame( 'affibloom-system', $category[0] );
		$this->assertSame( 'Affibloom system', $category[1]['label'] );
		$this->assertSame( 'affibloom/get-system-status', $ability[0] );
		$this->assertTrue( $ability[1]['meta']['show_in_rest'] );
		$this->assertTrue( $ability[1]['meta']['mcp']['public'] );
		$this->assertSame( 'affibloom-system', $ability[1]['category'] );
		$this->assertTrue( $ability[1]['meta']['annotations']['readonly'] );
		$this->assertInstanceOf( \Closure::class, $ability[1]['execute_callback'] );
		$this->assertInstanceOf( \Closure::class, $ability[1]['permission_callback'] );
	}

	public function test_does_nothing_without_the_abilities_api(): void {
		( new AbilitiesModule( self::catalog(), self::runner(), static fn(): bool => false ) )->register();

		$this->assertFalse( has_action( 'wp_abilities_api_init' ) );
		$this->assertFalse( has_action( 'wp_abilities_api_categories_init' ) );
	}

	public function test_registers_nothing_without_the_api_even_when_the_hooks_fire(): void {
		Functions\expect( 'wp_register_ability' )->never();
		Functions\expect( 'wp_register_ability_category' )->never();

		( new AbilitiesModule( self::catalog(), self::runner(), static fn(): bool => false ) )->register();

		$this->assertFalse( has_action( 'wp_abilities_api_init' ) );
	}

	public function test_the_ability_carries_its_schemas_and_every_annotation(): void {
		Functions\when( '__' )->returnArg();
		$args = array();
		Functions\expect( 'wp_register_ability' )->once()->andReturnUsing(
			static function ( string $name, array $a ) use ( &$args ): void {
				$args = $a;
			}
		);

		( new AbilitiesModule( self::catalog(), self::runner(), static fn(): bool => true ) )->register_abilities();

		$this->assertSame( array( 'readonly', 'destructive', 'idempotent', 'open_world' ), array_keys( $args['meta']['annotations'] ) );
		$this->assertSame( true, $args['meta']['annotations']['readonly'] );
		$this->assertSame( false, $args['meta']['annotations']['destructive'] );
		$this->assertSame( true, $args['meta']['annotations']['idempotent'] );
		$this->assertSame( array(), $args['input_schema']['default'] );
		$this->assertSame( 'object', $args['output_schema']['type'] );
		$this->assertNotEmpty( $args['label'] );
		$this->assertNotEmpty( $args['description'] );
	}

	public function test_the_registered_execute_callback_refuses_while_agents_are_off(): void {
		Functions\when( '__' )->returnArg();
		$args = array();
		Functions\expect( 'wp_register_ability' )->once()->andReturnUsing(
			static function ( string $name, array $a ) use ( &$args ): void {
				$args = $a;
			}
		);

		( new AbilitiesModule( self::catalog(), self::runner(), static fn(): bool => true ) )->register_abilities();

		$this->assertSame( 'affibloom_agents_off', $args['execute_callback']( null )->get_error_code() );
	}

	public function test_an_ability_s_meta_is_merged_over_the_defaults_so_a_resource_keeps_its_annotations_and_public_flag(): void {
		Functions\when( '__' )->returnArg();
		$registered = array();
		Functions\when( 'wp_register_ability' )->alias(
			static function ( string $name, array $args ) use ( &$registered ): void {
				$registered[ $name ] = $args;
			}
		);
		$codec   = static fn() => throw new LogicException( 'not in this test' );
		$catalog = new Catalog( array( new DisplayAbilities( $codec, $codec, $codec, $codec ) ) );

		( new AbilitiesModule( $catalog, self::runner(), static fn(): bool => true ) )->register_abilities();

		$resource = $registered['affibloom/shortcode-reference']['meta'];
		$this->assertSame( 'resource', $resource['mcp']['type'] );
		$this->assertSame( 'affibloom://reference/shortcode', $resource['mcp']['uri'] );
		$this->assertTrue( $resource['mcp']['public'] );
		$this->assertTrue( $resource['show_in_rest'] );
		$this->assertTrue( $resource['annotations']['readonly'] );
		// A tool sets none of these, so MCP's default (a tool) applies.
		$tool = $registered['affibloom/build-shortcode']['meta'];
		$this->assertSame( array( 'public' => true ), $tool['mcp'] );
	}
}
