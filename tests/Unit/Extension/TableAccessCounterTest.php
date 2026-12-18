<?php
namespace Affibloom\Tests\Unit\Extension;

use Affibloom\Application\Fields\FieldsService;
use Affibloom\Domain\Fields\FieldLibrary;
use Affibloom\Domain\Fields\FieldType;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Extension\TableAccess;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryTables;
use Affibloom\Tests\Unit\TestCase;

/**
 * Pre-release item 6: values an extension stores for a field the library does not have (the Lasso Migrator's unmapped ones)
 * raise the field counter, so the field that later takes that ID does not inherit them.
 */
final class TableAccessCounterTest extends TestCase {

	private InMemoryFieldRepository $library;
	private InMemoryProductRepository $products;
	private InMemoryTables $tables;
	private int $product;

	protected function setUp(): void {
		parent::setUp();
		$this->library  = new InMemoryFieldRepository();
		$this->products = new InMemoryProductRepository();
		$this->tables   = new InMemoryTables();
		$this->product  = (int) $this->products->save( Product::draft( 'Ball', AffiliateUrl::from_string( 'https://shop.example/ball' ), Settings::from_array( array() ) ) )->id;
		$this->library->stored = FieldLibrary::from_array( array(), array(), 100 );
	}

	private function fields(): FieldsService {
		return new FieldsService( $this->library, $this->products, new InMemoryFieldUsage( $this->products ) );
	}

	private function access(): TableAccess {
		return new TableAccess( $this->tables, static fn( int $field ): bool => $field < 99995, $this->products, fn( int $highest ) => $this->fields()->raise_floor( $highest ) );
	}

	/** @param array<int, string> $cells */
	private function put( array $cells ): int {
		return $this->access()->put(
			0,
			array(
				'name'     => 'Migrated',
				'products' => array( array( 'id' => $this->product, 'badge' => '' ) ),
				'groups'   => array( array( 'id' => 'g1', 'fields' => array( 99991 ) ) ),
				'values'   => array( $this->product => $cells ),
			)
		);
	}

	public function test_values_for_an_unknown_field_raise_the_counter_above_it(): void {
		$this->put( array( 99991 => 'img', 99996 => 'Lasso only' ) );

		$this->assertSame( 99997, $this->library->load()->next() );
		$this->assertSame( 99997, $this->fields()->create( 'New', 'text', '' )->id );
	}

	public function test_built_in_value_keys_and_a_lower_key_leave_the_counter_alone(): void {
		$this->put( array( 99991 => 'img', 99989 => 'd', 120 => 'old' ) );

		$this->assertSame( 121, $this->library->load()->next() );
		$this->put( array( 99991 => 'img', 99989 => 'd', 110 => 'old' ) );
		$this->assertSame( 121, $this->library->load()->next() );
	}

	public function test_a_key_beyond_the_ceiling_is_stored_but_does_not_move_the_counter(): void {
		$id = $this->put( array( 99991 => 'img', PHP_INT_MAX => 'huge' ) );

		$this->assertSame( 100, $this->library->load()->next() );
		$this->assertSame( 'huge', $this->access()->get( $id )['values'][ $this->product ][ PHP_INT_MAX ] );
	}

	public function test_the_migrators_data_is_kept(): void {
		$id = $this->put( array( 99991 => 'img', 99996 => 'Lasso only' ) );

		$this->assertSame( 'Lasso only', $this->access()->get( $id )['values'][ $this->product ][ 99996 ] );
	}

	public function test_a_site_with_no_counter_is_left_to_its_scan(): void {
		$this->library->stored = null;
		$this->put( array( 99991 => 'img', 99996 => 'Lasso only' ) );

		$this->assertNull( $this->library->load()->next() );
		$this->assertSame( 0, $this->library->saves );
	}

	public function test_without_a_helper_put_works_as_before(): void {
		$access = new TableAccess( $this->tables, static fn( int $field ): bool => true, $this->products );

		$this->assertGreaterThan( 0, $access->put( 0, array( 'name' => 'X', 'values' => array( $this->product => array( 99996 => 'v' ) ) ) ) );
	}
}
