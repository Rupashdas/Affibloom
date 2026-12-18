<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Fields\FieldsService;
use Affibloom\Domain\Fields\ProductField;
use Affibloom\Domain\InvalidField;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG33: FieldsService::replace, the whole list of a product's field rows in one stored change.
 */
final class FieldsServiceReplaceTest extends TestCase {

	private InMemoryProductRepository $products;

	private InMemoryFieldRepository $library;

	private int $product;

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$this->library  = new InMemoryFieldRepository();
		$this->product  = (int) $this->products->save( Product::draft( 'Shoe', AffiliateUrl::from_string( 'https://www.example.com/shoe' ), Settings::from_array( array() ) ) )->id;
	}

	private function service(): FieldsService {
		return new FieldsService( $this->library, $this->products, new InMemoryFieldUsage( $this->products ) );
	}

	public function test_it_adds_what_is_missing_drops_what_is_not_named_and_follows_the_order(): void {
		$service = $this->service();
		$notes   = $service->create( 'Notes', 'text', '' )->id;
		$other   = $service->create( 'Other', 'text', '' )->id;
		$service->attach( $this->product, $notes );

		$fields = $service->replace( $this->product, array( new ProductField( $other, 'b' ), new ProductField( 2, 'pro' ) ) );

		$this->assertSame( array( $other, 2 ), $fields?->ids() );
		$this->assertSame( array( $other, 2 ), $this->products->fields( $this->product )?->ids() );
	}

	public function test_an_unknown_field_refuses_the_call_and_stores_nothing(): void {
		$service = $this->service();
		$notes   = $service->create( 'Notes', 'text', '' )->id;
		$service->attach( $this->product, $notes );

		try {
			$service->replace( $this->product, array( new ProductField( $notes, 'changed' ), new ProductField( 4242, 'x' ) ) );
			$this->fail( 'An unknown field was accepted' );
		} catch ( InvalidField $e ) {
			$this->assertSame( 'field', $e->field );
			$this->assertSame( 'not_found', $e->reason );
		}
		$this->assertSame( '', $this->products->fields( $this->product )?->find( $notes )?->value );
	}

	public function test_a_value_that_is_too_long_refuses_the_call_and_adds_no_field(): void {
		$service = $this->service();
		$notes   = $service->create( 'Notes', 'text', '' )->id;

		try {
			$service->replace( $this->product, array( new ProductField( $notes, str_repeat( 'x', 1001 ) ) ) );
			$this->fail( 'A long value was accepted' );
		} catch ( InvalidField $e ) {
			$this->assertSame( 'rows.' . $notes, $e->field );
		}
		$this->assertSame( array(), $this->products->fields( $this->product )?->ids() );
	}

	public function test_a_product_that_is_not_there_gives_null_and_an_empty_list_empties_the_fields(): void {
		$service = $this->service();
		$notes   = $service->create( 'Notes', 'text', '' )->id;
		$service->attach( $this->product, $notes );

		$this->assertNull( $service->replace( 999, array() ) );
		$this->assertSame( array(), $service->replace( $this->product, array() )?->ids() );
	}
}
