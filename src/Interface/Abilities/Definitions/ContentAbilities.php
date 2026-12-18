<?php
/**
 * The abilities that read where Affibloom stands in the site's content.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Opportunities\OpportunityQueryBuilder;
use Affibloom\Application\Uninstall\PostsUsingAffibloom;
use Affibloom\Domain\Opportunity\OpportunityQuery;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\HiddenHosts;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Schemas;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Interface\HostAccess;
use Affibloom\Interface\Preview\HostNotReadable;
use Affibloom\Interface\Preview\LocationPreviewBuilder;
use Closure;

/**
 * Reading Affibloom in the content (Phase A design 5.6; Tasks AG13, AG17, AG19): a link in its paragraph, or a display, as the
 * Locations tab previews it, the lists of the Opportunities screen, and the posts that use Affibloom. A post the acting user may
 * not read is left out of the two lists whole (Phase A fix round 1), so no title can be probed through them.
 */
final class ContentAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): LocationPreviewBuilder  $preview       Builds the preview when an ability runs.
	 * @param Closure(): OpportunityQueryBuilder $opportunities Builds the Opportunities lists when an ability runs.
	 * @param Closure(): int                     $now           Now, as a Unix time.
	 * @param Closure(): PostsUsingAffibloom     $posts         Builds the list of posts that use Affibloom when an ability runs.
	 * @param Closure(): HiddenHosts             $hidden        Builds the set of posts the acting user may not read when an ability runs.
	 */
	public function __construct( private Closure $preview, private Closure $opportunities, private Closure $now, private Closure $posts, private Closure $hidden ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->preview_location(), $this->list_opportunities(), $this->list_posts_using_affibloom() );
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
			__( 'Lists what the Opportunities screen lists, 10 a page. kind "links" (the default): untied links to a domain a product covers, each with the post it is in, its address and anchor, and the product that could monetize it (dismissed ones are left out). "domains": linked domains with how many links each has and whether a product could monetize them. "domain_links": the links to one domain (domain is required). "content": posts with their link counts, filterable by show (all or unmonetized), content_type (post or page), category and min_clicks (clicks in the last 30 days). "post_links": one post\'s links (post is required). Inputs that belong to another kind are ignored; orderby must be one of the kind\'s own columns (links: url, post_title, suggestion; domains: domain, count; domain_links: url, post_title; content: post_modified, detection_title, detection_slug, count; post_links: none) and takes that column\'s usual direction when order is left out. A post you may not read is left out of every list (rows, total, search, sort and domain counts), and post_links for one is refused (403); if too many posts are unreadable to leave out, the list is refused (403). Read-only. Answers the page, total, per_page and pages.', 'affibloom' ),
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
			__( 'Lists the posts, pages and other content whose Affibloom boxes, displays or product links would stop drawing if Affibloom\'s data were removed (the Uninstall card\'s list), newest first, per_page 1 to 50 (default 10). Each item answers its id, type, status, title, address and edit_url. Drafts and private posts are listed only if you may read them: a post you may not read is left out, with the counts and paging (if too many are unreadable to leave out, the list is refused with a 403). edit_url is blank unless you may edit it. Read-only. Answers the page, total, per_page and pages.', 'affibloom' ),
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
		// A post the user cannot read is not listed, counted or paged: the index leaves it out whole.
		$found = ( $this->posts )()->page( ( $page - 1 ) * $per_page, $per_page, ( $this->hidden )()->ids() );
		$items = array();

		foreach ( $found['ids'] as $id ) {
			$items[] = array(
				'id'       => $id,
				'title'    => (string) get_the_title( $id ),
				'type'     => (string) get_post_type( $id ),
				'status'   => (string) get_post_status( $id ),
				'edit_url' => current_user_can( 'edit_post', $id ) ? (string) get_edit_post_link( $id, 'raw' ) : '',
				'url'      => (string) get_permalink( $id ),
			);
		}
		// The second layer: a post the user cannot read has nothing but its ID listed, whatever the query left in.
		$items = self::unnamed( $items, array( 'title', 'type', 'status', 'url' ) );

		return array(
			'items'    => $items,
			'total'    => $found['total'],
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => max( 1, (int) ceil( $found['total'] / $per_page ) ),
		);
	}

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
		// A post the user may not read is left out of the query itself, so it cannot be found by search, sort or count.
		// The list of one post was checked up front. The Content list shows published posts only, so only those can matter there.
		$hidden = OpportunityQuery::POST_LINKS === $kind ? array() : ( $this->hidden )()->ids( OpportunityQuery::CONTENT === $kind );
		$query  = OpportunityQueryBuilder::query( $kind, sanitize_text_field( $text( 'search' ) ), $orderby, $order, max( 1, $whole( 'page' ) ), $whole( 'product' ), $hidden );
		$filter = OpportunityQueryBuilder::filter( $text( 'show' ), $text( 'content_type' ), $whole( 'category' ), $whole( 'min_clicks' ) );
		$page   = $builder->page( $query, $domain, $filter, $post, ( $this->now )() );

		// The second layer: the query leaves out the posts it knows the user cannot read, and a row for any other post the
		// user cannot read (a published post on unusual rules, or whatever a plugin's capability filter decides) is blanked.
		$rows = self::unnamed(
			$builder->rows( $page, $kind ),
			match ( $kind ) {
				OpportunityQuery::CONTENT                                    => array( 'title', 'url', 'modified' ),
				OpportunityQuery::DOMAIN_LINKS, OpportunityQuery::POST_LINKS => array(
					'post_title',
					'post_url',
					'url',
					'anchor',
					'monetized_with' => 'name',
				),
				default                                                      => array(
					'post_title',
					'url',
					'anchor',
					'suggested_product' => 'name',
				),
			}
		);

		return array(
			'kind'     => $asked,
			'items'    => $rows,
			'total'    => $page->total,
			'page'     => $page->current(),
			'per_page' => $page->per_page,
			'pages'    => $page->pages(),
		);
	}

	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.Missing

	/**
	 * Rows with what describes an unreadable post blanked: the row, its IDs and its counts stay, so the paging stays right.
	 *
	 * @param list<array<string, mixed>> $rows   The rows; those with a `post_id` are checked.
	 * @param array<int|string, string>  $fields What to blank: a key blanks that field; a key => name blanks that name inside the field's array.
	 * @return list<array<string, mixed>>
	 */
	private static function unnamed( array $rows, array $fields ): array {
		$read = array();
		foreach ( $rows as $i => $row ) {
			$post = (int) ( $row['post_id'] ?? $row['id'] ?? 0 );
			if ( $post < 1 ) {
				continue;
			}
			$read[ $post ] ??= HostAccess::can_read( $post );
			if ( $read[ $post ] ) {
				continue;
			}
			foreach ( $fields as $key => $name ) {
				if ( is_int( $key ) ) {
					$rows[ $i ][ $name ] = '';
				} elseif ( is_array( $row[ $key ] ?? null ) ) {
					$rows[ $i ][ $key ][ $name ] = '';
				}
			}
		}

		return $rows;
	}
}
