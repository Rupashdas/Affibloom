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
 * The hosts the acting user may not read (Phase A, fix rounds 1 and 2): of the index's candidate hosts, those that fail
 * `read_post`. The agent lists take this set out of the query whole, so a draft's title cannot be probed through the
 * search, the sort, the counts or the paging. The candidates are the non-public hosts and the published hosts of a post
 * type that does not use plain `read` rules (see NonPublicHosts); a plugin that filters `map_meta_cap` for ordinary
 * published posts is not seen here, and only the lists' per-row check (HostAccess) covers those rows. Both ends are
 * bounded: more candidates than CANDIDATES to check, or more hidden than HIDDEN to put in a query, and the list is
 * refused (403) rather than answered unfiltered, except to someone who can read every candidate anyway.
 */
final class HiddenHosts {

	/** The most candidate hosts examined. */
	public const CANDIDATES = 20000;

	/** The most hosts left out of one query. */
	public const HIDDEN = 2000;

	/** Candidates examined at a time (their posts are read into the cache together, then dropped). */
	private const CHUNK = 500;

	/**
	 * Builds the set.
	 *
	 * @param Closure(int, bool): list<int>      $candidates The candidate hosts, up to the limit given (true: only the published ones).
	 * @param Closure(bool): array<string, bool> $types      The post types of the candidates, each with whether it uses plain `read` rules (true: only the published ones').
	 */
	public function __construct( private Closure $candidates, private Closure $types ) {}

	/**
	 * The host IDs the acting user may not read.
	 *
	 * @param bool $published Whether only published hosts can matter (the Content list shows nothing else).
	 * @return list<int>
	 * @throws AbilityFailure When there are too many candidates to check, or to leave out (403).
	 */
	public function ids( bool $published = false ): array {
		if ( $this->reads_all( ( $this->types )( $published ) ) ) {
			return array();
		}
		$found = ( $this->candidates )( self::CANDIDATES + 1, $published );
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
			// Core's own cache entries, dropped without the hooks clean_post_cache() would fire, so the memory stays bounded.
			wp_cache_delete_multiple( $chunk, 'posts' );
			if ( count( $hidden ) > self::HIDDEN ) {
				throw $this->too_many();
			}
		}

		return $hidden;
	}

	/**
	 * Whether the user can read every candidate without asking: nothing to check, or an editor-level user and only post
	 * types on plain rules whose own edit-others and read-private capabilities they hold.
	 *
	 * @param array<string, bool> $types The candidates' post types, each with whether it is on plain rules.
	 */
	private function reads_all( array $types ): bool {
		if ( array() === $types ) {
			return true;
		}
		if ( ! current_user_can( 'edit_others_posts' ) || ! current_user_can( 'read_private_posts' ) ) {
			return false;
		}
		foreach ( $types as $type => $plain ) {
			$object = $plain ? get_post_type_object( (string) $type ) : null;
			if ( ! is_object( $object ) || ! current_user_can( (string) $object->cap->edit_others_posts ) || ! current_user_can( (string) $object->cap->read_private_posts ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The refusal for a set too large to filter.
	 */
	private function too_many(): AbilityFailure {
		return Errors::forbidden( __( 'This site has too many posts you cannot read to list around them. Ask someone who can read every post.', 'affibloom' ) );
	}
}
