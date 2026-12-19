<?php
/**
 * A lock that its holder can push out while it works.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Upgrade;

/**
 * An UpgradeLock whose holder can renew it between steps of a long job, and whose release only removes the lock this
 * holder took (never one that another run took after this one's expired).
 */
interface RenewableLock extends UpgradeLock {

	/**
	 * Pushes the expiry out by the lock's full term, when the lock is still this holder's.
	 *
	 * @return bool False when this holder no longer has the lock (it expired and another run took it, or it was never taken): the job must stop.
	 */
	public function renew(): bool;
}
