<?php
/**
 * The opportunity queries over the link index.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

use Affibloom\Domain\LinkIndex\ProductLocation;
use Affibloom\Domain\Opportunity\AmazonDomains;
use Affibloom\Domain\Opportunity\BaseDomain;
use Affibloom\Domain\Opportunity\ContentFilter;
use Affibloom\Domain\Opportunity\ContentRow;
use Affibloom\Domain\Opportunity\DetectedLink;
use Affibloom\Domain\Opportunity\DomainCount;
use Affibloom\Domain\Opportunity\Opportunity;
use Affibloom\Domain\Opportunity\OpportunityPage;
use Affibloom\Domain\Opportunity\OpportunityQuery;
use Affibloom\Domain\Opportunity\OpportunityRepository;

/**
 * Lasso's opportunity queries (F22 R8, D4; `get_link_opportunities_query`) on `{prefix}affibloom_link_locations`: the
 * index row (l), its host post (h), the products whose `_affibloom_domain` is the row's domain (dm, p) and their Detect
 * Opportunities (`_affibloom_detect_opportunities`, absent = on; dop). Two queries a page: the total and the rows.
 */
final class TableOpportunityRepository implements OpportunityRepository {

	/**
	 * The products with an opportunity, read once in this request (product_ids()); null until read. Only the Dashboard
	 * list reads it, and nothing in that request writes the index (dismissing and assigning are requests of their own).
	 *
	 * @var list<int>|null
	 */
	private static ?array $with_opportunities = null;

	/**
	 * One page of Link Opportunities.
	 *
	 * @param OpportunityQuery $query The search, sort, page and product.
	 */
	public function links( OpportunityQuery $query ): OpportunityPage {
		global $wpdb;

		$left = self::hidden_ids( $query );
		// One entry when hosts are hidden, none when not: the NOT IN clause below is written once or not at all.
		$some   = array() === $left ? array() : array( 1 );
		$words  = $query->words();
		$like   = array() === $words ? '' : self::like( $words );
		$values = array_merge(
			array( $wpdb->prefix . TableLinkLocationRepository::TABLE, $wpdb->posts, $wpdb->postmeta, $wpdb->posts, ProductPostType::NAME, $wpdb->postmeta ),
			self::excluded(),
			$left,
			array( $like, $like, $like, $query->product, $query->product )
		);
		// The sort (R10): a column and its direction from OpportunityQuery's allow-list, '' for the index's order.
		$sort = '' === $query->orderby ? '' : $query->orderby . '_' . ( 'desc' === $query->order ? 'desc' : 'asc' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Affibloom's own table, read for one screen. One "%d" placeholder per hidden host, bound with them; none hidden, no clause.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i AS l
				JOIN %i AS h ON h.ID = l.host_id
				JOIN %i AS dm ON dm.meta_key = \'_affibloom_domain\' AND dm.meta_value = l.domain
				JOIN %i AS p ON p.ID = dm.post_id AND p.post_type = %s AND p.post_status = \'publish\'
				LEFT JOIN %i AS dop ON dop.post_id = p.ID AND dop.meta_key = \'_affibloom_detect_opportunities\'
				WHERE l.product_id = 0 AND l.assigned_product_id = 0 AND l.is_ignored = 0 AND l.domain IS NOT NULL AND l.domain <> \'\'
					AND l.domain NOT IN (' . implode( ',', array_fill( 0, count( self::excluded() ), '%s' ) ) . ') AND COALESCE(dop.meta_value, \'1\') <> \'0\'' . implode( '', array_fill( 0, count( $some ), ' AND l.host_id NOT IN (' . implode( ',', array_fill( 0, count( $left ), '%d' ) ) . ')' ) ) . '
					AND ( %s = \'\' OR l.url LIKE %s OR l.domain LIKE %s )
					AND ( %d = 0 OR p.ID = %d )',
				...$values
			)
		);
		$shell = new OpportunityPage( array(), $total, $query->page );
		$rows  = 0 === $total ? array() : $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.id, IF( l.use_original = 1, l.original_url, l.url ) AS url, l.domain, l.display_type, l.anchor_text, l.display_ref, l.host_id, l.host_url, h.post_title AS host_title, p.ID AS product_id, p.post_title AS product_name
				FROM %i AS l
				JOIN %i AS h ON h.ID = l.host_id
				JOIN %i AS dm ON dm.meta_key = \'_affibloom_domain\' AND dm.meta_value = l.domain
				JOIN %i AS p ON p.ID = dm.post_id AND p.post_type = %s AND p.post_status = \'publish\'
				LEFT JOIN %i AS dop ON dop.post_id = p.ID AND dop.meta_key = \'_affibloom_detect_opportunities\'
				WHERE l.product_id = 0 AND l.assigned_product_id = 0 AND l.is_ignored = 0 AND l.domain IS NOT NULL AND l.domain <> \'\'
					AND l.domain NOT IN (' . implode( ',', array_fill( 0, count( self::excluded() ), '%s' ) ) . ') AND COALESCE(dop.meta_value, \'1\') <> \'0\'' . implode( '', array_fill( 0, count( $some ), ' AND l.host_id NOT IN (' . implode( ',', array_fill( 0, count( $left ), '%d' ) ) . ')' ) ) . '
					AND ( %s = \'\' OR l.url LIKE %s OR l.domain LIKE %s )
					AND ( %d = 0 OR p.ID = %d )
				ORDER BY CASE WHEN %s = \'url_asc\' THEN l.url END ASC, CASE WHEN %s = \'url_desc\' THEN l.url END DESC,
					CASE WHEN %s = \'post_title_asc\' THEN h.post_title END ASC, CASE WHEN %s = \'post_title_desc\' THEN h.post_title END DESC,
					CASE WHEN %s = \'suggestion_asc\' THEN p.post_title END ASC, CASE WHEN %s = \'suggestion_desc\' THEN p.post_title END DESC,
					l.id ASC, p.ID ASC
				LIMIT %d OFFSET %d',
				...array_merge( $values, array_fill( 0, 6, $sort ), array( OpportunityPage::PER_PAGE, $shell->offset() ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$items[] = new Opportunity(
				self::place( $row ),
				(string) $row['domain'],
				(int) $row['host_id'],
				(string) $row['host_title'],
				(string) $row['host_url'],
				(int) $row['product_id'],
				(string) $row['product_name']
			);
		}

		return new OpportunityPage( $items, $total, $shell->current() );
	}

	/**
	 * How many Link Opportunities each product has (F22 R52, R53, D13; Task O8): D4's rows, or the distinct posts they
	 * are in (the Dashboard's Opportunities tab counts posts, its other tabs rows, as Lasso).
	 *
	 * @param list<int> $product_ids The products.
	 * @param bool      $hosts       Count distinct posts instead of rows.
	 * @return array<int, int> By product ID; a product without any is left out.
	 */
	public function counts_for( array $product_ids, bool $hosts ): array {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $product_ids ) ) );
		if ( array() === $ids ) {
			return array();
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Affibloom's own table, one page of products; one placeholder per product and excluded domain.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT dm.post_id AS product, COUNT(*) AS found_rows, COUNT(DISTINCT l.host_id) AS found_hosts FROM %i AS l
				JOIN %i AS h ON h.ID = l.host_id
				JOIN %i AS dm ON dm.meta_key = \'_affibloom_domain\' AND dm.meta_value = l.domain
					AND dm.post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')
				LEFT JOIN %i AS dop ON dop.post_id = dm.post_id AND dop.meta_key = \'_affibloom_detect_opportunities\'
				WHERE l.product_id = 0 AND l.assigned_product_id = 0 AND l.is_ignored = 0 AND l.domain IS NOT NULL AND l.domain <> \'\'
					AND l.domain NOT IN (' . implode( ',', array_fill( 0, count( self::excluded() ), '%s' ) ) . ') AND COALESCE(dop.meta_value, \'1\') <> \'0\'
				GROUP BY dm.post_id',
				$wpdb->prefix . TableLinkLocationRepository::TABLE,
				$wpdb->posts,
				$wpdb->postmeta,
				...array_merge( $ids, array( $wpdb->postmeta ), self::excluded() )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (int) $row['product'] ] = (int) ( $hosts ? $row['found_hosts'] : $row['found_rows'] );
		}

		return $counts;
	}

	/**
	 * A product's Link Opportunities as an SQL value, for the Dashboard's Opportunities sort (F22 R50-R52, D13; Task
	 * O8): the posts with an opportunity for the product in the column given, 0 for none. The product's own status is
	 * the outer query's (the Dashboard lists published products). The counts are made once for every product (D4's
	 * rule grouped by product, as a derived table) and looked up per row: a count made per row scanned the index's
	 * untied links once per product, ~0.9 s for 740 products against ~0.3 s (Task 37B, finding P3).
	 *
	 * @param string $alias  The outer query's table (or its alias) that holds the product's ID.
	 * @param string $column That table's ID column.
	 */
	public static function count_sql( string $alias, string $column ): string {
		global $wpdb;

		return (string) $wpdb->prepare(
			'COALESCE( ( SELECT afo.posts FROM ( SELECT dm.post_id AS product, COUNT(DISTINCT l.host_id) AS posts FROM %i AS l
					JOIN %i AS h ON h.ID = l.host_id
					JOIN %i AS dm ON dm.meta_key = \'_affibloom_domain\' AND dm.meta_value = l.domain
					LEFT JOIN %i AS dop ON dop.post_id = dm.post_id AND dop.meta_key = \'_affibloom_detect_opportunities\'
					WHERE l.product_id = 0 AND l.assigned_product_id = 0 AND l.is_ignored = 0 AND l.domain IS NOT NULL AND l.domain <> \'\'
					AND l.domain NOT IN (' . implode( ',', array_fill( 0, count( self::excluded() ), '%s' ) ) . ') AND COALESCE(dop.meta_value, \'1\') <> \'0\'
					GROUP BY dm.post_id ) AS afo WHERE afo.product = %i.%i ), 0 )',
			...array_merge( self::per_product_values(), array( $alias, $column ) )
		);
	}

	/**
	 * The products with at least one Link Opportunity: the Opportunities tab and its count on every Dashboard list
	 * (F22 R50, D13; Task O8). Read once per request and kept, as one list request asks for it up to three times (the
	 * tab's count, the tab's page and its total); one set, not a test per product (Task 37B, finding P3: ~1 s per use
	 * became ~0.2 s once).
	 *
	 * @return list<int>
	 */
	public static function product_ids(): array {
		if ( null === self::$with_opportunities ) {
			global $wpdb;

			self::$with_opportunities = array_map(
				'intval',
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Affibloom's own table; kept for the request.
				$wpdb->get_col(
					$wpdb->prepare(
						'SELECT afo.product FROM ( SELECT dm.post_id AS product, COUNT(DISTINCT l.host_id) AS posts FROM %i AS l
					JOIN %i AS h ON h.ID = l.host_id
					JOIN %i AS dm ON dm.meta_key = \'_affibloom_domain\' AND dm.meta_value = l.domain
					LEFT JOIN %i AS dop ON dop.post_id = dm.post_id AND dop.meta_key = \'_affibloom_detect_opportunities\'
					WHERE l.product_id = 0 AND l.assigned_product_id = 0 AND l.is_ignored = 0 AND l.domain IS NOT NULL AND l.domain <> \'\'
					AND l.domain NOT IN (' . implode( ',', array_fill( 0, count( self::excluded() ), '%s' ) ) . ') AND COALESCE(dop.meta_value, \'1\') <> \'0\'
					GROUP BY dm.post_id ) AS afo',
						...self::per_product_values()
					)
				)
			);
		}

		return self::$with_opportunities;
	}

	/**
	 * The values of D4's rule grouped by product (the derived table `product`, `posts` written out above), in order.
	 *
	 * @return list<string>
	 */
	private static function per_product_values(): array {
		global $wpdb;

		return array_merge(
			array( $wpdb->prefix . TableLinkLocationRepository::TABLE, $wpdb->posts, $wpdb->postmeta, $wpdb->postmeta ),
			self::excluded()
		);
	}

	/**
	 * The host IDs the list leaves out, one "%d" placeholder each in the queries where `$left` is used; none when none are
	 * hidden, and then the queries have no such clause, so they stay as they were. The IDs are whole numbers.
	 *
	 * @param OpportunityQuery $query The list.
	 * @return list<int>
	 */
	private static function hidden_ids( OpportunityQuery $query ): array {
		return array_values( array_map( 'intval', $query->hidden ) );
	}

	/**
	 * The domains that are never an opportunity (D4): this site's own, and Amazon's.
	 *
	 * @return list<string>
	 */
	private static function excluded(): array {
		return array_merge( array( BaseDomain::of( home_url() ) ), AmazonDomains::EXCLUDED );
	}

	/**
	 * One page of Domain Opportunities (R17-R19): untied `Text` rows by domain, not this site's, with their count; no
	 * dismissal or host filter, as Lasso. A search holding "Opportunities" lists External Text and Image-only rows per
	 * domain, tied or not (R18, kept by D16). Default order: the biggest count first.
	 *
	 * @param OpportunityQuery $query The search, sort and page.
	 */
	public function domains( OpportunityQuery $query ): OpportunityPage {
		global $wpdb;

		$left = self::hidden_ids( $query );
		// One entry when hosts are hidden, none when not: the NOT IN clause below is written once or not at all.
		$some = array() === $left ? array() : array( 1 );
		// A search holding "Opportunities" lists External Text and Image-only rows per domain, tied or not (R18, D16).
		$quirk = str_contains( $query->search, 'Opportunities' );
		$words = $quirk ? array() : $query->words();
		$like  = array() === $words ? '' : self::like( $words );
		$table = $wpdb->prefix . TableLinkLocationRepository::TABLE;
		$text  = $quirk ? 1 : 0;
		$home  = BaseDomain::of( home_url() );
		$sort  = match ( $query->orderby ) {
			'domain', 'count' => $query->orderby . '_' . ( 'desc' === $query->order ? 'desc' : 'asc' ),
			default           => '',
		};

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Affibloom's own table, read for one screen. One "%d" placeholder per hidden host, bound with them; none hidden, no clause.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT l.domain) FROM %i AS l
				WHERE ( ( %d = 1 AND l.link_type = 'external' AND l.display_type IN ('Text', 'Image-only anchor text') )
						OR ( %d = 0 AND l.product_id = 0 AND l.assigned_product_id = 0 AND l.display_type = 'Text' ) )
					AND l.domain IS NOT NULL AND l.domain <> '' AND l.domain <> %s" . implode( '', array_fill( 0, count( $some ), ' AND l.host_id NOT IN (' . implode( ',', array_fill( 0, count( $left ), '%d' ) ) . ')' ) ) . "
					AND ( %s = '' OR l.domain LIKE %s )",
				array_merge( array( $table, $text, $text, $home ), $left, array( $like, $like ) )
			)
		);
		$shell = new OpportunityPage( array(), $total, $query->page );
		$rows  = 0 === $total ? array() : $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.domain, COUNT(*) AS links FROM %i AS l
				WHERE ( ( %d = 1 AND l.link_type = 'external' AND l.display_type IN ('Text', 'Image-only anchor text') )
						OR ( %d = 0 AND l.product_id = 0 AND l.assigned_product_id = 0 AND l.display_type = 'Text' ) )
					AND l.domain IS NOT NULL AND l.domain <> '' AND l.domain <> %s" . implode( '', array_fill( 0, count( $some ), ' AND l.host_id NOT IN (' . implode( ',', array_fill( 0, count( $left ), '%d' ) ) . ')' ) ) . "
					AND ( %s = '' OR l.domain LIKE %s )
				GROUP BY l.domain
				ORDER BY CASE WHEN %s = 'domain_asc' THEN l.domain END ASC, CASE WHEN %s = 'domain_desc' THEN l.domain END DESC,
					CASE WHEN %s = 'count_asc' THEN COUNT(*) END ASC, CASE WHEN %s = 'count_desc' THEN COUNT(*) END DESC,
					CASE WHEN %s = '' THEN COUNT(*) END DESC,
					l.domain ASC
				LIMIT %d OFFSET %d",
				array_merge(
					array( $table, $text, $text, $home ),
					$left,
					array( $like, $like, $sort, $sort, $sort, $sort, $sort, OpportunityPage::PER_PAGE, $shell->offset() )
				)
			),
			ARRAY_A
		);
		$rows  = is_array( $rows ) ? $rows : array();
		// What could monetize each domain (R19): "Amazon Associates" for any of Lasso's 23 Amazon domains, short links
		// included, ahead of a product's name (pages/class-ajax.php 732-737); else the name of a product of that
		// domain, any status.
		$names = array();
		if ( array() !== $rows ) {
			$domains = array_map( static fn( array $row ): string => (string) $row['domain'], $rows );
			$found   = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT m.meta_value AS domain, MIN(p.post_title) AS name FROM %i AS m JOIN %i AS p ON p.ID = m.post_id AND p.post_type = %s WHERE m.meta_key = %s AND m.meta_value IN (' . implode( ',', array_fill( 0, count( $domains ), '%s' ) ) . ') GROUP BY m.meta_value',
					array_merge( array( $wpdb->postmeta, $wpdb->posts, ProductPostType::NAME, '_affibloom_domain' ), $domains )
				),
				ARRAY_A
			);
			foreach ( is_array( $found ) ? $found : array() as $named ) {
				$names[ (string) $named['domain'] ] = (string) $named['name'];
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$items = array();
		foreach ( $rows as $row ) {
			$domain  = (string) $row['domain'];
			$items[] = new DomainCount( $domain, (int) $row['links'], in_array( $domain, AmazonDomains::ALL, true ) ? 'Amazon Associates' : ( $names[ $domain ] ?? '' ) );
		}

		return new OpportunityPage( $items, $total, $shell->current() );
	}

	/**
	 * One page of Detected Links (R20): a domain's untied rows, any link or display type, no dismissal or host filter;
	 * a search matches the post's title or the link's text; default order: the index's.
	 *
	 * @param string           $domain The base domain.
	 * @param OpportunityQuery $query  The search, sort and page.
	 */
	public function domain_links( string $domain, OpportunityQuery $query ): OpportunityPage {
		global $wpdb;

		$left = self::hidden_ids( $query );
		// One entry when hosts are hidden, none when not: the NOT IN clause below is written once or not at all.
		$some  = array() === $left ? array() : array( 1 );
		$words = $query->words();
		$like  = array() === $words ? '' : self::like( $words );
		$table = $wpdb->prefix . TableLinkLocationRepository::TABLE;
		$sort  = '' === $query->orderby ? '' : $query->orderby . '_' . ( 'desc' === $query->order ? 'desc' : 'asc' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Affibloom's own table, one screen. One "%d" placeholder per hidden host, bound with them; none hidden, no clause.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i AS l JOIN %i AS h ON h.ID = l.host_id LEFT JOIN %i AS ap ON ap.ID = l.assigned_product_id
				WHERE l.product_id = 0 AND l.assigned_product_id = 0 AND l.domain = %s' . implode( '', array_fill( 0, count( $some ), ' AND l.host_id NOT IN (' . implode( ',', array_fill( 0, count( $left ), '%d' ) ) . ')' ) ) . "
					AND ( %s = '' OR h.post_title LIKE %s OR l.anchor_text LIKE %s )",
				array_merge( array( $table, $wpdb->posts, $wpdb->posts, $domain ), $left, array( $like, $like, $like ) )
			)
		);
		$shell = new OpportunityPage( array(), $total, $query->page );
		$rows  = 0 === $total ? array() : $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.id, IF( l.use_original = 1, l.original_url, l.url ) AS url, l.domain, l.display_type, l.anchor_text, l.display_ref, l.host_id, l.host_url, h.post_title AS host_title, ( l.product_id > 0 OR l.assigned_product_id > 0 ) AS tied, ( l.product_id > 0 AND l.assigned_product_id = 0 AND l.original_url <> l.url ) AS restorable, l.assigned_product_id AS assigned, ap.post_title AS assigned_name
				FROM %i AS l JOIN %i AS h ON h.ID = l.host_id LEFT JOIN %i AS ap ON ap.ID = l.assigned_product_id
				WHERE l.product_id = 0 AND l.assigned_product_id = 0 AND l.domain = %s' . implode( '', array_fill( 0, count( $some ), ' AND l.host_id NOT IN (' . implode( ',', array_fill( 0, count( $left ), '%d' ) ) . ')' ) ) . "
					AND ( %s = '' OR h.post_title LIKE %s OR l.anchor_text LIKE %s )
				ORDER BY CASE WHEN %s = 'url_asc' THEN l.url END ASC, CASE WHEN %s = 'url_desc' THEN l.url END DESC,
					CASE WHEN %s = 'post_title_asc' THEN h.post_title END ASC, CASE WHEN %s = 'post_title_desc' THEN h.post_title END DESC,
					l.id ASC
				LIMIT %d OFFSET %d",
				array_merge(
					array( $table, $wpdb->posts, $wpdb->posts, $domain ),
					$left,
					array( $like, $like, $like, $sort, $sort, $sort, $sort, OpportunityPage::PER_PAGE, $shell->offset() )
				)
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return self::detected( $rows, $total, $shell );
	}

	/**
	 * One page of a post's links (R29, R31): its Text and Image-only rows, tied or not, in a published post; a search
	 * matches the URL or the text; product links first, then internal, then external (Lasso's link type descending),
	 * then the index's order.
	 *
	 * @param int              $post  The post, 0 for every published post.
	 * @param OpportunityQuery $query The search and page.
	 */
	public function post_links( int $post, OpportunityQuery $query ): OpportunityPage {
		global $wpdb;

		$left = self::hidden_ids( $query );
		// One entry when hosts are hidden, none when not: the NOT IN clause below is written once or not at all.
		$some  = array() === $left ? array() : array( 1 );
		$words = $query->words();
		$like  = array() === $words ? '' : self::like( $words );
		$table = $wpdb->prefix . TableLinkLocationRepository::TABLE;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Affibloom's own table, one screen. One "%d" placeholder per hidden host, bound with them; none hidden, no clause.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i AS l JOIN %i AS h ON h.ID = l.host_id LEFT JOIN %i AS ap ON ap.ID = l.assigned_product_id
				WHERE h.post_status = 'publish' AND l.display_type IN ('Text', 'Image-only anchor text')
					AND ( %d = 0 OR l.host_id = %d )" . implode( '', array_fill( 0, count( $some ), ' AND l.host_id NOT IN (' . implode( ',', array_fill( 0, count( $left ), '%d' ) ) . ')' ) ) . "
					AND ( %s = '' OR l.url LIKE %s OR l.anchor_text LIKE %s )",
				array_merge( array( $table, $wpdb->posts, $wpdb->posts, $post, $post ), $left, array( $like, $like, $like ) )
			)
		);
		$shell = new OpportunityPage( array(), $total, $query->page );
		$rows  = 0 === $total ? array() : $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.id, IF( l.use_original = 1, l.original_url, l.url ) AS url, l.domain, l.display_type, l.anchor_text, l.display_ref, l.host_id, l.host_url, h.post_title AS host_title, ( l.product_id > 0 OR l.assigned_product_id > 0 ) AS tied, ( l.product_id > 0 AND l.assigned_product_id = 0 AND l.original_url <> l.url ) AS restorable, l.assigned_product_id AS assigned, ap.post_title AS assigned_name
				FROM %i AS l JOIN %i AS h ON h.ID = l.host_id LEFT JOIN %i AS ap ON ap.ID = l.assigned_product_id
				WHERE h.post_status = 'publish' AND l.display_type IN ('Text', 'Image-only anchor text')
					AND ( %d = 0 OR l.host_id = %d )" . implode( '', array_fill( 0, count( $some ), ' AND l.host_id NOT IN (' . implode( ',', array_fill( 0, count( $left ), '%d' ) ) . ')' ) ) . "
					AND ( %s = '' OR l.url LIKE %s OR l.anchor_text LIKE %s )
				ORDER BY l.link_type DESC, l.id ASC
				LIMIT %d OFFSET %d",
				array_merge( array( $table, $wpdb->posts, $wpdb->posts, $post, $post ), $left, array( $like, $like, $like, OpportunityPage::PER_PAGE, $shell->offset() ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return self::detected( $rows, $total, $shell );
	}

	/**
	 * One page of Content Opportunities (R24-R26, D17, D18): each published post with index rows, its link count and
	 * how many are tied; a search matches the title; the filter narrows by unmonetized links, type (posts, pages; all
	 * types includes reusable blocks), category and the 30-day clicks of the products tied in it. Default order: the
	 * most recently changed first.
	 *
	 * @param OpportunityQuery $query  The search, sort and page.
	 * @param ContentFilter    $filter The filter bar.
	 * @param string           $since  The first UTC day of the clicks counted, "Y-m-d".
	 */
	public function content( OpportunityQuery $query, ContentFilter $filter, string $since ): OpportunityPage {
		global $wpdb;

		$left = self::hidden_ids( $query );
		// One entry when hosts are hidden, none when not: the NOT IN clause below is written once or not at all.
		$some        = array() === $left ? array() : array( 1 );
		$words       = $query->words();
		$like        = array() === $words ? '' : self::like( $words );
		$clicks      = $wpdb->prefix . TableClickStore::TABLE;
		$table       = $wpdb->prefix . TableLinkLocationRepository::TABLE;
		$unmonetized = ContentFilter::UNMONETIZED === $filter->show ? 1 : 0;
		$counted     = $filter->min_clicks > 0 ? 1 : 0;
		$sort        = self::content_sort( $query );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Affibloom's own table, read for one screen. One "%d" placeholder per hidden host, bound with them; none hidden, no clause.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (
					SELECT l.host_id, h.post_title, h.post_modified, MAX(l.host_url) AS host_url, COUNT(*) AS links,
						SUM(l.product_id > 0 OR l.assigned_product_id > 0) AS monetized,
						( SELECT COALESCE(SUM(c.clicks), 0) FROM %i AS c
							WHERE %d = 1 AND c.day >= %s AND c.product_id IN (
								SELECT IF(t.assigned_product_id > 0, t.assigned_product_id, t.product_id) FROM %i AS t
								WHERE t.host_id = l.host_id AND ( t.product_id > 0 OR t.assigned_product_id > 0 ) ) ) AS clicks
					FROM %i AS l
					JOIN %i AS h ON h.ID = l.host_id
					WHERE h.post_status = 'publish'" . implode( '', array_fill( 0, count( $some ), ' AND l.host_id NOT IN (' . implode( ',', array_fill( 0, count( $left ), '%d' ) ) . ')' ) ) . "
						AND ( %s = '' OR h.post_type = %s )
						AND ( %s = '' OR h.post_title LIKE %s )
						AND ( %d = 0 OR EXISTS ( SELECT 1 FROM %i AS ctr
							JOIN %i AS ctt ON ctt.term_taxonomy_id = ctr.term_taxonomy_id AND ctt.taxonomy = 'category' AND ctt.term_id = %d
							WHERE ctr.object_id = h.ID ) )
					GROUP BY l.host_id, h.post_title, h.post_modified
					HAVING ( %d = 0 OR links > monetized ) AND ( %d = 0 OR clicks >= %d )
				) AS hosts",
				array(
					$clicks,
					$counted,
					$since,
					$table,
					$table,
					$wpdb->posts,
					...$left,
					$filter->post_type,
					$filter->post_type,
					$like,
					$like,
					$filter->category,
					$wpdb->term_relationships,
					$wpdb->term_taxonomy,
					$filter->category,
					$unmonetized,
					$filter->min_clicks,
					$filter->min_clicks,
				)
			)
		);
		$shell = new OpportunityPage( array(), $total, $query->page );
		$rows  = 0 === $total ? array() : $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.host_id, h.post_title, h.post_modified, MAX(l.host_url) AS host_url, COUNT(*) AS links,
					SUM(l.product_id > 0 OR l.assigned_product_id > 0) AS monetized,
					( SELECT COALESCE(SUM(c.clicks), 0) FROM %i AS c
						WHERE %d = 1 AND c.day >= %s AND c.product_id IN (
							SELECT IF(t.assigned_product_id > 0, t.assigned_product_id, t.product_id) FROM %i AS t
							WHERE t.host_id = l.host_id AND ( t.product_id > 0 OR t.assigned_product_id > 0 ) ) ) AS clicks
				FROM %i AS l
				JOIN %i AS h ON h.ID = l.host_id
				WHERE h.post_status = 'publish'" . implode( '', array_fill( 0, count( $some ), ' AND l.host_id NOT IN (' . implode( ',', array_fill( 0, count( $left ), '%d' ) ) . ')' ) ) . "
					AND ( %s = '' OR h.post_type = %s )
					AND ( %s = '' OR h.post_title LIKE %s )
					AND ( %d = 0 OR EXISTS ( SELECT 1 FROM %i AS ctr
						JOIN %i AS ctt ON ctt.term_taxonomy_id = ctr.term_taxonomy_id AND ctt.taxonomy = 'category' AND ctt.term_id = %d
						WHERE ctr.object_id = h.ID ) )
				GROUP BY l.host_id, h.post_title, h.post_modified
				HAVING ( %d = 0 OR links > monetized ) AND ( %d = 0 OR clicks >= %d )
				ORDER BY CASE WHEN %s = 'post_modified_asc' THEN h.post_modified END ASC, CASE WHEN %s = 'post_modified_desc' THEN h.post_modified END DESC,
					CASE WHEN %s = 'detection_title_asc' THEN h.post_title END ASC, CASE WHEN %s = 'detection_title_desc' THEN h.post_title END DESC,
					CASE WHEN %s = 'detection_slug_asc' THEN MAX(l.host_url) END ASC, CASE WHEN %s = 'detection_slug_desc' THEN MAX(l.host_url) END DESC,
					CASE WHEN %s = 'count_asc' THEN COUNT(*) END ASC, CASE WHEN %s = 'count_desc' THEN COUNT(*) END DESC,
					CASE WHEN %s = '' THEN h.post_modified END DESC,
					l.host_id DESC
				LIMIT %d OFFSET %d",
				array(
					$clicks,
					$counted,
					$since,
					$table,
					$table,
					$wpdb->posts,
					...$left,
					$filter->post_type,
					$filter->post_type,
					$like,
					$like,
					$filter->category,
					$wpdb->term_relationships,
					$wpdb->term_taxonomy,
					$filter->category,
					$unmonetized,
					$filter->min_clicks,
					$filter->min_clicks,
					$sort,
					$sort,
					$sort,
					$sort,
					$sort,
					$sort,
					$sort,
					$sort,
					$sort,
					OpportunityPage::PER_PAGE,
					$shell->offset(),
				)
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$items[] = new ContentRow( (int) $row['host_id'], (string) $row['post_title'], (string) $row['host_url'], (string) $row['post_modified'], (int) $row['links'], (int) $row['monetized'] );
		}

		return new OpportunityPage( $items, $total, $shell->current() );
	}

	/**
	 * How many anchors the Content Opportunities CSV would write for the list as searched and filtered (R58; Task O9).
	 *
	 * @param OpportunityQuery $query  The search and sort.
	 * @param ContentFilter    $filter The filter bar.
	 * @param string           $since  The first day of the clicks counted, UTC "Y-m-d".
	 */
	public function export_count( OpportunityQuery $query, ContentFilter $filter, string $since ): int {
		global $wpdb;

		$left = self::hidden_ids( $query );
		// One entry when hosts are hidden, none when not: the NOT IN clause below is written once or not at all.
		$some        = array() === $left ? array() : array( 1 );
		$words       = $query->words();
		$like        = array() === $words ? '' : self::like( $words );
		$clicks      = $wpdb->prefix . TableClickStore::TABLE;
		$table       = $wpdb->prefix . TableLinkLocationRepository::TABLE;
		$unmonetized = ContentFilter::UNMONETIZED === $filter->show ? 1 : 0;
		$counted     = $filter->min_clicks > 0 ? 1 : 0;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Affibloom's own table, counted once per export. One "%d" placeholder per hidden host, bound with them; none hidden, no clause.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (
					SELECT l.host_id, h.post_title, h.post_modified, MAX(l.host_url) AS host_url, COUNT(*) AS links,
						SUM(l.product_id > 0 OR l.assigned_product_id > 0) AS monetized,
						( SELECT COALESCE(SUM(c.clicks), 0) FROM %i AS c
							WHERE %d = 1 AND c.day >= %s AND c.product_id IN (
								SELECT IF(t.assigned_product_id > 0, t.assigned_product_id, t.product_id) FROM %i AS t
								WHERE t.host_id = l.host_id AND ( t.product_id > 0 OR t.assigned_product_id > 0 ) ) ) AS clicks
					FROM %i AS l
					JOIN %i AS h ON h.ID = l.host_id
					WHERE h.post_status = 'publish'" . implode( '', array_fill( 0, count( $some ), ' AND l.host_id NOT IN (' . implode( ',', array_fill( 0, count( $left ), '%d' ) ) . ')' ) ) . "
						AND ( %s = '' OR h.post_type = %s )
						AND ( %s = '' OR h.post_title LIKE %s )
						AND ( %d = 0 OR EXISTS ( SELECT 1 FROM %i AS ctr
							JOIN %i AS ctt ON ctt.term_taxonomy_id = ctr.term_taxonomy_id AND ctt.taxonomy = 'category' AND ctt.term_id = %d
							WHERE ctr.object_id = h.ID ) )
					GROUP BY l.host_id, h.post_title, h.post_modified
					HAVING ( %d = 0 OR links > monetized ) AND ( %d = 0 OR clicks >= %d )
				) AS hosts
				JOIN %i AS l ON l.host_id = hosts.host_id
				WHERE l.product_id = 0 AND l.assigned_product_id = 0 AND l.display_type IN ('Text', 'Image-only anchor text')",
				array(
					$clicks,
					$counted,
					$since,
					$table,
					$table,
					$wpdb->posts,
					...$left,
					$filter->post_type,
					$filter->post_type,
					$like,
					$like,
					$filter->category,
					$wpdb->term_relationships,
					$wpdb->term_taxonomy,
					$filter->category,
					$unmonetized,
					$filter->min_clicks,
					$filter->min_clicks,
					$table,
				)
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return $count;
	}

	/**
	 * The Content Opportunities CSV's posts (R59, R60; Task O9): those Content lists as searched and filtered, in its
	 * order, each with its post type, clicks and unmonetized count; one query for the whole file.
	 *
	 * @param OpportunityQuery $query  The search and sort.
	 * @param ContentFilter    $filter The filter bar.
	 * @param string           $since  The first day of the clicks counted, UTC "Y-m-d".
	 * @return list<array<string, string>> Each: host_id, post_title, host_url, post_type, post_modified, clicks, unmonetized.
	 */
	public function export_posts( OpportunityQuery $query, ContentFilter $filter, string $since ): array {
		global $wpdb;

		$left = self::hidden_ids( $query );
		// One entry when hosts are hidden, none when not: the NOT IN clause below is written once or not at all.
		$some        = array() === $left ? array() : array( 1 );
		$words       = $query->words();
		$like        = array() === $words ? '' : self::like( $words );
		$clicks      = $wpdb->prefix . TableClickStore::TABLE;
		$table       = $wpdb->prefix . TableLinkLocationRepository::TABLE;
		$unmonetized = ContentFilter::UNMONETIZED === $filter->show ? 1 : 0;
		$sort        = self::content_sort( $query );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Affibloom's own table, read once per export. One "%d" placeholder per hidden host, bound with them; none hidden, no clause.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT hosts.host_id, hosts.post_title, hosts.host_url, h.post_type, hosts.post_modified, hosts.clicks, hosts.links - hosts.monetized AS unmonetized
				FROM (
					SELECT l.host_id, h.post_title, h.post_modified, MAX(l.host_url) AS host_url, COUNT(*) AS links,
						SUM(l.product_id > 0 OR l.assigned_product_id > 0) AS monetized,
						( SELECT COALESCE(SUM(c.clicks), 0) FROM %i AS c
							WHERE %d = 1 AND c.day >= %s AND c.product_id IN (
								SELECT IF(t.assigned_product_id > 0, t.assigned_product_id, t.product_id) FROM %i AS t
								WHERE t.host_id = l.host_id AND ( t.product_id > 0 OR t.assigned_product_id > 0 ) ) ) AS clicks
					FROM %i AS l
					JOIN %i AS h ON h.ID = l.host_id
					WHERE h.post_status = 'publish'" . implode( '', array_fill( 0, count( $some ), ' AND l.host_id NOT IN (' . implode( ',', array_fill( 0, count( $left ), '%d' ) ) . ')' ) ) . "
						AND ( %s = '' OR h.post_type = %s )
						AND ( %s = '' OR h.post_title LIKE %s )
						AND ( %d = 0 OR EXISTS ( SELECT 1 FROM %i AS ctr
							JOIN %i AS ctt ON ctt.term_taxonomy_id = ctr.term_taxonomy_id AND ctt.taxonomy = 'category' AND ctt.term_id = %d
							WHERE ctr.object_id = h.ID ) )
					GROUP BY l.host_id, h.post_title, h.post_modified
					HAVING ( %d = 0 OR links > monetized ) AND ( %d = 0 OR clicks >= %d )
				) AS hosts
				JOIN %i AS h ON h.ID = hosts.host_id
				ORDER BY CASE WHEN %s = 'post_modified_asc' THEN hosts.post_modified END ASC, CASE WHEN %s = 'post_modified_desc' THEN hosts.post_modified END DESC,
					CASE WHEN %s = 'detection_title_asc' THEN hosts.post_title END ASC, CASE WHEN %s = 'detection_title_desc' THEN hosts.post_title END DESC,
					CASE WHEN %s = 'detection_slug_asc' THEN hosts.host_url END ASC, CASE WHEN %s = 'detection_slug_desc' THEN hosts.host_url END DESC,
					CASE WHEN %s = 'count_asc' THEN hosts.links END ASC, CASE WHEN %s = 'count_desc' THEN hosts.links END DESC,
					CASE WHEN %s = '' THEN hosts.post_modified END DESC,
					hosts.host_id DESC",
				array(
					$clicks,
					1,
					$since,
					$table,
					$table,
					$wpdb->posts,
					...$left,
					$filter->post_type,
					$filter->post_type,
					$like,
					$like,
					$filter->category,
					$wpdb->term_relationships,
					$wpdb->term_taxonomy,
					$filter->category,
					$unmonetized,
					$filter->min_clicks,
					$filter->min_clicks,
					$wpdb->posts,
					$sort,
					$sort,
					$sort,
					$sort,
					$sort,
					$sort,
					$sort,
					$sort,
					$sort,
				)
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return self::strings( $rows );
	}

	/**
	 * Some posts' anchors for the CSV (R59): their untied Text and Image-only rows, dismissed ones too, by post then row.
	 *
	 * @param list<int> $host_ids The posts.
	 * @return list<array<string, string>> Each: id, host_id, anchor_text, url, domain, link_type, display_type, source, occurrence.
	 */
	public function export_links( array $host_ids ): array {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $host_ids ) ) );
		if ( array() === $ids ) {
			return array();
		}
		// One array, in the order the placeholders come: the table, then a %d per host ID.
		$args = array_merge( array( $wpdb->prefix . TableLinkLocationRepository::TABLE ), $ids );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Affibloom's own table; the ID list holds only placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.id, l.host_id, l.anchor_text, IF( l.use_original = 1, l.original_url, l.url ) AS url, l.domain, l.link_type, l.display_type, l.source, l.occurrence FROM %i AS l
				WHERE l.host_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ") AND l.product_id = 0 AND l.assigned_product_id = 0
					AND l.display_type IN ('Text', 'Image-only anchor text')
				ORDER BY l.host_id, l.id",
				$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		return self::strings( $rows );
	}

	/**
	 * Each domain's suggested product for the CSV (R60): the lowest-ID published product with that domain.
	 *
	 * @return array<string, array{id: int, title: string}> By domain.
	 */
	public function suggestions(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one read per export.
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT first.domain, p.ID, p.post_title FROM (
					SELECT dm.meta_value AS domain, MIN(dm.post_id) AS id FROM %i AS dm
					JOIN %i AS sp ON sp.ID = dm.post_id AND sp.post_type = %s AND sp.post_status = 'publish'
					WHERE dm.meta_key = '_affibloom_domain' AND dm.meta_value <> '' GROUP BY dm.meta_value
				) AS first JOIN %i AS p ON p.ID = first.id",
				$wpdb->postmeta,
				$wpdb->posts,
				ProductPostType::NAME,
				$wpdb->posts
			),
			ARRAY_A
		);
		$products = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$products[ (string) $row['domain'] ] = array(
				'id'    => (int) $row['ID'],
				'title' => (string) $row['post_title'],
			);
		}

		return $products;
	}

	/**
	 * Some posts' categories for the CSV (R60): their names, A to Z, joined with ", ".
	 *
	 * @param list<int> $host_ids The posts.
	 * @return array<int, string> By post; a post without categories is left out.
	 */
	public function categories( array $host_ids ): array {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $host_ids ) ) );
		if ( array() === $ids ) {
			return array();
		}
		// One array, in the order the placeholders come: the three term tables, then a %d per post ID.
		$args = array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms ), $ids );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- WordPress's term tables; the ID list holds only placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tr.object_id, GROUP_CONCAT(DISTINCT t.name ORDER BY t.name SEPARATOR ', ') AS names FROM %i AS tr
				JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'category'
				JOIN %i AS t ON t.term_id = tt.term_id
				WHERE tr.object_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY tr.object_id',
				$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$names = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$names[ (int) $row['object_id'] ] = (string) $row['names'];
		}

		return $names;
	}

	/**
	 * Database rows as text.
	 *
	 * @param mixed $rows What get_results() gave.
	 * @return list<array<string, string>>
	 */
	private static function strings( mixed $rows ): array {
		return array_values( array_map( static fn( array $row ): array => array_map( 'strval', $row ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * Content's sort as one token (R26): the column and its direction from OpportunityQuery's allow-list, '' for the
	 * default (newest first). The query's ORDER BY compares this token against each column's name, so no input reaches
	 * the SQL.
	 *
	 * @param OpportunityQuery $query The sort.
	 */
	private static function content_sort( OpportunityQuery $query ): string {
		return match ( $query->orderby ) {
			'post_modified', 'detection_title', 'detection_slug', 'count' => $query->orderby . '_' . ( 'asc' === $query->order ? 'asc' : 'desc' ),
			default => '',
		};
	}

	/**
	 * A page of links with their posts, for Detected Links and a post's links, from its rows.
	 *
	 * @param mixed           $rows  What get_results() gave.
	 * @param int             $total The number of links in every page.
	 * @param OpportunityPage $shell The page asked for, without its links.
	 */
	private static function detected( mixed $rows, int $total, OpportunityPage $shell ): OpportunityPage {
		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$items[] = new DetectedLink( self::place( $row ), (int) $row['host_id'], (string) $row['host_title'], (string) $row['host_url'], '1' === (string) $row['tied'], (string) $row['domain'], (int) $row['assigned'], (string) $row['assigned_name'], '1' === (string) $row['restorable'] );
		}

		return new OpportunityPage( $items, $total, $shell->current() );
	}

	/**
	 * A LIKE pattern from the search's words: escaped, in order, anything between them (R7).
	 *
	 * @param list<string> $words The words.
	 */
	private static function like( array $words ): string {
		global $wpdb;

		return '%' . implode( '%', array_map( static fn( string $word ): string => $wpdb->esc_like( $word ), $words ) ) . '%';
	}

	/**
	 * A row's link as a place.
	 *
	 * @param array<string, mixed> $row The row.
	 */
	private static function place( array $row ): ProductLocation {
		return new ProductLocation( (int) $row['id'], (string) $row['display_type'], (string) $row['url'], null === $row['anchor_text'] ? null : (string) $row['anchor_text'], null === $row['display_ref'] ? null : (string) $row['display_ref'] );
	}
}
