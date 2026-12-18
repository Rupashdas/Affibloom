<?php
/**
 * Where the Amazon import's batch figures are kept.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Monetize;

/**
 * The Amazon import's batch figures (F35 R29; Task AM4: total, completed, running) and the one question the run asks the
 * database itself: whether Auto-Monetization is still on.
 */
interface AmazonImportState {

	/**
	 * The stored figures, as the status block reads them.
	 *
	 * @return array<string, mixed> `running`, `total` and `completed`; empty before the first run.
	 */
	public function get(): array;

	/**
	 * Stores the figures.
	 *
	 * @param array<string, mixed> $state The figures.
	 */
	public function save( array $state ): void;

	/**
	 * Whether Auto-Monetization is still on, read from the database past this request's settings and WordPress's cache of
	 * autoloaded options, so a switch-off saved meanwhile stops a run (D23).
	 */
	public function still_on(): bool;
}
