<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Fields\FieldsService;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\FieldAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG6: list-fields and get-field.
 */
final class FieldAbilitiesTest extends TestCase {

	private InMemoryFieldRepository $library;
	private InMemoryProductRepository $products;

	protected function setUp(): void {
		parent::setUp();
		$this->library  = new InMemoryFieldRepository();
		$this->products = new InMemoryProductRepository();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
	}

	private function service(): FieldsService {
		return new FieldsService( $this->library, $this->products, new InMemoryFieldUsage( $this->products ) );
	}

	private function abilities(): array {
		$service = $this->service();

		return ( new FieldAbilities( static fn() => $service ) )->abilities();
	}

	private function ability( string $name ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( $name === $ability->name ) {
				return $ability;
			}
		}
		$this->fail( "No ability $name" );
	}

	private static function agents(): AgentSwitch {
		return new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};
	}

	private function run_ability( string $name, ?array $input ): mixed {
		return ( new Runner( self::agents(), AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	private function product( string $name ): int {
		$id = (int) $this->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://www.example.com/' . strtolower( $name ) ), Settings::from_array( array() ) ) )->id;
		$this->service()->attach( $id, 2 );

		return $id;
	}

	public function test_the_two_abilities_and_what_they_cover(): void {
		$list = $this->ability( 'affibloom/list-fields' );
		$get  = $this->ability( 'affibloom/get-field' );

		$this->assertCount( 2, $this->abilities() );
		foreach ( array( $list, $get ) as $ability ) {
			$this->assertSame( Category::Fields, $ability->category );
			$this->assertSame( Toolset::Main, $ability->toolset );
			$this->assertTrue( $ability->annotations->readonly );
		}
		$this->assertSame( array( 'rest:GET /fields/list', 'rest:GET /fields', 'ext:Api::field_definitions' ), $list->covers );
		$this->assertSame( array(), $get->covers );
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );
	}

	public function test_list_fields_input_schema(): void {
		$props = $this->ability( 'affibloom/list-fields' )->input_schema['properties'];
		$full  = $this->ability( 'affibloom/list-fields' )->input_schema;

		$this->assertSame( array(), $full['default'] );
		$this->assertArrayNotHasKey( 'required', $full );
		$this->assertSame( 'string', $props['search']['type'] );
		$this->assertSame( 1, $props['page']['minimum'] );
		$this->assertSame( array( 1, 50, 10 ), array( $props['per_page']['minimum'], $props['per_page']['maximum'], $props['per_page']['default'] ) );
		$this->assertSame( array( 'product', 'table' ), $props['for']['enum'] );
		$this->assertSame( 'product', $props['for']['default'] );
		$this->assertSame( array( 'type' => 'integer' ), $props['omit']['items'] );
	}

	public function test_get_field_input_schema_requires_an_id(): void {
		$schema = $this->ability( 'affibloom/get-field' )->input_schema;

		$this->assertSame( array( 'id' ), $schema['required'] );
		$this->assertSame( 1, $schema['properties']['id']['minimum'] );
		$this->assertSame( 1, $schema['properties']['page']['minimum'] );
	}

	public function test_both_need_the_products_capability(): void {
		$can = array( 'edit_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);
		foreach ( array( 'affibloom/list-fields', 'affibloom/get-field' ) as $name ) {
			$this->assertFalse( ( $this->ability( $name )->permission )( array() ) );
		}

		$can = array( 'affibloom_products' );
		foreach ( array( 'affibloom/list-fields', 'affibloom/get-field' ) as $name ) {
			$this->assertTrue( ( $this->ability( $name )->permission )( array() ) );
		}
	}

	public function test_list_fields_asks_the_service_with_cleaned_input_and_defaults(): void {
		$all = $this->run_ability( 'affibloom/list-fields', array() );
		$this->assertSame( array( 1, 2, 3 ), array_column( $all['items'], 'id' ) );
		$this->assertSame( 10, $all['per_page'] );

		$table = $this->run_ability(
			'affibloom/list-fields',
			array(
				'for'      => 'table',
				'omit'     => array( 1, '2' ),
				'per_page' => 3,
				'page'     => 2,
				'search'   => '',
			)
		);
		$this->assertSame( array( 99991, 99992, 99993 ), array_column( $table['items'], 'id' ) );
		$this->assertSame( array( 7, 2, 3, 3 ), array( $table['total'], $table['page'], $table['per_page'], $table['pages'] ) );
	}

	public function test_the_list_answer_matches_its_output_schema(): void {
		$ability = $this->ability( 'affibloom/list-fields' );

		$answer = $this->run_ability( 'affibloom/list-fields', array( 'search' => 'pri rat' ) );

		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( 1, $answer['total'] );
		$this->assertTrue( $answer['items'][0]['built_in'] );
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), $ability->output_schema['required'] );
		$empty = $this->run_ability( 'affibloom/list-fields', array( 'search' => 'zzz' ) );
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $empty ) );
	}

	public function test_the_field_answer_matches_its_output_schema(): void {
		$one     = $this->product( 'One' );
		$ability = $this->ability( 'affibloom/get-field' );

		$answer = $this->run_ability( 'affibloom/get-field', array( 'id' => 2 ) );

		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( $one, $answer['products'][0]['id'] );
		$this->assertSame( 1, $answer['field']['usage'] );
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), $ability->output_schema['required'] );
	}

	public function test_an_unknown_field_is_a_404(): void {
		$result = $this->run_ability( 'affibloom/get-field', array( 'id' => 4242 ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_not_found', $result->get_error_code() );
		$this->assertSame( 'That field does not exist.', $result->get_error_message() );
		$this->assertSame( array( 'status' => 404 ), $result->get_error_data() );
	}

	public function test_the_service_is_built_only_when_called(): void {
		$built     = 0;
		$abilities = ( new FieldAbilities(
			static function () use ( &$built ) {
				++$built;
				throw new LogicException( 'built' );
			}
		) )->abilities();

		$this->assertCount( 2, $abilities );
		$this->assertSame( 0, $built );
	}
}
