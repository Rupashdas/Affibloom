<?php
/**
 * The posts in the link index that are not public.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

/**
 * The host posts of the link index a user may be unable to read, so the only ones worth asking `read_post` about: those whose
 * status is not a public one (drafts, pending, private, scheduled, any custom status), and those of a post type that is not
 * on plain rules (not registered any more, a read capability other than `read`, or no meta-capability mapping), because
 * core maps `read_post` for those to other capabilities even when the post is published. A plugin that filters
 * `map_meta_cap` for ordinary published posts is not seen here; the agent lists' per-row check covers those rows.
 */
final class NonPublicHosts {

	/** The most post types reported. */
	private const TYPES = 200;

	/**
	 * The hosts, newest first.
	 *
	 * @param int  $limit     The most IDs to give.
	 * @param bool $published Whether to give only the published hosts (those of a type not on plain rules).
	 * @return list<int>
	 */
	public function ids( int $limit, bool $published = false ): array {
		global $wpdb;

		[ $where, $args ] = $this->condition( $published );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Affibloom's own table, read once per agent request. The one dynamic piece is the condition: fixed text plus "%s" placeholders for the statuses and types, bound with them.
		$found = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT l.host_id FROM %i AS l JOIN %i AS h ON h.ID = l.host_id WHERE ' . $where . ' ORDER BY l.host_id DESC LIMIT %d',
				...array_merge( array( $wpdb->prefix . TableLinkLocationRepository::TABLE, $wpdb->posts ), $args, array( max( 1, $limit ) ) )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_values( array_map( 'intval', $found ) );
	}

	/**
	 * The post types of those hosts, each with whether it is on plain rules.
	 *
	 * @param bool $published Whether to look only at the published hosts.
	 * @return array<string, bool>
	 */
	public function types( bool $published = false ): array {
		global $wpdb;

		[ $where, $args ] = $this->condition( $published );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Affibloom's own table, read once per agent request. The one dynamic piece is the condition: fixed text plus "%s" placeholders for the statuses and types, bound with them.
		$found = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT h.post_type FROM %i AS l JOIN %i AS h ON h.ID = l.host_id WHERE ' . $where . ' LIMIT %d',
				...array_merge( array( $wpdb->prefix . TableLinkLocationRepository::TABLE, $wpdb->posts ), $args, array( self::TYPES ) )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$plain = $this->plain_types();
		$types = array();
		foreach ( $found as $type ) {
			$types[ (string) $type ] = in_array( (string) $type, $plain, true );
		}

		return $types;
	}

	/**
	 * The WHERE condition (on the index as l and the posts as h) and its values.
	 *
	 * @param bool $published Whether only published hosts count.
	 * @return array{string, list<string>}
	 */
	private function condition( bool $published ): array {
		$public = array_map( 'strval', array_keys( (array) get_post_stati( array( 'public' => true ) ) ) );
		$public = array() === $public ? array( 'publish' ) : $public;
		$plain  = $this->plain_types();
		$odd    = array() === $plain ? '1 = 1' : 'h.post_type NOT IN (' . implode( ',', array_fill( 0, count( $plain ), '%s' ) ) . ')';

		return array(
			'( h.post_status NOT IN (' . implode( ',', array_fill( 0, count( $public ), '%s' ) ) . ') OR ' . $odd . ' )' . ( $published ? " AND h.post_status = 'publish'" : '' ),
			array_merge( $public, $plain ),
		);
	}

	/**
	 * The registered post types whose `read_post` is the plain one: the `read` capability, mapped from the meta capability.
	 *
	 * @return list<string>
	 */
	private function plain_types(): array {
		$plain = array();
		foreach ( (array) get_post_types( array(), 'objects' ) as $name => $type ) {
			if ( 'read' === ( $type->cap->read ?? '' ) && ! empty( $type->map_meta_cap ) ) {
				$plain[] = (string) $name;
			}
		}

		return $plain;
	}
}
