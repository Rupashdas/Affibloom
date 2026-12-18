<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Catalog;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\GuideAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use Closure;
use LogicException;
use ReflectionClass;
use ReflectionNamedType;

/**
 * Phase A, Task AG26: the guide resource, and a guard that the guide names only abilities that exist and misses none.
 */
final class GuideAbilitiesTest extends TestCase {

	private const ROOT = __DIR__ . '/../../../../';

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
	}

	private static function file(): string {
		return self::ROOT . 'src/Interface/Abilities/guide.md';
	}

	private static function guide(): Ability {
		return ( new GuideAbilities( static fn(): string => self::file() ) )->abilities()[0];
	}

	/**
	 * The names of every ability under Definitions/, built with services that must not be used.
	 *
	 * @return list<string>
	 */
	private static function registered(): array {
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

		return array_map( static fn( Ability $a ): string => $a->name, ( new Catalog( $definitions ) )->all() );
	}

	public function test_every_ability_the_guide_names_exists(): void {
		preg_match_all( '#affibloom/[a-z-]+#', (string) file_get_contents( self::file() ), $found );
		$registered = self::registered();

		$this->assertNotEmpty( $found[0] );
		$this->assertSame( array(), array_values( array_diff( array_unique( $found[0] ), $registered ) ), 'The guide names abilities that do not exist' );
	}

	public function test_every_read_ability_is_mentioned(): void {
		$text    = (string) file_get_contents( self::file() );
		$missing = array();
		foreach ( self::registered() as $name ) {
			if ( 'affibloom/guide' !== $name && ! str_contains( $text, $name ) ) {
				$missing[] = $name;
			}
		}

		$this->assertSame( array(), $missing, 'The guide does not mention these abilities' );
	}

	public function test_the_guide_is_a_markdown_resource_for_those_who_insert_boxes(): void {
		$ability = self::guide();

		$this->assertSame( 'affibloom/guide', $ability->name );
		$this->assertSame( Toolset::Main, $ability->toolset );
		$this->assertTrue( $ability->annotations->readonly );
		$this->assertSame(
			array(
				'mcp' => array(
					'type'     => 'resource',
					'uri'      => 'affibloom://guide',
					'mimeType' => 'text/markdown',
				),
			),
			$ability->meta
		);
		$this->assertSame( array(), $ability->covers );
		$this->assertSame( array(), CatalogRules::problems( array( $ability ) ) );
	}

	public function test_the_answer_is_the_file_and_matches_its_schema(): void {
		$ability = self::guide();
		$agents  = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};

		$answer = ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $ability )( array() );

		$this->assertSame( array( 'text' => (string) file_get_contents( self::file() ) ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( array( 'text' ), $ability->output_schema['required'] );
		$this->assertSame( array(), $ability->input_schema['properties'] ?? array() );
	}

	public function test_a_missing_file_answers_an_empty_text_without_raising_anything(): void {
		$raised = array();
		set_error_handler(
			static function ( int $level, string $message ) use ( &$raised ): bool {
				$raised[] = $message;

				return true;
			}
		);
		$run    = ( new GuideAbilities( static fn(): string => self::ROOT . 'src/Interface/Abilities/no-such-guide.md' ) )->abilities()[0]->execute;
		$answer = $run( array() );
		restore_error_handler();

		$this->assertSame( array( 'text' => '' ), $answer );
		$this->assertSame( array(), $raised, 'no warning, not even a silenced one' );
	}

	public function test_the_file_is_read_once_a_request(): void {
		$calls   = 0;
		$ability = ( new GuideAbilities(
			static function () use ( &$calls ): string {
				++$calls;
				return self::file();
			}
		) )->abilities()[0];
		$run     = $ability->execute;

		$run( array() );
		$run( array() );

		$this->assertSame( 1, $calls );
	}
}
