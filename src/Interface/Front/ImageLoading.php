<?php
/**
 * The lazy-loading attribute of a box's picture.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Front;

/**
 * How a box's picture asks to load late (F30 R27; Lasso's Html_Helper::build_img_lazyload_attributes): the browser's
 * `loading="lazy"`, or with Ezoic active `class="ezlazyload"`, with WP Rocket's image lazy-load on
 * `class="rocket-lazyload"`, for those plugins to pick up. Lasso prints the class as the image's second `class`
 * attribute, as here. The Single boxes, the lone image, the SiteStripe card and the inline thumbnail use it; Lasso's
 * list card keeps `loading="lazy"`.
 */
final class ImageLoading {

	/**
	 * This request's attribute, once worked out: its name and its value.
	 *
	 * @var array{0: string, 1: string}|null
	 */
	private static ?array $current = null;

	/**
	 * The attribute's name for this site: `loading` or `class`.
	 */
	public static function name(): string {
		return self::current()[0];
	}

	/**
	 * The attribute's value for this site: `lazy`, `ezlazyload` or `rocket-lazyload`.
	 */
	public static function value(): string {
		return self::current()[1];
	}

	/**
	 * The attribute for this site, worked out once per request.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function current(): array {
		if ( null === self::$current ) {
			$rocket        = get_option( 'wp_rocket_settings', array() );
			self::$current = self::of(
				self::active( 'ezoic-integration/ezoic-integration.php' ),
				self::active( 'wp-rocket/wp-rocket.php' ) && is_array( $rocket ) && ! empty( $rocket['lazyload'] )
			);
		}

		return self::$current;
	}

	/**
	 * Whether a plugin is active on this site or network-wide, read from WordPress's own options, so no admin file has
	 * to be loaded on the front end.
	 *
	 * @param string $plugin The plugin's file, as WordPress names it.
	 */
	private static function active( string $plugin ): bool {
		$active = (array) get_option( 'active_plugins', array() );
		if ( in_array( $plugin, $active, true ) ) {
			return true;
		}

		return is_multisite() && isset( ( (array) get_site_option( 'active_sitewide_plugins', array() ) )[ $plugin ] );
	}

	/**
	 * The attribute for the plugins found: Ezoic first, as Lasso checks it first.
	 *
	 * @param bool $ezoic  Ezoic is active.
	 * @param bool $rocket WP Rocket is active with its image lazy-load on.
	 * @return array{0: string, 1: string}
	 */
	public static function of( bool $ezoic, bool $rocket ): array {
		if ( $ezoic ) {
			return array( 'class', 'ezlazyload' );
		}

		return $rocket ? array( 'class', 'rocket-lazyload' ) : array( 'loading', 'lazy' );
	}
}
