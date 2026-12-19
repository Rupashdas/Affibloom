<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\Tables\TableData;
use Affibloom\Application\Tables\TableService;
use Affibloom\Application\Tables\TableValues;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Domain\Fields\FieldLibrary;
use Affibloom\Domain\Fields\FieldUsage;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Table\StartingLayout;
use Affibloom\Domain\Table\Table;
use Affibloom\Domain\Table\TableProduct;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Definitions\FieldAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\TableKit;
use Affibloom\Tests\Unit\Interface\Abilities\AgentLogTest;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;

/**
 * Pre-release item 6: a field ID is never given twice, so the values a table keeps for a deleted field never reach a new one.
 */
final class FieldIdsNeverReusedTest extends TestCase {

	private InMemoryFieldRepository $library;
	private TableKit $kit;
	private int $product;

	protected function setUp(): void {
		parent::setUp();
		$this->library = new InMemoryFieldRepository();
		$this->kit     = new TableKit();
		$this->product = $this->kit->product( 'Boots' );
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text ): string => htmlspecialchars_decode( $text, ENT_QUOTES ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ) );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'current_user_can' )->justReturn( true );
	}

	private function tables(): TableService {
		return new TableService(
			$this->kit->tables,
			$this->kit->locations,
			$this->kit->products,
			new TableValues( static fn( Product $product ): string => '' ),
			fn(): FieldLibrary => $this->library->load(),
			new GroupService( $this->kit->groups, $this->kit->products )
		);
	}

	private function fields(): FieldsService {
		return new FieldsService( $this->library, $this->kit->products, new InMemoryFieldUsage( $this->kit->products ), fn(): int => $this->tables()->highest_field_id(), fn( int $id ): array => ( new TableData( $this->tables() ) )->using_field( $id ) );
	}

	/** A table with one product, one group and field X, which holds a value for it. */
	private function table_with( int $field, string $value ): int {
		$table = new Table(
			null,
			'Shoes',
			products: array( new TableProduct( $this->product, '' ) ),
			groups: array(
				array(
					'id'     => 'g1',
					'fields' => array( $field ),
				),
			),
			values: array( $this->product => array( $field => $value ) ),
			revision: 1
		);

		return (int) $this->kit->tables->save( $table )->id;
	}

	public function test_a_deleted_field_that_a_table_still_has_values_for_is_not_given_again(): void {
		$fields = $this->fields();
		$x      = $fields->create( 'Weight', 'text', '' )->id;
		$table  = $this->table_with( $x, 'OLD 500g' );

		$this->tables()->remove_field( $table, 1, 'g1', $x );
		$fields->delete( $x );
		$new = $this->fields()->create( 'Height', 'text', '' )->id;
		$this->assertNotSame( $x, $new );
		$this->assertGreaterThan( $x, $new );

		$now = $this->tables()->add_field( $table, 2, 'g1', $new );

		$this->assertNotNull( $now );
		$this->assertSame( array( $new ), $now->field_ids() );
		$this->assertSame( '', $now->values[ $this->product ][ $new ] );
		$this->assertStringNotContainsString( 'OLD', (string) json_encode( $now->values[ $this->product ][ $new ] ) );
	}

	public function test_the_same_path_through_the_abilities_gives_the_new_field_no_old_value(): void {
		$fields = $this->fields();
		$data   = new TableData( $this->tables() );
		$run    = function ( string $name, array $input ) use ( $fields ): mixed {
			foreach ( ( new FieldAbilities( static fn() => $fields ) )->abilities() as $ability ) {
				if ( 'affibloom/' . $name === $ability->name ) {
					return ( new Runner( AgentLogTest::silent() ) )->execute( $ability )( $input );
				}
			}
			throw new LogicException( "$name is not defined" );
		};

		$x     = $run( 'create-field', array( 'name' => 'Weight', 'type' => 'text', 'description' => '' ) )['id'];
		$table = $this->table_with( $x, 'OLD 500g' );
		$this->tables()->remove_field( $table, 1, 'g1', $x );
		$this->assertSame( array( 'id' => $x ), $run( 'delete-field', array( 'id' => $x, 'confirm' => true ) ) );

		$new = $run( 'create-field', array( 'name' => 'Height', 'type' => 'text', 'description' => '' ) )['id'];
		$this->assertGreaterThan( $x, $new );
		$this->tables()->add_field( $table, 2, 'g1', $new );

		$shown = $data->of( $table );
		$this->assertSame( '', $shown['values'][ $this->product ][ $new ] );
	}

	public function test_a_site_without_a_counter_is_seeded_above_the_ids_its_tables_keep(): void {
		// Field 140 was deleted long ago: only a table's stored values remember it. The library has just field 100.
		$this->library->stored = FieldLibrary::from_array( array( array( 'id' => 100, 'name' => 'A', 'type' => 'text', 'description' => '' ) ) );
		$this->kit->tables->save(
			new Table(
				null,
				'Old',
				products: array( new TableProduct( $this->product, '' ) ),
				groups: array( array( 'id' => 'g1', 'fields' => array( 120 ) ) ),
				values: array( $this->product => array( 120 => 'x', 140 => 'ghost' ) ),
				revision: 1
			)
		);

		$this->assertSame( 141, $this->fields()->create( 'B', 'text', '' )->id );
		$this->assertSame( 142, $this->library->load()->next() );
	}

	public function test_a_site_without_a_counter_is_seeded_above_a_groups_field_with_no_values(): void {
		$this->kit->tables->save( new Table( null, 'G', groups: array( array( 'id' => 'g1', 'fields' => array( 300 ) ) ), revision: 1 ) );

		$this->assertSame( 301, $this->fields()->create( 'B', 'text', '' )->id );
	}

	public function test_a_stored_counter_is_trusted_and_the_tables_are_not_read(): void {
		$this->library->stored = FieldLibrary::from_array( array(), array(), 150 );
		$read                  = new FieldsService( $this->library, $this->kit->products, new InMemoryFieldUsage( $this->kit->products ), static fn(): int => throw new LogicException( 'tables read' ) );

		$this->assertSame( 150, $read->create( 'B', 'text', '' )->id );
	}

	public function test_deleting_a_field_on_a_site_without_a_counter_stores_one_above_it(): void {
		$this->library->stored = FieldLibrary::from_array( array( array( 'id' => 100, 'name' => 'A', 'type' => 'text', 'description' => '' ), array( 'id' => 101, 'name' => 'B', 'type' => 'text', 'description' => '' ) ) );

		$this->fields()->delete( 101 );

		$this->assertSame( 102, $this->library->load()->next() );
		$this->assertSame( 102, $this->fields()->create( 'C', 'text', '' )->id );
	}

	public function test_a_starting_layout_table_seeds_the_counter_at_100(): void {
		$n      = 0;
		$layout = StartingLayout::groups( function () use ( &$n ): string { return 'g' . ++$n; } );
		$values = array();
		foreach ( array( 99991, 99990, 1, 99994, 99992 ) as $built_in ) {
			$values[ $this->product ][ $built_in ] = 'x';
		}
		$this->kit->tables->save( new Table( null, 'Layout', products: array( new TableProduct( $this->product, '' ) ), groups: $layout, values: $values, revision: 1 ) );

		$this->assertSame( 100, $this->fields()->create( 'B', 'text', '' )->id );
	}

	public function test_a_table_holding_only_the_built_in_description_seeds_the_counter_at_100(): void {
		$this->kit->tables->save( new Table( null, 'D', products: array( new TableProduct( $this->product, '' ) ), groups: array( array( 'id' => 'g1', 'fields' => array( 99989 ) ) ), values: array( $this->product => array( 99989 => 'x' ) ), revision: 1 ) );

		$this->assertSame( 100, $this->fields()->create( 'B', 'text', '' )->id );
	}

	public function test_a_value_key_beyond_the_ceiling_does_not_break_creating_fields(): void {
		$this->kit->tables->save( new Table( null, 'Big', products: array( new TableProduct( $this->product, '' ) ), groups: array( array( 'id' => 'g1', 'fields' => array() ) ), values: array( $this->product => array( PHP_INT_MAX => 'x', 150 => 'y' ) ), revision: 1 ) );

		$this->assertSame( 151, $this->fields()->create( 'B', 'text', '' )->id );
	}

	public function test_a_product_field_beyond_the_ceiling_is_ignored(): void {
		$this->assertSame( 0, ( new FieldUsage( array( PHP_INT_MAX => 1, 99990 => 1, 2 => 1 ) ) )->highest() );
		$this->assertSame( 140, ( new FieldUsage( array( PHP_INT_MAX => 1, 140 => 1, 99990 => 1 ) ) )->highest() );
	}

	public function test_the_scan_loads_the_tables_once(): void {
		for ( $i = 0; $i < 120; ++$i ) {
			$this->kit->tables->save( new Table( null, 'T' . $i, revision: 1 ) );
		}
		$this->kit->tables->page_reads = 0;

		$this->tables()->highest_field_id();

		$this->assertSame( 1, $this->kit->tables->page_reads );
	}
}
