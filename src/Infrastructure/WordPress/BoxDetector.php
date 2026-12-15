<?php
/**
 * Whether the page being served shows a product box.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

use WP_Post;
use WP_Query;

/**
 * Smart CSS Loading's question (F5 R46, D12; Lasso's Helper::page_needs_lasso_frontend_css): a page needs the CSS when
 * something it is about to draw holds a box: Affibloom's block or shortcode (Lasso's own markers are not read: the
 * separate migrator converts them, deviation 146). A single post or page is judged by its own content and its Elementor
 * data; any other view -- an archive, a search, the blog home -- by the posts its query loaded. The usage index
 * (Tasks 35A-35C) adds the boxes found in link locations when it exists. Boxes outside the content (widgets, theme
 * templates) are caught by the late enqueue, which every drawn box calls, so a view this says no to still gets its
 * stylesheet, printed late in the footer.
 */
final class BoxDetector {

	/**
	 * Text that means a box: Affibloom's block and shortcode (R46).
	 *
	 * @var list<string>
	 */
	private const MARKERS = array(
		'wp:affibloom/',
		'[affibloom',
	);

	/**
	 * Whether the current request's page needs the box's CSS.
	 */
	public function page_needs_css(): bool {
		if ( ! is_singular() ) {
			return $this->loop_holds_box();
		}
		$id = get_queried_object_id();
		if ( $id <= 0 ) {
			return true;
		}

		return $this->post_holds_box( $id, (string) get_post_field( 'post_content', $id ) );
	}

	/**
	 * Whether any post the main query loaded holds a box. The posts are already in memory and WordPress has primed
	 * their meta cache for the loop, so this adds no query of its own. A query that loaded nothing -- an empty search,
	 * a 404 -- holds no box; before the query runs there is nothing to judge, so the page is served the CSS.
	 */
	private function loop_holds_box(): bool {
		$query = $GLOBALS['wp_query'] ?? null;
		if ( ! $query instanceof WP_Query || ! $query->is_main_query() ) {
			return true;
		}

		foreach ( (array) $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				// Some queries return IDs or rows; judging them would cost a read per post, so keep the CSS.
				return true;
			}
			if ( $this->post_holds_box( $post->ID, (string) $post->post_content ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether one post holds a box, in its content or its Elementor data.
	 *
	 * @param int    $id      The post.
	 * @param string $content Its content, as the caller already has it.
	 */
	private function post_holds_box( int $id, string $content ): bool {
		if ( self::holds_box( $content ) ) {
			return true;
		}
		$elementor = get_post_meta( $id, '_elementor_data', true );

		return is_string( $elementor ) && self::holds_box( $elementor );
	}

	/**
	 * Whether text holds one of the markers.
	 *
	 * @param string $text Post content or Elementor data.
	 */
	public static function holds_box( string $text ): bool {
		foreach ( self::MARKERS as $marker ) {
			if ( str_contains( $text, $marker ) ) {
				return true;
			}
		}

		return false;
	}
}
