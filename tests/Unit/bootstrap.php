<?php
/**
 * Unit test bootstrap: Composer only, no WordPress.
 *
 * @package Affibloom
 */

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

// affibloom.php defines this before Plugin::boot(); the unit suite does not load affibloom.php.
define( 'AFFIBLOOM_VERSION', '0.0.0-test' );
// The data files under resources/ carry WordPress's own "not loaded directly" guard, which reads this constant.
define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );

/*
 * WordPress's pure helpers, defined here with WordPress's own behaviour.
 *
 * The plugin calls these instead of PHP's parse_url, strip_tags and dirname because the
 * review team asks for the WordPress wrappers. They are deterministic utilities with no
 * WordPress state behind them, so the honest model for a suite that does not load
 * WordPress is the real implementation, not a per-test fake: a test exercising a URL or a
 * path then follows the same branch it follows in production. Helpers that depend on
 * request context, is_admin() among them, are stubbed per test instead - see TestCase.
 *
 * Each is guarded, so loading this file alongside a real WordPress is harmless.
 */

// WordPress's time constants, which the plugin uses for cron intervals and cache lifetimes.
foreach (
	array(
		'MINUTE_IN_SECONDS' => 60,
		'HOUR_IN_SECONDS'   => 3600,
		'DAY_IN_SECONDS'    => 86400,
		'WEEK_IN_SECONDS'   => 604800,
		'MONTH_IN_SECONDS'  => 2592000,
		'YEAR_IN_SECONDS'   => 31536000,
	) as $affibloom_constant => $affibloom_seconds
) {
	if ( ! defined( $affibloom_constant ) ) {
		define( $affibloom_constant, $affibloom_seconds );
	}
}
unset( $affibloom_constant, $affibloom_seconds );

/**
 * WordPress's `wp-includes`, when there is one to read.
 *
 * A few tests exercise the plugin against WordPress's own HTML and block parsers rather than a stand-in, because a
 * stand-in would not tell us whether the plugin reads what WordPress produces. Those classes are taken from the
 * install the plugin is checked out into, or from `WP_ROOT`. A checkout on its own has neither, and those tests skip.
 */
function affibloom_test_wp_includes(): ?string {
	$named = getenv( 'WP_ROOT' );
	if ( is_string( $named ) && is_dir( rtrim( $named, '/\\' ) . '/wp-includes' ) ) {
		return rtrim( $named, '/\\' ) . '/wp-includes/';
	}

	$directory = dirname( __DIR__, 2 );
	for ( $up = 0; $up < 6; $up++ ) {
		$directory = dirname( $directory );
		if ( is_dir( $directory . '/wp-includes' ) ) {
			return $directory . '/wp-includes/';
		}
	}

	return null;
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * @param string $url       The URL to parse.
	 * @param int    $component The component to return, as parse_url()'s.
	 * @return string|int|array<string, string|int>|null|false
	 */
	function wp_parse_url( string $url, int $component = -1 ) {
		return parse_url( $url, $component );
	}
}

if ( ! function_exists( 'wp_parse_str' ) ) {
	/**
	 * @param string               $input_string The query string.
	 * @param array<string, mixed> $result       Filled with the parameters.
	 */
	function wp_parse_str( string $input_string, &$result ): void {
		parse_str( $input_string, $result );
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	/**
	 * @param string|null $text          The text to strip.
	 * @param bool        $remove_breaks Whether to collapse whitespace too.
	 */
	function wp_strip_all_tags( ?string $text, bool $remove_breaks = false ): string {
		if ( null === $text ) {
			return '';
		}
		$text = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text );
		$text = strip_tags( $text );
		if ( $remove_breaks ) {
			$text = (string) preg_replace( '/[\r\n\t ]+/', ' ', $text );
		}
		return trim( $text );
	}
}

if ( ! function_exists( 'sanitize_html_class' ) ) {
	/**
	 * @param string $class_name The class name to sanitise.
	 * @param string $fallback   Returned when nothing of the name survives.
	 */
	function sanitize_html_class( string $class_name, string $fallback = '' ): string {
		$sanitized = (string) preg_replace( '/%[a-fA-F0-9]{2}/', '', $class_name );
		$sanitized = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $sanitized );

		return '' === $sanitized && '' !== $fallback ? $fallback : $sanitized;
	}
}

if ( ! function_exists( 'trailingslashit' ) ) {
	/**
	 * @param string $value The path or URL to end with a single slash.
	 */
	function trailingslashit( string $value ): string {
		return rtrim( $value, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'untrailingslashit' ) ) {
	/**
	 * @param string $value The path or URL to strip trailing slashes from.
	 */
	function untrailingslashit( string $value ): string {
		return rtrim( $value, '/\\' );
	}
}

if ( ! function_exists( 'plugin_dir_path' ) ) {
	/**
	 * @param string $file A file inside the directory wanted.
	 */
	function plugin_dir_path( string $file ): string {
		return trailingslashit( dirname( $file ) );
	}
}

if ( ! function_exists( 'wp_mkdir_p' ) ) {
	/**
	 * @param string $target The directory to create, parents included.
	 */
	function wp_mkdir_p( string $target ): bool {
		return is_dir( $target ) || mkdir( $target, 0777, true );
	}
}

if ( ! function_exists( 'wp_hash' ) ) {
	/**
	 * @param string $data What to hash; the unit suite's site has no salts.
	 */
	function wp_hash( string $data ): string {
		return hash_hmac( 'md5', $data, 'unit-suite-salt' );
	}
}

if ( ! function_exists( 'wp_delete_file' ) ) {
	/**
	 * @param string $file The file to delete.
	 */
	function wp_delete_file( string $file ): void {
		if ( is_file( $file ) ) {
			unlink( $file );
		}
	}
}

if ( ! function_exists( 'wp_cache_delete_multiple' ) ) {
	/**
	 * The unit suite has no object cache: nothing is held, so nothing is dropped. What was asked is kept in
	 * $GLOBALS['affibloom_test_cache_dropped'], for the test that checks the memory is released.
	 *
	 * @param array<int, int|string> $keys  The keys.
	 * @param string                 $group The group.
	 * @return array<int|string, bool>
	 */
	function wp_cache_delete_multiple( array $keys, string $group = '' ): array {
		$GLOBALS['affibloom_test_cache_dropped'][] = array( $keys, $group );

		return array_fill_keys( $keys, true );
	}
}

// The unit suite has no WordPress, so WP_Error (which Errors returns) is a stand-in when the real class is missing.
if ( ! class_exists( 'WP_Error', false ) ) {
	require __DIR__ . '/Stubs/WP_Error.php';
}
