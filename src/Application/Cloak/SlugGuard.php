<?php
/**
 * What on the site already owns a path.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Cloak;

/**
 * Lasso's guards before a cloaked redirect (F24 R16, R17): the site's own posts and terms win over a product's address.
 */
interface SlugGuard {

	/**
	 * Whether a post or page (published or draft) has this slug.
	 *
	 * @param string $slug The slug.
	 */
	public function post_has( string $slug ): bool;

	/**
	 * Whether `/<prefix>/<slug>/` is an existing tag's or category's address.
	 *
	 * @param string $prefix The Cloaked Link Prefix.
	 * @param string $slug   The slug.
	 */
	public function term_path( string $prefix, string $slug ): bool;
}
