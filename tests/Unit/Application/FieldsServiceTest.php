<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\Fields\FieldBuiltIn;
use Affibloom\Application\Fields\FieldInTables;
use Affibloom\Application\Fields\FieldInUse;
use Affibloom\Application\Fields\FieldNotFound;
use Affibloom\Domain\Fields\FieldLibrary;
use Affibloom\Domain\Fields\FieldRepository;
use Affibloom\Domain\Fields\FieldType;
use Affibloom\Domain\Fields\ProductField;
use Affibloom\Domain\InvalidField;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use PHPUnit\Framework\TestCase;

final class FieldsServiceTest extends TestCase {
	private InMemoryProductRepository $products;
	private FieldRepository $library;
	private int $product;

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$this->library  = new class() implements FieldRepository {
			public ?FieldLibrary $stored = null;
			public function load(): FieldLibrary {
				return $this->stored ?? FieldLibrary::from_array( array() );
			}
			public function save( FieldLibrary $library ): void {
				$this->stored = $library;
			}
		};
		$this->product  = (int) $this->products->save( Product::draft( 'Shoe', AffiliateUrl::from_string( 'https://www.example.com/shoe' ), Settings::from_array( array() ) ) )->id;
	}

	private function service(): FieldsService {
		return new FieldsService( $this->library, $this->products, new InMemoryFieldUsage( $this->products ) );
	}

	public function test_a_created_field_is_stored_and_found_in_the_library(): void {
		$field = $this->service()->create( 'Sizes', 'bulleted_list', 'One size per line.' );

		self::assertSame( 100, $field->id );
		self::assertSame( array( 'Sizes' ), array_map( static fn( $f ) => $f->name, $this->service()->library( 'siz', 1 )->items ) );
	}

	public function test_an_unknown_type_is_refused(): void {
		$this->expectException( InvalidField::class );
		$this->service()->create( 'Sizes', 'colour', '' );
	}

	public function test_a_products_fields_are_added_saved_and_removed(): void {
		$service = $this->service();

		self::assertSame( array( 2 ), $service->attach( $this->product, 2 )?->ids() );
		// Primary Rating goes first, wherever it is added.
		$service->attach( $this->product, 1 );
		self::assertSame( array( 1, 2 ), $service->fields( $this->product )?->ids() );

		$service->update( $this->product, array( new ProductField( 2, 'Grippy', true, false ), new ProductField( 1, '9', false, true ) ) );
		self::assertSame( '5.0', $service->fields( $this->product )?->find( 1 )?->value );
		self::assertSame( 'Grippy', $service->fields( $this->product )?->find( 2 )?->value );

		self::assertSame( array( 2 ), $service->detach( $this->product, 1 )?->ids() );
	}

	/** The Fields list: every field with how many products have it; the dialog's library leaves the table fields out. */
	public function test_the_list_counts_each_fields_products_and_the_library_leaves_out_table_fields(): void {
		$service = $this->service();
		$service->attach( $this->product, 1 );
		$service->attach( $this->product, 2 );
		$other = (int) $this->products->save( Product::draft( 'Boot', AffiliateUrl::from_string( 'https://www.example.com/boot' ), Settings::from_array( array() ) ) )->id;
		$service->attach( $other, 1 );

		$listing = $service->list( '', 1 );
		self::assertSame( 9, $listing->page->total );
		self::assertSame( 2, $listing->usage->of( 1 ) );
		self::assertSame( 1, $listing->usage->of( 2 ) );
		self::assertSame( 0, $listing->usage->of( 3 ) );

		self::assertSame( 3, $service->library( '', 1 )->total );
		self::assertSame( 1, $service->list( 'pri rat', 1 )->page->total );
		self::assertSame( 0, $service->library( 'price', 1 )->total );
		self::assertSame( 1, $service->list( 'price', 1 )->page->total );
	}

	/** A built-in takes only its title; the type and description in the request are ignored (F26 D4, fixes Lasso's R16). */
	public function test_saving_a_built_in_field_changes_only_its_title(): void {
		$field = $this->service()->edit( 99990, 'Title', 'text', 'Other words.' );

		self::assertSame( 'Title', $field->name );
		self::assertSame( FieldType::ProductName, $field->type );
		self::assertSame( 'Product name.', $field->description );
		self::assertSame( 'Title', $this->service()->get( 99990 )?->name );
	}

	public function test_saving_an_own_field_changes_all_three_and_keeps_a_products_value(): void {
		$service = $this->service();
		$field   = $service->create( 'Sizes', 'text', 'Before.' );
		$service->attach( $this->product, $field->id );
		$service->update( $this->product, array( new ProductField( $field->id, '38', true, false ) ) );

		$changed = $service->edit( $field->id, 'Weight', 'number', 'After.' );

		self::assertSame( array( 'Weight', FieldType::Number, 'After.' ), array( $changed->name, $changed->type, $changed->description ) );
		self::assertSame( '38', $service->fields( $this->product )?->find( $field->id )?->value );
	}

	public function test_a_type_a_field_cannot_be_changed_to_is_refused(): void {
		$field = $this->service()->create( 'Sizes', 'text', '' );

		$this->expectException( InvalidField::class );
		$this->service()->edit( $field->id, 'Sizes', 'label', '' );
	}

	public function test_saving_a_field_that_does_not_exist_is_refused(): void {
		$this->expectException( FieldNotFound::class );
		$this->service()->edit( 4242, 'Nope', 'text', '' );
	}

	public function test_a_field_a_product_has_is_never_deleted_and_neither_is_a_built_in(): void {
		$service = $this->service();
		$field   = $service->create( 'Sizes', 'text', '' );
		$service->attach( $this->product, $field->id );

		try {
			$service->delete( $field->id );
			self::fail( 'A field in use was deleted.' );
		} catch ( FieldInUse ) {
			self::assertNotNull( $service->get( $field->id ) );
		}
		try {
			$service->delete( 1 );
			self::fail( 'A built-in field was deleted.' );
		} catch ( FieldBuiltIn ) {
			self::assertNotNull( $service->get( 1 ) );
		}

		$service->detach( $this->product, $field->id );
		$service->delete( $field->id );
		self::assertNull( $service->get( $field->id ) );
	}

	public function test_a_field_a_comparison_table_shows_is_never_deleted_and_the_refusal_names_the_tables(): void {
		$tables = array( array( 'id' => 7, 'title' => 'Best kettles' ) );
		$plain  = $this->service();
		$field  = $plain->create( 'Sizes', 'text', '' );
		$other  = $plain->create( 'Colour', 'text', '' );
		$shown  = new FieldsService( $this->library, $this->products, new InMemoryFieldUsage( $this->products ), null, static fn( int $id ): array => $id === $field->id ? $tables : array() );

		try {
			$shown->delete( $field->id );
			self::fail( 'A field a table shows was deleted.' );
		} catch ( FieldInTables $refused ) {
			self::assertSame( $tables, $refused->tables );
			self::assertNotNull( $shown->get( $field->id ) );
		}

		$shown->delete( $other->id );
		self::assertNull( $shown->get( $other->id ) );
	}

	public function test_a_field_a_product_has_is_refused_before_the_tables_are_asked(): void {
		$service = new FieldsService( $this->library, $this->products, new InMemoryFieldUsage( $this->products ), null, static fn( int $id ): array => throw new \LogicException( 'tables read' ) );
		$field   = $service->create( 'Sizes', 'text', '' );
		$service->attach( $this->product, $field->id );

		$this->expectException( FieldInUse::class );
		$service->delete( $field->id );
	}

	public function test_deleting_a_field_that_does_not_exist_is_refused(): void {
		$this->expectException( FieldNotFound::class );
		$this->service()->delete( 4242 );
	}

	public function test_an_unknown_field_is_refused_and_a_missing_product_is_null(): void {
		self::assertNull( $this->service()->fields( 999 ) );
		self::assertNull( $this->service()->attach( 999, 1 ) );

		$this->expectException( InvalidField::class );
		$this->service()->attach( $this->product, 55 );
	}

	/** The Links tab shows ten products a page; a page past the end is the last page. */
	public function test_products_using_clamps_a_page_past_the_end(): void {
		$service = $this->service();
		$service->attach( $this->product, 2 );
		for ( $i = 1; $i <= 11; $i++ ) {
			$id = (int) $this->products->save( Product::draft( 'P' . $i, AffiliateUrl::from_string( 'https://www.example.com/p' . $i ), Settings::from_array( array() ) ) )->id;
			$service->attach( $id, 2 );
		}

		$last = $service->products_using( 2, 99 );

		self::assertSame( 12, $last->total );
		self::assertSame( 2, $last->page );
		self::assertSame( 10, $last->per_page );
		self::assertCount( 2, $last->items );
		self::assertSame( 1, $service->products_using( 2, 0 )->page );
		self::assertCount( 10, $service->products_using( 2, 1 )->items );
	}

	public function test_row_is_the_field_as_the_dialog_shows_it(): void {
		$field = $this->service()->create( 'Sizes', 'bulleted_list', 'One per line.' );

		self::assertSame(
			array(
				'id'          => 100,
				'name'        => 'Sizes',
				'type'        => 'bulleted_list',
				'type_label'  => $field->type->label(),
				'description' => 'One per line.',
			),
			$this->service()->row( $field )
		);
	}

	public function test_catalog_answers_the_library_page_with_built_in_and_usage(): void {
		$service = $this->service();
		$service->attach( $this->product, 2 );

		$all   = $service->catalog( '', 1, 2, false, array() );
		$table = $service->catalog( '', 1, 50, true, array( 1, 2 ) );

		self::assertSame( array( 'items', 'total', 'page', 'per_page', 'pages' ), array_keys( $all ) );
		self::assertSame( array( 3, 1, 2, 2 ), array( $all['total'], $all['page'], $all['per_page'], $all['pages'] ) );
		self::assertSame( array( 'id', 'name', 'type', 'type_label', 'description', 'built_in', 'usage' ), array_keys( $all['items'][0] ) );
		self::assertSame( array( 1, true, 0 ), array( $all['items'][0]['id'], $all['items'][0]['built_in'], $all['items'][0]['usage'] ) );
		self::assertSame( 1, $all['items'][1]['usage'] );
		self::assertSame( array( 3, 99989, 99990, 99991, 99992, 99993, 99994 ), array_column( $table['items'], 'id' ) );
	}

	public function test_detail_of_an_unknown_field_is_none(): void {
		self::assertNull( $this->service()->detail( 4242, 1 ) );
	}

	public function test_detail_lists_the_published_products_ten_a_page_and_clamps_the_page(): void {
		$service = $this->service();
		$service->attach( $this->product, 2 );
		for ( $i = 1; $i <= 11; $i++ ) {
			$service->attach( (int) $this->products->save( Product::draft( 'P' . $i, AffiliateUrl::from_string( 'https://www.example.com/p' . $i ), Settings::from_array( array() ) ) )->id, 2 );
		}

		$last = $service->detail( 2, 99 );

		self::assertSame( array( 'field', 'products', 'total', 'page', 'per_page', 'pages' ), array_keys( $last ) );
		self::assertSame( 'Pros', $last['field']['name'] );
		self::assertSame( array( true, 12 ), array( $last['field']['built_in'], $last['field']['usage'] ) );
		self::assertSame( array( 12, 2, 10, 2 ), array( $last['total'], $last['page'], $last['per_page'], $last['pages'] ) );
		self::assertCount( 2, $last['products'] );
		self::assertSame( array( 'id', 'name', 'url' ), array_keys( $last['products'][0] ) );
		self::assertSame( 'https://www.example.com/p10', $last['products'][0]['url'] );
	}
}
