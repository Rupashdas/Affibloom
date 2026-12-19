<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Application\Upgrade\RenewableLock;

/**
 * A lock that can be renewed, and that can be taken over by "another run" after a number of renewals.
 */
final class RenewableRecordingLock implements RenewableLock {

	public int $renewals = 0;

	public int $released = 0;

	/** After this many renewals the lock is no longer ours (null: never). */
	public ?int $lost_after = null;

	public function acquire(): bool {
		return true;
	}

	public function renew(): bool {
		++$this->renewals;

		return null === $this->lost_after || $this->renewals <= $this->lost_after;
	}

	public function release(): void {
		++$this->released;
	}

	public function is_held(): bool {
		return true;
	}
}
