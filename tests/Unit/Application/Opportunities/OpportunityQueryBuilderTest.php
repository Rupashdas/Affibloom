<?php
namespace Affibloom\Tests\Unit\Application\Opportunities;

use Affibloom\Application\Opportunities\OpportunityQueryBuilder;
use Affibloom\Application\Opportunities\OpportunityService;
use Affibloom\Domain\LinkIndex\DisplayType;
use Affibloom\Domain\LinkIndex\ProductLocation;
use Affibloom\Domain\Opportunity\ContentFilter;
use Affibloom\Domain\Opportunity\DetectedLink;
use Affibloom\Domain\Opportunity\DomainCount;
use Affibloom\Domain\Opportunity\Opportunity;
use Affibloom\Domain\Opportunity\OpportunityPage;
use Affibloom\Domain\Opportunity\OpportunityQuery;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG17: the one place the Opportunities lists are chosen and shaped.
 */
final class OpportunityQueryBuilderTest extends TestCase {

	public function test_the_abilitys_names_map_to_the_lists(): void {
		$this->assertSame(
			array(
				'links'        => 'links',
				'domains'      => 'domains',
				'domain_links' => 'domain',
				'content'      => 'content',
				'post_links'   => 'post',
			),
			OpportunityQueryBuilder::KINDS
		);
	}

	public function test_each_kind_reads_its_own_list_and_the_default_is_links(): void {
		$repo = $this->createMock( OpportunityRepository::class );
		$repo->expects( $this->once() )->method( 'domain_links' )->with( 'shop.test' )->willReturn( new OpportunityPage( array(), 0, 1 ) );
		$repo->expects( $this->once() )->method( 'post_links' )->with( 7 )->willReturn( new OpportunityPage( array(), 0, 1 ) );
		$repo->expects( $this->once() )->method( 'content' )->willReturn( new OpportunityPage( array(), 0, 1 ) );
		$repo->expects( $this->once() )->method( 'domains' )->willReturn( new OpportunityPage( array(), 0, 1 ) );
		$repo->expects( $this->once() )->method( 'links' )->willReturn( new OpportunityPage( array(), 0, 1 ) );
		$builder = new OpportunityQueryBuilder( new OpportunityService( $repo, new InMemoryLinkLocations() ) );

		foreach ( array( 'domain', 'post', 'content', 'domains', 'nonsense' ) as $kind ) {
			$builder->page( OpportunityQueryBuilder::query( $kind, '', '', '', 1 ), ' Shop.test ', new ContentFilter(), 7, 1767225600 );
		}
	}

	public function test_rows_are_plain_data_for_each_list(): void {
		$builder = new OpportunityQueryBuilder( new OpportunityService( $this->createStub( OpportunityRepository::class ), new InMemoryLinkLocations() ) );
		$place   = new ProductLocation( 4, DisplayType::TEXT, 'https://shop.test/a', null );

		$links = $builder->rows( new OpportunityPage( array( new Opportunity( $place, 'shop.test', 7, 'Post', 'https://site.test/p', 5, 'Prod' ) ), 1, 1 ), OpportunityQuery::LINKS );
		$this->assertSame(
			array(
				'row_id'            => 4,
				'post_id'           => 7,
				'post_title'        => 'Post',
				'url'               => 'https://shop.test/a',
				'anchor'            => '',
				'suggested_product' => array(
					'id'   => 5,
					'name' => 'Prod',
				),
			),
			$links[0]
		);

		$domains = $builder->rows( new OpportunityPage( array( new DomainCount( 'shop.test', 3, 'Prod' ), new DomainCount( 'x.test', 1, '' ) ), 2, 1 ), OpportunityQuery::DOMAINS );
		$this->assertSame(
			array(
				'domain'            => 'shop.test',
				'count'             => 3,
				'has_opportunities' => true,
			),
			$domains[0]
		);
		$this->assertFalse( $domains[1]['has_opportunities'] );

		$detected = $builder->rows( new OpportunityPage( array( new DetectedLink( $place, 7, 'Post', 'https://site.test/p', true, 'shop.test', 5, 'Prod' ) ), 1, 1 ), OpportunityQuery::POST_LINKS );
		$this->assertSame(
			array(
				'id'   => 5,
				'name' => 'Prod',
			),
			$detected[0]['monetized_with']
		);
		$this->assertSame( 'text', $detected[0]['type'] );
		$this->assertTrue( $detected[0]['tied'] );
	}

	public function test_the_hosts_to_leave_out_ride_on_the_query_and_default_to_none(): void {
		$this->assertSame( array(), OpportunityQueryBuilder::query( OpportunityQuery::LINKS, '', '', '', 1 )->hidden );
		$this->assertSame( array( 8, 9 ), OpportunityQueryBuilder::query( OpportunityQuery::DOMAINS, '', '', '', 1, 0, array( 8, 9 ) )->hidden );
		$this->assertSame( array(), ( new OpportunityQuery() )->hidden );
	}
}
