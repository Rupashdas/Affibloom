<?php
namespace Affibloom\Tests\Unit\Extension;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Extension\GroupAccess;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use InvalidArgumentException;

/**
 * Phase A, Task AG34: what the Extension API's `set_group_members` does, pinned before it moved into GroupService. The one
 * intended change is the last test: a refused call leaves the group as it was.
 */
final class GroupAccessSetMembersTest extends TestCase {

	private InMemoryGroupRepository $groups;
	private InMemoryProductRepository $products;

	protected function setUp(): void {
		parent::setUp();
		$this->groups   = new InMemoryGroupRepository();
		$this->products = new InMemoryProductRepository();
		Functions\when( 'esc_html' )->returnArg();
	}

	private function access(): GroupAccess {
		return new GroupAccess( new GroupService( $this->groups, $this->products ) );
	}

	private function product( string $name ): int {
		return (int) $this->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://www.example.com/' . strtolower( $name ) ), Settings::from_array( array() ) ) )->id;
	}

	private function refusal( int $id, array $products ): string {
		try {
			$this->access()->set_members( $id, $products );
		} catch ( InvalidArgumentException $refused ) {
			return $refused->getMessage();
		}
		$this->fail( 'The call should have been refused.' );
	}

	public function test_missing_products_are_added_others_taken_out_and_the_order_is_the_one_sent(): void {
		$a  = $this->product( 'A' );
		$b  = $this->product( 'B' );
		$c  = $this->product( 'C' );
		$id = $this->access()->create( 'Best', '' );

		$this->access()->set_members( $id, array( $b, $a ) );
		$this->assertSame( array( $b, $a ), $this->access()->members( $id ) );

		$this->access()->set_members( $id, array( $c, $b ) );
		$this->assertSame( array( $c, $b ), $this->access()->members( $id ) );
		$this->assertNotNull( $this->products->get( $a ), 'A product taken out of a group stays.' );

		$this->access()->set_members( $id, array() );
		$this->assertSame( array(), $this->access()->members( $id ) );
	}

	public function test_an_unknown_group_is_refused_with_the_same_words(): void {
		$this->assertSame( 'No group 999, or a product that is not published.', $this->refusal( 999, array() ) );
		$this->assertSame( 'No group 999, or a product that is not published.', $this->refusal( 999, array( $this->product( 'A' ) ) ) );
	}

	public function test_an_unpublished_product_is_refused_with_the_same_words(): void {
		$a  = $this->product( 'A' );
		$id = $this->access()->create( 'Best', '' );

		$this->assertSame( "No group $id, or a product that is not published.", $this->refusal( $id, array( $a, 4242 ) ) );
	}

	public function test_a_refused_call_leaves_the_group_as_it_was(): void {
		$a  = $this->product( 'A' );
		$b  = $this->product( 'B' );
		$id = $this->access()->create( 'Best', '' );
		$this->access()->set_members( $id, array( $a, $b ) );
		$order = $this->groups->saved_order( $id );

		// $a is dropped, $b stays, and 4242 is not published: nothing may change.
		$this->refusal( $id, array( 4242, $b ) );

		$this->assertSame( array( $a, $b ), $this->access()->members( $id ) );
		$this->assertSame( $order, $this->groups->saved_order( $id ) );
	}
}
