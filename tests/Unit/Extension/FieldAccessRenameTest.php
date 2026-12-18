<?php
namespace Affibloom\Tests\Unit\Extension;

use Affibloom\Application\Fields\FieldsService;
use Affibloom\Extension\FieldAccess;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use InvalidArgumentException;

/**
 * Phase A, Task AG35: what FieldAccess::rename does and refuses, pinned before it moved onto FieldsService::change().
 * It must pass before and after the move.
 */
final class FieldAccessRenameTest extends TestCase {

	private InMemoryFieldRepository $library;

	protected function setUp(): void {
		parent::setUp();
		$this->library = new InMemoryFieldRepository();
		Functions\when( 'esc_html' )->returnArg();
	}

	private function service(): FieldsService {
		$products = new InMemoryProductRepository();

		return new FieldsService( $this->library, $products, new InMemoryFieldUsage( $products ) );
	}

	private function access(): FieldAccess {
		return new FieldAccess( $this->service() );
	}

	public function test_a_created_field_is_renamed_and_keeps_its_type_and_description(): void {
		$id = $this->service()->create( 'Weight', 'number', 'Grams.' )->id;

		$this->access()->rename( $id, ' Mass ' );

		$field = $this->service()->get( $id );
		$this->assertSame( 'Mass', $field->name );
		$this->assertSame( 'number', $field->type->value );
		$this->assertSame( 'Grams.', $field->description );
	}

	public function test_a_built_in_field_is_renamed_and_keeps_its_type(): void {
		$before = $this->service()->get( 99990 );

		$this->access()->rename( 99990, 'Title' );

		$field = $this->service()->get( 99990 );
		$this->assertSame( 'Title', $field->name );
		$this->assertSame( $before->type, $field->type );
		$this->assertSame( $before->description, $field->description );
	}

	public function test_a_field_of_a_built_in_only_kind_is_renamed(): void {
		$id = $this->service()->create( 'Cost', 'label', '' )->id;

		$this->access()->rename( $id, 'Price' );

		$field = $this->service()->get( $id );
		$this->assertSame( 'Price', $field->name );
		$this->assertSame( 'label', $field->type->value );
	}

	public function test_an_unknown_field_is_refused_with_its_number(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'No field 4242.' );

		$this->access()->rename( 4242, 'X' );
	}

	public function test_a_blank_or_long_name_is_refused_as_name_with_the_reason_and_changes_nothing(): void {
		$id = $this->service()->create( 'Weight', 'text', '' )->id;

		foreach ( array( array( '  ', 'name: field_title_required' ), array( str_repeat( 'a', 81 ), 'name: invalid_name' ) ) as [ $name, $message ] ) {
			try {
				$this->access()->rename( $id, $name );
				$this->fail( 'A refusal was expected.' );
			} catch ( InvalidArgumentException $refused ) {
				$this->assertSame( $message, $refused->getMessage() );
			}
		}
		$this->assertSame( 'Weight', $this->service()->get( $id )->name );
	}
}
