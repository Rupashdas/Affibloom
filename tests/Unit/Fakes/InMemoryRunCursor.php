<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Application\Monetize\RunCursor;

/**
 * The Auto-Detect run's place, kept in memory.
 */
final class InMemoryRunCursor implements RunCursor {

	public int $id = 0;

	public function get(): int {
		return $this->id;
	}

	public function save( int $id ): void {
		$this->id = $id;
	}
}
