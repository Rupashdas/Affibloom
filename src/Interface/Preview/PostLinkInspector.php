<?php
/**
 * A post's links as readers get them.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Preview;

use Affibloom\Infrastructure\WordPress\BoxDetector;
use Affibloom\Domain\Settings\SettingsRepository;
use Affibloom\Interface\Front\ClickScript;
use Affibloom\Interface\Front\DisplayRenderFilter;
use Affibloom\Interface\Front\LinkAttributesFilter;
use Affibloom\Interface\PublicLinks;
use WP_HTML_Tag_Processor;

/**
 * Runs Affibloom's own two render steps over a post's stored content, the ones readers get at `the_content` priorities 20
 * and 21 (Phase A design 5.6, Task AG21): the links printed with their product's address and attributes
 * (LinkAttributesFilter), and the SiteStripe embeds converted (DisplayRenderFilter). It does not run `the_content`: other
 * plugins' filters and every shortcode (Affibloom's own count, log and enqueue) stay out, so nothing is drawn, enqueued,
 * counted, logged, written or fetched, and no filter is added or removed. A link inside a shortcode's or block's output is
 * therefore not listed. The post is named by ID to each step; the global post is not touched.
 */
final class PostLinkInspector {

	/** The most links answered. */
	public const MAX_LINKS = 500;

	/**
	 * Builds the inspector.
	 *
	 * @param LinkAttributesFilter $links        Prints the links.
	 * @param DisplayRenderFilter  $sitestripe   Converts the SiteStripe embeds.
	 * @param ClickScript          $clicks       Says whether the click script would load.
	 * @param BoxDetector          $boxes        Says whether the box CSS would load.
	 * @param PublicLinks          $public_links The products' public links.
	 * @param SettingsRepository   $settings     Smart CSS Loading: off, the box CSS loads on every page.
	 */
	public function __construct(
		private LinkAttributesFilter $links,
		private DisplayRenderFilter $sitestripe,
		private ClickScript $clicks,
		private BoxDetector $boxes,
		private PublicLinks $public_links,
		private SettingsRepository $settings
	) {}

	/**
	 * A post's links.
	 *
	 * `original_url` is the address the post stores when readers get another one (a product's link, or a link turned back
	 * to its original), '' when they are the same. `cloaked` is a product link printed as its cloaked address.
	 *
	 * @param int $post The post (the caller has checked it exists and may be edited).
	 * @return array{links: list<array{href: string, rel: string, target: string, product: int, original_url: string, cloaked: bool}>, sitestripe: list<array{from: string, to: string}>, box_css: bool, click_script: bool, total_links: int, truncated: bool}
	 */
	public function inspect( int $post ): array {
		$stored  = (string) get_post_field( 'post_content', $post );
		$printed = $this->links->printed( $stored, $post );
		$changes = array();
		// What readers get after both steps: a tied SiteStripe embed is a box (its shortcode is not drawn here).
		$final = $this->sitestripe->drawn( $printed, $post, static fn( string $text ): string => $text, $changes );

		$before = self::anchors( $stored );
		$after  = self::anchors( $printed );
		$base   = $this->public_links->base();
		$tying  = rtrim( home_url(), '/' ) . '/' !== $base;
		$links  = array();
		foreach ( $after as $i => $link ) {
			if ( $i >= self::MAX_LINKS ) {
				break;
			}
			$from    = $before[ $i ]['href'] ?? $link['href'];
			$links[] = array(
				'href'         => $link['href'],
				'rel'          => $link['rel'],
				'target'       => $link['target'],
				'product'      => $link['product'],
				'original_url' => $from === $link['href'] ? '' : $from,
				// Without a prefix a cloaked address is only "on this site", so only a tied link counts as cloaked.
				'cloaked'      => str_starts_with( $link['href'], $base ) && ( $tying || $link['product'] > 0 ),
			);
		}

		return array(
			'links'        => $links,
			'sitestripe'   => array_slice( $changes, 0, self::MAX_LINKS ),
			// As BoxAssets asks: every page with Smart CSS Loading off, else a page that holds a box.
			'box_css'      => ! $this->settings->get()->bool( 'smart_css' ) || $this->boxes->post_holds_box( $post, $stored ) || BoxDetector::holds_box( $final ),
			'click_script' => $this->clicks->would_load( $final, $post ),
			'total_links'  => count( $after ),
			'truncated'    => count( $after ) > self::MAX_LINKS || count( $changes ) > self::MAX_LINKS,
		);
	}

	/**
	 * The anchors that have an address, in order.
	 *
	 * @param string $html The HTML.
	 * @return list<array{href: string, rel: string, target: string, product: int}>
	 */
	private static function anchors( string $html ): array {
		$found = array();
		if ( false === stripos( $html, '<a' ) ) {
			return $found;
		}
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_name' => 'a' ) ) ) {
			$href = $tags->get_attribute( 'href' );
			if ( ! is_string( $href ) ) {
				continue;
			}
			$rel     = $tags->get_attribute( 'rel' );
			$target  = $tags->get_attribute( 'target' );
			$product = $tags->get_attribute( 'data-affibloom-id' );
			$found[] = array(
				'href'    => $href,
				'rel'     => is_string( $rel ) ? $rel : '',
				'target'  => is_string( $target ) ? $target : '',
				'product' => is_string( $product ) ? (int) $product : 0,
			);
		}

		return $found;
	}
}
