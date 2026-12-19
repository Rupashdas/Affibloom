<?php
/**
 * Where the record of failed detected links is kept.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Monetize;

/**
 * Where the record of failed detected links is kept (one option; no table).
 */
interface FailureStore {

	/**
	 * The record.
	 *
	 * @return array<int, mixed> By detected-link ID: failures and last_failed_at (checked by FailedLinks).
	 */
	public function read(): array;

	/**
	 * Replaces the record.
	 *
	 * @param array<int, array{failures: int, last_failed_at: int}> $entries By detected-link ID.
	 */
	public function write( array $entries ): void;
}
