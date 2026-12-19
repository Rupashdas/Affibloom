<?php
/**
 * Where the Auto-Detect run's place in the detected links is kept.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Monetize;

/**
 * The last detected-link ID an Auto-Detect run reached (one option; no table). Each run goes on from there and wraps
 * round to the start, so every link gets its turn however many others keep failing.
 */
interface RunCursor {

	/**
	 * The last ID reached; 0 when none (start from the first link).
	 */
	public function get(): int;

	/**
	 * Remembers the last ID reached.
	 *
	 * @param int $id The detected link's ID.
	 */
	public function save( int $id ): void;
}
