<?php
/**
 * SiteStripe embeds drawn from their products at render time.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Front;

use Affibloom\Application\LinkIndex\RenderedLinks;
use Affibloom\Domain\LinkIndex\LocationKey;
use Affibloom\Domain\LinkIndex\SiteStripe;
use Affibloom\Domain\Settings\SettingsRepository;
use Affibloom\Module;
use Closure;
use WP_HTML_Tag_Processor;

/**
 * Lasso's SiteStripe write-back (F21 R45) at render time (N2, decided 2026-11-14; Task 35J): with "SiteStripe scan" on,
 * a SiteStripe iframe the index ties to a product is drawn as that product's SiteStripe box (`[affibloom id
 * sitestripe="true"]`, Lasso's `[lasso sitestripe="true"]`), and a SiteStripe image takes the product's image. Each
 * embed is matched to its row as the scan keyed it (host, source, src, occurrence). Nothing is written.
 *
 * Lasso's other conversions here: a `[lasso]` in an image block is the migrator's (LM5, deviation 146); Kadence buttons
 * wait for the non-affiliate integrations decision (open-decisions, 2026-11-17).
 */
final class DisplayRenderFilter implements Module {

	/**
	 * Builds the filter.
	 *
	 * @param RenderedLinks      $links    The post's tied links.
	 * @param SettingsRepository $settings "SiteStripe scan" (`scan_sitestripe_in_post_content`).
	 */
	public function __construct( private RenderedLinks $links, private SettingsRepository $settings ) {}

	/**
	 * Hooks into WordPress.
	 */
	public function register(): void {
		add_filter( 'the_content', array( $this, 'content' ), 21 );
	}

	/**
	 * A post's content with its tied SiteStripe embeds drawn from their products.
	 *
	 * @param mixed $html The content.
	 * @return mixed
	 */
	public function content( mixed $html ): mixed {
		return is_string( $html ) ? $this->drawn( $html, (int) get_the_ID(), static fn( string $text ): string => do_shortcode( $text ) ) : $html;
	}

	/**
	 * The HTML with its tied SiteStripe embeds converted. The front end passes `do_shortcode` as the drawer; an inspection
	 * passes one that leaves the text alone and reads `$changes`, so nothing is drawn, counted or logged (Task AG21).
	 *
	 * @param string                                $html    The content.
	 * @param int                                   $host    The post the content belongs to.
	 * @param Closure(string): string               $draw    Turns an iframe's shortcode text into what replaces it.
	 * @param list<array{from: string, to: string}> $changes Filled with each embed converted: its `src`, and the shortcode text or image address it becomes.
	 */
	public function drawn( string $html, int $host, Closure $draw, array &$changes = array() ): string {
		if ( ! str_contains( $html, 'amazon-adsystem.com' ) || ! $this->settings->get()->bool( 'scan_sitestripe_in_post_content' ) ) {
			return $html;
		}
		$tied = $host > 0 ? $this->links->for_host( $host ) : array();
		if ( array() === $tied ) {
			return $html;
		}

		$seen = array();
		$done = preg_replace_callback(
			'#<iframe\b[^>]*>.*?</iframe>|<img\b[^>]*>#is',
			static function ( array $found ) use ( $tied, $host, $draw, &$seen, &$changes ): string {
				$tags = new WP_HTML_Tag_Processor( $found[0] );
				$tags->next_tag();
				$src = trim( (string) $tags->get_attribute( 'src' ) );
				if ( ! SiteStripe::is( $src ) ) {
					return $found[0];
				}
				$md5          = LocationKey::md5( $src );
				$seen[ $md5 ] = ( $seen[ $md5 ] ?? 0 ) + 1;
				$product      = ( $tied[ LocationKey::of( $host, 'content', $md5, $seen[ $md5 ] ) ] ?? array( 'product' => null ) )['product'];
				if ( null === $product ) {
					return $found[0];
				}
				if ( 'IFRAME' === $tags->get_tag() ) {
					$text      = sprintf( '[affibloom id="%d" sitestripe="true"]', (int) $product->id );
					$changes[] = array(
						'from' => $src,
						'to'   => $text,
					);

					return $draw( $text );
				}
				// Only an http or https address may become an image's source; anything else leaves the embed as it was.
				$image = esc_url_raw( $product->image_url, array( 'http', 'https' ) );
				if ( '' === $image ) {
					return $found[0];
				}
				$changes[] = array(
					'from' => $src,
					'to'   => $image,
				);
				$tags->set_attribute( 'src', $image );

				return $tags->get_updated_html();
			},
			$html
		);

		return is_string( $done ) ? $done : $html;
	}
}
