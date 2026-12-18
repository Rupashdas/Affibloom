<?php
/**
 * Who may call an ability.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

use Affibloom\Interface\Admin\Capabilities;
use Closure;

/**
 * Who may call an ability (Phase A design 4.3): Affibloom's own capabilities, so Settings → Permissions applies to
 * agents as to people.
 */
final class Permissions {

	/**
	 * Whoever may change Affibloom's settings.
	 *
	 * @return Closure(array<string, mixed>): bool
	 */
	public static function settings(): Closure {
		return static fn(): bool => current_user_can( Capabilities::SETTINGS );
	}

	/**
	 * Whoever manages products, links and groups.
	 *
	 * @return Closure(array<string, mixed>): bool
	 */
	public static function products(): Closure {
		return static fn(): bool => current_user_can( Capabilities::PRODUCTS );
	}

	/**
	 * Whoever may place displays in posts (authors included).
	 *
	 * @return Closure(array<string, mixed>): bool
	 */
	public static function insert_boxes(): Closure {
		return static fn(): bool => current_user_can( Capabilities::INSERT_BOXES );
	}

	/**
	 * Whoever administers the site (`manage_options`): the keys and abilities Settings → Permissions does not open to others.
	 *
	 * @return Closure(array<string, mixed>): bool
	 */
	public static function admin(): Closure {
		return static fn(): bool => current_user_can( 'manage_options' );
	}

	/**
	 * Whoever manages products and may also edit the post the input names (an opportunity write acts on a host post, as REST does).
	 *
	 * @param string $post_key The input key holding the post's ID.
	 * @return Closure(array<string, mixed>): bool
	 */
	public static function products_and_edit_post( string $post_key ): Closure {
		return static function ( array $input ) use ( $post_key ): bool {
			if ( ! current_user_can( Capabilities::PRODUCTS ) ) {
				return false;
			}
			$post = $input[ $post_key ] ?? null;
			if ( is_string( $post ) && ctype_digit( $post ) ) {
				$post = (int) $post;
			}

			return is_int( $post ) && $post > 0 && current_user_can( 'edit_post', $post );
		};
	}

	/**
	 * A right that depends on one input value (`dismiss-notice`: each notice needs the right of the route that dismisses it).
	 * A missing value, one that is not a string or one with no entry is refused for everyone, so the check fails closed
	 * before any service is built.
	 *
	 * @param string                                             $key      The input key whose value picks the check.
	 * @param array<string, Closure(array<string, mixed>): bool> $by_value The check for each value.
	 * @return Closure(array<string, mixed>): bool
	 */
	public static function by_input( string $key, array $by_value ): Closure {
		return static function ( array $input ) use ( $key, $by_value ): bool {
			$value = $input[ $key ] ?? null;

			return is_string( $value ) && isset( $by_value[ $value ] ) && true === $by_value[ $value ]( $input );
		};
	}
}
