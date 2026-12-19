<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\Tables\TableData;
use Affibloom\Domain\Table\Table;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\FieldAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\TableKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG35: create-field, update-field and delete-field, over the real FieldsService on in-memory storage.
 */
final class FieldWriteAbilitiesTest extends TestCase {

	private InMemoryFieldRepository $library;
	private InMemoryProductRepository $products;
	private TableKit $kit;

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_products' );

	protected function setUp(): void {
		parent::setUp();
		$this->library  = new InMemoryFieldRepository();
		$this->products = new InMemoryProductRepository();
		$this->kit      = new TableKit();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text ): string => htmlspecialchars_decode( $text, ENT_QUOTES ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ) );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
	}

	private function service(): FieldsService {
		$data = new TableData( $this->kit->service() );

		return new FieldsService( $this->library, $this->products, new InMemoryFieldUsage( $this->products ), null, static fn( int $id ): array => $data->using_field( $id ) );
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$service = $this->service();

		return ( new FieldAbilities( static fn() => $service ) )->abilities();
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

	private function field( string $name = 'Weight', string $type = 'number', string $description = 'Grams.' ): int {
		return $this->service()->create( $name, $type, $description )->id;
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

	private function store(): ?object {
		return $this->library->stored;
	}

	public function test_the_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$expected = array(
			'create-field' => array( array( 'rest:POST /fields', 'ext:Api::create_field' ), Confirm::Never, false, false ),
			'update-field' => array( array( 'rest:POST /fields/(?P<id>\d+)', 'rest:PUT /fields/(?P<id>\d+)', 'rest:PATCH /fields/(?P<id>\d+)', 'ext:Api::rename_field' ), Confirm::Never, false, true ),
			'delete-field' => array( array( 'rest:DELETE /fields/(?P<id>\d+)' ), Confirm::Always, true, false ),
		);
		foreach ( $expected as $name => [ $covers, $confirm, $destructive, $idempotent ] ) {
			$ability = $this->ability( $name );
			$this->assertSame( $covers, $ability->covers, $name );
			$this->assertSame( $confirm, $ability->confirm, $name );
			$this->assertSame( $destructive, $ability->annotations->destructive, $name );
			$this->assertSame( $idempotent, $ability->annotations->idempotent, $name );
			$this->assertFalse( $ability->annotations->readonly, $name );
			$this->assertFalse( $ability->annotations->open_world, $name );
			$this->assertSame( Category::Fields, $ability->category, $name );
			$this->assertNull( $ability->preview, $name );
			$this->assertNotContains( 'confirm', $ability->input_schema['required'], $name );
		}
	}

	public function test_the_descriptions_name_the_refusals_and_the_confirm_rule(): void {
		$delete = $this->ability( 'delete-field' )->description;
		foreach ( array( 'affibloom_field_built_in', 'affibloom_field_in_use', 'trashed products included', 'affibloom_field_in_table', 'comparison tables', 'confirm: true' ) as $words ) {
			$this->assertStringContainsString( $words, $delete );
		}
		$update = $this->ability( 'update-field' )->description;
		foreach ( array( 'leave out keeps', 'built-in field takes only a new name', '422' ) as $words ) {
			$this->assertStringContainsString( $words, $update );
		}
		$this->assertStringContainsString( 'ability_invalid_input', $update );
		$this->assertStringContainsString( 'ability_invalid_input', $this->ability( 'create-field' )->description );
		$this->assertStringContainsString( 'become 1.0', $update );
		$this->assertStringNotContainsString( 'over 80 characters, or a description over', $update );
	}

	public function test_the_schemas_accept_valid_input(): void {
		$this->assertTrue( self::accepts( $this->ability( 'create-field' ), array( 'name' => 'Weight', 'type' => 'text' ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'create-field' ), array( 'name' => str_repeat( 'a', 80 ), 'type' => 'numbered_list', 'description' => str_repeat( 'b', 1000 ) ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'update-field' ), array( 'id' => 100 ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'update-field' ), array( 'id' => 100, 'name' => 'A', 'type' => 'rating', 'description' => '' ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'delete-field' ), array( 'id' => 100, 'confirm' => true ) ) );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function bad_inputs(): array {
		return array(
			'create: no name'              => array( 'create-field', array( 'type' => 'text' ) ),
			'create: no type'              => array( 'create-field', array( 'name' => 'a' ) ),
			'create: name too long'        => array( 'create-field', array( 'name' => str_repeat( 'a', 81 ), 'type' => 'text' ) ),
			'create: description too long' => array( 'create-field', array( 'name' => 'a', 'type' => 'text', 'description' => str_repeat( 'b', 1001 ) ) ),
			'create: confirm'              => array( 'create-field', array( 'name' => 'a', 'type' => 'text', 'confirm' => true ) ),
			'update: no id'                => array( 'update-field', array( 'name' => 'a' ) ),
			'update: id zero'              => array( 'update-field', array( 'id' => 0 ) ),
			'update: name too long'        => array( 'update-field', array( 'id' => 1, 'name' => str_repeat( 'a', 81 ) ) ),
			'update: dry_run'              => array( 'update-field', array( 'id' => 1, 'dry_run' => true ) ),
			'delete: no id'                => array( 'delete-field', array( 'confirm' => true ) ),
			'delete: confirm a string'     => array( 'delete-field', array( 'id' => 1, 'confirm' => 'yes' ) ),
			'delete: dry_run'              => array( 'delete-field', array( 'id' => 1, 'dry_run' => true ) ),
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

	public function test_the_type_enum_is_the_choosable_kinds_and_the_required_keys_are_as_documented(): void {
		$this->assertSame( array( 'text', 'copy_clipboard', 'textarea', 'number', 'rating', 'bulleted_list', 'numbered_list' ), $this->ability( 'create-field' )->input_schema['properties']['type']['enum'] );
		$this->assertSame( array( 'name', 'type' ), $this->ability( 'create-field' )->input_schema['required'] );
		$this->assertSame( array( 'id' ), $this->ability( 'update-field' )->input_schema['required'] );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function every_ability(): array {
		return array(
			'create' => array( 'create-field', array( 'name' => 'x', 'type' => 'text' ) ),
			'update' => array( 'update-field', array( 'id' => 100 ) ),
			'delete' => array( 'delete-field', array( 'id' => 100 ) ),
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
		foreach ( ( new FieldAbilities( $count ) )->abilities() as $candidate ) {
			if ( 'affibloom/' . $name === $candidate->name ) {
				$ability = $candidate;
			}
		}
		$this->caps = array();

		$this->assertFalse( ( new Runner( AgentLogTest::silent() ) )->permit( $ability )( $input ) );
		$this->assertSame( 0, $built );
	}

	public function test_create_makes_a_field_with_cleaned_text_and_answers_its_row(): void {
		$answer = $this->call( 'create-field', array( 'name' => '  <b>Weight</b>   limit ', 'type' => 'number', 'description' => ' In grams. ' ) );

		$this->assertSame(
			array(
				'id'          => 100,
				'name'        => 'Weight limit',
				'type'        => 'number',
				'type_label'  => 'Number',
				'description' => 'In grams.',
				'built_in'    => false,
				'usage'       => 0,
			),
			$answer
		);
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'create-field' )->output_schema, $answer ) );
		$this->assertSame( 'Weight limit', $this->service()->get( 100 )->name );
	}

	public function test_create_without_a_description_makes_one_with_none(): void {
		$this->assertSame( '', $this->call( 'create-field', array( 'name' => 'Weight', 'type' => 'text' ) )['description'] );
	}

	public function test_create_refuses_a_blank_name_with_422_under_name_and_makes_nothing(): void {
		$error = $this->assertRefused( $this->call( 'create-field', array( 'name' => '   ', 'type' => 'text' ) ), 'affibloom_invalid_field', 422 );

		$this->assertSame( 'Title is required.', $error->get_error_message() );
		$this->assertSame( array( 'name' => 'Title is required.' ), $error->get_error_data()['fields'] );
		$this->assertNull( $this->store() );
	}

	public function test_an_update_without_description_keeps_it_and_the_type(): void {
		$id = $this->field( 'Weight', 'number', 'Keep me' );

		$answer = $this->call( 'update-field', array( 'id' => $id, 'name' => 'Mass' ) );

		$this->assertSame( array( 'Mass', 'number', 'Keep me' ), array( $answer['name'], $answer['type'], $answer['description'] ) );
		$this->assertSame( 'Keep me', $this->service()->get( $id )->description );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'update-field' )->output_schema, $answer ) );
	}

	public function test_an_update_can_change_the_type_alone_and_an_empty_description_clears_it(): void {
		$id = $this->field();

		$this->assertSame( 'rating', $this->call( 'update-field', array( 'id' => $id, 'type' => 'rating' ) )['type'] );
		$this->assertSame( 'Weight', $this->service()->get( $id )->name );

		$answer = $this->call( 'update-field', array( 'id' => $id, 'description' => '' ) );
		$this->assertSame( array( '', 'rating', 'Weight' ), array( $answer['description'], $answer['type'], $answer['name'] ) );
	}

	public function test_an_update_answers_how_many_products_have_the_field(): void {
		$id      = $this->field();
		$product = (int) $this->products->save( Product::draft( 'One', AffiliateUrl::from_string( 'https://www.example.com/one' ), Settings::from_array( array() ) ) )->id;
		$this->service()->attach( $product, $id );

		$this->assertSame( 1, $this->call( 'update-field', array( 'id' => $id, 'name' => 'Mass' ) )['usage'] );
	}

	public function test_an_update_of_a_bad_name_is_422_and_of_an_unknown_field_404_and_changes_nothing(): void {
		$id = $this->field();

		$this->assertRefused( $this->call( 'update-field', array( 'id' => $id, 'name' => '  ', 'description' => 'New.' ) ), 'affibloom_invalid_field', 422 );
		$missing = $this->assertRefused( $this->call( 'update-field', array( 'id' => 4242, 'name' => 'X' ) ), 'affibloom_not_found', 404 );

		$this->assertSame( 'That field does not exist.', $missing->get_error_message() );
		$this->assertSame( array( 'Weight', 'Grams.' ), array( $this->service()->get( $id )->name, $this->service()->get( $id )->description ) );
	}

	public function test_a_built_in_field_is_renamed_but_refuses_a_type_or_a_description(): void {
		$answer = $this->call( 'update-field', array( 'id' => 99990, 'name' => 'Title' ) );
		$this->assertSame( array( 'Title', true ), array( $answer['name'], $answer['built_in'] ) );

		$stored = $this->store();
		foreach ( array( 'type' => 'rating', 'description' => 'Words.' ) as $key => $value ) {
			$error = $this->assertRefused( $this->call( 'update-field', array( 'id' => 99990, 'name' => 'Other', $key => $value ) ), 'affibloom_invalid_field', 422 );
			$this->assertSame( array( $key => 'A built-in field can only be renamed.' ), $error->get_error_data()['fields'] );
		}
		$this->assertSame( $stored, $this->store() );
		$this->assertSame( 'Title', $this->service()->get( 99990 )->name );
	}

	public function test_delete_without_confirm_true_is_400_and_deletes_nothing(): void {
		$id     = $this->field();
		$stored = $this->store();

		foreach ( array( array( 'id' => $id ), array( 'id' => $id, 'confirm' => false ) ) as $input ) {
			$this->assertRefused( $this->call( 'delete-field', $input ), 'affibloom_confirm_required', 400 );
			$this->assertSame( $stored, $this->store() );
		}
		$this->assertNotNull( $this->service()->get( $id ) );
	}

	public function test_delete_with_confirm_removes_an_unused_field_and_answers_its_id(): void {
		$id = $this->field();

		$answer = $this->call( 'delete-field', array( 'id' => $id, 'confirm' => true ) );

		$this->assertSame( array( 'id' => $id ), $answer );
		$this->assertNull( $this->service()->get( $id ) );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'delete-field' )->output_schema, $answer ) );
	}

	public function test_delete_of_a_built_in_field_is_409_and_deletes_nothing(): void {
		$stored = $this->store();

		$error = $this->assertRefused( $this->call( 'delete-field', array( 'id' => 99990, 'confirm' => true ) ), 'affibloom_field_built_in', 409 );

		$this->assertSame( "This is a built-in field, so it can't be deleted.", $error->get_error_message() );
		$this->assertSame( $stored, $this->store() );
	}

	public function test_delete_of_a_field_a_product_has_is_409_and_deletes_nothing(): void {
		$id      = $this->field();
		$product = (int) $this->products->save( Product::draft( 'One', AffiliateUrl::from_string( 'https://www.example.com/one' ), Settings::from_array( array() ) ) )->id;
		$this->service()->attach( $product, $id );
		$stored = $this->store();

		$error = $this->assertRefused( $this->call( 'delete-field', array( 'id' => $id, 'confirm' => true ) ), 'affibloom_field_in_use', 409 );

		$this->assertSame( "You can't delete a Field if there are Links using it. Remove all Links using this Field first.", $error->get_error_message() );
		$this->assertSame( $stored, $this->store() );
		$this->assertNotNull( $this->service()->get( $id ) );
	}

	/** A comparison table that shows these fields, stored. */
	private function table( string $title, array $fields ): int {
		$groups = array(
			array(
				'id'     => 'g1',
				'fields' => $fields,
			),
		);

		return (int) $this->kit->tables->save( new Table( null, $title, groups: $groups ) )->id;
	}

	public function test_delete_of_a_field_tables_use_is_409_lists_them_and_deletes_nothing(): void {
		$id     = $this->field();
		$other  = $this->field( 'Height' );
		$first  = $this->table( 'Shoes &amp; Socks', array( $id, $other ) );
		$this->table( 'Untouched', array( $other ) );
		$third  = $this->table( 'Hats', array( $id ) );
		$stored = $this->store();
		$saved  = $this->kit->tables->stored;

		$error = $this->assertRefused( $this->call( 'delete-field', array( 'id' => $id, 'confirm' => true ) ), 'affibloom_field_in_table', 409 );

		$this->assertSame( 'This field is used by comparison tables. Remove it from them first: Shoes & Socks, Hats', $error->get_error_message() );
		$this->assertSame(
			array(
				array( 'id' => $first, 'title' => 'Shoes & Socks' ),
				array( 'id' => $third, 'title' => 'Hats' ),
			),
			$error->get_error_data()['tables']
		);
		$this->assertSame( $stored, $this->store() );
		$this->assertNotNull( $this->service()->get( $id ) );
		$this->assertSame( $saved, $this->kit->tables->stored );
	}

	public function test_a_field_tables_use_is_refused_without_any_write_and_stays_in_the_library(): void {
		$id = $this->field();
		$this->table( 'Hats', array( $id ) );
		$saves = $this->library->saves;

		$this->assertRefused( $this->call( 'delete-field', array( 'id' => $id, 'confirm' => true ) ), 'affibloom_field_in_table', 409 );

		$this->assertSame( $saves, $this->library->saves );
		$this->assertNotNull( $this->service()->get( $id ) );
	}

	public function test_a_missing_field_a_table_still_lists_is_404_without_any_write(): void {
		$this->table( 'Ghost', array( 4242 ) );
		$saves = $this->library->saves;

		$this->assertRefused( $this->call( 'delete-field', array( 'id' => 4242, 'confirm' => true ) ), 'affibloom_not_found', 404 );

		$this->assertSame( $saves, $this->library->saves );
	}

	public function test_delete_of_a_built_in_or_product_field_is_refused_before_the_table_rule(): void {
		$this->table( 'Spec', array( 99990 ) );
		$this->assertRefused( $this->call( 'delete-field', array( 'id' => 99990, 'confirm' => true ) ), 'affibloom_field_built_in', 409 );

		$id      = $this->field();
		$product = (int) $this->products->save( Product::draft( 'One', AffiliateUrl::from_string( 'https://www.example.com/one' ), Settings::from_array( array() ) ) )->id;
		$this->service()->attach( $product, $id );
		$this->table( 'Both', array( $id ) );
		$this->assertRefused( $this->call( 'delete-field', array( 'id' => $id, 'confirm' => true ) ), 'affibloom_field_in_use', 409 );
	}

	public function test_delete_of_a_field_no_table_and_no_product_uses_still_works_beside_other_tables(): void {
		$id = $this->field();
		$this->table( 'Elsewhere', array( $this->field( 'Height' ) ) );

		$this->assertSame( array( 'id' => $id ), $this->call( 'delete-field', array( 'id' => $id, 'confirm' => true ) ) );
		$this->assertNull( $this->service()->get( $id ) );
	}

	public function test_delete_of_an_unknown_field_is_404(): void {
		$this->assertRefused( $this->call( 'delete-field', array( 'id' => 4242, 'confirm' => true ) ), 'affibloom_not_found', 404 );
	}
}
