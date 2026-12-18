<?php
/**
 * The abilities that read where Affibloom stands in the site's content.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Cloak\CloakTargetPreview;
use Affibloom\Application\Monetize\NetworkDetection;
use Affibloom\Application\Opportunities\OpportunityQueryBuilder;
use Affibloom\Application\Uninstall\PostsUsingAffibloom;
use Affibloom\Domain\Opportunity\OpportunityQuery;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Schemas;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Interface\HostAccess;
use Affibloom\Interface\Preview\HostNotReadable;
use Affibloom\Interface\Preview\LocationPreviewBuilder;
use Affibloom\Interface\Preview\PostLinkInspector;
use Closure;

/**
 * Reading Affibloom in the content (Phase A design 5.6; Tasks AG13, AG17, AG19, AG20, AG21): a link in its paragraph, or a display, as the
 * Locations tab previews it, the lists of the Opportunities screen, the posts that use Affibloom, a link's network, where a cloaked link goes, and a post's links as readers get them.
 */
final class ContentAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): LocationPreviewBuilder  $preview       Builds the preview when an ability runs.
	 * @param Closure(): OpportunityQueryBuilder $opportunities Builds the Opportunities lists when an ability runs.
	 * @param Closure(): int                     $now           Now, as a Unix time.
	 * @param Closure(): PostsUsingAffibloom     $posts         Builds the list of posts that use Affibloom when an ability runs.
	 * @param Closure(): NetworkDetection        $detection     Builds the network detection when an ability runs.
	 * @param Closure(): CloakTargetPreview|null $cloak         Builds the cloaked-link answer when an ability runs.
	 * @param Closure(): PostLinkInspector|null  $inspector     Builds the post-link inspector when an ability runs.
	 */
	public function __construct( private Closure $preview, private Closure $opportunities, private Closure $now, private Closure $posts, private Closure $detection, private ?Closure $cloak = null, private ?Closure $inspector = null ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->preview_location(), $this->list_opportunities(), $this->list_posts_using_affibloom(), $this->detect_affiliate_network(), $this->resolve_cloaked_link(), $this->inspect_post_links() );
	}

	/**
	 * The preview-location ability.
	 */
	private function preview_location(): Ability {
		$text = array( 'type' => 'string' );

		return new Ability(
			'affibloom/preview-location',
			__( 'Preview a link or display in its post', 'affibloom' ),
			__( 'Shows one place Affibloom is used, as the Locations tab previews it. A link answers the paragraph it is in (links and inline marks only, the link marked, every link opening in a new tab), kind "link". A display answers its drawn html with the styles, script and root a frame needs, kind "display". The title is the post it is in. The id is a location row from list-product-locations. A post you may not read is refused (403), as on the screen. Read-only. An unknown or rebuilt row is a 404.', 'affibloom' ),
			Category::Content,
			Toolset::Main,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The location row, from list-product-locations.', 'affibloom' ),
					),
				),
				'required'             => array( 'id' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'kind'   => array(
						'type' => 'string',
						'enum' => array( 'link', 'display' ),
					),
					'title'  => $text,
					'html'   => $text,
					'styles' => array(
						'type'  => 'array',
						'items' => $text,
					),
					'script' => $text,
					'root'   => $text,
				),
				'required'   => array( 'kind', 'title', 'html' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				try {
					$found = ( $this->preview )()->preview( (int) ( $input['id'] ?? 0 ) );
				} catch ( HostNotReadable ) {
					throw Errors::forbidden( __( 'You cannot view the post this location is in.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				if ( null === $found ) {
					throw Errors::not_found( 'affibloom_location_not_found', __( 'This location is no longer in the index.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return $found;
			},
			array( 'rest:GET /locations/(?P<id>\d+)/preview' )
		);
	}

	/**
	 * The list-opportunities ability.
	 */
	private function list_opportunities(): Ability {
		$int     = array( 'type' => 'integer' );
		$text    = array( 'type' => 'string' );
		$bool    = array( 'type' => 'boolean' );
		$id      = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$sorts   = array_keys( array_merge( ...array_values( OpportunityQuery::COLUMNS ) ) );
		$product = array(
			'type'       => array( 'object', 'null' ),
			'properties' => array(
				'id'   => $int,
				'name' => $text,
			),
		);

		return new Ability(
			'affibloom/list-opportunities',
			__( 'List link and content opportunities', 'affibloom' ),
			__( 'Lists what the Opportunities screen lists, 10 a page. kind "links" (the default): untied links to a domain a product covers, each with the post it is in, its address and anchor, and the product that could monetize it (dismissed ones are left out). "domains": linked domains with how many links each has and whether a product could monetize them. "domain_links": the links to one domain (domain is required). "content": posts with their link counts, filterable by show (all or unmonetized), content_type (post or page), category and min_clicks (clicks in the last 30 days). "post_links": one post\'s links (post is required). Inputs that belong to another kind are ignored; orderby must be one of the kind\'s own columns (links: url, post_title, suggestion; domains: domain, count; domain_links: url, post_title; content: post_modified, detection_title, detection_slug, count; post_links: none) and takes that column\'s usual direction when order is left out. A post you may not read is never named: its row stays so the counts are right, with the post and the link blank. Read-only. Answers the page, total, per_page and pages.', 'affibloom' ),
			Category::Content,
			Toolset::Main,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'kind'         => array(
						'type'        => 'string',
						'enum'        => array_keys( OpportunityQueryBuilder::KINDS ),
						'default'     => 'links',
						'description' => __( 'Which list.', 'affibloom' ),
					),
					'search'       => array(
						'type'        => 'string',
						'maxLength'   => 200,
						'description' => __( 'Part of an address, domain, anchor or post title (as the list searches); spaces match anything.', 'affibloom' ),
					),
					'orderby'      => array(
						'type' => 'string',
						'enum' => $sorts,
					),
					'order'        => array(
						'type' => 'string',
						'enum' => array( 'asc', 'desc' ),
					),
					'page'         => Schemas::page(),
					'product'      => $id + array( 'description' => __( 'Links only: the suggested product, by id.', 'affibloom' ) ),
					'domain'       => array(
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 253,
						'pattern'     => '^[a-z0-9.-]+$',
						'description' => __( 'The domain, lower case. Required for domain_links.', 'affibloom' ),
					),
					'post'         => $id + array( 'description' => __( 'The post, by id. Required for post_links.', 'affibloom' ) ),
					'show'         => array(
						'type' => 'string',
						'enum' => array( 'all', 'unmonetized' ),
					),
					'content_type' => array(
						'type' => 'string',
						'enum' => array( 'post', 'page' ),
					),
					'category'     => $id + array( 'description' => __( 'Content only: a category, by id.', 'affibloom' ) ),
					'min_clicks'   => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => __( 'Content only: posts whose links drew at least this many clicks in the last 30 days.', 'affibloom' ),
					),
				),
			),
			Schemas::page_of(
				array(
					'type'       => 'object',
					'properties' => array(
						'row_id'            => $int,
						'post_id'           => $int,
						'post_title'        => $text,
						'post_url'          => $text,
						'title'             => $text,
						'url'               => $text,
						'anchor'            => $text,
						'suggested_product' => $product,
						'domain'            => $text,
						'count'             => $int,
						'has_opportunities' => $bool,
						'modified'          => $text,
						'links'             => $int,
						'monetized'         => $int,
						'type'              => $text,
						'tied'              => $bool,
						'monetized_with'    => $product,
					),
				),
				'items',
				array( 'kind' => $text )
			),
			Permissions::products(),
			function ( array $input ): array {
				return $this->opportunities( $input );
			},
			array(
				'rest:GET /opportunities/links',
				'rest:GET /opportunities/domains',
				'rest:GET /opportunities/domains/(?P<domain>[a-z0-9.-]+)/links',
				'rest:GET /opportunities/content',
				'rest:GET /opportunities/posts/(?P<post>\d+)/links',
				'ext:Api::opportunity_dismissed',
			)
		);
	}

	/**
	 * The list-posts-using-affibloom ability.
	 */
	private function list_posts_using_affibloom(): Ability {
		$text = array( 'type' => 'string' );

		return new Ability(
			'affibloom/list-posts-using-affibloom',
			__( 'List the posts that use Affibloom', 'affibloom' ),
			__( 'Lists the posts, pages and other content whose Affibloom boxes, displays or product links would stop drawing if Affibloom\'s data were removed (the Uninstall card\'s list), newest first, per_page 1 to 50 (default 10). Each item answers its id, type, status, title, address and edit_url. Any post is listed, drafts, private posts and other authors\' posts included; for a post you may not read, the title and address are blank (its row stays, so the counts and paging are right), and edit_url is blank unless you may edit it. Read-only. Answers the page, total, per_page and pages.', 'affibloom' ),
			Category::Content,
			Toolset::Main,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => Schemas::paging( 10, 50 ),
			),
			Schemas::page_of(
				array(
					'type'       => 'object',
					'properties' => array(
						'id'       => array( 'type' => 'integer' ),
						'title'    => $text,
						'type'     => $text,
						'status'   => $text,
						'edit_url' => $text,
						'url'      => $text,
					),
					'required'   => array( 'id', 'title', 'type', 'status', 'edit_url', 'url' ),
				)
			),
			Permissions::products(),
			function ( array $input ): array {
				return $this->posts_using( $input );
			}
		);
	}

	/**
	 * What list-posts-using-affibloom answers.
	 *
	 * @param array<string, mixed> $input The validated input.
	 * @return array<string, mixed>
	 */
	private function posts_using( array $input ): array {
		$per_page = min( 50, max( 1, is_int( $input['per_page'] ?? null ) ? $input['per_page'] : 10 ) );
		$page     = max( 1, is_int( $input['page'] ?? null ) ? $input['page'] : 1 );
		$found    = ( $this->posts )()->page( ( $page - 1 ) * $per_page, $per_page );
		$items    = array();

		foreach ( $found['ids'] as $id ) {
			// A post the user cannot read is never named: its row stays, its status and type stay (the counts and the
			// paging are about them), its title and address go.
			$read    = HostAccess::can_read( $id );
			$items[] = array(
				'id'       => $id,
				'title'    => $read ? (string) get_the_title( $id ) : '',
				'type'     => (string) get_post_type( $id ),
				'status'   => (string) get_post_status( $id ),
				'edit_url' => current_user_can( 'edit_post', $id ) ? (string) get_edit_post_link( $id, 'raw' ) : '',
				'url'      => $read ? (string) get_permalink( $id ) : '',
			);
		}

		return array(
			'items'    => $items,
			'total'    => $found['total'],
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => max( 1, (int) ceil( $found['total'] / $per_page ) ),
		);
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
		if ( null === $this->inspector ) {
			throw Errors::invalid_input( __( 'Post links are not available.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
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
		if ( null === $this->cloak ) {
			throw Errors::invalid_input( __( 'Cloaked links are not available.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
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

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.Missing -- the Errors factories build the AbilityFailure the tag names.
	/**
	 * What list-opportunities answers.
	 *
	 * The schema cannot say "domain is required for domain_links" without a root oneOf (clients drop such tools), so it is
	 * checked here, and answered as a 400.
	 *
	 * @param array<string, mixed> $input The validated input.
	 * @return array<string, mixed>
	 * @throws AbilityFailure When the input does not name what the kind needs (400), or a post is not readable (403).
	 */
	private function opportunities( array $input ): array {
		$text    = static fn( string $key ): string => is_string( $input[ $key ] ?? null ) ? $input[ $key ] : '';
		$whole   = static fn( string $key ): int => max( 0, (int) ( $input[ $key ] ?? 0 ) );
		$asked   = '' !== $text( 'kind' ) ? $text( 'kind' ) : 'links';
		$kind    = OpportunityQueryBuilder::KINDS[ $asked ] ?? OpportunityQuery::LINKS;
		$domain  = strtolower( trim( $text( 'domain' ) ) );
		$post    = $whole( 'post' );
		$orderby = $text( 'orderby' );
		$order   = $text( 'order' );
		$columns = OpportunityQuery::COLUMNS[ $kind ];

		if ( OpportunityQuery::DOMAIN_LINKS === $kind && '' === $domain ) {
			throw Errors::invalid_input( __( 'The domain_links list needs a domain.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}
		if ( OpportunityQuery::POST_LINKS === $kind ) {
			if ( $post < 1 ) {
				throw Errors::invalid_input( __( 'The post_links list needs a post.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
			}
			if ( ! HostAccess::can_read( $post ) ) {
				throw Errors::forbidden( __( 'You cannot view this post.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
			}
		}
		if ( '' !== $orderby && ! isset( $columns[ $orderby ] ) ) {
			/* translators: %s: the columns this list sorts by, or "none". */
			throw Errors::invalid_input( sprintf( __( 'This list cannot be sorted by that column. It sorts by: %s.', 'affibloom' ), array() === $columns ? __( 'none', 'affibloom' ) : implode( ', ', array_keys( $columns ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}
		if ( '' !== $orderby && '' === $order ) {
			$order = $columns[ $orderby ];
		}

		$builder = ( $this->opportunities )();
		$query   = OpportunityQueryBuilder::query( $kind, sanitize_text_field( $text( 'search' ) ), $orderby, $order, max( 1, $whole( 'page' ) ), $whole( 'product' ) );
		$filter  = OpportunityQueryBuilder::filter( $text( 'show' ), $text( 'content_type' ), $whole( 'category' ), $whole( 'min_clicks' ) );
		$page    = $builder->page( $query, $domain, $filter, $post, ( $this->now )() );

		return array(
			'kind'     => $asked,
			'items'    => self::unnamed( $builder->rows( $page, $kind ), $kind ),
			'total'    => $page->total,
			'page'     => $page->current(),
			'per_page' => $page->per_page,
			'pages'    => $page->pages(),
		);
	}

	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.Missing

	/**
	 * Rows with the post and the link blank where the acting user cannot read the post. The row stays, so the counts and the
	 * paging stay right. Only the Link, Detected Links and Content lists can reach such a post today (the others list
	 * published posts only), but the rule does not depend on that.
	 *
	 * @param list<array<string, mixed>> $rows The rows.
	 * @param string                     $kind OpportunityQuery's kind.
	 * @return list<array<string, mixed>>
	 */
	private static function unnamed( array $rows, string $kind ): array {
		$blank = match ( $kind ) {
			OpportunityQuery::LINKS        => array( 'post_title', 'url', 'anchor' ),
			OpportunityQuery::CONTENT      => array( 'title', 'url' ),
			OpportunityQuery::DOMAIN_LINKS, OpportunityQuery::POST_LINKS => array( 'post_title', 'post_url', 'url', 'anchor' ),
			default                        => array(),
		};
		$read = array();
		foreach ( $rows as $i => $row ) {
			$post = is_int( $row['post_id'] ?? null ) ? $row['post_id'] : 0;
			if ( array() === $blank || $post < 1 ) {
				continue;
			}
			$read[ $post ] ??= HostAccess::can_read( $post );
			if ( ! $read[ $post ] ) {
				foreach ( $blank as $key ) {
					$rows[ $i ][ $key ] = '';
				}
			}
		}

		return $rows;
	}
}
