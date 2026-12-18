<?php
/**
 * A product's field rows as the product page cleans them.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Products;

use Affibloom\Domain\Fields\Field;
use Affibloom\Domain\Fields\ProductField;

/**
 * Cleans the rows of a product's fields before FieldsService stores them (F26 D10): a value is cleaned as its kind needs,
 * through sanitize_textarea_field for long text and lists (several lines) and sanitize_text_field otherwise; the same
 * sanitisers the product page's route uses. The Extension API does not use this: it keeps FieldValue::clean only, so the
 * values it migrates stay as they were.
 */
final class ProductFieldRowsInput {

	/**
	 * A list of fields keyed by their IDs, as clean() takes them.
	 *
	 * @param list<Field> $fields The library's fields (FieldLibrary::all()).
	 * @return array<int, Field>
	 */
	public static function by_id( array $fields ): array {
		$map = array();
		foreach ( $fields as $field ) {
			$map[ $field->id ] = $field;
		}

		return $map;
	}

	/**
	 * The rows, cleaned and in the order sent. A missing `visible` is true, a missing `show_name` false, and a field
	 * that is not in the library (ID 0 when none is given) is cleaned as a one-line value.
	 *
	 * @param list<array{field?: int, value?: string, visible?: bool, show_name?: bool}> $rows   The rows as sent.
	 * @param array<int, Field>                                                          $fields The library's fields, by ID.
	 * @return list<ProductField>
	 */
	public static function clean( array $rows, array $fields ): array {
		$clean = array();
		foreach ( $rows as $row ) {
			$id        = (int) ( $row['field'] ?? 0 );
			$field     = $fields[ $id ] ?? null;
			$multiline = null !== $field && $field->type->is_multiline();
			$value     = (string) ( $row['value'] ?? '' );
			$clean[]   = new ProductField(
				$id,
				$multiline ? sanitize_textarea_field( $value ) : sanitize_text_field( $value ),
				(bool) ( $row['visible'] ?? true ),
				(bool) ( $row['show_name'] ?? false ),
			);
		}

		return $clean;
	}
}
