<?php
/**
 * Brings Affibloom's tables up to date, by hand (Task AG51).
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Shell;

use Affibloom\Domain\Schema\Tables;

/**
 * Brings Affibloom's tables up to date (Phase A, Task AG51), as the DB Status page does when it loads and as the
 * `repair-database` ability does on request: each table is created if it is missing, or has the columns it lacks added,
 * and says what happened. Nothing is dropped.
 */
final class TableSetup {

	/** The table was already as defined; nothing changed. */
	public const UNCHANGED = 'unchanged';

	/** The table was created, or columns or keys were added. */
	public const CHANGED = 'changed';

	/** The table could not be made. */
	public const FAILED = 'failed';

	/**
	 * Builds the setup.
	 *
	 * @param Tables $tables Affibloom's tables.
	 */
	public function __construct( private Tables $tables ) {}

	/**
	 * Repairs every table.
	 *
	 * @return list<array{table: string, result: string, lines: list<string>}> One row per table: its full name, `unchanged`,
	 *         `changed` or `failed`, and the lines that say what was done (dbDelta's), or the reason it failed.
	 */
	public function repair(): array {
		$rows = array();
		foreach ( $this->tables->repair() as $table ) {
			if ( '' !== $table['error'] ) {
				$rows[] = array(
					'table'  => $table['table'],
					'result' => self::FAILED,
					'lines'  => array( $table['error'] ),
				);
				continue;
			}
			$rows[] = array(
				'table'  => $table['table'],
				'result' => array() === $table['changes'] ? self::UNCHANGED : self::CHANGED,
				'lines'  => $table['changes'],
			);
		}

		return $rows;
	}
}
