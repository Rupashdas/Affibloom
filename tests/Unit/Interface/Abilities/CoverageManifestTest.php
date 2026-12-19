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
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Reversibility;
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
		$ledger = self::ledger();
		$covers = array();
		foreach ( self::catalog()->all() as $ability ) {
			$covers[ $ability->name ] = $ability->covers;
		}

		self::assertSame(
			array(),
			self::unknown_keys( array_flip( self::inventory() ), array_merge( array_keys( $ledger['excluded'] ), array_keys( $ledger['pending'] ) ), $covers ),
			'Not an entry point (renamed or removed?)'
		);
	}

	/**
	 * The keys that are no entry point. `new:<ability>` is allowed in that ability's own covers and nowhere else: it marks
	 * an ability that covers no existing entry point (restore-products undoes a trash REST never could).
	 *
	 * @param array<string, mixed>         $inventory   The entry points, as array keys.
	 * @param list<string>                 $ledger_keys The keys of the ledger's excluded and pending lists.
	 * @param array<string, list<string>>  $covers      Each ability's covers, by ability name.
	 * @return list<string>
	 */
	private static function unknown_keys( array $inventory, array $ledger_keys, array $covers ): array {
		$unknown = array();
		foreach ( $ledger_keys as $key ) {
			if ( ! isset( $inventory[ $key ] ) ) {
				$unknown[] = $key;
			}
		}
		foreach ( $covers as $name => $keys ) {
			foreach ( $keys as $key ) {
				if ( ! isset( $inventory[ $key ] ) && 'new:' . substr( $name, strlen( 'affibloom/' ) ) !== $key ) {
					$unknown[] = $key;
				}
			}
		}

		return $unknown;
	}

	public function test_a_new_key_is_allowed_only_in_its_own_abilitys_covers(): void {
		$inventory = array( 'rest:GET /x' => 0 );

		self::assertSame( array(), self::unknown_keys( $inventory, array(), array( 'affibloom/restore-products' => array( 'new:restore-products', 'rest:GET /x' ) ) ) );
		self::assertSame( array( 'new:something-else' ), self::unknown_keys( $inventory, array(), array( 'affibloom/restore-products' => array( 'new:something-else' ) ) ), "Another ability's new: key." );
		self::assertSame( array( 'new:restore-products' ), self::unknown_keys( $inventory, array(), array( 'affibloom/other' => array( 'new:restore-products' ) ) ), 'A new: key in the wrong ability.' );
		self::assertSame( array( 'new:restore-products' ), self::unknown_keys( $inventory, array( 'new:restore-products' ), array() ), 'A new: key in the ledger.' );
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
			'readonly and destructive'      => array( static fn(): array => array( self::ability( array( 'annotations' => new Annotations( true, true, true, false ), 'confirm' => Confirm::Always, 'input_schema' => self::with_properties( 'confirm' ) ) ) ), 'readonly ability cannot be destructive' ),
			'readonly and spends quota'     => array( static fn(): array => array( self::ability( array( 'spends_quota' => true ) ) ), 'cannot spend quota' ),
			'background without quota'      => array( static fn(): array => array( self::ability( array( 'annotations' => new Annotations( false, false, false, false ), 'background' => true ) ) ), 'background work is refused at the quota reserve' ),
			'quota without open world'      => array( static fn(): array => array( self::ability( array( 'annotations' => new Annotations( false, false, false, false ), 'spends_quota' => true, 'output_schema' => self::output( 'quota_left_today' ) ) ) ), 'must be open_world' ),
			'quota without quota_left_today' => array( static fn(): array => array( self::ability( array( 'annotations' => new Annotations( false, false, false, true ), 'spends_quota' => true ) ) ), 'quota_left_today' ),
			'a write answering html'        => array( static fn(): array => array( self::ability( array( 'annotations' => new Annotations( false, false, true, false ), 'output_schema' => self::output( 'html' ) ) ) ), 'must not answer html' ),
			'confirm in the schema, policy Never' => array( static fn(): array => array( self::ability( array( 'input_schema' => self::with_properties( 'confirm' ) ) ) ), 'confirm is in the input schema' ),
			'policy Always, no confirm in the schema' => array( static fn(): array => array( self::ability( array( 'confirm' => Confirm::Always ) ) ), 'confirm is in the input schema' ),
			'dry_run without a preview'     => array( static fn(): array => array( self::ability( array( 'input_schema' => self::with_properties( 'dry_run' ) ) ) ), 'dry_run is in the input schema' ),
			'a preview without dry_run'     => array( static fn(): array => array( self::ability( array( 'preview' => static fn( array $input ): array => array() ) ) ), 'dry_run is in the input schema' ),
			'confirm required'              => array( static fn(): array => array( self::ability( array( 'confirm' => Confirm::Always, 'input_schema' => self::with_properties( 'confirm', true ) ) ) ), 'confirm must not be required' ),
			'dry_run required'              => array( static fn(): array => array( self::ability( array( 'preview' => static fn( array $input ): array => array(), 'input_schema' => self::with_properties( 'dry_run', true ) ) ) ), 'dry_run must not be required' ),
			'destructive, policy Never'     => array( static fn(): array => array( self::ability( array( 'annotations' => new Annotations( false, true, false, false ) ) ) ), 'policy Always or When' ),
			'a preview, no dry_run in the output' => array( static fn(): array => array( self::ability( array( 'annotations' => new Annotations( false, true, false, false ), 'confirm' => Confirm::Always, 'input_schema' => self::with_properties( array( 'confirm', 'dry_run' ) ), 'preview' => static fn( array $input ): array => array(), 'output_schema' => self::output( 'would_remove' ) ) ) ), 'output schema must declare a dry_run boolean' ),
			'dry_run in the output, not a boolean' => array( static fn(): array => array( self::ability( array( 'annotations' => new Annotations( false, true, false, false ), 'confirm' => Confirm::Always, 'input_schema' => self::with_properties( array( 'confirm', 'dry_run' ) ), 'preview' => static fn( array $input ): array => array(), 'output_schema' => array( 'type' => 'object', 'properties' => array( 'dry_run' => array( 'type' => 'string' ) ) ) ) ) ), 'output schema must declare a dry_run boolean' ),
			'confirm_key not would_remove or would_change' => array( static fn(): array => array( self::ability( array( 'annotations' => new Annotations( false, true, false, false ), 'confirm' => Confirm::Always, 'input_schema' => self::with_properties( 'confirm' ), 'confirm_key' => 'would_delete' ) ) ), 'confirm_key must be would_remove or would_change' ),
			'policy Always, not destructive' => array( static fn(): array => array( self::ability( array( 'confirm' => Confirm::Always, 'input_schema' => self::with_properties( 'confirm' ) ) ) ), 'policy Always needs the destructive annotation' ),
			'When without a check'          => array( static fn(): array => array( self::ability( array( 'confirm' => Confirm::When, 'input_schema' => self::with_properties( 'confirm' ) ) ) ), 'needs a confirm_check' ),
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

	public function test_a_confirmed_destructive_write_with_a_dry_run_passes(): void {
		$ability = self::ability(
			array(
				'annotations'   => new Annotations( false, true, false, false ),
				'input_schema'  => self::with_properties( array( 'confirm', 'dry_run' ) ),
				'confirm'       => Confirm::Always,
				'preview'       => static fn( array $input ): array => array(),
				'output_schema' => self::output( 'would_remove', 'dry_run' ),
			)
		);

		self::assertSame( array(), CatalogRules::problems( array( $ability ) ) );
	}

	public function test_both_confirm_keys_pass(): void {
		foreach ( array( 'would_remove', 'would_change' ) as $key ) {
			$ability = self::ability(
				array(
					'annotations'   => new Annotations( false, true, false, false ),
					'input_schema'  => self::with_properties( 'confirm' ),
					'confirm'       => Confirm::Always,
					'confirm_key'   => $key,
				)
			);

			self::assertSame( array(), CatalogRules::problems( array( $ability ) ), $key );
		}
	}

	public function test_a_when_write_with_a_check_and_a_quota_spender_pass(): void {
		$when  = self::ability(
			array(
				'annotations'   => new Annotations( false, false, true, false ),
				'input_schema'  => self::with_properties( 'confirm' ),
				'confirm'       => Confirm::When,
				'confirm_check' => static fn( array $input ): array => array(),
			)
		);
		$quota = self::ability(
			array(
				'name'          => 'affibloom/spend-quota',
				'annotations'   => new Annotations( false, false, false, true ),
				'spends_quota'  => true,
				'output_schema' => self::output( 'quota_left_today' ),
			)
		);

		self::assertSame( array(), CatalogRules::problems( array( $when, $quota ) ) );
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

		// The screens an ability also covers: an entry point for people that is no REST route, command or hook (Task AG51).
		$screens = array( 'screen:db-status' );

		return array_values( array_merge( $rest, $cli, $cron, $ext, $screens ) );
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
				'confirm'       => Confirm::Never,
				'confirm_check' => null,
				'confirm_key'   => 'would_remove',
				'preview'       => null,
				'spends_quota'  => false,
				'background'    => false,
				'reversibility' => null,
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
			$parts['confirm'],
			$parts['confirm_check'],
			$parts['confirm_key'],
			$parts['preview'],
			$parts['spends_quota'],
			$parts['background'],
			reversibility: $parts['reversibility'] ?? ( Confirm::Never === $parts['confirm'] ? null : Reversibility::Permanent ),
		);
	}

	/**
	 * A valid input schema with optional boolean properties.
	 *
	 * @param string|list<string> $names    The properties.
	 * @param bool                $required Whether to list them in `required`.
	 * @return array<string, mixed>
	 */
	private static function with_properties( string|array $names, bool $required = false ): array {
		$names      = (array) $names;
		$properties = array();
		foreach ( $names as $name ) {
			$properties[ $name ] = array( 'type' => 'boolean' );
		}

		return self::schema( array( 'properties' => $properties ) + ( $required ? array( 'required' => $names ) : array() ) );
	}

	/**
	 * An output schema with the given properties.
	 *
	 * @return array<string, mixed>
	 */
	private static function output( string ...$properties ): array {
		$schema = array(
			'type'       => 'object',
			'properties' => array(),
		);
		foreach ( $properties as $property ) {
			$schema['properties'][ $property ] = array( 'type' => 'dry_run' === $property ? 'boolean' : 'integer' );
		}

		return $schema;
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
