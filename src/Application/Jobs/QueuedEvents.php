<?php
/**
 * What WP-Cron has queued for one hook.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Jobs;

/**
 * What WP-Cron holds for one hook, read only: nothing is run, scheduled or cleared.
 */
interface QueuedEvents {

	/**
	 * The arguments of each event queued for a hook, the soonest first; empty when none is.
	 *
	 * @param string $hook The hook.
	 * @return list<list<mixed>>
	 */
	public function queued( string $hook ): array;
}
