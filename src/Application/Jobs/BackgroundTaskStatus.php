<?php
/**
 * Where Affibloom's background queues stand.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Jobs;

use Affibloom\Application\Upgrade\UpgradeLock;
use Closure;

/**
 * The state of every background queue, for get-system-status (Phase A design 5.8; Task AG50). The geni.us clean-up and
 * Auto-Detect have no status of their own, so this reads them from what WP-Cron holds and the run's lock; the others
 * (the Amazon import, the scheduled refresh, the link check, the link index, bulk add and bulk sync) are read by the
 * closure each is given. It only reads: nothing is run, scheduled, cleared or woken.
 */
final class BackgroundTaskStatus {

	/** Nothing queued and nothing running. */
	public const IDLE = 'idle';

	/** A run is queued and has not started. */
	public const WAITING = 'waiting';

	/** A run is going. */
	public const RUNNING = 'running';

	/**
	 * Builds the reader.
	 *
	 * @param QueuedEvents                                                                  $events           What WP-Cron holds (read only).
	 * @param string                                                                        $genius_hook      The geni.us clean-up's event.
	 * @param string                                                                        $auto_detect_hook The single Auto-Detect run's event.
	 * @param UpgradeLock                                                                   $auto_detect_lock Held while a run goes.
	 * @param array<string, Closure(): array{running: bool, waiting?: bool, pending?: int}> $readers The other queues, each read by its own closure, by name.
	 */
	public function __construct( private QueuedEvents $events, private string $genius_hook, private string $auto_detect_hook, private UpgradeLock $auto_detect_lock, private array $readers ) {}

	/**
	 * The geni.us clean-up: waiting while a run is queued (each run queues the next while products are left).
	 *
	 * @return array{name: string, state: string}
	 */
	public function geni_us_cleanup(): array {
		return array(
			'name'  => 'geni_us_cleanup',
			'state' => array() === $this->events->queued( $this->genius_hook ) ? self::IDLE : self::WAITING,
		);
	}

	/**
	 * Auto-Detect Affiliate Links: running while a run holds its lock, waiting while the single run a detection schedules
	 * is queued. (Its daily event is a recurring schedule, not a queue.)
	 *
	 * @return array{name: string, state: string}
	 */
	public function auto_detect(): array {
		if ( $this->auto_detect_lock->is_held() ) {
			$state = self::RUNNING;
		} else {
			$state = array() === $this->events->queued( $this->auto_detect_hook ) ? self::IDLE : self::WAITING;
		}

		return array(
			'name'  => 'auto_detect',
			'state' => $state,
		);
	}

	/**
	 * Every queue: the ones read by closure first, then the geni.us clean-up and Auto-Detect.
	 *
	 * @return list<array{name: string, state: string, pending?: int}>
	 */
	public function queues(): array {
		$queues = array();
		foreach ( $this->readers as $name => $read ) {
			$figures = $read();
			$queue   = array(
				'name'  => $name,
				'state' => $figures['running'] ? self::RUNNING : ( ! empty( $figures['waiting'] ) ? self::WAITING : self::IDLE ),
			);
			if ( isset( $figures['pending'] ) ) {
				$queue['pending'] = $figures['pending'];
			}
			$queues[] = $queue;
		}
		$queues[] = $this->geni_us_cleanup();
		$queues[] = $this->auto_detect();

		return $queues;
	}
}
