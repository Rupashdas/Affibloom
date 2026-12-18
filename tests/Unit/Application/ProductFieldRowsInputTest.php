<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Products\ProductFieldRowsInput;
use Affibloom\Domain\Fields\Field;
use Affibloom\Domain\Fields\FieldType;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG33: the cleaning the product page's Fields route and set-product-fields share. The Extension API does not
 * use it.
 */
final class ProductFieldRowsInputTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( str_replace( array( "\n", "\r" ), ' ', $text ) ) ) );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
	}

	/** @return array<int, Field> */
	private static function library(): array {
		return ProductFieldRowsInput::by_id(
			array(
				new Field( 100, 'Notes', FieldType::Text, '' ),
				new Field( 101, 'Pros list', FieldType::BulletedList, '' ),
			)
		);
	}

	public function test_a_value_is_one_line_for_a_text_field_and_several_for_a_list(): void {
		$rows = ProductFieldRowsInput::clean(
			array(
				array(
					'field' => 100,
					'value' => "One <b>x</b>\nTwo",
				),
				array(
					'field' => 101,
					'value' => "One <b>x</b>\nTwo",
				),
			),
			self::library()
		);

		$this->assertSame( 'One x Two', $rows[0]->value );
		$this->assertSame( "One x\nTwo", $rows[1]->value );
	}

	public function test_visible_defaults_to_true_and_show_name_to_false_and_the_order_is_kept(): void {
		$rows = ProductFieldRowsInput::clean(
			array(
				array(
					'field' => 101,
					'value' => 'a',
				),
				array(
					'field'     => 100,
					'value'     => 'b',
					'visible'   => false,
					'show_name' => true,
				),
			),
			self::library()
		);

		$this->assertSame( array( 101, 100 ), array_map( static fn( $row ): int => $row->field_id, $rows ) );
		$this->assertTrue( $rows[0]->visible );
		$this->assertFalse( $rows[0]->show_name );
		$this->assertFalse( $rows[1]->visible );
		$this->assertTrue( $rows[1]->show_name );
	}

	public function test_a_field_that_is_not_in_the_library_is_cleaned_as_one_line_and_a_missing_field_is_zero(): void {
		$rows = ProductFieldRowsInput::clean(
			array(
				array(
					'field' => 4242,
					'value' => "a\nb",
				),
				array( 'value' => 'c' ),
			),
			self::library()
		);

		$this->assertSame( array( 4242, 0 ), array_map( static fn( $row ): int => $row->field_id, $rows ) );
		$this->assertSame( 'a b', $rows[0]->value );
		$this->assertSame( array(), ProductFieldRowsInput::clean( array(), self::library() ) );
	}
}
