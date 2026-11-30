<?php
/**
 * The query string a cloaked redirect passes on.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Domain\Cloak;

/**
 * Lasso's pass-through (F24 R22, D7, N5; Lasso_Redirect::pass_through_url_parameters without its cloud call):
 * - a reader's `sid`, arriving from another site, for a destination of a known network, becomes that network's first
 *   sub-ID parameter (and is not passed on as `sid`);
 * - every other parameter of the request fills one the destination lacks; a `utm_*` one always replaces the
 *   destination's; `doing_wp_cron`, `lcid` (Lasso's script's click ID) and empty values are dropped;
 * - a destination parameter whose value is `{url}` becomes the referring page without its query (else the site's
 *   address), `{url_full}` the same plus the referrer's own parameters;
 * - unlike Lasso's `urldecode( http_build_query() )` rebuild, the destination's own `key=value` pairs keep their bytes
 *   and a value set here is percent-encoded (deviation 173), so an encoded inner link such as Walmart's `u=` stays one;
 *   with nothing changed the destination comes back exactly as it was.
 */
final class RedirectQuery {

	/**
	 * The destination with the request's parameters applied.
	 *
	 * @param string                $destination The product's destination.
	 * @param array<string, string> $request     The request's parameters (first values, as received).
	 * @param string                $referer     The referring page, '' for none.
	 * @param string                $site_url    The site's address.
	 * @param NetworkSubIds         $networks    The known networks' sub-ID parameters.
	 */
	public static function apply( string $destination, array $request, string $referer, string $site_url, NetworkSubIds $networks ): string {
		$parts = parse_url( $destination ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Domain code does not call WordPress.
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return $destination;
		}
		$hash     = strpos( $destination, '#' );
		$fragment = false === $hash ? '' : substr( $destination, $hash );
		$base     = false === $hash ? $destination : substr( $destination, 0, $hash );
		$mark     = strpos( $base, '?' );
		$pairs    = self::pairs( false === $mark ? '' : substr( $base, $mark + 1 ) );
		$base     = false === $mark ? $base : substr( $base, 0, $mark );
		$changed  = false;

		$sid = (string) ( $request['sid'] ?? '' );
		if ( '' !== $sid && self::host( $referer ) !== self::host( $site_url ) ) {
			$sub_id = $networks->first_for( $destination );
			if ( null !== $sub_id ) {
				$pairs   = self::set( $pairs, $sub_id, $sid, rawurlencode( $sub_id ) . '=' . rawurlencode( $sid ) );
				$changed = true;
				unset( $request['sid'] );
			}
		}

		foreach ( $request as $key => $value ) {
			$key = (string) $key;
			if ( in_array( $key, array( 'doing_wp_cron', 'lcid' ), true ) || '' === (string) $value ) {
				continue;
			}
			if ( str_starts_with( strtolower( $key ), 'utm_' ) || ! in_array( $key, array_column( $pairs, 'key' ), true ) ) {
				$pairs   = self::set( $pairs, $key, (string) $value, rawurlencode( $key ) . '=' . rawurlencode( (string) $value ) );
				$changed = true;
			}
		}

		$from = '' !== $referer ? $referer : $site_url;
		$full = false;
		foreach ( $pairs as $index => $pair ) {
			if ( '{url}' === $pair['value'] || '{url_full}' === $pair['value'] ) {
				$raw_key                = explode( '=', $pair['raw'], 2 )[0];
				$pairs[ $index ]['raw'] = $raw_key . '=' . rawurlencode( rtrim( (string) strtok( $from, '?#' ), '/' ) );
				$full                   = $full || '{url_full}' === $pair['value'];
				$changed                = true;
			}
		}
		if ( $full ) {
			foreach ( self::pairs( (string) parse_url( $from, PHP_URL_QUERY ) ) as $pair ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Domain code does not call WordPress.
				$pairs = self::set( $pairs, $pair['key'], $pair['value'], $pair['raw'] );
			}
		}

		if ( ! $changed ) {
			return $destination;
		}

		return $base . '?' . implode( '&', array_column( $pairs, 'raw' ) ) . $fragment;
	}

	/**
	 * A query's `key=value` pairs as written, each with the key and value PHP reads from it.
	 *
	 * @param string $query A query string without its "?".
	 * @return list<array{key: string, value: ?string, raw: string}>
	 */
	private static function pairs( string $query ): array {
		$pairs = array();
		foreach ( '' === $query ? array() : explode( '&', $query ) as $raw ) {
			parse_str( $raw, $read );
			$value   = reset( $read );
			$pairs[] = array(
				'key'   => (string) array_key_first( $read ),
				'value' => is_string( $value ) ? $value : null,
				'raw'   => $raw,
			);
		}

		return $pairs;
	}

	/**
	 * The pairs with a key set to a pair as written: in the first one of that key's place (later ones dropped, as PHP
	 * keeps one value), else added at the end.
	 *
	 * @param list<array{key: string, value: ?string, raw: string}> $pairs The query's pairs.
	 * @param string                                                $key   The key PHP reads.
	 * @param ?string                                               $value The value PHP reads.
	 * @param string                                                $raw   The pair as written.
	 * @return list<array{key: string, value: ?string, raw: string}>
	 */
	private static function set( array $pairs, string $key, ?string $value, string $raw ): array {
		$set    = array(
			'key'   => $key,
			'value' => $value,
			'raw'   => $raw,
		);
		$out    = array();
		$placed = false;
		foreach ( $pairs as $pair ) {
			if ( $pair['key'] !== $key ) {
				$out[] = $pair;
			} elseif ( ! $placed ) {
				$out[]  = $set;
				$placed = true;
			}
		}
		if ( ! $placed ) {
			$out[] = $set;
		}

		return $out;
	}

	/**
	 * A site's host without "www.", as Lasso's get_base_domain().
	 *
	 * @param string $url An address.
	 */
	private static function host( string $url ): string {
		$host = strtolower( (string) parse_url( $url, PHP_URL_HOST ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Domain code does not call WordPress.

		return str_replace( 'www.', '', $host );
	}
}
