<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Catalog;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use Closure;
use LogicException;
use ReflectionClass;
use ReflectionNamedType;

/**
 * Phase A, Task AG56: the whole catalog, counted and held to the rules in CatalogRules, with nothing left pending in the
 * coverage ledger.
 */
final class CatalogRulesTest extends TestCase {

	private const ROOT = __DIR__ . '/../../../../';

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
	}

	/**
	 * Every ability under Definitions/, built with services that must not be used.
	 *
	 * @return list<Ability>
	 */
	private static function abilities(): array {
		$definitions = array();
		foreach ( glob( self::ROOT . 'src/Interface/Abilities/Definitions/*.php' ) ?: array() as $file ) {
			$class      = 'Affibloom\\Interface\\Abilities\\Definitions\\' . basename( $file, '.php' );
			$reflection = new ReflectionClass( $class );
			self::assertTrue( $reflection->implementsInterface( AbilityDefinitions::class ), "$class is not AbilityDefinitions" );
			$arguments = array();
			foreach ( $reflection->getConstructor()?->getParameters() ?? array() as $parameter ) {
				$type = $parameter->getType();
				self::assertTrue( $type instanceof ReflectionNamedType && Closure::class === $type->getName(), "$class::__construct \${$parameter->getName()} must be a Closure" );
				$arguments[] = static function (): never {
					throw new LogicException( 'not in this test' );
				};
			}
			$definitions[] = $reflection->newInstanceArgs( $arguments );
		}

		return array_values( ( new Catalog( $definitions ) )->all() );
	}

	public function test_every_text_an_ability_sends_to_an_agent_is_valid_utf8(): void {
		foreach ( self::abilities() as $ability ) {
			foreach ( array( $ability->label, $ability->description ) as $text ) {
				$this->assertTrue( mb_check_encoding( $text, 'UTF-8' ), "{$ability->name}: invalid UTF-8 (a connector cannot encode it)" );
			}
			foreach ( array( $ability->input_schema, $ability->output_schema ) as $schema ) {
				$this->assertNotFalse( json_encode( $schema ), "{$ability->name}: a schema is not valid UTF-8" );
			}
		}
	}

	public function test_the_catalog_has_106_abilities_and_the_ledger_no_pending_key(): void {
		$abilities = self::abilities();
		$reads     = array_filter( $abilities, static fn( Ability $a ): bool => $a->annotations->readonly );
		$ledger    = require __DIR__ . '/coverage-ledger.php';

		$this->assertCount( 106, $abilities );
		$this->assertCount( 106, array_unique( array_map( static fn( Ability $a ): string => $a->name, $abilities ) ), 'a name is used twice' );
		$this->assertCount( 39, $reads );
		$this->assertCount( 67, array_diff_key( $abilities, $reads ), 'the other 67 are writes' );
		$this->assertSame( array(), CatalogRules::problems( $abilities ) );
		$this->assertSame( array(), $ledger['pending'], 'Every entry point is covered or excluded: nothing is pending' );
	}
}
