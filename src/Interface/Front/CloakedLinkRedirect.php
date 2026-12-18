<?php
/**
 * Answers a product's cloaked address.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Front;

use Affibloom\Application\Cloak\CloakResolver;
use Affibloom\Application\Cloak\CloakTargetPreview;
use Affibloom\Application\Cloak\SlugGuard;
use Affibloom\Domain\Cloak\NetworkSubIds;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\SettingsRepository;
use Affibloom\Module;
use InvalidArgumentException;

/**
 * F24 R15-R17, R21, R24, R25, D2-D5: `/<slug>/` (or `/<prefix>/<slug>/`) of a published or retired product answers 302
 * to its destination, before any template, with `X-Redirect-By: Affibloom`, `X-Robots-Tag: noindex, nofollow` when
 * the product has NoFollow or Link Cloaking on, and `Cache-Control: private, no-store, no-cache, must-revalidate`
 * (LiteSpeed Cache told so through its own API, which it reads instead); an
 * empty destination goes to the home page. Like Lasso's, it does not look at the cloaking flag (an Amazon product's
 * slug answers too). A retired product repointed to a published one answers with that one (the user, 2026-11-24;
 * deviation 165). A post or page with the slug wins; requests in the admin are never redirected. WordPress's
 * canonical guess for a product's path is cancelled, and Rank Math's redirections step aside for it.
 * `affibloom_before_link_redirect( product ID, referrer )` runs first. The request's query passes through by Lasso's
 * rules (RedirectQuery; Task CL2).
 */
final class CloakedLinkRedirect implements Module {

	/**
	 * The answer, shared with the resolve-cloaked-link ability.
	 *
	 * @var CloakTargetPreview
	 */
	private CloakTargetPreview $preview;

	/**
	 * Builds the redirect from the shared answer, which is all it uses (Plugin builds it that way).
	 *
	 * For the older callers and the characterization tests the answer may instead be built here from the four things it is
	 * made of: pass the resolver first, then the settings, the slug guard and the networks.
	 *
	 * @param CloakTargetPreview|CloakResolver $source   The shared answer, or the resolver that finds the product.
	 * @param SettingsRepository|null          $settings The Cloaked Link Prefix (with a resolver).
	 * @param SlugGuard|null                   $guard    The site's own posts and terms (with a resolver).
	 * @param NetworkSubIds|null               $networks The networks whose links take a reader's `sid` (with a resolver; CL2).
	 * @throws InvalidArgumentException When a resolver is given without the settings, the guard and the networks.
	 */
	public function __construct( CloakTargetPreview|CloakResolver $source, ?SettingsRepository $settings = null, ?SlugGuard $guard = null, ?NetworkSubIds $networks = null ) {
		if ( $source instanceof CloakTargetPreview ) {
			$this->preview = $source;
			return;
		}
		if ( null === $settings || null === $guard || null === $networks ) {
			throw new InvalidArgumentException( 'A resolver needs the settings, the slug guard and the networks.' );
		}
		$this->preview = new CloakTargetPreview( $source, $settings, $guard, $networks );
	}

	/**
	 * Hooks into WordPress.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'redirect' ), 5 );
		add_filter( 'redirect_canonical', array( $this, 'canonical' ) );
		add_filter( 'rank_math/redirection/pre_search', array( $this, 'before_rank_math' ) );
	}

	/**
	 * Sends a reader on, when the request is a product's address.
	 */
	public function redirect(): void {
		if ( is_admin() ) {
			return;
		}
		$uri     = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? sanitize_url( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		$target  = $this->preview->resolve( $uri, $referer );
		if ( null === $target ) {
			return;
		}

		if ( $target['robots'] ) {
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
		do_action( 'affibloom_before_link_redirect', $target['product'], $referer );
		// LiteSpeed Cache caches a 302 by its own header, not by Cache-Control below: its API keeps this one uncached, so a
		// changed destination and the reader's query count at once (staging 2026-11-30: the second request was a hit).
		do_action( 'litespeed_control_set_nocache', 'Affibloom cloaked link' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own API hook.
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- a product's destination is another site by design.
		wp_redirect( $target['final_url'], 302, 'Affibloom' );
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate' );
		exit;
	}

	/**
	 * Rank Math's redirections look a request up first; a product's address is answered here instead.
	 *
	 * @param mixed $value What the filter carries.
	 * @return mixed
	 */
	public function before_rank_math( mixed $value ): mixed {
		$this->redirect();
		return $value;
	}

	/**
	 * WordPress's canonical guess (a 404 made into a near post) is cancelled for a product's address (R24).
	 *
	 * @param mixed $redirect_url Where WordPress would send the reader, or false.
	 * @return mixed
	 */
	public function canonical( mixed $redirect_url ): mixed {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';

		return is_string( $redirect_url ) && null !== $this->target( $uri ) ? false : $redirect_url;
	}

	/**
	 * The redirect a request URI asks for, or null when it is not a product's address.
	 *
	 * @param string $uri The request URI.
	 * @return array{product: int, destination: string, robots: bool}|null
	 */
	public function target( string $uri ): ?array {
		return $this->preview->target( $uri );
	}

	/**
	 * The product a link to this site's own cloaked address answers for, or null (F24 R36; Task CL11): Add Link takes
	 * it as that product, as Lasso's get_lasso_post_id_by_url does for its own permalinks.
	 *
	 * @param string $url A pasted link.
	 */
	public function product_at( string $url ): ?Product {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! is_string( $host ) || ! is_string( $home ) || strtolower( preg_replace( '/^www\./i', '', $host ) ?? '' ) !== strtolower( preg_replace( '/^www\./i', '', $home ) ?? '' ) ) {
			return null;
		}

		return $this->preview->product_at_path( (string) wp_parse_url( $url, PHP_URL_PATH ) );
	}
}
