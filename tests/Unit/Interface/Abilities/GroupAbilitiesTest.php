<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\GroupAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG5: list-groups and get-group.
 */
final class GroupAbilitiesTest extends TestCase {

	private InMemoryGroupRepository $groups;
	private InMemoryProductRepository $products;

	protected function setUp(): void {
		parent::setUp();
		$this->groups   = new InMemoryGroupRepository();
		$this->products = new InMemoryProductRepository();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text ): string => htmlspecialchars_decode( $text, ENT_QUOTES ) );
	}

	private function abilities(): array {
		$service = new GroupService( $this->groups, $this->products );

		return ( new GroupAbilities( static fn() => $service ) )->abilities();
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
		return (int) $this->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://www.example.com/' . strtolower( $name ) ), Settings::from_array( array() ) ) )->id;
	}

	public function test_the_two_abilities_and_what_they_cover(): void {
		$list = $this->ability( 'affibloom/list-groups' );
		$get  = $this->ability( 'affibloom/get-group' );

		$this->assertCount( 2, $this->abilities() );
		foreach ( array( $list, $get ) as $ability ) {
			$this->assertSame( Category::Groups, $ability->category );
			$this->assertSame( Toolset::Main, $ability->toolset );
			$this->assertTrue( $ability->annotations->readonly );
		}
		$this->assertSame( array( 'rest:GET /groups', 'ext:Api::groups' ), $list->covers );
		$this->assertSame( array( 'ext:Api::group_members' ), $get->covers );
		$this->assertSame( array(), \Affibloom\Tests\Unit\Interface\Abilities\CatalogRules::problems( $this->abilities() ) );
	}

	public function test_list_groups_input_schema_takes_a_search_and_a_page_of_up_to_fifty(): void {
		$schema = $this->ability( 'affibloom/list-groups' )->input_schema;

		$this->assertSame( array(), $schema['default'] );
		$this->assertArrayNotHasKey( 'required', $schema );
		$this->assertSame( 'string', $schema['properties']['search']['type'] );
		$this->assertSame(
			array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			array_intersect_key( $schema['properties']['page'], array_flip( array( 'type', 'minimum' ) ) )
		);
		$this->assertSame( 1, $schema['properties']['per_page']['minimum'] );
		$this->assertSame( 50, $schema['properties']['per_page']['maximum'] );
		$this->assertSame( 10, $schema['properties']['per_page']['default'] );
	}

	public function test_get_group_input_schema_requires_an_id(): void {
		$schema = $this->ability( 'affibloom/get-group' )->input_schema;

		$this->assertSame( array( 'id' ), $schema['required'] );
		$this->assertSame( 1, $schema['properties']['id']['minimum'] );
		$this->assertSame( 'integer', $schema['properties']['id']['type'] );
		$this->assertSame( 1, $schema['properties']['page']['minimum'] );
	}

	public function test_list_groups_is_for_anyone_who_may_place_displays_and_get_group_for_product_managers(): void {
		$can = array( 'edit_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);

		$this->assertTrue( ( $this->ability( 'affibloom/list-groups' )->permission )( array() ) );
		$this->assertFalse( ( $this->ability( 'affibloom/get-group' )->permission )( array( 'id' => 1 ) ) );

		$can = array( 'affibloom_products' );
		$this->assertFalse( ( $this->ability( 'affibloom/list-groups' )->permission )( array() ) );
		$this->assertTrue( ( $this->ability( 'affibloom/get-group' )->permission )( array( 'id' => 1 ) ) );
	}

	public function test_list_groups_asks_the_service_with_cleaned_input_and_defaults(): void {
		$this->run_ability(
			'affibloom/list-groups',
			array(
				'search'   => 'wave  momentum',
				'page'     => 2,
				'per_page' => 25,
			)
		);
		$this->assertSame( array( 'wave momentum', 2, 25 ), $this->groups->asked );

		$this->run_ability( 'affibloom/list-groups', array() );
		$this->assertSame( array( '', 1, 10 ), $this->groups->asked );
	}

	public function test_the_list_answer_matches_its_output_schema(): void {
		$this->groups->create( 'Shoes &amp; Socks', 'Warm.' );
		$this->groups->create( 'Hats', '' );
		$ability = $this->ability( 'affibloom/list-groups' );

		$answer = $this->run_ability( 'affibloom/list-groups', array() );

		$this->assertIsArray( $answer );
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( 2, $answer['total'] );
		$this->assertSame( 'Hats', $answer['items'][0]['name'] );
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), $ability->output_schema['required'] );
		// An empty list is still a list, not an object.
		$this->groups->groups = array();
		$empty                = $this->run_ability( 'affibloom/list-groups', array() );
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $empty ) );
	}

	public function test_the_group_answer_matches_its_output_schema(): void {
		$group = $this->groups->create( 'Shoes', 'For running.' );
		$one   = $this->product( 'One' );
		$this->groups->add_to_groups( array( $one ), array( $group->id ) );
		$ability = $this->ability( 'affibloom/get-group' );

		$answer = $this->run_ability( 'affibloom/get-group', array( 'id' => $group->id ) );

		$this->assertIsArray( $answer );
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( $one, $answer['products'][0]['id'] );
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), $ability->output_schema['required'] );
	}

	public function test_an_unknown_group_is_a_404(): void {
		$result = $this->run_ability( 'affibloom/get-group', array( 'id' => 99 ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_not_found', $result->get_error_code() );
		$this->assertSame( 'This group does not exist.', $result->get_error_message() );
		$this->assertSame( array( 'status' => 404 ), $result->get_error_data() );
	}

	public function test_the_service_is_built_only_when_called(): void {
		$built     = 0;
		$abilities = ( new GroupAbilities(
			static function () use ( &$built ) {
				++$built;
				throw new LogicException( 'built' );
			}
		) )->abilities();

		$this->assertCount( 2, $abilities );
		$this->assertSame( 0, $built );
	}
}
