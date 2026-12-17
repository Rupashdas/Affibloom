<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG5: the list and a group's page as plain arrays, for the abilities (and any other reader).
 */
final class GroupServiceReadTest extends TestCase {

	private InMemoryGroupRepository $groups;
	private InMemoryProductRepository $products;

	protected function setUp(): void {
		parent::setUp();
		$this->groups   = new InMemoryGroupRepository();
		$this->products = new InMemoryProductRepository();
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text ): string => htmlspecialchars_decode( $text, ENT_QUOTES ) );
	}

	private function service(): GroupService {
		return new GroupService( $this->groups, $this->products );
	}

	private function product( string $name ): int {
		return (int) $this->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://www.example.com/' . strtolower( $name ) ), Settings::from_array( array() ) ) )->id;
	}

	public function test_listing_answers_the_page_with_decoded_names_and_the_paging(): void {
		$this->groups->groups[1] = new \Affibloom\Domain\Group\Group( 1, 'Shoes &amp; Socks', 'shoes-socks', 'Warm.', 3 );
		$this->groups->groups[2] = new \Affibloom\Domain\Group\Group( 2, 'Hats', 'hats', '', 0 );

		$answer = $this->service()->listing( SearchTerm::from_input( '' ), 1, 1 );

		$this->assertSame( array( 'items', 'total', 'page', 'per_page', 'pages' ), array_keys( $answer ) );
		$this->assertSame(
			array(
				array(
					'id'          => 2,
					'name'        => 'Hats',
					'slug'        => 'hats',
					'description' => '',
					'count'       => 0,
				),
			),
			$answer['items']
		);
		$this->assertSame( array( 2, 1, 1, 2 ), array( $answer['total'], $answer['page'], $answer['per_page'], $answer['pages'] ) );

		$second = $this->service()->listing( SearchTerm::from_input( '' ), 2, 1 );
		$this->assertSame( 'Shoes & Socks', $second['items'][0]['name'] );
		$this->assertSame( 3, $second['items'][0]['count'] );
	}

	public function test_detail_of_an_unknown_group_is_none(): void {
		$this->assertNull( $this->service()->detail( 99, 1 ) );
		$this->assertNull( $this->service()->detail( 0, 1 ) );
	}

	public function test_detail_lists_ten_members_a_page_in_display_order(): void {
		$group = $this->service()->create( 'Shoes', 'For running.' );
		$ids   = array();
		for ( $i = 1; $i <= 12; $i++ ) {
			$ids[] = $this->product( 'P' . $i );
			$this->service()->add( $group->id, $ids[ $i - 1 ] );
		}
		$this->service()->reorder( $group->id, array( $ids[11] ) );

		$first = $this->service()->detail( $group->id, 1 );

		$this->assertSame( array( 'group', 'products', 'total', 'page', 'per_page', 'pages' ), array_keys( $first ) );
		$this->assertSame(
			array(
				'id'          => $group->id,
				'name'        => 'Shoes',
				'slug'        => 'shoes',
				'description' => 'For running.',
				'count'       => 12,
			),
			$first['group']
		);
		$this->assertSame( array( 12, 1, 10, 2 ), array( $first['total'], $first['page'], $first['per_page'], $first['pages'] ) );
		$this->assertCount( 10, $first['products'] );
		$this->assertSame( array( 'id', 'name', 'url', 'image_url', 'position' ), array_keys( $first['products'][0] ) );
		$this->assertSame( array( $ids[11], 1, 'P12', 'https://www.example.com/p12' ), array( $first['products'][0]['id'], $first['products'][0]['position'], $first['products'][0]['name'], $first['products'][0]['url'] ) );

		$second = $this->service()->detail( $group->id, 2 );
		$this->assertSame( array( 11, 12 ), array_column( $second['products'], 'position' ) );
		$this->assertSame( array( $ids[9], $ids[10] ), array_column( $second['products'], 'id' ) );
	}

	public function test_detail_keeps_a_page_past_the_end_on_the_last_page(): void {
		$group = $this->service()->create( 'Shoes', '' );
		$this->service()->add( $group->id, $this->product( 'One' ) );

		$answer = $this->service()->detail( $group->id, 9 );

		$this->assertSame( 1, $answer['page'] );
		$this->assertCount( 1, $answer['products'] );
	}

	public function test_detail_of_an_empty_group_has_one_empty_page(): void {
		$group = $this->service()->create( 'Empty', '' );

		$answer = $this->service()->detail( $group->id, 1 );

		$this->assertSame( array(), $answer['products'] );
		$this->assertSame( array( 0, 1, 1 ), array( $answer['total'], $answer['page'], $answer['pages'] ) );
	}

	public function test_detail_batches_the_member_reads(): void {
		$group = $this->service()->create( 'Shoes', '' );
		$one   = $this->product( 'One' );
		$this->service()->add( $group->id, $one );

		$this->service()->detail( $group->id, 1 );

		$this->assertSame( array( array( $one ) ), $this->products->primed );
	}
}
