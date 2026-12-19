<?php
/**
 * Lasso's checks before a product's variants are stored.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Domain\Variant;

use Affibloom\Domain\InvalidField;
use Affibloom\Domain\Product\Product;

/**
 * F27 R15 (Lasso's class-url-variants.php 231-284), row by row, the first refusal winning: an empty key, a key over the column's 191 characters, a key twice in
 * the list; for permalinks also a word WordPress answers at, the product's own slug, another product's variant, a post or page, another product's
 * slug or old slug (D7). Amazon tags are unique per product only. The refusal names the row's key field,
 * `variants.<i>.key`, under which the tab shows it.
 */
final class VariantRules {

	/** The `variant_key` column is varchar(191). */
	public const MAX_KEY = 191;

	/**
	 * Words and files WordPress answers at before any post: the feed names and `embed` (the words wp_unique_post_slug
	 * refuses), the REST, admin, login and sitemap paths, the files in the site's root, and the short paths
	 * wp_redirect_admin_locations sends to the dashboard or login. A slug of only digits is refused
	 * as core does, since it reads as a date or a post ID; the page number (`page2`, or the site's own pagination base) is WpSlugTaken's, as the base is a setting.
	 */
	private const RESERVED = array(
		'feed',
		'feeds',
		'rss',
		'rss2',
		'rdf',
		'atom',
		'comments',
		'comment-page',
		'embed',
		'trackback',
		'page',
		'attachment',
		'wp-json',
		'wp-admin',
		'wp-login',
		'wp-login.php',
		'wp-content',
		'wp-includes',
		'wp-cron.php',
		'wp-signup.php',
		'wp-activate.php',
		'wp-comments-post.php',
		'wp-links-opml.php',
		'wp-load.php',
		'wp-mail.php',
		'wp-settings.php',
		'wp-trackback.php',
		'xmlrpc.php',
		'index.php',
		'robots.txt',
		'favicon.ico',
		'sitemap.xml',
		'sitemap_index.xml',
		'admin',
		'login',
		'dashboard',
	);

	/**
	 * Whether WordPress itself answers at this key, whatever posts exist.
	 *
	 * @param string $key The key.
	 */
	public static function is_reserved( string $key ): bool {
		$key = self::dashed( $key );

		return in_array( $key, self::reserved_forms(), true )
			|| str_starts_with( $key, 'wp-sitemap' )
			|| 1 === preg_match( '/^\d+$/', $key );
	}

	/**
	 * The key as sanitize_title leaves it: lower case, a dot a dash. A permalink key is always cleaned that way before
	 * it is checked, so `robots.txt` reaches the rules as `robots-txt`.
	 *
	 * @param string $key The key.
	 */
	private static function dashed( string $key ): string {
		return str_replace( '.', '-', strtolower( $key ) );
	}

	/**
	 * The reserved words in the cleaned form a key arrives in.
	 *
	 * @return list<string>
	 */
	private static function reserved_forms(): array {
		return array_map( array( self::class, 'dashed' ), self::RESERVED );
	}

	/**
	 * Refuses the list at its first problem.
	 *
	 * @param list<array{name: string, key: string}> $rows    The list as it will be stored, keys normalised.
	 * @param Product                                $product The product.
	 * @param VariantKind                            $kind    The product's kind.
	 * @param SlugTaken                              $taken   Who else answers at a slug.
	 * @throws InvalidField At the first row Lasso refuses, with the reason code.
	 */
	public static function check( array $rows, Product $product, VariantKind $kind, SlugTaken $taken ): void {
		$seen       = array();
		$product_id = (int) $product->id;
		foreach ( $rows as $index => $row ) {
			$key    = $row['key'];
			$field  = 'variants.' . $index . '.key';
			$reason = match ( true ) {
				'' === $key                     => 'variant_key_empty',
				mb_strlen( $key ) > self::MAX_KEY => 'variant_key_too_long',
				isset( $seen[ $key ] )          => 'variant_key_twice',
				VariantKind::AmazonTag === $kind => null,
				self::is_reserved( $key )       => 'variant_key_reserved',
				$key === $product->slug         => 'variant_key_own_slug',
				$taken->by_other_variant( $key, $product_id ) => 'variant_key_other_variant',
				$taken->by_post( $key )         => 'variant_key_post',
				$taken->by_other_product( $key, $product_id ) => 'variant_key_product',
				default                         => null,
			};
			if ( null !== $reason ) {
				$failure = new InvalidField( $field, $reason );
				throw $failure;
			}
			$seen[ $key ] = true;
		}
	}
}
