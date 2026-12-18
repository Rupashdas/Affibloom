<?php
/**
 * The abilities that read a link: its network, where a cloaked address goes, and a post's links as readers get them.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Cloak\CloakTargetPreview;
use Affibloom\Application\Monetize\NetworkDetection;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Interface\Preview\PostLinkInspector;
use Closure;

/**
 * Reading a link (Phase A design 5.6; Tasks AG20, AG21): which affiliate network a link belongs to, where a cloaked link
 * goes, and a post's links as readers get them. Split from ContentAbilities so each class takes only what it uses.
 */
final class LinkAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): NetworkDetection   $detection Builds the network detection when an ability runs.
	 * @param Closure(): CloakTargetPreview $cloak     Builds the cloaked-link answer when an ability runs.
	 * @param Closure(): PostLinkInspector  $inspector Builds the post-link inspector when an ability runs.
	 */
	public function __construct( private Closure $detection, private Closure $cloak, private Closure $inspector ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->detect_affiliate_network(), $this->resolve_cloaked_link(), $this->inspect_post_links() );
	}

	/**
	 * The detect-affiliate-network ability.
	 */
	private function detect_affiliate_network(): Ability {
		$text = array( 'type' => 'string' );
		$bool = array( 'type' => 'boolean' );

		return new Ability(
			'affibloom/detect-affiliate-network',
			__( 'Identify the affiliate network of a link', 'affibloom' ),
			__( 'Says which affiliate network a link belongs to, as "wp affibloom links detect" does, and what it carries: the affiliate and advertiser IDs, the deep link and its domain. It reads the text of the link only: it follows no redirect, resolves no short link, makes no request and saves nothing, so a short or cloaked link is not seen through. The url must be a full http or https address (otherwise a 400). found is false for a link no network claims. Amazon Associates is named (is_amazon) but its IDs are not read, and four more networks are never auto-detected: they are named with auto_detected false and no IDs. Read-only.', 'affibloom' ),
			Category::Content,
			Toolset::Main,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'url' => array(
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 2000,
						'description' => __( 'The link, a full http or https address.', 'affibloom' ),
					),
				),
				'required'             => array( 'url' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'found'         => $bool,
					'network'       => array(
						'type'       => array( 'object', 'null' ),
						'properties' => array(
							'slug' => $text,
							'name' => $text,
						),
					),
					'is_amazon'     => $bool,
					'auto_detected' => $bool,
					'affiliate_id'  => $text,
					'advertiser_id' => $text,
					'deep_link'     => $text,
					'domain'        => $text,
				),
				'required'   => array( 'found', 'network', 'is_amazon', 'auto_detected', 'affiliate_id', 'advertiser_id', 'deep_link', 'domain' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				return $this->detected( is_string( $input['url'] ?? null ) ? trim( $input['url'] ) : '' );
			}
		);
	}

	/**
	 * The resolve-cloaked-link ability.
	 */
	private function resolve_cloaked_link(): Ability {
		$text = array( 'type' => 'string' );

		return new Ability(
			'affibloom/resolve-cloaked-link',
			__( 'See where a cloaked link goes', 'affibloom' ),
			__( 'Says where a cloaked address on this site sends a reader, as the redirect does, without requesting it: the product, its destination, the final address with the reader\'s query applied, the status (302) and whether the redirect asks search engines not to follow it (robots). Give exactly one of url (a full address on this site, or a path; its own query is used) and slug (the product\'s slug, taken at its current cloaked address); neither or both is a 400, and so is an address on another site. query adds parameters as a reader\'s query would (at most 50 are kept; names of letters, digits and _ - . [ ] only) and referer is the page the reader came from. The answer is the one a reader gets today: only a published or retired product answers (a retired one answers where it points), and a post or page with the same slug wins, so a draft or trashed product, or an address that matches nothing, is a 404 with code affibloom_not_found. It follows nothing: a destination that is itself a short link (geni.us, amzn.to) is answered as stored. It logs no click and changes nothing. Read-only.', 'affibloom' ),
			Category::Content,
			Toolset::Main,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'url'     => array(
						'type'        => 'string',
						'maxLength'   => 2000,
						'description' => __( 'The cloaked link: a full address on this site, or a path such as /go/shoe/. Give this or slug.', 'affibloom' ),
					),
					'slug'    => array(
						'type'        => 'string',
						'maxLength'   => 200,
						'pattern'     => '^[^/?#]+$',
						'description' => __( 'The product\'s slug. Give this or url.', 'affibloom' ),
					),
					'query'   => array(
						'type'                 => 'object',
						'maxProperties'        => 50,
						'additionalProperties' => array(
							'type'      => 'string',
							'maxLength' => 2000,
						),
						'description'          => __( 'Query parameters a reader arrives with, as name: value.', 'affibloom' ),
					),
					'referer' => array(
						'type'        => 'string',
						'maxLength'   => 2000,
						'description' => __( 'The page the reader came from.', 'affibloom' ),
					),
				),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'product'     => array( 'type' => 'integer' ),
					'destination' => $text,
					'final_url'   => $text,
					'status'      => array( 'type' => 'integer' ),
					'robots'      => array( 'type' => 'boolean' ),
				),
				'required'   => array( 'product', 'destination', 'final_url', 'status', 'robots' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				return $this->cloaked( $input );
			}
		);
	}

	/**
	 * The inspect-post-links ability.
	 */
	private function inspect_post_links(): Ability {
		$text = array( 'type' => 'string' );
		$int  = array( 'type' => 'integer' );
		$bool = array( 'type' => 'boolean' );

		return new Ability(
			'affibloom/inspect-post-links',
			__( 'Inspect a post\'s links as readers get them', 'affibloom' ),
			__( 'Runs the two steps Affibloom applies to a post\'s content for readers over its stored content, without drawing the page: each link\'s href, rel and target as printed, the product it is tied to (0 for none), original_url (the address the post stores when readers get another one, else empty) and whether it is a cloaked address; the SiteStripe embeds converted (from the stored src, to the shortcode or image address a reader gets, when the SiteStripe scan setting is on); whether the box stylesheet (box_css) and the click script (click_script) would load. It does not run other plugins\' content filters or expand shortcodes and blocks, so links inside them are not listed. It enqueues, counts, logs and writes nothing. At most 500 links and 500 conversions are answered: total_links is the full count and truncated says when the lists were cut. A draft, private or password-protected post can be inspected by someone who may edit it; a post you may not edit is refused (403) and an unknown post is a 404. Read-only.', 'affibloom' ),
			Category::Content,
			Toolset::Main,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'post' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The post, by id.', 'affibloom' ),
					),
				),
				'required'             => array( 'post' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'links'        => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'href'         => $text,
								'rel'          => $text,
								'target'       => $text,
								'product'      => $int,
								'original_url' => $text,
								'cloaked'      => $bool,
							),
							'required'   => array( 'href', 'rel', 'target', 'product', 'original_url', 'cloaked' ),
						),
					),
					'sitestripe'   => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'from' => $text,
								'to'   => $text,
							),
							'required'   => array( 'from', 'to' ),
						),
					),
					'box_css'      => $bool,
					'click_script' => $bool,
					'total_links'  => $int,
					'truncated'    => $bool,
				),
				'required'   => array( 'links', 'sitestripe', 'box_css', 'click_script', 'total_links', 'truncated' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				return $this->inspected( (int) ( $input['post'] ?? 0 ) );
			},
			array( 'ext:Api::original_link', 'ext:Api::link_ties' )
		);
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.Missing -- the Errors factories build the AbilityFailure the tag names.
	/**
	 * What inspect-post-links answers. The products check has already passed, so a missing post is a 404 only to someone who
	 * manages products; whoever may not edit the post is refused before anything is read from it.
	 *
	 * @param int $id The post.
	 * @return array<string, mixed>
	 * @throws AbilityFailure When the post does not exist (404) or the user may not edit it (403).
	 */
	private function inspected( int $id ): array {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! is_object( $post ) ) {
			throw Errors::not_found( 'affibloom_not_found', __( 'This post does not exist.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			throw Errors::forbidden( __( 'You cannot edit this post.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}
		return ( $this->inspector )()->inspect( $id );
	}

	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.Missing

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.Missing -- the Errors factories build the AbilityFailure the tag names.
	/**
	 * What resolve-cloaked-link answers.
	 *
	 * @param array<string, mixed> $input The validated input.
	 * @return array<string, mixed>
	 * @throws AbilityFailure When url and slug are not given exactly once, or the url is not on this site (400), or nothing answers there (404).
	 */
	private function cloaked( array $input ): array {
		$url   = is_string( $input['url'] ?? null ) ? trim( $input['url'] ) : '';
		$slug  = is_string( $input['slug'] ?? null ) ? trim( $input['slug'] ) : '';
		$given = is_array( $input['query'] ?? null ) ? $input['query'] : array();
		if ( ( '' === $url ) === ( '' === $slug ) ) {
			throw Errors::invalid_input( __( 'Give exactly one of url and slug.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}
		$preview = ( $this->cloak )();
		$own     = array();

		if ( '' !== $url ) {
			$parts  = wp_parse_url( $url );
			$host   = is_array( $parts ) ? strtolower( (string) preg_replace( '/^www\./i', '', (string) ( $parts['host'] ?? '' ) ) ) : '';
			$site   = strtolower( (string) preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
			$scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
			if ( ! is_array( $parts ) || ( '' !== $host && $host !== $site ) || ( '' !== $scheme && ! in_array( $scheme, array( 'http', 'https' ), true ) ) || ( '' === $host && '' !== $scheme ) ) {
				throw Errors::invalid_input( __( 'The url must be an address on this site, or a path on it.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
			}
			$path = (string) ( $parts['path'] ?? '' );
			wp_parse_str( (string) ( $parts['query'] ?? '' ), $own );
		} else {
			$path = $preview->address( $slug );
		}

		$query = http_build_query( array_merge( $own, $given ) );
		$found = $preview->resolve( $path . ( '' === $query ? '' : '?' . $query ), is_string( $input['referer'] ?? null ) ? $input['referer'] : '' );
		if ( null === $found ) {
			throw Errors::not_found( 'affibloom_not_found', __( 'No cloaked link answers at that address.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}

		return $found;
	}

	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.Missing

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.Missing -- the Errors factory builds the AbilityFailure the tag names.
	/**
	 * What detect-affiliate-network answers.
	 *
	 * @param string $url The link.
	 * @return array<string, mixed>
	 * @throws AbilityFailure When the value is not a full http or https address (400).
	 */
	private function detected( string $url ): array {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) || '' === (string) ( $parts['host'] ?? '' ) ) {
			throw Errors::invalid_input( __( 'The url must be a full http or https address, such as https://example.com/offer.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}
		$found = ( $this->detection )()->detect( $url );

		return array(
			'found'         => null !== $found,
			'network'       => $found['network'] ?? null,
			'is_amazon'     => $found['is_amazon'] ?? false,
			'auto_detected' => $found['auto_detected'] ?? false,
			'affiliate_id'  => $found['affiliate_id'] ?? '',
			'advertiser_id' => $found['advertiser_id'] ?? '',
			'deep_link'     => $found['deep_link'] ?? '',
			'domain'        => $found['domain'] ?? '',
		);
	}

	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.Missing
}
