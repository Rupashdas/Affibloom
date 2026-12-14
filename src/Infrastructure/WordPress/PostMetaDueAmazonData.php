<?php
/**
 * The ASINs and stores whose stored Amazon data is due, from the products' meta and the Amazon products table.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

use Affibloom\Domain\Amazon\DueAmazonData;
use Affibloom\Domain\Amazon\Marketplace;

/**
 * The due ASIN and store pairs (C1 R38; C1Q4b): published Amazon products with an ASIN (as the bulk sync's pending
 * query reads them) whose row in `{prefix}affibloom_amazon_products` is missing or older than the cutoff, oldest first,
 * missing first. A pair shared by several products is one item, with one of their links. With "Only update products with
 * Locations" (Task C1E), only products the link index finds in use, by the Locations count's rule.
 */
final class PostMetaDueAmazonData implements DueAmazonData {

	/**
	 * How many pairs are due.
	 *
	 * @param string $before    The cutoff, "Y-m-d H:i:s" in UTC.
	 * @param bool   $used_only Only products used in content.
	 */
	public function count( string $before, bool $used_only = false ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read once an hour.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (
					SELECT UPPER( a.meta_value ) AS asin, COALESCE( NULLIF( c.meta_value, '' ), %s ) AS country
					FROM %i p
					INNER JOIN %i t ON t.post_id = p.ID AND t.meta_key = '_affibloom_type' AND t.meta_value = 'amazon'
					INNER JOIN %i a ON a.post_id = p.ID AND a.meta_key = '_affibloom_asin' AND a.meta_value <> ''
					LEFT JOIN %i c ON c.post_id = p.ID AND c.meta_key = '_affibloom_amazon_country'
					LEFT JOIN %i ap ON ap.asin = a.meta_value AND ap.country = COALESCE( NULLIF( c.meta_value, '' ), %s )
					WHERE p.post_type = %s AND p.post_status = 'publish' AND ( ap.asin IS NULL OR ap.last_updated < %s )
						AND ( %d = 0
							OR EXISTS ( SELECT 1 FROM %i AS afl_t WHERE afl_t.assigned_product_id = p.ID )
							OR EXISTS ( SELECT 1 FROM %i AS afl_u WHERE afl_u.product_id = p.ID AND afl_u.assigned_product_id = 0 )
							OR EXISTS ( SELECT 1 FROM %i AS afl_g JOIN %i AS afl_tt ON afl_tt.taxonomy = %s AND afl_g.display_ref = CONCAT('group:', afl_tt.term_id)
								JOIN %i AS afl_tr ON afl_tr.term_taxonomy_id = afl_tt.term_taxonomy_id WHERE afl_tr.object_id = p.ID ) )
					GROUP BY UPPER( a.meta_value ), COALESCE( NULLIF( c.meta_value, '' ), %s )
				) due",
				...$this->values( $before, $used_only )
			)
		);
	}

	/**
	 * The due pairs, oldest first.
	 *
	 * @param string $before    The cutoff, "Y-m-d H:i:s" in UTC.
	 * @param int    $limit     At most this many.
	 * @param bool   $used_only Only products used in content.
	 * @return list<array{asin: string, country: string, link: string}>
	 */
	public function due( string $before, int $limit, bool $used_only = false ): array {
		global $wpdb;

		if ( $limit < 1 ) {
			return array();
		}
		// The aggregate itself, not its alias: MariaDB (the live host's) refuses an alias of a group function inside an
		// expression ("Reference 'updated' not supported"), so due() came back empty there and the refresh never ran.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read once an hour.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT UPPER( a.meta_value ) AS asin, COALESCE( NULLIF( c.meta_value, '' ), %s ) AS country,
					MIN( u.meta_value ) AS link, MIN( ap.last_updated ) AS updated
				FROM %i p
				INNER JOIN %i t ON t.post_id = p.ID AND t.meta_key = '_affibloom_type' AND t.meta_value = 'amazon'
				INNER JOIN %i a ON a.post_id = p.ID AND a.meta_key = '_affibloom_asin' AND a.meta_value <> ''
				LEFT JOIN %i c ON c.post_id = p.ID AND c.meta_key = '_affibloom_amazon_country'
				LEFT JOIN %i u ON u.post_id = p.ID AND u.meta_key = '_affibloom_url'
				LEFT JOIN %i ap ON ap.asin = a.meta_value AND ap.country = COALESCE( NULLIF( c.meta_value, '' ), %s )
				WHERE p.post_type = %s AND p.post_status = 'publish' AND ( ap.asin IS NULL OR ap.last_updated < %s )
					AND ( %d = 0
						OR EXISTS ( SELECT 1 FROM %i AS afl_t WHERE afl_t.assigned_product_id = p.ID )
						OR EXISTS ( SELECT 1 FROM %i AS afl_u WHERE afl_u.product_id = p.ID AND afl_u.assigned_product_id = 0 )
						OR EXISTS ( SELECT 1 FROM %i AS afl_g JOIN %i AS afl_tt ON afl_tt.taxonomy = %s AND afl_g.display_ref = CONCAT('group:', afl_tt.term_id)
							JOIN %i AS afl_tr ON afl_tr.term_taxonomy_id = afl_tt.term_taxonomy_id WHERE afl_tr.object_id = p.ID ) )
				GROUP BY UPPER( a.meta_value ), COALESCE( NULLIF( c.meta_value, '' ), %s )
				ORDER BY MIN( ap.last_updated ) IS NOT NULL, MIN( ap.last_updated ) ASC
				LIMIT %d",
				...array_merge( $this->values( $before, $used_only, true ), array( $limit ) )
			),
			ARRAY_A
		);

		$due = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$due[] = array(
				'asin'    => (string) $row['asin'],
				'country' => (string) $row['country'],
				'link'    => (string) $row['link'],
			);
		}

		return $due;
	}

	/**
	 * The values for the due query's placeholders, in their order.
	 *
	 * @param string $before    The cutoff.
	 * @param bool   $used_only Only products used in content.
	 * @param bool   $with_link Whether the query joins the product's link (due() does, count() does not).
	 * @return list<string|int>
	 */
	private function values( string $before, bool $used_only, bool $with_link = false ): array {
		global $wpdb;

		$index = $wpdb->prefix . TableLinkLocationRepository::TABLE;
		$meta  = $with_link ? array( $wpdb->postmeta, $wpdb->postmeta, $wpdb->postmeta, $wpdb->postmeta ) : array( $wpdb->postmeta, $wpdb->postmeta, $wpdb->postmeta );

		return array_merge(
			array( Marketplace::DEFAULT_COUNTRY, $wpdb->posts ),
			$meta,
			array(
				$wpdb->prefix . TableAmazonProductRepository::TABLE,
				Marketplace::DEFAULT_COUNTRY,
				ProductPostType::NAME,
				$before,
				$used_only ? 1 : 0,
				$index,
				$index,
				$index,
				$wpdb->term_taxonomy,
				GroupTaxonomy::NAME,
				$wpdb->term_relationships,
				Marketplace::DEFAULT_COUNTRY,
			)
		);
	}
}
