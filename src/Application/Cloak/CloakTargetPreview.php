<?php
/**
 * Where a cloaked address sends a reader, worked out without sending anyone.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Cloak;

use Affibloom\Domain\Cloak\CloakPath;
use Affibloom\Domain\Cloak\CloakPrefix;
use Affibloom\Domain\Cloak\NetworkSubIds;
use Affibloom\Domain\Cloak\PublicLink;
use Affibloom\Domain\Cloak\RedirectQuery;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\SettingsRepository;

/**
 * The answer of the cloaked redirect (F24 R15-R17, R21, R22, D2-D5), taken out of it (Phase A, Task AG20) so the live
 * redirect and the `resolve-cloaked-link` ability give the same one. Everything here is pure over the address and the
 * referrer it is given: it reads the library and the site's posts, and nothing else. It sends no header, redirects no
 * one, logs no click, writes no option or transient, reads no `$_SERVER` or `$_GET`, and never follows a link, so a
 * destination that is itself a short link (geni.us, amzn.to) is left as it is.
 */
final class CloakTargetPreview {

	/**
	 * Builds the preview.
	 *
	 * @param CloakResolver      $resolver Finds the product.
	 * @param SettingsRepository $settings The Cloaked Link Prefix.
	 * @param SlugGuard          $guard    The site's own posts and terms.
	 * @param NetworkSubIds      $networks The networks whose links take a reader's `sid` (CL2).
	 */
	public function __construct( private CloakResolver $resolver, private SettingsRepository $settings, private SlugGuard $guard, private NetworkSubIds $networks ) {}

	/**
	 * What a request for this address and referrer gets, or null when it is not a product's address.
	 *
	 * @param string $uri     The request URI (path and query).
	 * @param string $referer The referring page, '' for none.
	 * @return array{product: int, destination: string, final_url: string, status: int, robots: bool}|null
	 */
	public function resolve( string $uri, string $referer = '' ): ?array {
		$target = $this->target( $uri );
		if ( null === $target ) {
			return null;
		}

		return array(
			'product'     => $target['product'],
			'destination' => $target['destination'],
			'final_url'   => '' === $target['destination'] ? home_url( '/' ) : RedirectQuery::apply( $target['destination'], self::query( $uri ), $referer, site_url(), $this->networks ),
			'status'      => 302,
			'robots'      => $target['robots'],
		);
	}

	/**
	 * The redirect a request URI asks for, before the reader's query is applied, or null when it is not a product's address.
	 *
	 * @param string $uri The request URI.
	 * @return array{product: int, destination: string, robots: bool}|null
	 */
	public function target( string $uri ): ?array {
		$product = $this->product_at_path( $uri );
		if ( null === $product ) {
			return null;
		}
		// A retired product repointed to a published one sends readers there (deviation 165).
		$product = $this->resolver->sends_to( $product );

		return array(
			'product'     => (int) $product->id,
			'destination' => PublicLink::destination( $product ),
			'robots'      => $product->nofollow || $product->cloak,
		);
	}

	/**
	 * The path a slug's cloaked address has now (the current prefix), as a request would carry it.
	 *
	 * @param string $slug The slug.
	 */
	public function address( string $slug ): string {
		$home = (string) wp_parse_url( home_url(), PHP_URL_PATH );

		return (string) wp_parse_url( PublicLink::cloaked( rawurlencode( $slug ), rtrim( $home, '/' ), $this->settings->get()->string( 'link_prefix' ) ), PHP_URL_PATH );
	}

	/**
	 * The product whose cloaked address a request path is, or null.
	 *
	 * @param string $uri The request URI or path.
	 */
	public function product_at_path( string $uri ): ?Product {
		$settings = $this->settings->get();
		$home     = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		// The current prefix first, then the old ones, '' for "no prefix" (F24 N2; Task CL5).
		foreach ( CloakPrefix::all( $settings->string( 'link_prefix' ), $settings->list( 'cloak_prefix_history' ) ) as $prefix ) {
			$slug = CloakPath::slug( $uri, $prefix, $home );
			if ( null === $slug || ( '' === $prefix && $this->guard->post_has( $slug ) ) || $this->guard->term_path( $prefix, $slug ) ) {
				continue;
			}
			$product = $this->resolver->product_for( $slug );
			if ( null !== $product ) {
				return $product;
			}
		}

		// A URL variant answers at the root whatever the prefix (F27 D4, R18; Task V3), after every product's address and
		// never over a post or a term's page.
		$slug = CloakPath::slug( $uri, '', $home );
		if ( null === $slug || $this->guard->post_has( $slug ) || $this->guard->term_path( '', $slug ) ) {
			return null;
		}

		return $this->resolver->product_for_variant( $slug );
	}

	/**
	 * The reader's query parameters, to pass on to the destination: the first value of each, as Lasso flattens them
	 * (R22). They are read from the address given, never acted on here, and each is validated: a name of letters, digits,
	 * `_`, `-`, `.`, `[` and `]` only, a value of plain text, at most 50 of them.
	 *
	 * @param string $uri The request URI.
	 * @return array<string, string>
	 */
	public static function query( string $uri ): array {
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		if ( '' === $query ) {
			return array();
		}
		$found = array();
		wp_parse_str( $query, $found );

		$params = array();
		foreach ( $found as $key => $value ) {
			$key = (string) $key;
			if ( 1 !== preg_match( '/^[A-Za-z0-9_.\[\]-]{1,100}$/', $key ) ) {
				continue;
			}
			while ( is_array( $value ) ) {
				$value = reset( $value );
			}
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$params[ $key ] = sanitize_text_field( (string) $value );
			if ( count( $params ) >= 50 ) {
				break;
			}
		}

		return $params;
	}
}
