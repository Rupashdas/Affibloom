<?php
/**
 * Prints the CSS for the icons added in Affibloom (F28).
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface;

use Affibloom\Application\Icons\IconService;
use Affibloom\Domain\Icons\Icon;
use Affibloom\Domain\Icons\IconSet;
use Affibloom\Domain\Settings\CustomCss;
use Affibloom\Module;

/**
 * Prints the CSS for the icons added in Affibloom, on the site's pages (F28 requirements B2). Imported icons are drawn
 * by the site's own Additional CSS, so they get nothing here and keep their exact look (ADR-6). Nothing is printed when
 * no icon has been added. A preview frame in the admin gets both, the site's CSS and the added icons' (preview_css()).
 */
final class IconStyles implements Module {

	/** The empty style handle the CSS is attached to. */
	private const HANDLE = 'affibloom-icons';

	/**
	 * Builds the printer.
	 *
	 * @param IconService $icons The icon set.
	 */
	public function __construct( private IconService $icons ) {}

	/**
	 * Hooks into WordPress.
	 */
	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Adds the CSS to the page, when there is any.
	 */
	public function enqueue(): void {
		$css = self::css( $this->icons->all() );
		if ( '' === $css ) {
			return;
		}
		wp_register_style( self::HANDLE, false, array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- inline only, no file.
		wp_enqueue_style( self::HANDLE );
		wp_add_inline_style( self::HANDLE, wp_strip_all_tags( $css ) );
	}

	/**
	 * The icon CSS for a preview frame (the product page's and Display's), which shows the box alone in an admin page:
	 * the site's Additional CSS, which draws the imported icons (and the rest of the site's box rules) as the site's
	 * pages print it, then the added icons' rules. Cleaned as the Custom CSS is, so it cannot close the style element.
	 * Reads the set with IconService::peek(), so a preview (an agent's render-display or preview-product, the editor's
	 * frame) never stores the icon set on a site that has none yet; the front end (enqueue()) and the Display tab store it.
	 */
	public function preview_css(): string {
		return CustomCss::clean( wp_get_custom_css() . "\n" . self::css( $this->icons->peek() ) );
	}

	/**
	 * The CSS for the set's added icons, shaped like the site's own icon rules: 21×21, 3px right margin, raised 2px,
	 * 15×15 at 768px and below. Classes and links are safe inside it: Icon's rules allow no character that could end
	 * the selector or the url("…").
	 *
	 * @param IconSet $set The icon set.
	 */
	public static function css( IconSet $set ): string {
		$added = array_filter( $set->all(), static fn( Icon $icon ): bool => ! $icon->imported );

		$css = '';
		foreach ( $added as $icon ) {
			$class = sanitize_html_class( $icon->css_class );
			$url   = str_replace( array( '"', '\\', ')' ), array( '%22', '%5C', '%29' ), esc_url_raw( $icon->url ) );
			if ( '' === $class || '' === $url ) {
				continue;
			}
			$css .= 'span.' . $class . '{content:url("' . $url . '");object-fit:contain;width:21px;height:21px;'
				. "margin-right:3px;position:relative;top:2px}\n";
			$css .= '@media (max-width:768px){span.' . $class . "{width:15px;height:15px}}\n";
		}

		return $css;
	}
}
