<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Domain\Lifecycle\DataInventory;
use Affibloom\Extension\Api;
use Affibloom\Interface\Abilities\AbilitiesModule;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Catalog;
use Affibloom\Interface\Abilities\Category;
use Closure;
use LogicException;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Phase A, Task AG1: "if Affibloom can do it, an agent can". Every REST route and method, WP-CLI command, cron hook and
 * Extension API method is covered by an ability, excluded for a reason the design gives (section 5.10), or pending with
 * the ability that will cover it (section 6). When the pending list is empty, coverage is 100%; an entry point added
 * without a line here fails the suite and is named.
 */
final class CoverageManifestTest extends TestCase {

	// The definitions translate their labels while they are listed (AG2).
	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
	}

	private const ROOT = __DIR__ . '/../../../../';

	public function test_every_entry_point_is_covered_excluded_or_pending(): void {
		$ledger  = self::ledger();
		$covered = self::covered();
		$none    = array();
		$several = array();
		foreach ( self::inventory() as $key ) {
			$places = (int) isset( $covered[ $key ] ) + (int) isset( $ledger['excluded'][ $key ] ) + (int) isset( $ledger['pending'][ $key ] );
			if ( 0 === $places ) {
				$none[] = $key;
			} elseif ( $places > 1 ) {
				$several[] = $key;
			}
		}

		self::assertSame( array(), $none, "In no list: give each an ability's covers, an excluded reason or a pending ability in coverage-ledger.php" );
		self::assertSame( array(), $several, 'In more than one list (covers, excluded, pending)' );
	}

	public function test_the_ledger_names_only_entry_points_that_exist(): void {
		$ledger    = self::ledger();
		$inventory = array_flip( self::inventory() );
		$unknown   = array();
		foreach ( array_merge( array_keys( self::covered() ), array_keys( $ledger['excluded'] ), array_keys( $ledger['pending'] ) ) as $key ) {
			if ( ! isset( $inventory[ $key ] ) ) {
				$unknown[] = $key;
			}
		}

		self::assertSame( array(), $unknown, 'Not an entry point (renamed or removed?)' );
	}

	public function test_every_excluded_entry_point_says_why(): void {
		$blank = array_keys( array_filter( self::ledger()['excluded'], static fn( string $reason ): bool => '' === trim( $reason ) ) );

		self::assertSame( array(), $blank );
	}

	public function test_pending_names_an_ability_not_built_yet(): void {
		$built = array();
		foreach ( self::catalog()->all() as $ability ) {
			$built[ $ability->name ] = true;
		}
		$problems = array();
		foreach ( self::ledger()['pending'] as $key => $name ) {
			if ( 1 !== preg_match( CatalogRules::NAME, $name ) ) {
				$problems[] = "$key: '$name' is not an ability name";
			} elseif ( isset( $built[ $name ] ) ) {
				$problems[] = "$key: $name is built; move $key into $name's covers";
			}
		}

		self::assertSame( array(), $problems );
	}

	public function test_the_catalog_follows_the_rules(): void {
		self::assertSame( array(), CatalogRules::problems( self::catalog()->all() ) );
	}

	public function test_a_good_ability_passes_the_rules(): void {
		self::assertSame( array(), CatalogRules::problems( array( self::ability() ) ) );
	}

	/**
	 * @dataProvider bad_abilities
	 *
	 * @param Closure(): list<Ability> $abilities
	 */
	public function test_the_rules_catch_bad_abilities( Closure $abilities, string $expected ): void {
		$problems = CatalogRules::problems( $abilities() );

		self::assertNotSame( array(), $problems );
		self::assertStringContainsString( $expected, implode( "\n", $problems ) );
	}

	/** @return array<string, array{Closure(): list<Ability>, string}> */
	public static function bad_abilities(): array {
		$confirm = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'default'              => array(),
			'properties'           => array( 'confirm' => array( 'type' => 'boolean' ) ),
		);

		return array(
			'name not kebab-case'           => array( static fn(): array => array( self::ability( array( 'name' => 'affibloom/Get_Status' ) ) ), 'affibloom/Get_Status' ),
			'name without the namespace'    => array( static fn(): array => array( self::ability( array( 'name' => 'get-status' ) ) ), 'get-status' ),
			'duplicate name'                => array( static fn(): array => array( self::ability(), self::ability() ), 'more than once' ),
			'tool name of 65'               => array( static fn(): array => array( self::ability( array( 'name' => 'affibloom/' . str_repeat( 'a', 44 ) ) ) ), '65 characters' ),
			'not public'                    => array( static fn(): array => array( self::ability( array( 'meta' => array( 'public' => false ) ) ) ), 'meta.public' ),
			'not shown in REST'             => array( static fn(): array => array( self::ability( array( 'meta' => array( 'show_in_rest' => false ) ) ) ), 'show_in_rest' ),
			'not public to MCP'             => array( static fn(): array => array( self::ability( array( 'meta' => array( 'mcp' => array( 'public' => false ) ) ) ) ), 'mcp.public' ),
			'an MCP resource'               => array( static fn(): array => array( self::ability( array( 'meta' => array( 'mcp' => array( 'type' => 'resource' ) ) ) ) ), 'mcp.type' ),
			'root anyOf'                    => array( static fn(): array => array( self::ability( array( 'input_schema' => self::schema( array( 'anyOf' => array() ) ) ) ) ), 'anyOf' ),
			'root oneOf'                    => array( static fn(): array => array( self::ability( array( 'input_schema' => self::schema( array( 'oneOf' => array() ) ) ) ) ), 'oneOf' ),
			'root not an object'            => array( static fn(): array => array( self::ability( array( 'input_schema' => self::schema( array( 'type' => 'array' ) ) ) ) ), 'type' ),
			'additionalProperties missing'  => array( static fn(): array => array( self::ability( array( 'input_schema' => self::without( 'additionalProperties' ) ) ) ), 'additionalProperties' ),
			'additionalProperties true'     => array( static fn(): array => array( self::ability( array( 'input_schema' => self::schema( array( 'additionalProperties' => true ) ) ) ) ), 'additionalProperties' ),
			'default missing'               => array( static fn(): array => array( self::ability( array( 'input_schema' => self::without( 'default' ) ) ) ), 'default' ),
			'empty properties'              => array( static fn(): array => array( self::ability( array( 'input_schema' => self::schema( array( 'properties' => array() ) ) ) ) ), 'properties' ),
			'$ref nested in a property'     => array( static fn(): array => array( self::ability( array( 'input_schema' => self::schema( array( 'properties' => array( 'id' => array( '$ref' => '#/x' ) ) ) ) ) ) ), '$ref' ),
			'allOf in an item'              => array(
				static fn(): array => array(
					self::ability(
						array(
							'input_schema' => self::schema(
								array(
									'properties' => array(
										'ids' => array(
											'type'  => 'array',
											'items' => array( 'allOf' => array() ),
										),
									),
								)
							),
						)
					),
				),
				'allOf',
			),
			'const in a property'           => array( static fn(): array => array( self::ability( array( 'input_schema' => self::schema( array( 'properties' => array( 'x' => array( 'const' => 1 ) ) ) ) ) ) ), 'const' ),
			'$ref in an output property'    => array(
				static fn(): array => array(
					self::ability(
						array(
							'output_schema' => array(
								'type'       => 'object',
								'properties' => array( 'id' => array( '$ref' => '#/x' ) ),
							),
						)
					),
				),
				'output',
			),
			'allOf in an output item'       => array(
				static fn(): array => array(
					self::ability(
						array(
							'output_schema' => array(
								'type'       => 'object',
								'properties' => array(
									'rows' => array(
										'type'  => 'array',
										'items' => array( 'allOf' => array() ),
									),
								),
							),
						)
					),
				),
				'output.properties.rows.items.allOf',
			),
			'not in an output property'     => array(
				static fn(): array => array(
					self::ability(
						array(
							'output_schema' => array(
								'type'       => 'object',
								'properties' => array( 'x' => array( 'not' => array() ) ),
							),
						)
					),
				),
				'output.properties.x.not',
			),
			'const in an output property'   => array(
				static fn(): array => array(
					self::ability(
						array(
							'output_schema' => array(
								'type'       => 'object',
								'properties' => array( 'x' => array( 'const' => 1 ) ),
							),
						)
					),
				),
				'output.properties.x.const',
			),
			'empty description'             => array( static fn(): array => array( self::ability( array( 'description' => ' ' ) ) ), 'description' ),
			'empty label'                   => array( static fn(): array => array( self::ability( array( 'label' => '' ) ) ), 'label' ),
			'destructive without confirm'   => array( static fn(): array => array( self::ability( array( 'annotations' => new Annotations( false, true, false, false ) ) ) ), 'confirm' ),
			'destructive, confirm optional' => array(
				static fn(): array => array(
					self::ability(
						array(
							'annotations'  => new Annotations( false, true, false, false ),
							'input_schema' => $confirm,
						)
					),
				),
				'confirm',
			),
		);
	}

	public function test_a_property_may_be_named_like_a_keyword(): void {
		$schema = self::schema(
			array(
				'properties' => array(
					'not'   => array( 'type' => 'string' ),
					'const' => array( 'type' => 'string' ),
				),
			)
		);

		self::assertSame( array(), CatalogRules::problems( array( self::ability( array( 'input_schema' => $schema ) ) ) ) );
	}

	public function test_a_destructive_ability_with_a_required_confirm_passes(): void {
		$schema = self::schema(
			array(
				'properties' => array( 'confirm' => array( 'type' => 'boolean' ) ),
				'required'   => array( 'confirm' ),
			)
		);

		self::assertSame(
			array(),
			CatalogRules::problems(
				array(
					self::ability(
						array(
							'annotations'  => new Annotations( false, true, false, false ),
							'input_schema' => $schema,
						)
					),
				)
			)
		);
	}

	public function test_the_catalog_flattens_the_definitions_in_order(): void {
		$first  = self::definitions( self::ability( array( 'name' => 'affibloom/a-one' ) ), self::ability( array( 'name' => 'affibloom/a-two' ) ) );
		$second = self::definitions( self::ability( array( 'name' => 'affibloom/b-one' ) ) );

		$catalog = new Catalog( array( $first, $second ) );

		self::assertSame( array( 'affibloom/a-one', 'affibloom/a-two', 'affibloom/b-one' ), array_map( static fn( Ability $a ): string => $a->name, $catalog->all() ) );
		self::assertSame( $catalog->all(), $catalog->all() );
	}

	public function test_the_catalog_lists_each_category_once(): void {
		$catalog = new Catalog( array( self::definitions( self::ability(), self::ability( array( 'name' => 'affibloom/other' ) ) ) ) );

		self::assertSame( array( Category::System ), $catalog->categories() );
	}

	public function test_a_tool_name_of_exactly_64_characters_is_allowed(): void {
		self::assertSame( array(), CatalogRules::problems( array( self::ability( array( 'name' => 'affibloom/' . str_repeat( 'a', 43 ) ) ) ) ) );
	}

	public function test_an_ability_s_own_meta_cannot_change_its_annotations(): void {
		$ability = self::ability( array( 'meta' => array( 'annotations' => array( 'readonly' => false, 'destructive' => true ) ) ) );

		self::assertSame( Annotations::read()->to_array(), AbilitiesModule::meta( $ability )['annotations'] );
		self::assertSame( array(), CatalogRules::problems( array( $ability ) ) );
	}

	public function test_read_annotations(): void {
		self::assertSame(
			array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
				'open_world'  => false,
			),
			Annotations::read()->to_array()
		);
	}

	/**
	 * Every entry point, as a ledger key.
	 *
	 * @return list<string>
	 */
	private static function inventory(): array {
		$inventory = (string) file_get_contents( self::ROOT . 'docs/reviews/entry-points.md' );

		// The REST table's rows, `| `GET` | `/products/(?P<id>\d+)` | … |`, as DocsCoverageTest reads them.
		preg_match_all( '/^\| `([A-Z]+)` \| `([^`]+)` \|/m', $inventory, $rows, PREG_SET_ORDER );
		$rest = array_map( static fn( array $row ): string => "rest:{$row[1]} {$row[2]}", $rows );
		self::assertGreaterThan( 50, count( $rest ), 'No REST routes found in entry-points.md' );

		preg_match_all( '/`(wp affibloom [a-z -]+)`/', $inventory, $commands );
		$cli = array_map( static fn( string $command ): string => 'cli:' . trim( $command ), array_values( array_unique( $commands[1] ) ) );
		self::assertNotSame( array(), $cli, 'No WP-CLI commands found in entry-points.md' );

		$cron = array_map( static fn( string $hook ): string => "cron:$hook", DataInventory::CRON_HOOKS );

		// The helper plugins' one way in. The *Access classes behind it are internal.
		$ext = array();
		foreach ( ( new ReflectionClass( Api::class ) )->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
			if ( ! $method->isStatic() && '__construct' !== $method->getName() ) {
				$ext[] = 'ext:Api::' . $method->getName();
			}
		}
		self::assertGreaterThanOrEqual( 61, count( $ext ), 'Extension\Api lost methods' );

		return array_values( array_merge( $rest, $cli, $cron, $ext ) );
	}

	/**
	 * Every ability definition under src/Interface/Abilities/Definitions/, built with services that must not be used.
	 */
	private static function catalog(): Catalog {
		$definitions = array();
		foreach ( glob( self::ROOT . 'src/Interface/Abilities/Definitions/*.php' ) ?: array() as $file ) {
			$class = 'Affibloom\\Interface\\Abilities\\Definitions\\' . basename( $file, '.php' );
			self::assertTrue( class_exists( $class ), "$class not found" );
			$reflection = new ReflectionClass( $class );
			self::assertTrue( $reflection->implementsInterface( AbilityDefinitions::class ), "$class is not AbilityDefinitions" );
			$arguments = array();
			foreach ( $reflection->getConstructor()?->getParameters() ?? array() as $parameter ) {
				$type = $parameter->getType();
				self::assertTrue(
					$type instanceof ReflectionNamedType && Closure::class === $type->getName(),
					"$class::__construct \${$parameter->getName()} must be a Closure: definitions get their services lazily"
				);
				$arguments[] = static function (): never {
					throw new LogicException( 'not in this test' );
				};
			}
			$instance = $reflection->newInstanceArgs( $arguments );
			self::assertInstanceOf( AbilityDefinitions::class, $instance );
			$definitions[] = $instance;
		}

		return new Catalog( $definitions );
	}

	/**
	 * Each covered key, from the abilities' covers.
	 *
	 * @return array<string, true>
	 */
	private static function covered(): array {
		$covered = array();
		foreach ( self::catalog()->all() as $ability ) {
			foreach ( $ability->covers as $key ) {
				$covered[ $key ] = true;
			}
		}

		return $covered;
	}

	/** @return array{excluded: array<string, string>, pending: array<string, string>} */
	private static function ledger(): array {
		return require __DIR__ . '/coverage-ledger.php';
	}

	/**
	 * A valid ability, with some parts replaced.
	 *
	 * @param array<string, mixed> $with
	 */
	private static function ability( array $with = array() ): Ability {
		$parts = array_merge(
			array(
				'name'          => 'affibloom/get-status',
				'label'         => 'Get status',
				'description'   => 'Reads the status.',
				'category'      => Category::System,
				'annotations'   => Annotations::read(),
				'input_schema'  => self::schema(),
				'output_schema' => array( 'type' => 'object' ),
				'meta'          => array(),
			),
			$with
		);

		return new Ability(
			$parts['name'],
			$parts['label'],
			$parts['description'],
			$parts['category'],
			$parts['annotations'],
			$parts['input_schema'],
			$parts['output_schema'],
			static fn( array $input ): bool => true,
			static fn( array $input ): array => array(),
			array(),
			$parts['meta'],
		);
	}

	/**
	 * A valid input schema, with some keys replaced.
	 *
	 * @param array<string, mixed> $with
	 * @return array<string, mixed>
	 */
	private static function schema( array $with = array() ): array {
		return array_merge(
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
			),
			$with
		);
	}

	/** @return array<string, mixed> */
	private static function without( string $key ): array {
		$schema = self::schema();
		unset( $schema[ $key ] );

		return $schema;
	}

	private static function definitions( Ability ...$abilities ): AbilityDefinitions {
		return new class( array_values( $abilities ) ) implements AbilityDefinitions {

			/** @param list<Ability> $abilities */
			public function __construct( private readonly array $abilities ) {}

			public function abilities(): array {
				return $this->abilities;
			}
		};
	}
}
