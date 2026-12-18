<?php
/**
 * What an Opportunities list was asked for, and its page as plain data.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Opportunities;

use Affibloom\Domain\LinkIndex\ProductLocation;
use Affibloom\Domain\Opportunity\ContentFilter;
use Affibloom\Domain\Opportunity\ContentRow;
use Affibloom\Domain\Opportunity\DetectedLink;
use Affibloom\Domain\Opportunity\DomainCount;
use Affibloom\Domain\Opportunity\Opportunity;
use Affibloom\Domain\Opportunity\OpportunityPage;
use Affibloom\Domain\Opportunity\OpportunityQuery;

/**
 * The Opportunities screen, its REST routes, the Content export and the list-opportunities ability read a request the same
 * way (Phase A, Task AG17): an unknown list is Link Opportunities, only that list has the product filter, a sort the list
 * does not have is no sort, and each list is read through the one service call that belongs to it.
 */
final class OpportunityQueryBuilder {

	/** The ability's names for the lists, and the list each one reads. */
	public const KINDS = array(
		'links'        => OpportunityQuery::LINKS,
		'domains'      => OpportunityQuery::DOMAINS,
		'domain_links' => OpportunityQuery::DOMAIN_LINKS,
		'content'      => OpportunityQuery::CONTENT,
		'post_links'   => OpportunityQuery::POST_LINKS,
	);

	/**
	 * Builds the builder.
	 *
	 * @param OpportunityService $opportunities The lists.
	 */
	public function __construct( private OpportunityService $opportunities ) {}

	/**
	 * The list a request asks for.
	 *
	 * @param string          $kind    Which list (OpportunityQuery's constants).
	 * @param string          $search  The search.
	 * @param string          $orderby The sort column.
	 * @param string          $order   The direction.
	 * @param int             $page    The page.
	 * @param int             $product The "Filter by Link" product, 0 for none.
	 * @param array<int, int> $hidden Host posts to leave out of the list (the agent abilities pass the ones the user may not read).
	 */
	public static function query( string $kind, string $search, string $orderby, string $order, int $page, int $product = 0, array $hidden = array() ): OpportunityQuery {
		$kind = isset( OpportunityQuery::COLUMNS[ $kind ] ) ? $kind : OpportunityQuery::LINKS;

		return new OpportunityQuery( trim( $search ), $orderby, $order, max( 1, $page ), OpportunityQuery::LINKS === $kind ? max( 0, $product ) : 0, $kind, array_values( array_unique( array_map( 'intval', $hidden ) ) ) );
	}

	/**
	 * Content's filter bar from a request's values.
	 *
	 * @param string $show       Show.
	 * @param string $post_type  Post type.
	 * @param int    $category   Category.
	 * @param int    $min_clicks Min link clicks.
	 */
	public static function filter( string $show, string $post_type, int $category, int $min_clicks ): ContentFilter {
		return new ContentFilter( $show, $post_type, $category, $min_clicks );
	}

	/**
	 * A list's page, as the screen and the route draw it.
	 *
	 * @param OpportunityQuery $query  The list.
	 * @param string           $domain Detected Links' domain.
	 * @param ContentFilter    $filter Content's filter bar.
	 * @param int              $post   A post's links' post.
	 * @param int              $now    Now, as a Unix time.
	 */
	public function page( OpportunityQuery $query, string $domain, ContentFilter $filter, int $post, int $now ): OpportunityPage {
		return match ( $query->kind ) {
			OpportunityQuery::POST_LINKS   => $this->opportunities->post_links( $post, $query ),
			OpportunityQuery::DOMAINS      => $this->opportunities->domains( $query ),
			OpportunityQuery::DOMAIN_LINKS => $this->opportunities->domain_links( $domain, $query ),
			OpportunityQuery::CONTENT      => $this->opportunities->content( $query, $filter, $now ),
			default                        => $this->opportunities->links( $query ),
		};
	}

	/**
	 * A page's rows as plain data, for an agent.
	 *
	 * Link Opportunities: row_id, post_id, post_title, url, anchor and suggested_product (id and name). Domains: domain,
	 * count, has_opportunities. Content: post_id, title, url, modified, links, monetized. A domain's or a post's links:
	 * row_id, post_id, post_title, post_url, url, anchor, type (text, image or a display), tied, and monetized_with (the
	 * product it was assigned, or null).
	 *
	 * @param OpportunityPage $page The page.
	 * @param string          $kind OpportunityQuery's kind the page was read for.
	 * @return list<array<string, mixed>>
	 */
	public function rows( OpportunityPage $page, string $kind ): array {
		$rows = array();
		foreach ( $page->items as $item ) {
			$row = match ( $kind ) {
				OpportunityQuery::DOMAINS                                  => $item instanceof DomainCount ? self::domain( $item ) : null,
				OpportunityQuery::CONTENT                                  => $item instanceof ContentRow ? self::content( $item ) : null,
				OpportunityQuery::DOMAIN_LINKS, OpportunityQuery::POST_LINKS => $item instanceof DetectedLink ? self::detected( $item ) : null,
				default                                                    => $item instanceof Opportunity ? self::opportunity( $item ) : null,
			};
			if ( null !== $row ) {
				$rows[] = $row;
			}
		}

		return $rows;
	}

	/**
	 * One Link Opportunity.
	 *
	 * @param Opportunity $item The row.
	 * @return array<string, mixed>
	 */
	private static function opportunity( Opportunity $item ): array {
		return array(
			'row_id'            => $item->place->id,
			'post_id'           => $item->host_id,
			'post_title'        => $item->host_title,
			'url'               => $item->place->url,
			'anchor'            => $item->place->anchor_text ?? '',
			'suggested_product' => array(
				'id'   => $item->product_id,
				'name' => $item->product_name,
			),
		);
	}

	/**
	 * One Domain Opportunity.
	 *
	 * @param DomainCount $item The row.
	 * @return array<string, mixed>
	 */
	private static function domain( DomainCount $item ): array {
		return array(
			'domain'            => $item->domain,
			'count'             => $item->links,
			'has_opportunities' => $item->has_opportunities(),
		);
	}

	/**
	 * One Content Opportunity.
	 *
	 * @param ContentRow $item The row.
	 * @return array<string, mixed>
	 */
	private static function content( ContentRow $item ): array {
		return array(
			'post_id'   => $item->host_id,
			'title'     => $item->title,
			'url'       => $item->url,
			'modified'  => $item->modified,
			'links'     => $item->links,
			'monetized' => $item->monetized,
		);
	}

	/**
	 * One link of a domain's or a post's list.
	 *
	 * @param DetectedLink $link The link.
	 * @return array<string, mixed>
	 */
	private static function detected( DetectedLink $link ): array {
		return array(
			'row_id'         => $link->place->id,
			'post_id'        => $link->host_id,
			'post_title'     => $link->host_title,
			'post_url'       => $link->host_url,
			'url'            => $link->place->url,
			'anchor'         => $link->place->anchor_text ?? '',
			'type'           => self::type( $link->place ),
			'tied'           => $link->tied,
			'monetized_with' => $link->assigned > 0 ?
				array(
					'id'   => $link->assigned,
					'name' => $link->assigned_name,
				) : null,
		);
	}

	/**
	 * A link's type as the lists name it.
	 *
	 * @param ProductLocation $place The link.
	 */
	private static function type( ProductLocation $place ): string {
		return $place->kind();
	}
}
