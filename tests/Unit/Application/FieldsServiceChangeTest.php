<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Fields\FieldNotFound;
use Affibloom\Application\Fields\FieldsService;
use Affibloom\Domain\InvalidField;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG35: FieldsService::change(), the partial update the field abilities and the Extension API's rename use.
 */
final class FieldsServiceChangeTest extends TestCase {

	private InMemoryFieldRepository $library;

	protected function setUp(): void {
		parent::setUp();
		$this->library = new InMemoryFieldRepository();
	}

	private function service(): FieldsService {
		$products = new InMemoryProductRepository();

		return new FieldsService( $this->library, $products, new InMemoryFieldUsage( $products ) );
	}

	private function refusal( callable $call ): InvalidField {
		try {
			$call();
		} catch ( InvalidField $refused ) {
			return $refused;
		}
		self::fail( 'A refusal was expected.' );
	}

	public function test_a_key_not_sent_is_read_from_the_stored_field(): void {
		$id = $this->service()->create( 'Weight', 'number', 'Grams.' )->id;

		$renamed = $this->service()->change( $id, array( 'name' => 'Mass' ) );
		self::assertSame( array( 'Mass', 'number', 'Grams.' ), array( $renamed->name, $renamed->type->value, $renamed->description ) );

		$typed = $this->service()->change( $id, array( 'type' => 'rating' ) );
		self::assertSame( array( 'Mass', 'rating', 'Grams.' ), array( $typed->name, $typed->type->value, $typed->description ) );

		$described = $this->service()->change( $id, array( 'description' => 'Kilos.' ) );
		self::assertSame( array( 'Mass', 'rating', 'Kilos.' ), array( $described->name, $described->type->value, $described->description ) );
	}

	public function test_an_empty_description_clears_it_and_an_empty_partial_changes_nothing(): void {
		$id = $this->service()->create( 'Weight', 'number', 'Grams.' )->id;

		$cleared = $this->service()->change( $id, array( 'description' => '' ) );
		self::assertSame( '', $cleared->description );
		self::assertSame( 'Weight', $cleared->name );

		$same = $this->service()->change( $id, array() );
		self::assertSame( array( 'Weight', 'number', '' ), array( $same->name, $same->type->value, $same->description ) );
	}

	public function test_a_refused_key_stores_nothing(): void {
		$id = $this->service()->create( 'Weight', 'number', 'Grams.' )->id;

		self::assertSame( 'name', $this->refusal( fn() => $this->service()->change( $id, array( 'name' => '  ', 'description' => 'New.' ) ) )->field );
		self::assertSame( 'type', $this->refusal( fn() => $this->service()->change( $id, array( 'type' => 'button', 'name' => 'New' ) ) )->field );
		self::assertSame( 'type', $this->refusal( fn() => $this->service()->change( $id, array( 'type' => '' ) ) )->field );
		self::assertSame( 'description', $this->refusal( fn() => $this->service()->change( $id, array( 'description' => str_repeat( 'a', 1001 ) ) ) )->field );

		$field = $this->service()->get( $id );
		self::assertSame( array( 'Weight', 'number', 'Grams.' ), array( $field->name, $field->type->value, $field->description ) );
	}

	public function test_a_built_in_field_takes_a_name_only(): void {
		$before = $this->service()->get( 99990 );

		$renamed = $this->service()->change( 99990, array( 'name' => 'Title' ) );

		self::assertSame( 'Title', $renamed->name );
		self::assertSame( $before->type, $renamed->type );
		self::assertSame( $before->description, $renamed->description );
		self::assertTrue( $renamed->built_in );
	}

	public function test_a_built_in_field_refuses_a_type_or_a_description_and_stores_nothing(): void {
		$stored = $this->library->stored;

		foreach ( array( 'type' => 'rating', 'description' => 'Words.' ) as $key => $value ) {
			$refused = $this->refusal( fn() => $this->service()->change( 99990, array( 'name' => 'Title', $key => $value ) ) );
			self::assertSame( array( $key, 'field_built_in_locked' ), array( $refused->field, $refused->reason ) );
		}
		self::assertSame( $stored, $this->library->stored );
		self::assertSame( 'Product name', $this->service()->get( 99990 )->name );
	}

	public function test_an_unknown_field_is_not_found(): void {
		$this->expectException( FieldNotFound::class );

		$this->service()->change( 4242, array( 'name' => 'X' ) );
	}
}
