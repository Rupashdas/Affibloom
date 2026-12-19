<?php
/**
 * Who else answers at a slug, from WordPress and the variants table.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Domain\Variant\SlugTaken;
use Affibloom\Domain\Variant\VariantKind;

/**
 * F27 R15, D7 against the stores: the variants table, posts of any status in any public post type, WordPress's own paths, and
 * products' slugs and old slugs (`_affibloom_old_slugs`, F24 N1), the saved product left out.
 */
final class WpSlugTaken implements SlugTaken {

	/**
	 * Builds the check.
	 *
	 * @param ProductRepository $products The products, for their slugs and old slugs.
	 */
	public function __construct( private ProductRepository $products ) {}

	/**
	 * Whether another product has a permalink variant with this key. A variant whose product no longer exists (deleted
	 * outside WordPress, so its rows stayed) blocks nothing: it answers no address either (V2 edge case 3). A trashed
	 * product keeps its keys, since it can come back.
	 *
	 * @param string $key        The key.
	 * @param int    $product_id The product whose variants are saved.
	 */
	public function by_other_variant( string $key, int $product_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Affibloom's own table, once per saved row.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT v.id FROM %i AS v INNER JOIN %i AS p ON p.ID = v.parent_id AND p.post_type = %s WHERE v.variant_key = %s AND v.variant_kind = %s AND v.parent_id <> %d LIMIT 1', $wpdb->prefix . TableVariantRepository::TABLE, $wpdb->posts, ProductPostType::NAME, $key, VariantKind::Permalink->value, $product_id ) );
	}

	/**
	 * Whether WordPress already answers at this slug: a post of any status (published, scheduled, draft, pending,
	 * private, attachment) in any public post type, a feed name, the REST prefix, one of WordPress's own bases, or a file
	 * or folder in the site's root. Trashed posts and auto-drafts answer nothing. The reserved words are
	 * VariantRules::is_reserved's.
	 *
	 * @param string $key The key.
	 */
	public function by_post( string $key ): bool {
		global $wpdb, $wp_rewrite;

		$objects = get_post_types( array( 'public' => true ), 'objects' );
		unset( $objects[ ProductPostType::NAME ] );
		$types = array_map( 'strval', array_keys( $objects ) );

		$is_dots = '' === trim( $key, '.' );
		$base    = is_object( $wp_rewrite ) ? (string) ( $wp_rewrite->pagination_base ?? '' ) : '';
		if ( '' !== $base && 1 === preg_match( '/^' . preg_quote( $base, '/' ) . '\d+$/', $key ) ) {
			return true; // A page number, as the site's pagination base names it (VariantRules leaves it, being free of settings).
		}
		if ( in_array( $key, $this->wordpress_paths( $wp_rewrite, $objects ), true ) || ( ! $is_dots && false === strpbrk( $key, '/\\' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . $key ) ) ) {
			return true;
		}

		if ( array() === $types ) {
			return false;
		}
		$statuses = array( 'publish', 'future', 'draft', 'pending', 'private', 'inherit' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.UnsupportedPlaceholder, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the store as it is, so a filter that hides a post cannot let two addresses answer as one; the IN lists are only placeholders.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_name = %s AND post_status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ') AND post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') LIMIT 1', $wpdb->posts, $key, ...$statuses, ...$types ) );
	}

	/**
	 * The paths this site's rewrite settings answer at before any post.
	 *
	 * @param mixed                    $rewrite WordPress's rewrite object.
	 * @param array<int|string, mixed> $types   The public post types as objects.
	 * @return list<string>
	 */
	private function wordpress_paths( mixed $rewrite, array $types ): array {
		$paths = array( rest_get_url_prefix() );
		if ( is_object( $rewrite ) ) {
			$paths = array_merge( $paths, (array) ( $rewrite->feeds ?? array() ) );
			foreach ( array( 'author_base', 'search_base', 'comments_base', 'pagination_base', 'comments_pagination_base', 'category_base', 'tag_base' ) as $base ) {
				$paths[] = $rewrite->$base ?? '';
			}
		}
		foreach ( $types as $type ) {
			$paths[] = $this->archive_slug( $type );
		}

		return array_values( array_filter( array_map( 'strval', $paths ), static fn( string $path ): bool => '' !== $path ) );
	}

	/**
	 * Where a post type's archive answers: its rewrite slug (or its name) when `has_archive` is true, `has_archive` itself
	 * when it is a string, nothing for a type without an archive.
	 *
	 * @param mixed $type The post type object.
	 */
	private function archive_slug( mixed $type ): string {
		$archive = is_object( $type ) ? ( $type->has_archive ?? false ) : false;
		if ( true === $archive ) {
			$rewrite = $type->rewrite ?? false;
			$slug    = is_array( $rewrite ) ? ( $rewrite['slug'] ?? '' ) : '';

			return '' !== (string) $slug ? (string) $slug : (string) ( $type->name ?? '' );
		}

		return is_string( $archive ) ? $archive : '';
	}

	/**
	 * Whether another product has this slug, now or before.
	 *
	 * @param string $key    The key.
	 * @param int    $product_id The product whose variants are saved.
	 */
	public function by_other_product( string $key, int $product_id ): bool {
		$now    = $this->products->find_by_slug( $key );
		$before = $this->products->find_by_old_slug( $key );

		return ( null !== $now && $product_id !== $now->id ) || ( null !== $before && $product_id !== $before->id );
	}
}
