<?php
/**
 * Affibloom's own database tables, to repair (Task AG51).
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Domain\Schema;

/**
 * Affibloom's own database tables, to repair (Phase A, Task AG51): the DB Status page's loop, behind a port.
 */
interface Tables {

	/**
	 * Creates every table that is missing and adds the columns and keys a table lacks, as the DB Status page's button does.
	 * Never drops a table, a column or a row, and a repeat changes nothing more. One table that cannot be made does not
	 * stop the rest.
	 *
	 * @return list<array{table: string, changes: list<string>, error: string}> One row per table, in a fixed order: its
	 *         full name with the site's prefix, what was created or added (empty when it was already as defined), and why
	 *         it could not be made ('' when it could).
	 */
	public function repair(): array;
}
