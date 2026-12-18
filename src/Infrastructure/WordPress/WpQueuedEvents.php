<?php
/**
 * What WP-Cron has queued, read from its event array.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

use Affibloom\Application\Jobs\QueuedEvents;

/**
 * What WP-Cron has queued for one hook, read from `_get_cron_array()` (a read; it schedules and runs nothing).
 */
final class WpQueuedEvents implements QueuedEvents {

	/**
	 * The arguments of each event queued for a hook, the soonest first.
	 *
	 * @param string $hook The hook.
	 * @return list<list<mixed>>
	 */
	public function queued( string $hook ): array {
		$found = array();
		foreach ( (array) _get_cron_array() as $by_hook ) { // Sorted by time.
			foreach ( (array) ( $by_hook[ $hook ] ?? array() ) as $event ) {
				$found[] = array_values( $event['args'] );
			}
		}

		return $found;
	}
}
