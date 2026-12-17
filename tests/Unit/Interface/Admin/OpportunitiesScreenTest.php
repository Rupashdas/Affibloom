<?php
namespace Affibloom\Tests\Unit\Interface\Admin;

use Affibloom\Domain\Opportunity\ContentFilter;
use Affibloom\Domain\Opportunity\OpportunityQuery;
use Affibloom\Interface\Admin\OpportunitiesScreen;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG17: what the Opportunities screen (and the routes, which call the same two statics) make of a request,
 * pinned before the logic moved into OpportunityQueryBuilder.
 */
final class OpportunitiesScreenTest extends TestCase {

	public function test_query_falls_back_to_links(): void {
		$query = OpportunitiesScreen::query( 'nonsense', '  shoes  ', '', '', 0 );

		$this->assertSame( OpportunityQuery::LINKS, $query->kind );
		$this->assertSame( 'shoes', $query->search );
		$this->assertSame( 1, $query->page );
		foreach ( array( 'links', 'domains', 'domain', 'content', 'post' ) as $kind ) {
			$this->assertSame( $kind, OpportunitiesScreen::query( $kind, '', '', '', 3 )->kind );
		}
	}

	public function test_the_product_filter_applies_to_links_only(): void {
		$this->assertSame( 7, OpportunitiesScreen::query( 'links', '', '', '', 1, 7 )->product );
		$this->assertSame( 0, OpportunitiesScreen::query( 'links', '', '', '', 1, -4 )->product );
		foreach ( array( 'domains', 'domain', 'content', 'post' ) as $kind ) {
			$this->assertSame( 0, OpportunitiesScreen::query( $kind, '', '', '', 1, 7 )->product );
		}
	}

	public function test_orderby_and_order_are_cleaned(): void {
		$sorted = OpportunitiesScreen::query( 'domains', '', 'count', 'desc', 1 );
		$this->assertSame( array( 'count', 'desc' ), array( $sorted->orderby, $sorted->order ) );

		foreach ( array( array( 'url', 'desc' ), array( 'count', 'sideways' ), array( 'count', '' ), array( '', 'asc' ) ) as $case ) {
			$query = OpportunitiesScreen::query( 'domains', '', $case[0], $case[1], 1 );
			$this->assertSame( array( '', '' ), array( $query->orderby, $query->order ), implode( '/', $case ) );
		}
	}

	public function test_content_filter_defaults(): void {
		$default = OpportunitiesScreen::filter( '', '', 0, 0 );
		$this->assertSame( array( ContentFilter::ALL, '', 0, 0 ), array( $default->show, $default->post_type, $default->category, $default->min_clicks ) );

		$odd = OpportunitiesScreen::filter( 'weird', 'attachment', -3, -1 );
		$this->assertSame( array( ContentFilter::ALL, '', 0, 0 ), array( $odd->show, $odd->post_type, $odd->category, $odd->min_clicks ) );

		$set = OpportunitiesScreen::filter( 'unmonetized', 'page', 4, 9 );
		$this->assertSame( array( ContentFilter::UNMONETIZED, 'page', 4, 9 ), array( $set->show, $set->post_type, $set->category, $set->min_clicks ) );
	}
}
