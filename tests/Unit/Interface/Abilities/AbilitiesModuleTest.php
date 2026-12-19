<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Interface\Abilities\AbilitiesModule;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\DisplayAbilities;
use Affibloom\Interface\Abilities\Catalog;
use Affibloom\Interface\Abilities\Definitions\SystemAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use LogicException;
use ReflectionClass;

/**
 * Phase A, Task AG2: the module that hands the catalog to WordPress's Abilities API.
 */
final class AbilitiesModuleTest extends TestCase {

	private static function catalog(): Catalog {
		return new Catalog( array( new SystemAbilities( static fn() => throw new LogicException( 'not in this test' ) ) ) );
	}

	private static function runner(): Runner {
		return new Runner( AgentLogTest::silent() );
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
		$this->assertTrue( $ability[1]['meta']['public'] );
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

	public function test_an_ability_s_meta_is_merged_over_the_defaults_and_every_ability_is_a_plain_tool(): void {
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

		foreach ( array( 'affibloom/shortcode-reference', 'affibloom/build-shortcode' ) as $name ) {
			$meta = $registered[ $name ]['meta'];
			$this->assertSame( array( 'public' => true ), $meta['mcp'], $name );
			$this->assertTrue( $meta['public'], $name );
			$this->assertTrue( $meta['show_in_rest'], $name );
			$this->assertTrue( $meta['annotations']['readonly'], $name );
		}
	}

	public function test_an_ability_s_meta_cannot_override_its_annotations(): void {
		$ability = new Ability(
			'affibloom/get-thing',
			'Get thing',
			'Gets a thing.',
			Category::System,
			Annotations::read(),
			array(),
			array(),
			static fn(): bool => true,
			static fn(): array => array(),
			array(),
			array( 'annotations' => array( 'readonly' => false, 'destructive' => true ) )
		);

		$this->assertSame( Annotations::read()->to_array(), AbilitiesModule::meta( $ability )['annotations'] );
	}

	/**
	 * Every ability definition, built with services that must not be used.
	 *
	 * @return list<AbilityDefinitions>
	 */
	private static function definitions(): array {
		$definitions = array();
		foreach ( glob( dirname( __DIR__, 4 ) . '/src/Interface/Abilities/Definitions/*.php' ) ?: array() as $file ) {
			$class     = 'Affibloom\\Interface\\Abilities\\Definitions\\' . basename( $file, '.php' );
			$arguments = array();
			foreach ( ( new ReflectionClass( $class ) )->getConstructor()?->getParameters() ?? array() as $unused ) {
				$arguments[] = static function (): never {
					throw new LogicException( 'not in this test' );
				};
			}
			$definitions[] = new $class( ...$arguments );
		}

		return $definitions;
	}

	/** @return list<Ability> */
	private static function every_ability(): array {
		return ( new Catalog( self::definitions() ) )->all();
	}

	public function test_abilities_register_with_no_connector_installed(): void {
		$this->assertFalse( class_exists( 'WP\\MCP\\Core\\McpAdapter', false ), 'a test must not load a connector' );
		$this->assertFalse( class_exists( 'WP\\MCP\\Plugin', false ) );
		$this->assertFalse( class_exists( 'Easy_MCP_AI', false ) );
		Functions\when( '__' )->returnArg();
		$registered = array();
		Functions\when( 'wp_register_ability' )->alias(
			static function ( string $name, array $args ) use ( &$registered ): void {
				$registered[ $name ] = $args;
			}
		);
		Functions\when( 'wp_register_ability_category' )->justReturn( null );
		$catalog = new Catalog( self::definitions() );

		( new AbilitiesModule( $catalog, self::runner(), static fn(): bool => true ) )->register_abilities();

		$this->assertCount( 104, $registered );
		$this->assertSame( array_map( static fn( Ability $a ): string => $a->name, self::every_ability() ), array_keys( $registered ) );
	}

	public function test_every_ability_is_public_and_shown_in_rest(): void {
		Functions\when( '__' )->returnArg();
		$registered = array();
		Functions\when( 'wp_register_ability' )->alias(
			static function ( string $name, array $args ) use ( &$registered ): void {
				$registered[ $name ] = $args;
			}
		);
		$catalog = new Catalog( self::definitions() );

		( new AbilitiesModule( $catalog, self::runner(), static fn(): bool => true ) )->register_abilities();

		$this->assertNotEmpty( $registered );
		foreach ( $registered as $name => $args ) {
			$this->assertTrue( $args['meta']['public'], $name );
			$this->assertTrue( $args['meta']['show_in_rest'], $name );
			$this->assertTrue( $args['meta']['mcp']['public'], $name );
			$this->assertTrue( ! isset( $args['meta']['mcp']['type'] ) || 'tool' === $args['meta']['mcp']['type'], $name );
		}
	}
}
