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

		$values = $this->values( $published );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Affibloom's own table, read once per agent request. One "%s" placeholder per status and type, bound with them; the statuses and types are the only values.
		$found = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT l.host_id FROM %i AS l JOIN %i AS h ON h.ID = l.host_id'
				. ' WHERE ( h.post_status NOT IN (' . implode( ',', array_fill( 0, count( $values['statuses'] ), '%s' ) ) . ') OR '
				. implode( '', array_fill( 0, count( $values['typed'] ), 'h.post_type NOT IN (' . implode( ',', array_fill( 0, count( $values['types'] ), '%s' ) ) . ')' ) )
				. implode( '', array_fill( 0, count( $values['untyped'] ), '1 = 1' ) )
				. ' )'
				. implode( '', array_fill( 0, count( $values['only'] ), ' AND h.post_status = \'publish\'' ) )
				. ' ORDER BY l.host_id DESC LIMIT %d',
				$wpdb->prefix . TableLinkLocationRepository::TABLE,
				$wpdb->posts,
				...$values['statuses'],
				...$values['types'],
				...array( max( 1, $limit ) )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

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

		$values = $this->values( $published );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Affibloom's own table, read once per agent request. One "%s" placeholder per status and type, bound with them; the statuses and types are the only values.
		$found = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT h.post_type FROM %i AS l JOIN %i AS h ON h.ID = l.host_id'
				. ' WHERE ( h.post_status NOT IN (' . implode( ',', array_fill( 0, count( $values['statuses'] ), '%s' ) ) . ') OR '
				. implode( '', array_fill( 0, count( $values['typed'] ), 'h.post_type NOT IN (' . implode( ',', array_fill( 0, count( $values['types'] ), '%s' ) ) . ')' ) )
				. implode( '', array_fill( 0, count( $values['untyped'] ), '1 = 1' ) )
				. ' )'
				. implode( '', array_fill( 0, count( $values['only'] ), ' AND h.post_status = \'publish\'' ) )
				. ' LIMIT %d',
				$wpdb->prefix . TableLinkLocationRepository::TABLE,
				$wpdb->posts,
				...$values['statuses'],
				...$values['types'],
				...array( self::TYPES )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$plain = $this->plain_types();
		$types = array();
		foreach ( $found as $type ) {
			$types[ (string) $type ] = in_array( (string) $type, $plain, true );
		}

		return $types;
	}

	/**
	 * The values of the WHERE condition (on the index as l and the posts as h): the public statuses, the plain types, and
	 * three lists that say which parts of the condition are written, each holding one entry or none: `typed` (some type is
	 * plain, so "post_type NOT IN" is written), `untyped` (none is, so "1 = 1" stands instead) and `only` (only published
	 * hosts count).
	 *
	 * @param bool $published Whether only published hosts count.
	 * @return array{statuses: list<string>, types: list<string>, typed: list<int>, untyped: list<int>, only: list<int>}
	 */
	private function values( bool $published ): array {
		$public = array_map( 'strval', array_keys( (array) get_post_stati( array( 'public' => true ) ) ) );
		$plain  = $this->plain_types();

		return array(
			'statuses' => array() === $public ? array( 'publish' ) : $public,
			'types'    => $plain,
			'typed'    => array() === $plain ? array() : array( 1 ),
			'untyped'  => array() === $plain ? array( 1 ) : array(),
			'only'     => $published ? array( 1 ) : array(),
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
