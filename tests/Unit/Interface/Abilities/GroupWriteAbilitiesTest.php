<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\GroupAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG34: create-group, update-group, delete-group, add-group-products, remove-group-products,
 * set-group-products and add-products-to-groups, over the real GroupService on in-memory storage.
 */
final class GroupWriteAbilitiesTest extends TestCase {

	private InMemoryGroupRepository $groups;

	private InMemoryProductRepository $products;

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_products' );

	protected function setUp(): void {
		parent::setUp();
		$this->groups   = new InMemoryGroupRepository();
		$this->products = new InMemoryProductRepository();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ) );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text ): string => htmlspecialchars_decode( $text, ENT_QUOTES ) );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$service = new GroupService( $this->groups, $this->products );

		return ( new GroupAbilities( static fn() => $service ) )->abilities();
	}

	private function ability( string $name ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( 'affibloom/' . $name === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( "$name is not defined" );
	}

	private function call( string $name, array $input ): mixed {
		return ( new Runner( AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	private function product( string $name ): int {
		return (int) $this->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://www.example.com/' . strtolower( $name ) ), Settings::from_array( array() ) ) )->id;
	}

	/** A group holding these products, in this order. */
	private function group( string $name, array $members = array(), string $description = '' ): int {
		$id = $this->groups->create( $name, $description )->id;
		if ( array() !== $members ) {
			$this->call( 'set-group-products', array( 'id' => $id, 'products' => $members ) );
		}

		return $id;
	}

	private static function accepts( Ability $ability, array $input ): bool {
		return array() === ProductWriteAbilitiesTest::problems( $ability->input_schema, $input );
	}

	private function assertRefused( mixed $answer, string $code, int $status ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( $status, $answer->get_error_data()['status'] );

		return $answer;
	}

	/** What the store holds, to see that a refused call changed nothing. */
	private function store(): array {
		return array(
			'groups'  => $this->groups->groups,
			'members' => $this->groups->members,
			'orders'  => $this->groups->orders,
		);
	}

	public function test_the_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$expected = array(
			'create-group'           => array( array( 'rest:POST /groups', 'ext:Api::create_group' ), Confirm::Never, false, false ),
			'update-group'           => array( array( 'rest:POST /groups/(?P<id>\d+)', 'rest:PUT /groups/(?P<id>\d+)', 'rest:PATCH /groups/(?P<id>\d+)', 'ext:Api::update_group' ), Confirm::Never, false, true ),
			'delete-group'           => array( array( 'rest:DELETE /groups/(?P<id>\d+)' ), Confirm::Always, true, false ),
			'add-group-products'     => array( array( 'rest:POST /groups/(?P<id>\d+)/products' ), Confirm::Never, false, false ),
			'remove-group-products'  => array( array( 'rest:DELETE /groups/(?P<id>\d+)/products' ), Confirm::Never, false, true ),
			'set-group-products'     => array( array( 'rest:POST /groups/(?P<id>\d+)/order', 'rest:PUT /groups/(?P<id>\d+)/order', 'rest:PATCH /groups/(?P<id>\d+)/order', 'ext:Api::set_group_members' ), Confirm::When, true, true ),
			'add-products-to-groups' => array( array( 'rest:POST /products/groups' ), Confirm::Never, false, false ),
		);
		foreach ( $expected as $name => [ $covers, $confirm, $destructive, $idempotent ] ) {
			$ability = $this->ability( $name );
			$this->assertSame( $covers, $ability->covers, $name );
			$this->assertSame( $confirm, $ability->confirm, $name );
			$this->assertSame( $destructive, $ability->annotations->destructive, $name );
			$this->assertSame( $idempotent, $ability->annotations->idempotent, $name );
			$this->assertFalse( $ability->annotations->readonly, $name );
			$this->assertFalse( $ability->annotations->open_world, "$name reaches nothing outside the site." );
			$this->assertNull( $ability->preview, $name );
			$this->assertNotContains( 'confirm', $ability->input_schema['required'], $name );
		}
	}

	public function test_the_descriptions_say_what_the_calls_do_and_refuse(): void {
		$set = $this->ability( 'set-group-products' )->description;
		foreach ( array( 'Replaces the whole list', 'would_remove', 'confirm: true', 'drafts or in the trash are left alone', 'only adds products or reorders needs no confirmation' ) as $words ) {
			$this->assertStringContainsString( $words, $set );
		}
		$delete = $this->ability( 'delete-group' )->description;
		$this->assertStringContainsString( 'affibloom_group_in_use', $delete );
		$this->assertStringContainsString( 'Only published products block it', $delete );
	}

	public function test_the_schemas_accept_valid_input(): void {
		$this->assertTrue( self::accepts( $this->ability( 'create-group' ), array( 'name' => 'Shoes' ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'create-group' ), array( 'name' => str_repeat( 'a', 200 ), 'description' => str_repeat( 'b', 2000 ) ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'update-group' ), array( 'id' => 3 ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'update-group' ), array( 'id' => 3, 'description' => '' ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'delete-group' ), array( 'id' => 3, 'confirm' => true ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'add-group-products' ), array( 'id' => 3, 'products' => range( 1, 50 ) ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'remove-group-products' ), array( 'id' => 3, 'products' => array( 4 ) ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'set-group-products' ), array( 'id' => 3, 'products' => array(), 'confirm' => true ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'set-group-products' ), array( 'id' => 3, 'products' => range( 1, 500 ) ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'add-products-to-groups' ), array( 'products' => array( 4 ), 'group_ids' => array( 2 ) ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'add-products-to-groups' ), array( 'products' => array( 4 ), 'new_group_names' => array( '2024' ) ) ) );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function bad_inputs(): array {
		return array(
			'create: no name'               => array( 'create-group', array( 'description' => 'x' ) ),
			'create: name too long'         => array( 'create-group', array( 'name' => str_repeat( 'a', 201 ) ) ),
			'create: description too long'  => array( 'create-group', array( 'name' => 'a', 'description' => str_repeat( 'b', 2001 ) ) ),
			'create: a number as the name'  => array( 'create-group', array( 'name' => 5 ) ),
			'create: confirm'               => array( 'create-group', array( 'name' => 'a', 'confirm' => true ) ),
			'update: no id'                 => array( 'update-group', array( 'name' => 'a' ) ),
			'update: id zero'               => array( 'update-group', array( 'id' => 0 ) ),
			'update: name too long'         => array( 'update-group', array( 'id' => 1, 'name' => str_repeat( 'a', 201 ) ) ),
			'update: dry_run'               => array( 'update-group', array( 'id' => 1, 'dry_run' => true ) ),
			'delete: no id'                 => array( 'delete-group', array( 'confirm' => true ) ),
			'delete: confirm a string'      => array( 'delete-group', array( 'id' => 1, 'confirm' => 'yes' ) ),
			'delete: dry_run'               => array( 'delete-group', array( 'id' => 1, 'dry_run' => true ) ),
			'add: no products'              => array( 'add-group-products', array( 'id' => 1, 'products' => array() ) ),
			'add: 51 products'              => array( 'add-group-products', array( 'id' => 1, 'products' => range( 1, 51 ) ) ),
			'add: duplicates'               => array( 'add-group-products', array( 'id' => 1, 'products' => array( 2, 2 ) ) ),
			'add: confirm'                  => array( 'add-group-products', array( 'id' => 1, 'products' => array( 2 ), 'confirm' => true ) ),
			'remove: product zero'          => array( 'remove-group-products', array( 'id' => 1, 'products' => array( 0 ) ) ),
			'remove: 51 products'           => array( 'remove-group-products', array( 'id' => 1, 'products' => range( 1, 51 ) ) ),
			'set: no products'              => array( 'set-group-products', array( 'id' => 1 ) ),
			'set: 501 products'             => array( 'set-group-products', array( 'id' => 1, 'products' => range( 1, 501 ) ) ),
			'set: duplicates'               => array( 'set-group-products', array( 'id' => 1, 'products' => array( 2, 2 ) ) ),
			'set: a name in the list'       => array( 'set-group-products', array( 'id' => 1, 'products' => array( 'Boots' ) ) ),
			'set: dry_run'                  => array( 'set-group-products', array( 'id' => 1, 'products' => array( 2 ), 'dry_run' => true ) ),
			'to groups: no products'        => array( 'add-products-to-groups', array( 'group_ids' => array( 1 ) ) ),
			'to groups: 51 products'        => array( 'add-products-to-groups', array( 'products' => range( 1, 51 ), 'group_ids' => array( 1 ) ) ),
			'to groups: 21 group ids'       => array( 'add-products-to-groups', array( 'products' => array( 1 ), 'group_ids' => range( 1, 21 ) ) ),
			'to groups: group id a string'  => array( 'add-products-to-groups', array( 'products' => array( 1 ), 'group_ids' => array( '5' ) ) ),
			'to groups: 21 names'           => array( 'add-products-to-groups', array( 'products' => array( 1 ), 'new_group_names' => array_map( 'strval', range( 1, 21 ) ) ) ),
			'to groups: a name too long'    => array( 'add-products-to-groups', array( 'products' => array( 1 ), 'new_group_names' => array( str_repeat( 'a', 201 ) ) ) ),
			'to groups: a number as name'   => array( 'add-products-to-groups', array( 'products' => array( 1 ), 'new_group_names' => array( 5 ) ) ),
			'to groups: an empty name'      => array( 'add-products-to-groups', array( 'products' => array( 1 ), 'new_group_names' => array( '' ) ) ),
			'to groups: the old groups key' => array( 'add-products-to-groups', array( 'products' => array( 1 ), 'groups' => array( 'x' ) ) ),
		);
	}

	/**
	 * @dataProvider bad_inputs
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_the_schemas_reject_bad_input( string $name, array $input ): void {
		$this->assertFalse( self::accepts( $this->ability( $name ), $input ) );
	}

	public function test_a_whole_list_needs_its_list_and_a_partial_update_needs_only_the_id(): void {
		$this->assertSame( array( 'id', 'products' ), $this->ability( 'set-group-products' )->input_schema['required'] );
		$this->assertSame( array( 'name' ), $this->ability( 'create-group' )->input_schema['required'] );
		$this->assertSame( array( 'id' ), $this->ability( 'update-group' )->input_schema['required'] );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function every_ability(): array {
		return array(
			'create'    => array( 'create-group', array( 'name' => 'x' ) ),
			'update'    => array( 'update-group', array( 'id' => 1 ) ),
			'delete'    => array( 'delete-group', array( 'id' => 1 ) ),
			'add'       => array( 'add-group-products', array( 'id' => 1, 'products' => array( 1 ) ) ),
			'remove'    => array( 'remove-group-products', array( 'id' => 1, 'products' => array( 1 ) ) ),
			'set'       => array( 'set-group-products', array( 'id' => 1, 'products' => array( 1 ) ) ),
			'to groups' => array( 'add-products-to-groups', array( 'products' => array( 1 ), 'group_ids' => array( 1 ) ) ),
		);
	}

	/**
	 * @dataProvider every_ability
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_a_products_user_is_let_in_and_anyone_else_refused( string $name, array $input ): void {
		$permit = ( new Runner( AgentLogTest::silent() ) )->permit( $this->ability( $name ) );

		$this->caps = array( 'affibloom_products' );
		$this->assertTrue( $permit( $input ) );
		$this->caps = array( 'edit_posts', 'affibloom_insert_boxes', 'affibloom_settings', 'manage_options' );
		$this->assertFalse( $permit( $input ) );
		$this->caps = array();
		$this->assertFalse( $permit( $input ) );
	}

	/**
	 * @dataProvider every_ability
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_no_service_is_built_before_the_permission_check( string $name, array $input ): void {
		$built   = 0;
		$count   = static function () use ( &$built ): never {
			++$built;
			throw new LogicException( 'built' );
		};
		$ability = null;
		foreach ( ( new GroupAbilities( $count ) )->abilities() as $candidate ) {
			if ( 'affibloom/' . $name === $candidate->name ) {
				$ability = $candidate;
			}
		}
		$this->caps = array();

		$this->assertFalse( ( new Runner( AgentLogTest::silent() ) )->permit( $ability )( $input ) );
		$this->assertSame( 0, $built );
	}

	public function test_create_makes_a_group_with_cleaned_text_and_answers_its_id(): void {
		$answer = $this->call( 'create-group', array( 'name' => '  <b>Best</b>   Shoes ', 'description' => ' For the court. ' ) );

		$this->assertSame( array( 'id' => 1 ), $answer );
		$this->assertSame( 'Best Shoes', $this->groups->find( 1 )->name );
		$this->assertSame( 'For the court.', $this->groups->find( 1 )->description );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'create-group' )->output_schema, $answer ) );
	}

	public function test_create_without_a_description_makes_one_with_none(): void {
		$this->call( 'create-group', array( 'name' => 'Shoes' ) );

		$this->assertSame( '', $this->groups->find( 1 )->description );
	}

	public function test_create_refuses_a_blank_or_taken_name_with_422_and_makes_nothing(): void {
		$this->group( 'Shoes' );
		$before = $this->store();

		foreach ( array( array( '   ', 'Name is required.' ), array( 'shoes', 'A group with this name already exists.' ) ) as [ $name, $message ] ) {
			$error = $this->assertRefused( $this->call( 'create-group', array( 'name' => $name ) ), 'affibloom_invalid_field', 422 );
			$this->assertSame( $message, $error->get_error_message() );
			$this->assertSame( array( 'name' => $message ), $error->get_error_data()['fields'] );
		}
		$this->assertSame( $before, $this->store() );
	}

	public function test_an_update_without_description_keeps_it(): void {
		$id = $this->group( 'Shoes', array(), 'Keep me' );

		$answer = $this->call( 'update-group', array( 'id' => $id, 'name' => 'Best Shoes' ) );

		$this->assertSame( 'Best Shoes', $answer['name'] );
		$this->assertSame( 'Keep me', $answer['description'] );
		$this->assertSame( 'Keep me', $this->groups->find( $id )->description );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'update-group' )->output_schema, $answer ) );
	}

	public function test_an_update_without_name_keeps_it_and_an_empty_description_clears_it(): void {
		$id = $this->group( 'Shoes', array(), 'Old text' );

		$this->call( 'update-group', array( 'id' => $id, 'description' => 'New text' ) );
		$this->assertSame( 'Shoes', $this->groups->find( $id )->name );
		$this->assertSame( 'New text', $this->groups->find( $id )->description );

		$answer = $this->call( 'update-group', array( 'id' => $id, 'description' => '' ) );
		$this->assertSame( '', $answer['description'] );
		$this->assertSame( 'Shoes', $answer['name'] );

		$before = $this->store();
		$this->assertSame( 'Shoes', $this->call( 'update-group', array( 'id' => $id ) )['name'] );
		$this->assertEquals( $before, $this->store(), 'No key sent, nothing changed.' );
	}

	public function test_an_update_answers_the_published_count_and_the_slug(): void {
		$id = $this->group( 'Shoes', array( $this->product( 'One' ), $this->product( 'Two' ) ) );

		$answer = $this->call( 'update-group', array( 'id' => $id, 'name' => 'Best Shoes' ) );

		$this->assertSame( 'shoes', $answer['slug'] );
		$this->assertSame( 2, $answer['count'] );
	}

	public function test_an_update_of_an_unknown_group_is_404_and_a_bad_name_422(): void {
		$one = $this->group( 'Shoes', array(), 'Text' );
		$this->group( 'Pads' );

		$missing = $this->assertRefused( $this->call( 'update-group', array( 'id' => 99, 'name' => 'X' ) ), 'affibloom_not_found', 404 );
		$this->assertSame( 'This group does not exist.', $missing->get_error_message() );
		$this->assertRefused( $this->call( 'update-group', array( 'id' => $one, 'name' => 'pads' ) ), 'affibloom_invalid_field', 422 );
		$this->assertRefused( $this->call( 'update-group', array( 'id' => $one, 'name' => '  ' ) ), 'affibloom_invalid_field', 422 );
		$this->assertSame( 'Shoes', $this->groups->find( $one )->name );
		$this->assertSame( 'Text', $this->groups->find( $one )->description );
	}

	public function test_delete_without_confirm_true_is_400_and_deletes_nothing(): void {
		$id     = $this->group( 'Empty' );
		$before = $this->store();

		foreach ( array( array( 'id' => $id ), array( 'id' => $id, 'confirm' => false ) ) as $input ) {
			$this->assertRefused( $this->call( 'delete-group', $input ), 'affibloom_confirm_required', 400 );
			$this->assertSame( $before, $this->store() );
		}
	}

	public function test_delete_with_confirm_removes_an_empty_group_and_answers_its_id(): void {
		$id = $this->group( 'Empty' );

		$answer = $this->call( 'delete-group', array( 'id' => $id, 'confirm' => true ) );

		$this->assertSame( array( 'id' => $id ), $answer );
		$this->assertNull( $this->groups->find( $id ) );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'delete-group' )->output_schema, $answer ) );
	}

	public function test_delete_of_a_group_with_published_products_is_409_and_deletes_nothing(): void {
		$id     = $this->group( 'Shoes', array( $this->product( 'One' ) ) );
		$before = $this->store();

		$error = $this->assertRefused( $this->call( 'delete-group', array( 'id' => $id, 'confirm' => true ) ), 'affibloom_group_in_use', 409 );

		$this->assertSame( "You can't delete a Group if it has associated Links. Remove all Links using this Group first.", $error->get_error_message() );
		$this->assertSame( $before, $this->store() );
	}

	public function test_delete_of_an_unknown_group_is_404(): void {
		$this->assertRefused( $this->call( 'delete-group', array( 'id' => 99, 'confirm' => true ) ), 'affibloom_not_found', 404 );
	}

	public function test_add_puts_products_last_in_the_order_sent_and_lists_the_ones_already_in(): void {
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$three = $this->product( 'Three' );
		$id    = $this->group( 'Shoes', array( $one ) );

		$answer = $this->call( 'add-group-products', array( 'id' => $id, 'products' => array( $three, $one, $two ) ) );

		$this->assertSame( array( 'added' => array( $three, $two ), 'already' => array( $one ) ), $answer );
		$this->assertSame( array( $one, $three, $two ), $this->groups->saved_order( $id ) );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'add-group-products' )->output_schema, $answer ) );
		$this->assertSame( array( 'added' => array(), 'already' => array( $one, $three, $two ) ), $this->call( 'add-group-products', array( 'id' => $id, 'products' => array( $one, $three, $two ) ) ), 'A repeat adds nothing.' );
	}

	public function test_add_with_a_product_that_is_not_published_or_a_group_that_is_not_there_is_404_and_adds_nothing(): void {
		$one    = $this->product( 'One' );
		$id     = $this->group( 'Shoes' );
		$before = $this->store();

		$no_product = $this->assertRefused( $this->call( 'add-group-products', array( 'id' => $id, 'products' => array( $one, 999 ) ) ), 'affibloom_not_found', 404 );
		$no_group   = $this->assertRefused( $this->call( 'add-group-products', array( 'id' => 99, 'products' => array( $one ) ) ), 'affibloom_not_found', 404 );

		$this->assertSame( 'This product does not exist.', $no_product->get_error_message() );
		$this->assertSame( 'This group does not exist.', $no_group->get_error_message() );
		$this->assertSame( $before, $this->store() );
	}

	public function test_remove_takes_products_out_and_lists_only_the_ones_that_were_in(): void {
		$one = $this->product( 'One' );
		$two = $this->product( 'Two' );
		$id  = $this->group( 'Shoes', array( $one, $two ) );

		$answer = $this->call( 'remove-group-products', array( 'id' => $id, 'products' => array( 999, $two ) ) );

		$this->assertSame( array( 'removed' => array( $two ) ), $answer );
		$this->assertSame( array( $one ), $this->groups->member_ids( $id ) );
		$this->assertNotNull( $this->products->get( $two ), 'The product stays.' );
		$this->assertSame( array( 'removed' => array() ), $this->call( 'remove-group-products', array( 'id' => $id, 'products' => array( $two ) ) ), 'A repeat removes nothing more.' );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'remove-group-products' )->output_schema, $answer ) );
		$this->assertRefused( $this->call( 'remove-group-products', array( 'id' => 99, 'products' => array( $one ) ) ), 'affibloom_not_found', 404 );
	}

	public function test_dropping_a_member_needs_confirm_and_lists_it(): void {
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$three = $this->product( 'Three' );
		$id    = $this->group( 'Shoes', array( $one, $two, $three ) );
		$this->assertSame( Confirm::When, $this->ability( 'set-group-products' )->confirm );

		$refused = $this->assertRefused( $this->call( 'set-group-products', array( 'id' => $id, 'products' => array( $three, $one ) ) ), 'affibloom_confirm_required', 400 );

		$this->assertSame( array( array( 'id' => $two, 'name' => 'Two' ) ), $refused->get_error_data()['would_remove'] );
		$this->assertArrayNotHasKey( 'would_change', $refused->get_error_data() );
	}

	public function test_an_unconfirmed_drop_changes_nothing(): void {
		$one    = $this->product( 'One' );
		$two    = $this->product( 'Two' );
		$id     = $this->group( 'Shoes', array( $one, $two ) );
		$before = $this->store();

		foreach ( array( array(), array( 'confirm' => false ) ) as $extra ) {
			$this->assertRefused( $this->call( 'set-group-products', array( 'id' => $id, 'products' => array( $two ) ) + $extra ), 'affibloom_confirm_required', 400 );
			$this->assertRefused( $this->call( 'set-group-products', array( 'id' => $id, 'products' => array() ) + $extra ), 'affibloom_confirm_required', 400 );
			$this->assertSame( $before, $this->store() );
		}
	}

	public function test_a_confirmed_drop_replaces_the_list_and_the_products_stay(): void {
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$three = $this->product( 'Three' );
		$id    = $this->group( 'Shoes', array( $one, $two ) );

		$answer = $this->call( 'set-group-products', array( 'id' => $id, 'products' => array( $three, $one ), 'confirm' => true ) );

		$this->assertSame( array( 'members' => array( $three, $one ) ), $answer );
		$this->assertSame( array( $three, $one ), $this->groups->saved_order( $id ) );
		$this->assertEqualsCanonicalizing( array( $one, $three ), $this->groups->member_ids( $id ) );
		$this->assertNotNull( $this->products->get( $two ), 'The product stays.' );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'set-group-products' )->output_schema, $answer ) );
		$this->assertSame( array( 'members' => array() ), $this->call( 'set-group-products', array( 'id' => $id, 'products' => array(), 'confirm' => true ) ) );
		$this->assertSame( array(), $this->groups->member_ids( $id ) );
	}

	public function test_a_reorder_or_an_add_needs_no_confirm(): void {
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$three = $this->product( 'Three' );
		$id    = $this->group( 'Shoes', array( $one, $two ) );

		$reordered = $this->call( 'set-group-products', array( 'id' => $id, 'products' => array( $two, $one ) ) );
		$this->assertSame( array( 'members' => array( $two, $one ) ), $reordered );

		$added = $this->call( 'set-group-products', array( 'id' => $id, 'products' => array( $three, $two, $one ) ) );
		$this->assertSame( array( 'members' => array( $three, $two, $one ) ), $added );
		$this->assertSame( array( $three, $two, $one ), $this->groups->saved_order( $id ) );
	}

	public function test_set_with_a_product_that_is_not_published_is_404_and_changes_nothing(): void {
		$one    = $this->product( 'One' );
		$two    = $this->product( 'Two' );
		$id     = $this->group( 'Shoes', array( $one, $two ) );
		$before = $this->store();

		$this->assertRefused( $this->call( 'set-group-products', array( 'id' => $id, 'products' => array( 999, $one ), 'confirm' => true ) ), 'affibloom_not_found', 404 );
		$this->assertSame( $before, $this->store(), 'The drop of the second product did not happen.' );
		$this->assertRefused( $this->call( 'set-group-products', array( 'id' => 99, 'products' => array( $one ), 'confirm' => true ) ), 'affibloom_not_found', 404 );
	}

	public function test_the_confirm_check_and_the_write_read_the_list_the_same_way(): void {
		$one = $this->product( 'One' );
		$two = $this->product( 'Two' );
		$id  = $this->group( 'Shoes', array( $one, $two ) );
		// A list the schema would refuse, sent straight to the closures: a repeat, a zero, a text and a negative number.
		$list = array( $two, $two, 0, '100', -4 );

		$refused = $this->assertRefused( $this->call( 'set-group-products', array( 'id' => $id, 'products' => $list ) ), 'affibloom_confirm_required', 400 );
		$this->assertSame( array( array( 'id' => $one, 'name' => 'One' ) ), $refused->get_error_data()['would_remove'] );

		$answer = $this->call( 'set-group-products', array( 'id' => $id, 'products' => $list, 'confirm' => true ) );
		$this->assertSame( array( 'members' => array( $two ) ), $answer );
	}

	public function test_products_to_groups_keeps_ids_and_names_apart(): void {
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$shoes = $this->group( 'Shoes', array( $one ) );

		$answer = $this->call( 'add-products-to-groups', array( 'products' => array( $one, $two ), 'group_ids' => array( $shoes ), 'new_group_names' => array( ' Fresh ' ) ) );

		$fresh = $this->groups->find_id_by_name( 'Fresh' );
		$this->assertNotNull( $fresh );
		$this->assertSame( array( 'groups' => array( $shoes, $fresh ), 'updated' => 2 ), $answer );
		$this->assertSame( array( $one, $two ), $this->groups->member_ids( $shoes ) );
		$this->assertSame( array( $one, $two ), $this->groups->member_ids( $fresh ) );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'add-products-to-groups' )->output_schema, $answer ) );
	}

	public function test_a_digit_string_name_stays_a_name(): void {
		$one   = $this->product( 'One' );
		$shoes = $this->group( 'Shoes' );

		$answer = $this->call( 'add-products-to-groups', array( 'products' => array( $one ), 'new_group_names' => array( (string) $shoes ) ) );

		$made = $this->groups->find_id_by_name( (string) $shoes );
		$this->assertNotNull( $made, 'A group named "' . $shoes . '" was made.' );
		$this->assertNotSame( $shoes, $made );
		$this->assertSame( array( $made ), $answer['groups'] );
		$this->assertSame( array(), $this->groups->member_ids( $shoes ), 'The number was not read as the id of group ' . $shoes . '.' );
		$this->assertSame( array( $one ), $this->groups->member_ids( $made ) );
	}

	public function test_products_to_groups_needs_a_group_by_id_or_by_name(): void {
		$one    = $this->product( 'One' );
		$before = $this->store();

		foreach ( array( array(), array( 'group_ids' => array() ), array( 'new_group_names' => array( '   ', '<b></b>' ) ) ) as $groups ) {
			$this->assertRefused( $this->call( 'add-products-to-groups', array( 'products' => array( $one ) ) + $groups ), 'affibloom_invalid_input', 400 );
		}
		$this->assertSame( $before, $this->store() );
	}

	public function test_products_to_groups_with_an_unknown_group_or_product_is_404_and_makes_no_group(): void {
		$one    = $this->product( 'One' );
		$shoes  = $this->group( 'Shoes' );
		$before = $this->store();

		$this->assertRefused( $this->call( 'add-products-to-groups', array( 'products' => array( $one ), 'group_ids' => array( 99 ), 'new_group_names' => array( 'Fresh' ) ) ), 'affibloom_not_found', 404 );
		$this->assertRefused( $this->call( 'add-products-to-groups', array( 'products' => array( $one, 999 ), 'group_ids' => array( $shoes ), 'new_group_names' => array( 'Fresh' ) ) ), 'affibloom_not_found', 404 );

		$this->assertSame( $before, $this->store() );
	}

	public function test_products_to_groups_refuses_the_whole_call_for_a_new_name_too_long_once_stored(): void {
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, $value ) => 'pre_term_name' === $hook ? htmlspecialchars( (string) $value, ENT_NOQUOTES, 'UTF-8', false ) : $value
		);
		$one    = $this->product( 'One' );
		$shoes  = $this->group( 'Shoes' );
		$before = $this->store();

		$answer = $this->call( 'add-products-to-groups', array( 'products' => array( $one ), 'group_ids' => array( $shoes ), 'new_group_names' => array( 'Fresh', str_repeat( '&', 100 ) ) ) );

		$this->assertRefused( $answer, 'affibloom_invalid_field', 422 );
		$this->assertSame( array( 'name' => 'A group name can be at most 200 characters (an & or < counts as several).' ), $answer->get_error_data()['fields'] );
		$this->assertSame( $before, $this->store(), 'No group was made and the product joined none.' );
		$this->assertStringContainsString( 'refused', $this->ability( 'add-products-to-groups' )->description );
		$this->assertStringContainsString( 'counts as several', $this->ability( 'add-products-to-groups' )->description );
	}

	public function test_create_and_update_refuse_a_name_too_long_once_stored_with_422(): void {
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, $value ) => 'pre_term_name' === $hook ? htmlspecialchars( (string) $value, ENT_NOQUOTES, 'UTF-8', false ) : $value
		);
		$shoes  = $this->group( 'Shoes' );
		$before = $this->store();
		$long   = str_repeat( '&', 100 );

		$this->assertRefused( $this->call( 'create-group', array( 'name' => $long ) ), 'affibloom_invalid_field', 422 );
		$this->assertRefused( $this->call( 'update-group', array( 'id' => $shoes, 'name' => $long ) ), 'affibloom_invalid_field', 422 );
		$this->assertSame( $before, $this->store() );
	}

	public function test_products_to_groups_with_only_names_that_clean_to_nothing_is_the_400_before_anything_is_written(): void {
		$one    = $this->product( 'One' );
		$before = $this->store();

		$this->assertRefused( $this->call( 'add-products-to-groups', array( 'products' => array( $one ), 'group_ids' => array(), 'new_group_names' => array( '<i></i>' ) ) ), 'affibloom_invalid_input', 400 );
		$this->assertSame( $before, $this->store() );
	}

	public function test_the_text_limits_are_not_called_storage_limits(): void {
		foreach ( array( 'create-group', 'update-group' ) as $name ) {
			$this->assertStringNotContainsString( 'storage', $this->ability( $name )->description );
		}
	}
}
