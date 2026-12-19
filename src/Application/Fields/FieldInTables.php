<?php
/**
 * The field is shown by comparison tables, so it cannot be deleted.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Fields;

use RuntimeException;

/**
 * Comparison tables show the field, so deleting it would drop that column from them without a word. It carries the tables.
 */
final class FieldInTables extends RuntimeException {

	/**
	 * Builds the refusal.
	 *
	 * @param list<array{id: int, title: string}> $tables The tables that show the field, by id and title.
	 */
	public function __construct( public readonly array $tables ) {
		parent::__construct( 'Comparison tables show this field.' );
	}
}
