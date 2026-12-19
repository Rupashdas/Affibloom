<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Tables\TableData;
use Affibloom\Application\Tables\TableService;
use Affibloom\Application\Tables\TableValues;
use Affibloom\Domain\Fields\FieldLibrary;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Domain\Table\Table;
use Affibloom\Domain\Table\TablePage;
use Affibloom\Domain\Table\TableRepository;
use Affibloom\Domain\Table\TableStyle;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\TableAbilities;
use Affibloom\Interface\Abilities\Reversibility;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\TableKit;
use Affibloom\Tests\Unit\Fakes\TablePreviewKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use Closure;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG39: add-table-row, remove-table-row, add-table-row-field, remove-table-row-field, move-table-field and
 * reorder-table, over the real TableService on in-memory storage.
 */
final class TableRowAbilitiesTest extends TestCase {

	private const NAMES = array( 'add-table-row', 'remove-table-row', 'add-table-row-field', 'remove-table-row-field', 'move-table-field', 'reorder-table' );

	private const MISSING_FIELD = 'That field is no longer in this table. Reload to see the latest version.';

	private TableKit $kit;

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_products' );

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new TableKit();
		TablePreviewKit::stub();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ) );
		Functions\when( 'wp_kses' )->alias( static fn( string $text, array $allowed ): string => strip_tags( $text, array_map( static fn( string $tag ): string => "<$tag>", array_keys( $allowed ) ) ) );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$service = $this->kit->service();
		$data    = new TableData( $service );

		return ( new TableAbilities( static fn() => $data, static fn() => null, static fn() => $service ) )->abilities();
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

	private function table( string $name = 'Shoes' ): int {
		return (int) $this->kit->service()->create( $name, TableStyle::Column )->id;
	}

	private function revision( int $table ): int {
		return $this->kit->tables->stored[ $table ]->revision;
	}

	/** @return list<string> */
	private function rows( int $table ): array {
		return array_column( $this->kit->tables->stored[ $table ]->groups, 'id' );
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

	/**
	 * A table holding one product, so with the starting layout (rows: image; name, rating, price; button).
	 *
	 * @return array{int, int, list<string>} The table, the product, the three rows' ids.
	 */
	private function with_a_product(): array {
		$id      = $this->table();
		$product = $this->kit->product( 'One' );
		$this->call( 'add-table-products', array( 'id' => $id, 'revision' => 1, 'product' => $product ) );

		return array( $id, $product, $this->rows( $id ) );
	}

	public function test_the_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$group   = 'rest:%s /tables/(?P<id>\d+)/groups';
		$one     = $group . '/(?P<group>[A-Za-z0-9_-]+)';
		$expects = array(
			'add-table-row'          => array( array( sprintf( $group, 'POST' ) ), Confirm::Never, false, false ),
			'remove-table-row'       => array( array( sprintf( $one, 'DELETE' ) ), Confirm::Always, true, false ),
			'add-table-row-field'    => array( array( sprintf( $one, 'POST' ) . '/fields' ), Confirm::Never, false, false ),
			'remove-table-row-field' => array( array( sprintf( $one, 'DELETE' ) . '/fields/(?P<field>\d+)' ), Confirm::Never, false, false ),
			'move-table-field'       => array( array( sprintf( $one, 'POST' ) . '/fields/(?P<field>\d+)/move' ), Confirm::Never, false, false ),
			'reorder-table'          => array( array( 'rest:PUT /tables/(?P<id>\d+)/order' ), Confirm::Never, false, true ),
		);
		$this->assertSame( self::NAMES, array_keys( $expects ) );
		foreach ( $expects as $name => [ $covers, $confirm, $destructive, $idempotent ] ) {
			$ability = $this->ability( $name );
			$this->assertSame( $covers, $ability->covers, $name );
			$this->assertSame( $confirm, $ability->confirm, $name );
			$this->assertSame( $destructive, $ability->annotations->destructive, $name );
			$this->assertSame( $idempotent, $ability->annotations->idempotent, $name );
			$this->assertFalse( $ability->annotations->readonly, $name );
			$this->assertFalse( $ability->annotations->open_world, $name );
			$this->assertNull( $ability->preview, $name );
			$this->assertNotContains( 'confirm', $ability->input_schema['required'], $name );
			$this->assertSame( array( 'id', 'revision' ), array_slice( $ability->input_schema['required'], 0, 2 ), $name );
		}
	}

	public function test_the_descriptions_say_what_the_calls_do_and_refuse(): void {
		$words = array(
			'add-table-row'          => array( 'empty', 'affibloom_table_no_products', 'affibloom_table_empty_group', '409', 'affibloom_table_changed', 'data.revision', 'affibloom_table_not_found' ),
			'remove-table-row'       => array( 'values', 'kept', 'confirm: true', 'affibloom_confirm_required', 'first row', 'affibloom_table_row_missing', '404', 'affibloom_table_changed' ),
			'add-table-row-field'    => array( 'every product', 'affibloom_table_field_exists', 'affibloom_table_no_products', 'affibloom_table_field_invalid', '422', 'affibloom_table_row_missing', 'affibloom_table_changed' ),
			'remove-table-row-field' => array( 'values', 'kept', 'affibloom_table_field_missing', 'affibloom_table_row_missing', 'left empty', 'affibloom_table_changed' ),
			'move-table-field'       => array( 'to_row', 'position', 'affibloom_table_field_exists', 'affibloom_table_field_missing', 'affibloom_table_row_missing', 'affibloom_table_changed' ),
			'reorder-table'          => array( 'exactly one', 'products', 'rows', 'cell', 'affibloom_invalid_input', 'affibloom_table_invalid_order', '409', 'affibloom_table_row_missing', 'ability_invalid_input', 'affibloom_table_changed' ),
		);
		foreach ( $words as $name => $needles ) {
			$description = $this->ability( $name )->description;
			foreach ( $needles as $needle ) {
				$this->assertStringContainsString( $needle, $description, "$name: $needle" );
			}
		}
	}

	public function test_remove_table_row_says_exactly_what_is_lost_and_what_is_kept(): void {
		$remove = $this->ability( 'remove-table-row' );

		$this->assertSame( Reversibility::Permanent, $remove->reversibility );
		$this->assertStringStartsWith( Reversibility::Permanent->sentence(), $remove->description );
		// The row (its ID and place) is gone for good; the values are kept and come back into a new row.
		foreach ( array( 'The row itself cannot be brought back', 'new ID', 'add-table-row', 'add-table-row-field', 'values' ) as $words ) {
			$this->assertStringContainsString( $words, $remove->description, $words );
		}
	}

	public function test_a_row_id_is_any_text_without_control_characters_so_every_stored_id_fits(): void {
		$pattern = $this->ability( 'remove-table-row' )->input_schema['properties']['row']['pattern'];
		// A table moved in from Lasso, or put by the Extension, may hold ids such as uniqid( '', true ) makes, or ones with a space.
		foreach ( array( 'g_0123456789ab', 'rating', 'A-b_9', 'x', '65f1c2a3b4d5e6.12345678', 'my row', 'a/b', "\u{e9}", str_repeat( 'a', 100 ) ) as $stored ) {
			// Core checks a pattern as '#' . pattern . '#u' (rest_validate_json_schema_pattern); the guard's helper uses '/'.
			$this->assertSame( 1, preg_match( '#' . str_replace( '#', '\\#', $pattern ) . '#u', $stored ), $stored );
			foreach ( array( 'remove-table-row', 'reorder-table' ) as $name ) {
				$input = 'remove-table-row' === $name ? array( 'row' => $stored, 'confirm' => true ) : array( 'rows' => array( $stored ) );
				$this->assertTrue( self::accepts( $this->ability( $name ), array( 'id' => 1, 'revision' => 1 ) + $input ), "$name: $stored" );
			}
			$this->assertTrue( self::accepts( $this->ability( 'move-table-field' ), array( 'id' => 1, 'revision' => 1, 'row' => $stored, 'field' => 2, 'to_row' => $stored ) ), $stored );
			$this->assertTrue( self::accepts( $this->ability( 'reorder-table' ), array( 'id' => 1, 'revision' => 1, 'cell' => array( 'row' => $stored, 'fields' => array( 1 ) ) ) ), $stored );
		}
		foreach ( array( '', "a\tb", "a\nb", "\x00", "a\x7f" ) as $bad ) {
			$this->assertSame( 0, preg_match( '#' . $pattern . '#u', $bad ), json_encode( $bad ) );
			$this->assertFalse( self::accepts( $this->ability( 'remove-table-row' ), array( 'id' => 1, 'revision' => 1, 'row' => $bad, 'confirm' => true ) ), json_encode( $bad ) );
		}
		$this->assertFalse( self::accepts( $this->ability( 'remove-table-row' ), array( 'id' => 1, 'revision' => 1, 'row' => str_repeat( 'a', 201 ), 'confirm' => true ) ) );
	}

	public function test_the_schemas_accept_valid_input(): void {
		$base = array( 'id' => 3, 'revision' => 0 );

		$this->assertTrue( self::accepts( $this->ability( 'add-table-row' ), $base ) );
		$this->assertTrue( self::accepts( $this->ability( 'remove-table-row' ), $base + array( 'row' => 'g_ab', 'confirm' => true ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'add-table-row-field' ), $base + array( 'row' => 'pros', 'field' => 2 ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'remove-table-row-field' ), $base + array( 'row' => 'pros', 'field' => 2 ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'move-table-field' ), $base + array( 'row' => 'a', 'field' => 2, 'to_row' => 'b', 'position' => 0 ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'move-table-field' ), $base + array( 'row' => 'a', 'field' => 2, 'to_row' => 'b' ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'reorder-table' ), $base + array( 'products' => array( 4, 2 ) ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'reorder-table' ), $base + array( 'rows' => array( 'b', 'a' ) ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'reorder-table' ), $base + array( 'rows' => array() ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'reorder-table' ), $base + array( 'cell' => array( 'row' => 'a', 'fields' => array( 3, 1 ) ) ) ) );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function bad_inputs(): array {
		$base = array( 'id' => 1, 'revision' => 1 );

		return array(
			'add-row: no id'              => array( 'add-table-row', array( 'revision' => 1 ) ),
			'add-row: no revision'        => array( 'add-table-row', array( 'id' => 1 ) ),
			'add-row: negative revision'  => array( 'add-table-row', array( 'id' => 1, 'revision' => -1 ) ),
			'add-row: a row'              => array( 'add-table-row', $base + array( 'row' => 'x' ) ),
			'add-row: confirm'            => array( 'add-table-row', $base + array( 'confirm' => true ) ),
			'remove-row: no row'          => array( 'remove-table-row', $base + array( 'confirm' => true ) ),
			'remove-row: empty row'       => array( 'remove-table-row', $base + array( 'row' => '', 'confirm' => true ) ),
			'remove-row: a bad id'        => array( 'remove-table-row', $base + array( 'row' => "a\nb", 'confirm' => true ) ),
			'remove-row: a number'        => array( 'remove-table-row', $base + array( 'row' => 5, 'confirm' => true ) ),
			'remove-row: confirm string'  => array( 'remove-table-row', $base + array( 'row' => 'a', 'confirm' => 'yes' ) ),
			'remove-row: dry_run'         => array( 'remove-table-row', $base + array( 'row' => 'a', 'dry_run' => true ) ),
			'add-field: no field'         => array( 'add-table-row-field', $base + array( 'row' => 'a' ) ),
			'add-field: field zero'       => array( 'add-table-row-field', $base + array( 'row' => 'a', 'field' => 0 ) ),
			'add-field: no row'           => array( 'add-table-row-field', $base + array( 'field' => 2 ) ),
			'add-field: confirm'          => array( 'add-table-row-field', $base + array( 'row' => 'a', 'field' => 2, 'confirm' => true ) ),
			'remove-field: no row'        => array( 'remove-table-row-field', $base + array( 'field' => 2 ) ),
			'remove-field: field a string' => array( 'remove-table-row-field', $base + array( 'row' => 'a', 'field' => '2' ) ),
			'move: no to_row'             => array( 'move-table-field', $base + array( 'row' => 'a', 'field' => 2 ) ),
			'move: no field'              => array( 'move-table-field', $base + array( 'row' => 'a', 'to_row' => 'b' ) ),
			'move: negative position'     => array( 'move-table-field', $base + array( 'row' => 'a', 'field' => 2, 'to_row' => 'b', 'position' => -1 ) ),
			'move: bad to_row'            => array( 'move-table-field', $base + array( 'row' => 'a', 'field' => 2, 'to_row' => "b\x00c" ) ),
			'reorder: products zero'      => array( 'reorder-table', $base + array( 'products' => array( 0 ) ) ),
			'reorder: product duplicates' => array( 'reorder-table', $base + array( 'products' => array( 1, 1 ) ) ),
			'reorder: a string product'   => array( 'reorder-table', $base + array( 'products' => array( '1' ) ) ),
			'reorder: bad row id'         => array( 'reorder-table', $base + array( 'rows' => array( "a\tb" ) ) ),
			'reorder: row duplicates'     => array( 'reorder-table', $base + array( 'rows' => array( 'a', 'a' ) ) ),
			'reorder: cell no fields'     => array( 'reorder-table', $base + array( 'cell' => array( 'row' => 'a' ) ) ),
			'reorder: cell no row'        => array( 'reorder-table', $base + array( 'cell' => array( 'fields' => array( 1 ) ) ) ),
			'reorder: cell extra key'     => array( 'reorder-table', $base + array( 'cell' => array( 'row' => 'a', 'fields' => array( 1 ), 'x' => 1 ) ) ),
			'reorder: cell field zero'    => array( 'reorder-table', $base + array( 'cell' => array( 'row' => 'a', 'fields' => array( 0 ) ) ) ),
			'reorder: groups (REST name)' => array( 'reorder-table', $base + array( 'groups' => array( 'a' ) ) ),
			'reorder: confirm'            => array( 'reorder-table', $base + array( 'products' => array( 1 ), 'confirm' => true ) ),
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

	public function test_the_reorder_schema_has_no_root_choice_and_names_the_three_ways_in(): void {
		$schema = $this->ability( 'reorder-table' )->input_schema;

		$this->assertArrayNotHasKey( 'anyOf', $schema );
		$this->assertArrayNotHasKey( 'oneOf', $schema );
		$this->assertSame( array( 'id', 'revision' ), $schema['required'] );
		foreach ( array( 'products', 'rows', 'cell' ) as $way ) {
			$this->assertArrayHasKey( $way, $schema['properties'] );
		}
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function every_ability(): array {
		$base = array( 'id' => 1, 'revision' => 1 );

		return array(
			'add-row'      => array( 'add-table-row', $base ),
			'remove-row'   => array( 'remove-table-row', $base + array( 'row' => 'a', 'confirm' => true ) ),
			'add-field'    => array( 'add-table-row-field', $base + array( 'row' => 'a', 'field' => 2 ) ),
			'remove-field' => array( 'remove-table-row-field', $base + array( 'row' => 'a', 'field' => 2 ) ),
			'move'         => array( 'move-table-field', $base + array( 'row' => 'a', 'field' => 2, 'to_row' => 'b', 'position' => 0 ) ),
			'reorder'      => array( 'reorder-table', $base + array( 'products' => array( 1 ) ) ),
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
		$built = 0;
		$count = static function () use ( &$built ): never {
			++$built;
			throw new LogicException( 'built' );
		};
		$found = null;
		foreach ( ( new TableAbilities( $count, $count, $count ) )->abilities() as $candidate ) {
			if ( 'affibloom/' . $name === $candidate->name ) {
				$found = $candidate;
			}
		}
		$this->caps = array();

		$this->assertFalse( ( new Runner( AgentLogTest::silent() ) )->permit( $found )( $input ) );
		$this->assertSame( 0, $built );
	}

	/**
	 * @dataProvider every_ability
	 *
	 * @param array<string, mixed> $input What the agent sent (a table that is not there).
	 */
	public function test_an_unknown_table_is_404_for_each_ability( string $name, array $input ): void {
		$error = $this->assertRefused( $this->call( $name, array( 'id' => 99 ) + $input ), 'affibloom_table_not_found', 404 );

		$this->assertSame( 'That table does not exist.', $error->get_error_message() );
		$this->assertSame( array(), $this->kit->tables->stored );
	}

	public function test_a_stale_revision_answers_the_current_one_and_writes_nothing_for_each_ability(): void {
		[ $id, , $rows ] = $this->with_a_product();
		$stale           = $this->revision( $id ) - 1;
		$calls           = array(
			'add-table-row'          => array(),
			'remove-table-row'       => array( 'row' => $rows[1], 'confirm' => true ),
			'add-table-row-field'    => array( 'row' => $rows[1], 'field' => 2 ),
			'remove-table-row-field' => array( 'row' => $rows[1], 'field' => 1 ),
			'move-table-field'       => array( 'row' => $rows[1], 'field' => 1, 'to_row' => $rows[2], 'position' => 0 ),
			'reorder-table'          => array( 'rows' => array( $rows[2], $rows[1] ) ),
		);
		$before          = $this->kit->tables->stored;

		foreach ( $calls as $name => $input ) {
			$error = $this->assertRefused( $this->call( $name, array( 'id' => $id, 'revision' => $stale ) + $input ), 'affibloom_table_changed', 409 );
			$this->assertSame( $stale + 1, $error->get_error_data()['revision'], $name );
			$this->assertEquals( $before, $this->kit->tables->stored, $name );
		}
		$this->assertSame( $stale + 2, $this->call( 'add-table-row', array( 'id' => $id, 'revision' => $stale + 1 ) )['revision'] );
	}

	public function test_add_row_adds_an_empty_row_last_and_answers_its_id_and_the_revision(): void {
		[ $id ] = $this->with_a_product();

		$answer = $this->call( 'add-table-row', array( 'id' => $id, 'revision' => 2 ) );

		$this->assertSame( array( 'row', 'revision' ), array_keys( $answer ) );
		$this->assertSame( 3, $answer['revision'] );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'add-table-row' )->output_schema, $answer ) );
		$groups = $this->kit->tables->stored[ $id ]->groups;
		$this->assertCount( 4, $groups );
		$this->assertSame( $groups[3]['id'], $answer['row'] );
		$this->assertSame( array(), $groups[3]['fields'] );
		$this->assertMatchesRegularExpression( '/^g_[0-9a-f]{12}$/', $answer['row'] );
		$this->assertSame( 1, preg_match( '/' . $this->ability( 'add-table-row' )->output_schema['properties']['row']['pattern'] . '/', $answer['row'] ) );
	}

	public function test_add_row_is_refused_before_a_product_and_while_an_empty_row_waits(): void {
		$empty = $this->table( 'Empty' );
		[ $id ] = $this->with_a_product();
		$this->call( 'add-table-row', array( 'id' => $id, 'revision' => 2 ) );
		$before = $this->kit->tables->stored;

		$none    = $this->assertRefused( $this->call( 'add-table-row', array( 'id' => $empty, 'revision' => 1 ) ), 'affibloom_table_no_products', 409 );
		$waiting = $this->assertRefused( $this->call( 'add-table-row', array( 'id' => $id, 'revision' => 3 ) ), 'affibloom_table_empty_group', 409 );

		$this->assertSame( 'Please add a Product before adding a field', $none->get_error_message() );
		$this->assertSame( 'Please add a Field to the empty column before adding another', $waiting->get_error_message() );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}

	public function test_remove_row_without_confirm_true_is_400_and_changes_nothing(): void {
		[ $id, , $rows ] = $this->with_a_product();
		$before          = $this->kit->tables->stored;

		foreach ( array( array(), array( 'confirm' => false ) ) as $extra ) {
			$this->assertRefused( $this->call( 'remove-table-row', array( 'id' => $id, 'revision' => 2, 'row' => $rows[1] ) + $extra ), 'affibloom_confirm_required', 400 );
			$this->assertEquals( $before, $this->kit->tables->stored );
		}
	}

	public function test_remove_row_takes_the_row_out_and_keeps_the_values(): void {
		[ $id, $product, $rows ] = $this->with_a_product();
		$values                  = $this->kit->tables->stored[ $id ]->values;

		$answer = $this->call( 'remove-table-row', array( 'id' => $id, 'revision' => 2, 'row' => $rows[1], 'confirm' => true ) );

		$this->assertSame( array( 'revision' => 3 ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'remove-table-row' )->output_schema, $answer ) );
		$this->assertSame( array( $rows[0], $rows[2] ), $this->rows( $id ) );
		$this->assertSame( $values, $this->kit->tables->stored[ $id ]->values, 'D7: the values stay.' );
		$this->assertSame( array( $product ), $this->kit->tables->stored[ $id ]->product_ids() );
	}

	public function test_remove_row_of_an_unknown_row_or_the_first_row_is_404_with_the_ability_row_code(): void {
		[ $id, , $rows ] = $this->with_a_product();
		$before          = $this->kit->tables->stored;

		$unknown = $this->assertRefused( $this->call( 'remove-table-row', array( 'id' => $id, 'revision' => 2, 'row' => 'nope', 'confirm' => true ) ), 'affibloom_table_row_missing', 404 );
		$first   = $this->assertRefused( $this->call( 'remove-table-row', array( 'id' => $id, 'revision' => 2, 'row' => $rows[0], 'confirm' => true ) ), 'affibloom_table_row_missing', 404 );

		$this->assertStringContainsString( '"nope"', $unknown->get_error_message() );
		$this->assertStringContainsString( 'first row', $first->get_error_message() );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}

	/**
	 * Calls an ability on a store that changes under the call: the second read of the table (the one that tells a missing row
	 * from a missing field after a refusal) finds `$race` done first, as when another window saves in between.
	 *
	 * @param Closure $race Runs when the table is read the second time.
	 */
	private function call_while_racing( string $name, array $input, Closure $race ): mixed {
		$inner   = $this->kit->tables;
		$tables  = new class( $inner, $race ) implements TableRepository {
			private int $reads = 0;

			public function __construct( private TableRepository $inner, private Closure $race ) {}

			public function page( SearchTerm $term, int $page, int $per_page, bool $newest = false ): TablePage {
				return $this->inner->page( $term, $page, $per_page, $newest );
			}

			public function count(): int {
				return $this->inner->count();
			}

			public function get( int $id ): ?Table {
				if ( 2 === ++$this->reads ) {
					( $this->race )();
				}

				return $this->inner->get( $id );
			}

			public function save( Table $table ): Table {
				return $this->inner->save( $table );
			}

			public function name_taken( string $name ): bool {
				return $this->inner->name_taken( $name );
			}

			public function delete( int $id ): void {
				$this->inner->delete( $id );
			}

			public function product_ids(): array {
				return $this->inner->product_ids();
			}

			public function containing( int $product ): array {
				return $this->inner->containing( $product );
			}
		};
		$service = new TableService(
			$tables,
			$this->kit->locations,
			$this->kit->products,
			new TableValues( static fn( Product $product ): string => 'https://site.test/go/' . $product->id . '/' ),
			static fn(): FieldLibrary => FieldLibrary::from_array( array() ),
			new GroupService( $this->kit->groups, $this->kit->products )
		);
		$data    = new TableData( $service );
		foreach ( ( new TableAbilities( static fn() => $data, static fn() => null, static fn() => $service ) )->abilities() as $ability ) {
			if ( 'affibloom/' . $name === $ability->name ) {
				return ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( $input );
			}
		}
		throw new LogicException( "$name is not defined" );
	}

	public function test_a_missing_row_is_only_told_from_the_table_that_was_refused_so_a_table_that_moved_on_answers_409(): void {
		[ $id ] = $this->with_a_product();
		$stored = $this->kit->tables;

		$error = $this->assertRefused(
			$this->call_while_racing( 'remove-table-row', array( 'id' => $id, 'revision' => 2, 'row' => 'nope', 'confirm' => true ), static fn() => $stored->save( $stored->stored[ $id ]->with( array( 'revision' => 3 ) ) ) ),
			'affibloom_table_changed',
			409
		);

		$this->assertSame( 3, $error->get_error_data()['revision'] );
	}

	public function test_a_missing_row_on_a_table_deleted_meanwhile_answers_404_table_not_found(): void {
		[ $id ] = $this->with_a_product();
		$stored = $this->kit->tables;

		$error = $this->assertRefused(
			$this->call_while_racing( 'add-table-row-field', array( 'id' => $id, 'revision' => 2, 'row' => 'nope', 'field' => 3 ), static fn() => $stored->delete( $id ) ),
			'affibloom_table_not_found',
			404
		);

		$this->assertSame( 'That table does not exist.', $error->get_error_message() );
	}

	public function test_a_missing_row_on_a_table_that_did_not_move_is_still_404_row_missing(): void {
		[ $id ] = $this->with_a_product();

		$this->assertRefused( $this->call_while_racing( 'remove-table-row-field', array( 'id' => $id, 'revision' => 2, 'row' => 'nope', 'field' => 1 ), static fn() => null ), 'affibloom_table_row_missing', 404 );
	}

	public function test_add_field_puts_the_field_in_the_row_for_every_product(): void {
		[ $id, $product, $rows ] = $this->with_a_product();
		$other                   = $this->kit->product( 'Two' );
		$this->call( 'add-table-products', array( 'id' => $id, 'revision' => 2, 'product' => $other ) );

		$answer = $this->call( 'add-table-row-field', array( 'id' => $id, 'revision' => 3, 'row' => $rows[1], 'field' => 2 ) );

		$this->assertSame( array( 'revision' => 4 ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'add-table-row-field' )->output_schema, $answer ) );
		$saved = $this->kit->tables->stored[ $id ];
		$this->assertSame( array( 99990, 1, 99994, 2 ), $saved->groups[1]['fields'] );
		$this->assertArrayHasKey( 2, $saved->values[ $product ] );
		$this->assertArrayHasKey( 2, $saved->values[ $other ] );
	}

	public function test_add_field_refusals_name_the_rest_codes_and_the_ability_row_code(): void {
		[ $id, , $rows ] = $this->with_a_product();
		$empty           = $this->table( 'Empty' );
		$this->call( 'add-table-row-field', array( 'id' => $id, 'revision' => 2, 'row' => $rows[1], 'field' => 2 ) );
		$before = $this->kit->tables->stored;

		$again   = $this->assertRefused( $this->call( 'add-table-row-field', array( 'id' => $id, 'revision' => 3, 'row' => $rows[2], 'field' => 2 ) ), 'affibloom_table_field_exists', 409 );
		$unknown = $this->assertRefused( $this->call( 'add-table-row-field', array( 'id' => $id, 'revision' => 3, 'row' => $rows[2], 'field' => 424242 ) ), 'affibloom_table_field_invalid', 422 );
		$row     = $this->assertRefused( $this->call( 'add-table-row-field', array( 'id' => $id, 'revision' => 3, 'row' => 'nope', 'field' => 3 ) ), 'affibloom_table_row_missing', 404 );
		$none    = $this->assertRefused( $this->call( 'add-table-row-field', array( 'id' => $empty, 'revision' => 1, 'row' => 'x', 'field' => 3 ) ), 'affibloom_table_no_products', 409 );

		$this->assertSame( 'This field already exists, please select another field', $again->get_error_message() );
		$this->assertSame( 'That field does not exist.', $unknown->get_error_message() );
		$this->assertStringContainsString( '"nope"', $row->get_error_message() );
		$this->assertSame( 'Please add a Product before adding a field', $none->get_error_message() );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}

	public function test_remove_field_takes_it_out_keeps_the_values_and_drops_a_row_left_empty(): void {
		[ $id, $product, $rows ] = $this->with_a_product();

		$one = $this->call( 'remove-table-row-field', array( 'id' => $id, 'revision' => 2, 'row' => $rows[1], 'field' => 1 ) );

		$this->assertSame( array( 'revision' => 3 ), $one );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'remove-table-row-field' )->output_schema, $one ) );
		$this->assertSame( array( 99990, 99994 ), $this->kit->tables->stored[ $id ]->groups[1]['fields'] );
		$this->assertArrayHasKey( 1, $this->kit->tables->stored[ $id ]->values[ $product ], 'D7: the value stays.' );

		$this->call( 'remove-table-row-field', array( 'id' => $id, 'revision' => 3, 'row' => $rows[2], 'field' => 99992 ) );

		$this->assertSame( array( $rows[0], $rows[1] ), $this->rows( $id ), 'A row left empty goes.' );
		$this->assertArrayHasKey( 99992, $this->kit->tables->stored[ $id ]->values[ $product ] );
	}

	public function test_remove_field_of_a_field_not_in_the_row_keeps_the_rest_code_and_an_unknown_row_is_the_row_code(): void {
		[ $id, , $rows ] = $this->with_a_product();
		$before          = $this->kit->tables->stored;

		$field = $this->assertRefused( $this->call( 'remove-table-row-field', array( 'id' => $id, 'revision' => 2, 'row' => $rows[1], 'field' => 99992 ) ), 'affibloom_table_field_missing', 404 );
		$row   = $this->assertRefused( $this->call( 'remove-table-row-field', array( 'id' => $id, 'revision' => 2, 'row' => 'nope', 'field' => 1 ) ), 'affibloom_table_row_missing', 404 );

		$this->assertSame( self::MISSING_FIELD, $field->get_error_message() );
		$this->assertStringContainsString( '"nope"', $row->get_error_message() );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}

	public function test_move_puts_the_field_in_another_row_at_a_place_and_a_row_left_empty_goes(): void {
		[ $id, , $rows ] = $this->with_a_product();

		$answer = $this->call( 'move-table-field', array( 'id' => $id, 'revision' => 2, 'row' => $rows[1], 'field' => 1, 'to_row' => $rows[2], 'position' => 0 ) );

		$this->assertSame( array( 'revision' => 3 ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'move-table-field' )->output_schema, $answer ) );
		$saved = $this->kit->tables->stored[ $id ];
		$this->assertSame( array( array( 99990, 99994 ), array( 1, 99992 ) ), array( $saved->groups[1]['fields'], $saved->groups[2]['fields'] ) );

		$last = $this->call( 'move-table-field', array( 'id' => $id, 'revision' => 3, 'row' => $rows[2], 'field' => 99992, 'to_row' => $rows[1] ) );

		$this->assertSame( array( 'revision' => 4 ), $last );
		$this->assertSame( array( 99992, 99990, 99994 ), $this->kit->tables->stored[ $id ]->groups[1]['fields'], 'No position: first.' );
		$this->call( 'move-table-field', array( 'id' => $id, 'revision' => 4, 'row' => $rows[1], 'field' => 99992, 'to_row' => $rows[2], 'position' => 99 ) );
		$this->assertSame( array( 1, 99992 ), $this->kit->tables->stored[ $id ]->groups[2]['fields'], 'Past the end: last.' );
	}

	public function test_move_refusals_name_which_thing_is_wrong(): void {
		[ $id, , $rows ] = $this->with_a_product();
		$before          = $this->kit->tables->stored;
		$base            = array( 'id' => $id, 'revision' => 2, 'position' => 0 );

		$same    = $this->assertRefused( $this->call( 'move-table-field', $base + array( 'row' => $rows[1], 'field' => 1, 'to_row' => $rows[1] ) ), 'affibloom_table_field_exists', 409 );
		$to      = $this->assertRefused( $this->call( 'move-table-field', $base + array( 'row' => $rows[1], 'field' => 1, 'to_row' => 'there' ) ), 'affibloom_table_row_missing', 404 );
		$from    = $this->assertRefused( $this->call( 'move-table-field', $base + array( 'row' => 'here', 'field' => 1, 'to_row' => $rows[2] ) ), 'affibloom_table_row_missing', 404 );
		$field   = $this->assertRefused( $this->call( 'move-table-field', $base + array( 'row' => $rows[1], 'field' => 99992, 'to_row' => $rows[2] ) ), 'affibloom_table_field_missing', 404 );

		// The table checks the rows only after this rule, so the message must not claim the field is in that row.
		$this->assertSame( 'to_row is the same as row: send a different row, or use reorder-table with cell to change a field\'s place in its row.', $same->get_error_message() );
		$this->assertStringContainsString( '"there"', $to->get_error_message() );
		$this->assertStringContainsString( '"here"', $from->get_error_message() );
		$this->assertSame( self::MISSING_FIELD, $field->get_error_message() );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}

	public function test_reorder_puts_the_products_the_rows_or_a_rows_fields_in_a_new_order(): void {
		[ $id, $first, $rows ] = $this->with_a_product();
		$second                = $this->kit->product( 'Two' );
		$this->call( 'add-table-products', array( 'id' => $id, 'revision' => 2, 'product' => $second ) );

		$products = $this->call( 'reorder-table', array( 'id' => $id, 'revision' => 3, 'products' => array( $second, $first ) ) );
		$this->assertSame( array( 'revision' => 4 ), $products );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'reorder-table' )->output_schema, $products ) );
		$this->assertSame( array( $second, $first ), $this->kit->tables->stored[ $id ]->product_ids() );

		$this->call( 'reorder-table', array( 'id' => $id, 'revision' => 4, 'rows' => array( $rows[2], $rows[1] ) ) );
		$this->assertSame( array( $rows[0], $rows[2], $rows[1] ), $this->rows( $id ) );

		$cell = $this->call( 'reorder-table', array( 'id' => $id, 'revision' => 5, 'cell' => array( 'row' => $rows[1], 'fields' => array( 99994, 1, 99990 ) ) ) );
		$this->assertSame( array( 'revision' => 6 ), $cell );
		$this->assertSame( array( 99994, 1, 99990 ), $this->kit->tables->stored[ $id ]->groups[2]['fields'] );
	}

	public function test_reorder_with_two_of_the_keys_or_none_is_400_and_writes_nothing(): void {
		[ $id, $product, $rows ] = $this->with_a_product();
		$before                  = $this->kit->tables->stored;
		$base                    = array( 'id' => $id, 'revision' => 2 );
		$cell                    = array( 'row' => $rows[1], 'fields' => array( 1, 99990, 99994 ) );
		$cases                   = array(
			'none'              => array(),
			'products and rows' => array( 'products' => array( $product ), 'rows' => array( $rows[1] ) ),
			'products and cell' => array( 'products' => array( $product ), 'cell' => $cell ),
			'rows and cell'     => array( 'rows' => array( $rows[1] ), 'cell' => $cell ),
			'all three'         => array( 'products' => array( $product ), 'rows' => array( $rows[1] ), 'cell' => $cell ),
		);

		foreach ( $cases as $what => $keys ) {
			$error = $this->assertRefused( $this->call( 'reorder-table', $base + $keys ), 'affibloom_invalid_input', 400 );
			$this->assertStringContainsString( 'exactly one', $error->get_error_message(), $what );
			$this->assertEquals( $before, $this->kit->tables->stored, $what );
		}
	}

	public function test_reorder_with_a_list_that_is_not_the_tables_own_is_409_and_an_unknown_row_404(): void {
		[ $id, $product, $rows ] = $this->with_a_product();
		$before                  = $this->kit->tables->stored;
		$base                    = array( 'id' => $id, 'revision' => 2 );
		$wrong                   = array(
			'a product too few'     => array( 'products' => array() ),
			'a stranger product'    => array( 'products' => array( $product + 50 ) ),
			'an unknown row'        => array( 'rows' => array( $rows[1], 'nope' ) ),
			'a row too few'         => array( 'rows' => array( $rows[1] ) ),
			'the cell too short'    => array( 'cell' => array( 'row' => $rows[1], 'fields' => array( 1 ) ) ),
			'a field of another row' => array( 'cell' => array( 'row' => $rows[1], 'fields' => array( 1, 99990, 99992 ) ) ),
		);

		foreach ( $wrong as $what => $keys ) {
			$error = $this->assertRefused( $this->call( 'reorder-table', $base + $keys ), 'affibloom_table_invalid_order', 409 );
			$this->assertStringContainsString( 'get-table', $error->get_error_message(), $what );
		}
		$row = $this->assertRefused( $this->call( 'reorder-table', $base + array( 'cell' => array( 'row' => 'nope', 'fields' => array( 1 ) ) ) ), 'affibloom_table_row_missing', 404 );
		$this->assertStringContainsString( '"nope"', $row->get_error_message() );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}
}
