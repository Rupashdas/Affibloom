<?php
/**
 * The posts an agent's lists leave out, because the acting user may not read them.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

use Affibloom\Interface\HostAccess;
use Closure;

/**
 * The hosts the acting user may not read (Phase A, fix round 1): of the index's non-public posts, those that fail
 * `read_post`. The agent lists take this set out of the query whole, so a draft's title cannot be probed through the
 * search, the sort, the counts or the paging. A published post is always readable, so only the non-public ones are asked
 * about. Both ends are bounded: more candidates than CANDIDATES to check, or more hidden than HIDDEN to put in a query,
 * and the list is refused (403) rather than answered unfiltered.
 */
final class HiddenHosts {

	/** The most non-public hosts examined. */
	public const CANDIDATES = 20000;

	/** The most hosts left out of one query. */
	public const HIDDEN = 2000;

	/** Candidates examined at a time (their posts are read into the cache together). */
	private const CHUNK = 500;

	/**
	 * Builds the set.
	 *
	 * @param Closure(int): list<int> $candidates The index's non-public hosts, up to the limit given.
	 */
	public function __construct( private Closure $candidates ) {}

	/**
	 * The host IDs the acting user may not read.
	 *
	 * @return list<int>
	 * @throws AbilityFailure When there are too many non-public posts to check, or to leave out (403).
	 */
	public function ids(): array {
		$found = ( $this->candidates )( self::CANDIDATES + 1 );
		if ( count( $found ) > self::CANDIDATES ) {
			throw $this->too_many();
		}
		$hidden = array();
		foreach ( array_chunk( $found, self::CHUNK ) as $chunk ) {
			if ( function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $chunk, false, false );
			}
			foreach ( $chunk as $id ) {
				if ( ! HostAccess::can_read( $id ) ) {
					$hidden[] = $id;
				}
			}
			if ( count( $hidden ) > self::HIDDEN ) {
				throw $this->too_many();
			}
		}

		return $hidden;
	}

	/**
	 * The refusal for a set too large to filter.
	 */
	private function too_many(): AbilityFailure {
		return Errors::forbidden( __( 'This site has too many posts you cannot read to list around them. Ask someone who can read every post.', 'affibloom' ) );
	}
}
