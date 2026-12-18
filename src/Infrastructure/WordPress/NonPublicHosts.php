<?php
/**
 * The posts in the link index that are not public.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

/**
 * The host posts of the link index whose status is not a public one (drafts, pending, private, scheduled, and any custom
 * status): the only posts a user below Editor may be unable to read, so the only ones worth asking `read_post` about.
 */
final class NonPublicHosts {

	/**
	 * The hosts, newest first.
	 *
	 * @param int $limit The most IDs to give.
	 * @return list<int>
	 */
	public function ids( int $limit ): array {
		global $wpdb;

		$public = array_map( 'strval', array_keys( (array) get_post_stati( array( 'public' => true ) ) ) );
		$public = array() === $public ? array( 'publish' ) : $public;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Affibloom's own table, read once per agent request.
		$found = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT l.host_id FROM %i AS l JOIN %i AS h ON h.ID = l.host_id WHERE h.post_status NOT IN (' . implode( ',', array_fill( 0, count( $public ), '%s' ) ) . ') ORDER BY l.host_id DESC LIMIT %d',
				...array_merge( array( $wpdb->prefix . TableLinkLocationRepository::TABLE, $wpdb->posts ), $public, array( max( 1, $limit ) ) )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_values( array_map( 'intval', $found ) );
	}
}
