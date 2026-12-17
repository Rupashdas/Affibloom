<?php
/**
 * What a preview frame needs apart from the page.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Preview;

use Affibloom\Interface\Front\BoxAssets;
use Affibloom\Interface\IconStyles;

/**
 * The frame every preview answers with (the table's, the location's, the product's, a display's): the box's stylesheets
 * (a table's too), the phone script, and the site's `:root` block with its icons. It is assembled here once; each preview
 * puts the three keys in its own answer in the order its route has always had.
 */
final class PreviewFrame {

	/**
	 * The frame.
	 *
	 * @param BoxAssets  $assets   The box's stylesheets, script and `:root` block.
	 * @param IconStyles $icons    The site's icon CSS (badges and buttons carry them).
	 * @param bool       $advanced Whether the Display settings render advanced (its stylesheet comes too).
	 * @param bool       $table    Whether a comparison table's stylesheet comes too.
	 * @return array{styles: list<string>, script: string, root: string}
	 */
	public static function of( BoxAssets $assets, IconStyles $icons, bool $advanced, bool $table = false ): array {
		return array(
			'styles' => array_merge( $assets->stylesheets( $advanced ), $table ? array( $assets->table_stylesheet() ) : array() ),
			'script' => $assets->phone_script(),
			'root'   => $assets->head_css() . "\n" . $icons->preview_css(),
		);
	}
}
