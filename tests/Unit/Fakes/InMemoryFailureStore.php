<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Application\Monetize\FailureStore;

/**
 * The record of failed detected links, kept in memory.
 */
final class InMemoryFailureStore implements FailureStore {

	/** @var array<int, array{failures: int, last_failed_at: int}> */
	public array $data = array();

	public function read(): array {
		return $this->data;
	}

	public function write( array $entries ): void {
		$this->data = $entries;
	}
}
