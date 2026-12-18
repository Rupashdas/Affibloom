<?php
/**
 * The revision rule of every table builder write an ability makes.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

use Affibloom\Application\Tables\TableService;
use Affibloom\Domain\Table\Table;
use Affibloom\Domain\Table\TableChanged;
use Affibloom\Domain\Table\TableRuleBroken;
use Closure;

/**
 * The revision rule (Phase A plan, AG37): a builder write carries the `revision` the last `get-table` answered. A table that
 * moved on since is refused with 409 `affibloom_table_changed` and the current revision in `data.revision`, and nothing is
 * written. A write answers the new revision. The table abilities of AG37 to AG40 all write through `write()`.
 */
final class TableRevision {

	/**
	 * The `revision` input property, as every builder write takes it (required by the ability that has it).
	 *
	 * @return array{type: string, minimum: int, description: string}
	 */
	public static function input(): array {
		return Schemas::revision() + array(
			'description' => __( "The table's revision, from get-table (or the one the last write on it answered). A table that has changed since is refused with 409 (code affibloom_table_changed) and data.revision holds the current revision; nothing is written.", 'affibloom' ),
		);
	}

	/**
	 * Runs one builder write and answers the table it saved.
	 *
	 * @param TableService $tables Reads the table again when the write is refused for a stale revision.
	 * @param int          $id     The table the write is for.
	 * @param Closure      $write  The write: `fn(): ?Table`, a `TableService` call that carries the agent's revision. Null means the table is gone.
	 * @return Table The table as saved, with its new revision.
	 * @throws TableRuleBroken The write's own refusal, for `Errors::from`.
	 * @throws AbilityFailure 404 `affibloom_table_not_found` when the table is gone; 409 `affibloom_table_changed` with `revision` (the table's current one) in its data when the revision is stale. The write's other refusals (`TableRuleBroken`, `InvalidField`) pass through for `Errors::from`.
	 */
	public static function write( TableService $tables, int $id, Closure $write ): Table {
		try {
			$saved = $write();
		} catch ( TableChanged $changed ) {
			$refusal = self::stale( $changed, $tables->get( $id ) );
			throw $refusal; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}
		if ( null === $saved ) {
			throw self::gone();
		}

		return $saved;
	}

	/**
	 * The 409 for a stale revision, with the table's current revision, or the 404 when the table is gone by now.
	 *
	 * @param TableChanged $changed What the service threw.
	 * @param Table|null   $current The table as it is stored now.
	 */
	private static function stale( TableChanged $changed, ?Table $current ): AbilityFailure {
		$failure = Errors::from( $changed );
		if ( null === $current || null === $failure ) {
			return self::gone();
		}

		return new AbilityFailure( $failure->error_code, $failure->getMessage(), $failure->status, $failure->data + array( 'revision' => $current->revision ) );
	}

	/**
	 * The 404 for a table that is not there.
	 */
	public static function gone(): AbilityFailure {
		return Errors::not_found( 'affibloom_table_not_found', __( 'That table does not exist.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
	}
}
