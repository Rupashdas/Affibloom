<?php
/**
 * The query values that choose what an Affibloom admin screen shows.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Admin;

/**
 * Reads the values in an Affibloom screen's address that choose what it shows: which product, tab, page, sort or
 * search. Each is read only for a user who may see Affibloom's screens, then sanitised and validated for its type here,
 * in one place. None of them changes anything, so none carries a nonce, as WordPress's own list screens do not: every
 * change goes through the REST API, which checks the user's capability and the REST nonce.
 */
final class AdminRequest {

	/**
	 * Whether the address holds the value.
	 *
	 * @param string $name The value's name.
	 */
	public static function has( string $name ): bool {
		return self::allowed() && isset( $_GET[ $name ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only; checked by capability.
	}

	/**
	 * A whole number, 0 or more; $fallback when the address does not hold one.
	 *
	 * @param string $name     The value's name.
	 * @param int    $fallback The value when there is none.
	 */
	public static function int( string $name, int $fallback = 0 ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only; checked by capability above.
		if ( ! self::allowed() || ! isset( $_GET[ $name ] ) || ! is_scalar( $_GET[ $name ] ) ) {
			return $fallback;
		}

		return absint( wp_unslash( $_GET[ $name ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.
	}

	/**
	 * A key: lower-case letters, digits, dashes and underscores; $fallback when the address does not hold one.
	 *
	 * @param string $name     The value's name.
	 * @param string $fallback The value when there is none.
	 */
	public static function key( string $name, string $fallback = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only; checked by capability above.
		if ( ! self::allowed() || ! isset( $_GET[ $name ] ) || ! is_scalar( $_GET[ $name ] ) ) {
			return $fallback;
		}

		return sanitize_key( (string) wp_unslash( $_GET[ $name ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.
	}

	/**
	 * One of the given keys; $fallback for anything else.
	 *
	 * @param string       $name     The value's name.
	 * @param list<string> $allowed  The keys allowed.
	 * @param string       $fallback The value when there is none or it is not allowed.
	 */
	public static function one_of( string $name, array $allowed, string $fallback = '' ): string {
		$key = self::key( $name, $fallback );

		return in_array( $key, $allowed, true ) ? $key : $fallback;
	}

	/**
	 * A line of text, such as a search; $fallback when the address does not hold one.
	 *
	 * @param string $name     The value's name.
	 * @param string $fallback The value when there is none.
	 */
	public static function text( string $name, string $fallback = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only; checked by capability above.
		if ( ! self::allowed() || ! isset( $_GET[ $name ] ) || ! is_scalar( $_GET[ $name ] ) ) {
			return $fallback;
		}

		return sanitize_text_field( (string) wp_unslash( $_GET[ $name ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.
	}

	/**
	 * Whether the current user may see Affibloom's screens.
	 */
	private static function allowed(): bool {
		return is_admin() && ( current_user_can( Capabilities::PRODUCTS ) || current_user_can( Capabilities::SETTINGS ) );
	}
}
