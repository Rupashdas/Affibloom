<?php
/**
 * The site's own Additional CSS, as a preview may print it.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Domain\Settings;

/**
 * The site's Additional CSS (Appearance → Customize) through Lasso's own allowlist (Helper::format_css), for the admin
 * preview frames, which print it as the site's pages do: it goes inside a style element, so `<` is removed and
 * `</style>` can never be written; the characters CSS needs stay. Affibloom keeps no CSS of its own (since 1.1.1).
 */
final class CustomCss {

	/**
	 * The CSS with every character outside the allowlist removed.
	 *
	 * @param string $raw Raw CSS.
	 */
	public static function clean( string $raw ): string {
		return trim( (string) preg_replace( '~[^a-zA-Z0-9\-\_\{\}\@\#\!\;\:\.\,\s\(\)\%\[\]=*"\'\~\|\^\$/>+?&]~', '', $raw ) );
	}
}
