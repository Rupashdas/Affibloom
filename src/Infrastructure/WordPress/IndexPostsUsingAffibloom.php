<?php
/**
 * The posts that still use Affibloom, read from the link index (Task 38).
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

use Affibloom\Application\Uninstall\PostsUsingAffibloom;

/**
 * The posts that still use Affibloom, read from the link index (F21; Task 38): a post with a row tied or assigned to a
 * product, or a group or table display ("group:<id>", "table:<id>"). Lasso's own boxes are indexed too but tie to no
 * Affibloom product, so they do not count. Trashed posts have no rows (F21 D6).
 */
final class IndexPostsUsingAffibloom implements PostsUsingAffibloom {

	/**
	 * The newest posts, and how many there are in all.
	 *
	 * @param int $limit How many IDs to give.
	 * @return array{ids: list<int>, total: int}
	 */
	public function first( int $limit ): array {
		return $this->page( 0, $limit );
	}

	/**
	 * One page of the posts, newest first, and how many there are in all.
	 *
	 * @param int $offset How many posts to skip.
	 * @param int $limit  How many IDs to give.
	 * @return array{ids: list<int>, total: int}
	 */
	public function page( int $offset, int $limit ): array {
		global $wpdb;

		$table = $wpdb->prefix . TableLinkLocationRepository::TABLE;
		$group = $wpdb->esc_like( 'group:' ) . '%';
		$used  = $wpdb->esc_like( 'table:' ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Affibloom's own table, the Settings page only.
		$ids   = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT host_id FROM %i WHERE product_id > 0 OR assigned_product_id > 0 OR display_ref LIKE %s OR display_ref LIKE %s ORDER BY host_id DESC LIMIT %d OFFSET %d',
				$table,
				$group,
				$used,
				max( 1, $limit ),
				max( 0, $offset )
			)
		);
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT host_id) FROM %i WHERE product_id > 0 OR assigned_product_id > 0 OR display_ref LIKE %s OR display_ref LIKE %s',
				$table,
				$group,
				$used
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array(
			'ids'   => array_map( 'intval', $ids ),
			'total' => $total,
		);
	}
}
