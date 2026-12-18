<?php
/**
 * How many products have each field (F26 Task FL1).
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Domain\Fields;

/**
 * How many products have each field: Lasso's Usage column (`count(distinct posts)` through the field mapping, any
 * status, trash included; F26 R9).
 */
final class FieldUsage {

	/**
	 * Builds the counts.
	 *
	 * @param array<int, int> $counts Products by field ID; a field no product has is absent.
	 */
	public function __construct( private array $counts ) {}

	/**
	 * How many products have this field.
	 *
	 * @param int $field The field's ID.
	 */
	public function of( int $field ): int {
		return $this->counts[ $field ] ?? 0;
	}

	/**
	 * The highest field ID any product has that a new field could clash with; 0 when none has one. The built-in fields and an ID
	 * above FieldLibrary::MAX_ID are left out.
	 */
	public function highest(): int {
		$ids = array_filter( array_keys( $this->counts ), static fn( int $id ): bool => $id <= FieldLibrary::MAX_ID && ! FieldLibrary::is_built_in( $id ) );

		return array() === $ids ? 0 : max( $ids );
	}
}
