<?php
/**
 * The detected links whose product could not be made.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Monetize;

use Closure;

/**
 * A small, capped record of detected links the add path refused or could not store (item 8), so a run does not try the
 * same failing links first every time and hold back the newer ones. A failed link waits before it is tried again: an
 * hour after its first failure, then four times as long after each next one, up to a week. At most CAP links are
 * remembered; the one that failed longest ago is dropped first.
 */
final class FailedLinks {

	/** The most links remembered (also the longest list a query has to skip). */
	public const CAP = 300;

	/** Seconds to wait after the first failure. */
	public const BASE = 3600;

	/** What each further failure multiplies the wait by. */
	public const FACTOR = 4;

	/** The longest wait: one week. */
	public const MAX = 604800;

	/**
	 * The time source.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Builds the record.
	 *
	 * @param FailureStore $store Where it is kept.
	 * @param Closure|null $clock The time now, in seconds: fn(): int (the system clock when null).
	 */
	public function __construct( private FailureStore $store, ?Closure $clock = null ) {
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * How many seconds a link waits after this many failures.
	 *
	 * @param int $failures The failures so far (1 or more).
	 */
	public static function delay( int $failures ): int {
		$delay = self::BASE;
		for ( $i = 1; $i < $failures && $delay < self::MAX; $i++ ) {
			$delay *= self::FACTOR;
		}

		return min( self::MAX, $delay );
	}

	/**
	 * The record read once, at one moment: the links still waiting out their back-off, and the remembered ones whose
	 * back-off has passed (they may be tried again). Each remembered link is in exactly one list.
	 *
	 * @return array{skip: list<int>, due: list<int>} Detected-link IDs.
	 */
	public function snapshot(): array {
		$now  = ( $this->clock )();
		$skip = array();
		$due  = array();
		foreach ( $this->entries() as $id => $entry ) {
			if ( $entry['last_failed_at'] + self::delay( $entry['failures'] ) > $now ) {
				$skip[] = $id;
			} else {
				$due[] = $id;
			}
		}

		return array(
			'skip' => $skip,
			'due'  => $due,
		);
	}

	/**
	 * The links still waiting out their back-off.
	 *
	 * @return list<int> Detected-link IDs.
	 */
	public function skipped(): array {
		return $this->snapshot()['skip'];
	}

	/**
	 * The remembered links whose back-off has passed (they may be tried again).
	 *
	 * @return list<int> Detected-link IDs.
	 */
	public function due(): array {
		return $this->snapshot()['due'];
	}

	/**
	 * Notes that a link failed now.
	 *
	 * @param int $id The detected link.
	 */
	public function failed( int $id ): void {
		$entries        = $this->entries();
		$entries[ $id ] = array(
			'failures'       => ( $entries[ $id ]['failures'] ?? 0 ) + 1,
			'last_failed_at' => ( $this->clock )(),
		);
		if ( count( $entries ) > self::CAP ) {
			uasort( $entries, static fn( array $a, array $b ): int => $a['last_failed_at'] <=> $b['last_failed_at'] );
			$entries = array_slice( $entries, count( $entries ) - self::CAP, null, true );
		}
		$this->store->write( $entries );
	}

	/**
	 * Forgets links: they succeeded, or their row is gone.
	 *
	 * @param list<int> $ids Detected-link IDs.
	 */
	public function forget( array $ids ): void {
		$entries = $this->entries();
		$kept    = array_diff_key( $entries, array_flip( $ids ) );
		if ( count( $kept ) !== count( $entries ) ) {
			$this->store->write( $kept );
		}
	}

	/**
	 * The record, keeping only sound entries.
	 *
	 * @return array<int, array{failures: int, last_failed_at: int}>
	 */
	private function entries(): array {
		$clean = array();
		foreach ( $this->store->read() as $id => $entry ) {
			if ( is_array( $entry ) && is_int( $entry['failures'] ?? null ) && is_int( $entry['last_failed_at'] ?? null ) && $entry['failures'] > 0 ) {
				$clean[ (int) $id ] = array(
					'failures'       => $entry['failures'],
					'last_failed_at' => $entry['last_failed_at'],
				);
			}
		}

		return $clean;
	}
}
