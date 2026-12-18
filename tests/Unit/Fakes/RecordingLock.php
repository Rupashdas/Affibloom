<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Application\Upgrade\UpgradeLock;

/**
 * A lock that can be held by "someone else" and that counts what was asked of it.
 */
final class RecordingLock implements UpgradeLock {

	/** Whether another request holds the lock. */
	public bool $held_by_other = false;

	public int $acquired = 0;

	public int $released = 0;

	/** Whether this lock is taken now (by the code under test). */
	public bool $taken = false;

	public function acquire(): bool {
		if ( $this->held_by_other || $this->taken ) {
			return false;
		}
		$this->taken = true;
		++$this->acquired;

		return true;
	}

	public function release(): void {
		$this->taken = false;
		++$this->released;
	}

	public function is_held(): bool {
		return $this->held_by_other || $this->taken;
	}
}
