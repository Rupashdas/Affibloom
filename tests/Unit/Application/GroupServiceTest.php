<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Domain\InvalidField;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Application\Groups\AlreadyInGroup;
use Affibloom\Application\Groups\GroupInUse;
use Affibloom\Application\Groups\GroupNotFound;
use Affibloom\Application\Groups\NoGroupToAddTo;
use Affibloom\Application\Products\ProductNotFound;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use PHPUnit\Framework\TestCase;

final class GroupServiceTest extends TestCase {
	private InMemoryGroupRepository $groups;
	private InMemoryProductRepository $products;

	protected function setUp(): void {
		parent::setUp();
		$this->groups   = new InMemoryGroupRepository();
		$this->products = new InMemoryProductRepository();
	}

	private function service(): GroupService {
		return new GroupService( $this->groups, $this->products );
	}

	public function test_a_group_is_made_with_a_trimmed_name_and_its_description(): void {
		$group = $this->service()->create( '  Best Shoes ', ' For the court. ' );

		self::assertSame( 'Best Shoes', $group->name );
		self::assertSame( 'For the court.', $group->description );
		self::assertSame( 1, $this->groups->next - 1 );
	}

	public function test_an_empty_name_is_refused_and_nothing_is_made(): void {
		foreach ( array( '', '   ' ) as $name ) {
			try {
				$this->service()->create( $name, 'text' );
				self::fail( 'An empty name must be refused.' );
			} catch ( InvalidField $error ) {
				self::assertSame( 'name', $error->field );
				self::assertSame( 'group_name_required', $error->reason );
			}
		}
		self::assertSame( array(), $this->groups->groups );
	}

	public function test_a_name_another_group_has_is_refused_without_regard_to_case(): void {
		$this->service()->create( 'Best Shoes', '' );

		try {
			$this->service()->create( 'best shoes', '' );
			self::fail( 'A taken name must be refused.' );
		} catch ( InvalidField $error ) {
			self::assertSame( 'name', $error->field );
			self::assertSame( 'group_name_taken', $error->reason );
		}
		self::assertCount( 1, $this->groups->groups );
	}

	public function test_a_group_is_found_by_its_id_and_an_unknown_id_is_none(): void {
		$made = $this->service()->create( 'Best Shoes', '' );

		self::assertSame( 'Best Shoes', $this->service()->get( $made->id )?->name );
		self::assertNull( $this->service()->get( 999 ) );
		self::assertNull( $this->service()->get( 0 ) );
	}

	public function test_the_list_asks_for_ten_a_page_and_never_below_page_one(): void {
		$this->service()->list( SearchTerm::from_input( 'wave  momentum' ), 0 );

		self::assertSame( array( 'wave momentum', 1, 10 ), $this->groups->asked );
	}

	public function test_the_list_is_newest_first(): void {
		$this->service()->create( 'First', '' );
		$this->service()->create( 'Second', '' );

		$page = $this->service()->list( SearchTerm::from_input( '' ), 1 );

		self::assertSame( array( 'Second', 'First' ), array_map( static fn( $group ) => $group->name, $page->items ) );
	}

	private function product( string $name ): int {
		return (int) $this->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://www.example.com/' . strtolower( $name ) ), Settings::from_array( array() ) ) )->id;
	}

	/** @param list<\Affibloom\Domain\Product\Product> $items */
	private function ids( array $items ): array {
		return array_map( static fn( $p ) => (int) $p->id, $items );
	}

	public function test_an_update_keeps_the_slug_and_refuses_another_groups_name(): void {
		$a = $this->service()->create( 'Shoes', '' );
		$b = $this->service()->create( 'Pads', '' );

		$changed = $this->service()->update( $a->id, 'Best Shoes', 'New text' );
		self::assertSame( 'shoes', $changed->slug );
		self::assertSame( 'Best Shoes', $changed->name );
		// Saving a group under its own name is not a clash.
		self::assertSame( 'Pads', $this->service()->update( $b->id, 'Pads', 'x' )->name );

		$this->expectException( InvalidField::class );
		$this->service()->update( $b->id, 'best shoes', '' );
	}

	public function test_updating_or_deleting_an_unknown_group_is_not_found(): void {
		$this->expectException( GroupNotFound::class );
		$this->service()->update( 99, 'X', '' );
	}

	public function test_a_group_with_products_cannot_be_deleted_and_an_empty_one_can(): void {
		$group = $this->service()->create( 'Shoes', '' );
		$this->service()->add( $group->id, $this->product( 'One' ) );

		try {
			$this->service()->delete( $group->id );
			self::fail( 'A group in use must not be deleted.' );
		} catch ( GroupInUse $in_use ) {
			self::assertNotNull( $this->groups->find( $group->id ) );
		}

		$empty = $this->service()->create( 'Empty', '' );
		$this->service()->delete( $empty->id );
		self::assertNull( $this->groups->find( $empty->id ) );
	}

	public function test_a_new_member_comes_last_and_a_member_twice_is_refused(): void {
		$group = $this->service()->create( 'Shoes', '' );
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$this->service()->add( $group->id, $one );
		$this->service()->add( $group->id, $two );

		self::assertSame( array( $one, $two ), $this->ids( $this->service()->members( $group->id ) ) );
		$this->expectException( AlreadyInGroup::class );
		$this->service()->add( $group->id, $one );
	}

	public function test_members_come_in_display_order_and_skip_unpublished(): void {
		$group = $this->service()->create( 'Shoes', '' );
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$this->service()->add( $group->id, $one );
		$this->service()->add( $group->id, $two );
		// A member the product store no longer answers for (not published).
		$this->groups->members[ $group->id ][] = 999;
		$this->service()->reorder( $group->id, array( $two, 999, $one ) );

		self::assertSame( array( $two, $one ), $this->ids( $this->service()->members( $group->id ) ) );
	}

	public function test_reorder_and_remove_change_the_list_not_the_products(): void {
		$group = $this->service()->create( 'Shoes', '' );
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$three = $this->product( 'Three' );
		foreach ( array( $one, $two, $three ) as $id ) {
			$this->service()->add( $group->id, $id );
		}

		$this->service()->reorder( $group->id, array( $three, $one, 999 ) );
		// 999 is no member and is ignored; the member left out comes last.
		self::assertSame( array( $three, $one, $two ), $this->ids( $this->service()->members( $group->id ) ) );

		$this->service()->remove( $group->id, array( $one ) );
		self::assertSame( array( $three, $two ), $this->ids( $this->service()->members( $group->id ) ) );
		self::assertNotNull( $this->products->get( $one ) );
		self::assertSame( 2, $this->service()->get( $group->id )?->count );
	}

	public function test_resolve_takes_ids_and_names_and_makes_new_groups(): void {
		$shoes = $this->service()->create( 'Shoes', '' );

		$ids = $this->service()->resolve( array( $shoes->id, 'shoes', 'Fresh Group', 999, '' ) );

		self::assertSame( $shoes->id, $ids[0] );
		self::assertCount( 2, $ids );
		self::assertSame( 'Fresh Group', $this->groups->find( $ids[1] )?->name );
	}

	public function test_resolve_names_treats_digits_as_a_name_not_an_id(): void {
		$shoes = $this->service()->create( 'Shoes', '' );

		$ids = $this->service()->resolve_names( array( (string) $shoes->id, 'shoes', 'Fresh Group', 'Fresh Group', ' ' ) );

		self::assertCount( 3, $ids );
		self::assertNotContains( $shoes->id, array_slice( $ids, 0, 1 ), 'The name "' . $shoes->id . '" is not group ' . $shoes->id );
		self::assertSame( (string) $shoes->id, $this->groups->find( $ids[0] )?->name );
		self::assertSame( $shoes->id, $ids[1], 'A name that exists is found' );
		self::assertSame( 'Fresh Group', $this->groups->find( $ids[2] )?->name );
	}

	public function test_a_products_groups_become_exactly_the_chosen_ones(): void {
		$a       = $this->service()->create( 'A', '' );
		$b       = $this->service()->create( 'B', '' );
		$product = $this->product( 'One' );
		$other   = $this->product( 'Other' );
		$this->service()->add( $a->id, $other );

		$this->service()->set_for_product( $product, array( $a->id, $b->id ) );
		self::assertSame( array( $other, $product ), $this->ids( $this->service()->members( $a->id ) ) );

		$this->service()->set_for_product( $product, array( $b->id ) );
		self::assertSame( array( $other ), $this->ids( $this->service()->members( $a->id ) ) );
		self::assertSame( array( $other ), $this->groups->saved_order( $a->id ) );
		self::assertSame( array( $product ), $this->ids( $this->service()->members( $b->id ) ) );
	}

	public function test_append_adds_groups_and_keeps_the_ones_a_product_has(): void {
		$a   = $this->service()->create( 'A', '' );
		$b   = $this->service()->create( 'B', '' );
		$one = $this->product( 'One' );
		$two = $this->product( 'Two' );
		$this->service()->add( $a->id, $one );

		$given = $this->service()->append( array( $one, $two, 999 ), array( $b->id ) );

		self::assertSame( 2, $given );
		self::assertSame( array( $one ), $this->ids( $this->service()->members( $a->id ) ) );
		self::assertSame( array( $one, $two ), $this->ids( $this->service()->members( $b->id ) ) );
	}

	/**
	 * F30 R6, R15, D2 (Task DT2): a group display's products by the group's slug, in its order or newest first, the
	 * first `limit`; an unknown slug shows none.
	 */
	public function test_a_group_display_shows_its_products_by_slug(): void {
		$group = $this->service()->create( 'Best Shoes', '' );
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$three = $this->product( 'Three' );
		foreach ( array( $two, $one, $three ) as $id ) {
			$this->service()->add( $group->id, $id );
		}

		self::assertSame( array( $two, $one, $three ), $this->ids( $this->service()->shown( 'best-shoes', null, false ) ) );
		self::assertSame( array( $two, $one ), $this->ids( $this->service()->shown( 'best-shoes', 2, false ) ) );
		self::assertSame( array( $three, $two, $one ), $this->ids( $this->service()->shown( 'best-shoes', null, true ) ) );
		self::assertSame( array(), $this->service()->shown( 'unknown', null, false ) );
	}

	public function test_change_keeps_what_is_not_sent(): void {
		$group = $this->service()->create( 'Shoes', 'Keep me' );

		$renamed = $this->service()->change( $group->id, array( 'name' => 'Best Shoes' ) );
		self::assertSame( 'Best Shoes', $renamed->name );
		self::assertSame( 'Keep me', $renamed->description );

		$described = $this->service()->change( $group->id, array( 'description' => 'New' ) );
		self::assertSame( 'Best Shoes', $described->name );
		self::assertSame( 'New', $described->description );
		self::assertSame( 'shoes', $described->slug );

		$cleared = $this->service()->change( $group->id, array( 'description' => '' ) );
		self::assertSame( '', $cleared->description, 'A description sent empty is cleared.' );
		self::assertSame( 'Best Shoes', $this->service()->change( $group->id, array() )->name );
	}

	public function test_change_refuses_a_blank_or_taken_name_and_an_unknown_group(): void {
		$a = $this->service()->create( 'Shoes', 'Text' );
		$this->service()->create( 'Pads', '' );

		foreach ( array( '  ' => 'group_name_required', 'pads' => 'group_name_taken' ) as $name => $reason ) {
			try {
				$this->service()->change( $a->id, array( 'name' => (string) $name ) );
				self::fail( 'The name must be refused.' );
			} catch ( InvalidField $error ) {
				self::assertSame( $reason, $error->reason );
			}
		}
		self::assertSame( 'Shoes', $this->groups->find( $a->id )?->name );
		$this->expectException( GroupNotFound::class );
		$this->service()->change( 99, array( 'name' => 'X' ) );
	}

	public function test_set_members_adds_removes_and_orders_in_one_call(): void {
		$group = $this->service()->create( 'Shoes', '' );
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$three = $this->product( 'Three' );
		$this->service()->add( $group->id, $one );
		$this->service()->add( $group->id, $two );

		$members = $this->service()->set_members( $group->id, array( $three, $two ) );

		self::assertSame( array( $three, $two ), $members );
		self::assertSame( array( $three, $two ), $this->ids( $this->service()->members( $group->id ) ) );
		self::assertNotNull( $this->products->get( $one ), 'A product taken out stays.' );
		self::assertSame( array(), $this->service()->set_members( $group->id, array() ) );
		self::assertSame( array(), $this->ids( $this->service()->members( $group->id ) ) );
	}

	public function test_set_members_counts_a_product_listed_twice_once(): void {
		$group = $this->service()->create( 'Shoes', '' );
		$one   = $this->product( 'One' );

		self::assertSame( array( $one ), $this->service()->set_members( $group->id, array( $one, $one ) ) );
	}

	public function test_set_members_is_all_or_nothing(): void {
		$group = $this->service()->create( 'Shoes', '' );
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$this->service()->set_members( $group->id, array( $one, $two ) );
		$members = $this->groups->members;
		$orders  = $this->groups->orders;

		try {
			$this->service()->set_members( $group->id, array( 999, $two ) );
			self::fail( 'A product that is not published must be refused.' );
		} catch ( ProductNotFound ) {
			self::assertSame( $members, $this->groups->members );
			self::assertSame( $orders, $this->groups->orders );
		}
		try {
			$this->service()->set_members( 99, array( $one ) );
			self::fail( 'An unknown group must be refused.' );
		} catch ( GroupNotFound ) {
			self::assertSame( $members, $this->groups->members );
		}
	}

	public function test_add_all_names_the_members_it_already_had_and_adds_the_rest_last(): void {
		$group = $this->service()->create( 'Shoes', '' );
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$three = $this->product( 'Three' );
		$this->service()->add( $group->id, $one );

		$answer = $this->service()->add_all( $group->id, array( $three, $one, $two ) );

		self::assertSame( array( 'added' => array( $three, $two ), 'already' => array( $one ) ), $answer );
		self::assertSame( array( $one, $three, $two ), $this->ids( $this->service()->members( $group->id ) ) );
	}

	public function test_add_all_with_a_product_that_is_not_published_changes_nothing(): void {
		$group = $this->service()->create( 'Shoes', '' );
		$one   = $this->product( 'One' );

		try {
			$this->service()->add_all( $group->id, array( $one, 999 ) );
			self::fail( 'A product that is not published must be refused.' );
		} catch ( ProductNotFound ) {
			self::assertSame( array(), $this->groups->member_ids( $group->id ) );
		}
	}

	public function test_remove_members_names_only_the_ones_that_were_in_the_group(): void {
		$group = $this->service()->create( 'Shoes', '' );
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$this->service()->add( $group->id, $one );

		self::assertSame( array( $one ), $this->service()->remove_members( $group->id, array( $two, $one, 999 ) ) );
		self::assertSame( array(), $this->groups->member_ids( $group->id ) );
		$this->expectException( GroupNotFound::class );
		$this->service()->remove_members( 99, array( $one ) );
	}

	public function test_add_to_groups_keeps_a_digit_name_a_name_and_an_id_an_id(): void {
		$shoes = $this->service()->create( 'Shoes', '' );
		$one   = $this->product( 'One' );

		$answer = $this->service()->add_to_groups( array( $one ), array( $shoes->id ), array( (string) $shoes->id, 'Fresh' ) );

		self::assertSame( 1, $answer['updated'] );
		self::assertCount( 3, $answer['groups'] );
		self::assertSame( $shoes->id, $answer['groups'][0] );
		self::assertSame( (string) $shoes->id, $this->groups->find( $answer['groups'][1] )?->name, 'The digits became a group of that name.' );
		self::assertSame( 'Fresh', $this->groups->find( $answer['groups'][2] )?->name );
		foreach ( $answer['groups'] as $id ) {
			self::assertSame( array( $one ), $this->groups->member_ids( $id ) );
		}
	}

	public function test_add_to_groups_makes_no_group_when_an_id_or_product_is_refused(): void {
		$shoes = $this->service()->create( 'Shoes', '' );
		$one   = $this->product( 'One' );

		foreach ( array(
			array( array( $one ), array( 99 ), GroupNotFound::class ),
			array( array( 999 ), array( $shoes->id ), ProductNotFound::class ),
		) as [ $products, $ids, $expected ] ) {
			try {
				$this->service()->add_to_groups( $products, $ids, array( 'Fresh' ) );
				self::fail( 'The call must be refused.' );
			} catch ( \RuntimeException $refused ) {
				self::assertInstanceOf( $expected, $refused );
			}
		}
		self::assertCount( 1, $this->groups->groups, 'No group was made.' );
		self::assertSame( array(), $this->groups->member_ids( $shoes->id ) );
	}

	/** Core's pre_term_name filters end in _wp_specialchars(): "&" and "<" are stored as "&amp;" and "&lt;". */
	private function escape_names_as_core_does(): void {
		\Brain\Monkey\Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, $value ) => 'pre_term_name' === $hook ? htmlspecialchars( (string) $value, ENT_NOQUOTES, 'UTF-8', false ) : $value
		);
	}

	public function test_a_name_whose_stored_form_is_over_200_characters_is_refused_when_made_or_renamed(): void {
		$this->escape_names_as_core_does();
		$fits = $this->service()->create( str_repeat( 'a', 200 ), '' );
		self::assertSame( 200, strlen( $fits->name ) );
		$group = $this->service()->create( 'Shoes', '' );

		foreach ( array( str_repeat( 'a', 201 ), str_repeat( '&', 100 ), str_repeat( '<', 50 ) . 'a' ) as $name ) {
			foreach ( array( fn() => $this->service()->create( $name, '' ), fn() => $this->service()->update( $group->id, $name, '' ), fn() => $this->service()->change( $group->id, array( 'name' => $name ) ) ) as $attempt ) {
				try {
					$attempt();
					self::fail( 'A name too long once stored must be refused.' );
				} catch ( InvalidField $error ) {
					self::assertSame( 'name', $error->field );
					self::assertSame( 'group_name_too_long', $error->reason );
				}
			}
		}
		self::assertCount( 2, $this->groups->groups );
		self::assertSame( 'Shoes', $this->groups->find( $group->id )?->name );
		self::assertSame( 'group_name_too_long', $this->reason_of( fn() => $this->service()->create( str_repeat( '&', 101 ), '' ) ), '101 ampersands store as 505 characters.' );
		$this->service()->create( str_repeat( '&', 40 ), '' );
	}

	private function reason_of( callable $attempt ): string {
		try {
			$attempt();
		} catch ( InvalidField $error ) {
			return $error->reason;
		}

		return '';
	}

	public function test_add_to_groups_refuses_a_name_too_long_once_stored_and_makes_nothing(): void {
		$this->escape_names_as_core_does();
		$shoes = $this->service()->create( 'Shoes', '' );
		$one   = $this->product( 'One' );

		try {
			$this->service()->add_to_groups( array( $one ), array( $shoes->id ), array( 'Fresh', str_repeat( '&', 100 ) ) );
			self::fail( 'A name too long once stored must refuse the whole call.' );
		} catch ( InvalidField $error ) {
			self::assertSame( 'group_name_too_long', $error->reason );
		}
		self::assertCount( 1, $this->groups->groups, 'No group was made.' );
		self::assertSame( array(), $this->groups->member_ids( $shoes->id ) );
	}

	public function test_add_to_groups_with_no_group_after_the_names_are_resolved_is_refused_before_anything_is_written(): void {
		$one = $this->product( 'One' );

		foreach ( array( array(), array( '   ' ), array( '' ) ) as $names ) {
			try {
				$this->service()->add_to_groups( array( $one ), array(), $names );
				self::fail( 'A call with no group to add to must be refused.' );
			} catch ( NoGroupToAddTo ) {
				self::assertSame( array(), $this->groups->groups );
				self::assertSame( array(), $this->groups->members );
			}
		}
	}

	public function test_add_all_is_all_or_nothing_even_when_a_product_goes_mid_call(): void {
		$group = $this->service()->create( 'Shoes', '' );
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$seen  = 0;
		$store = $this->products;
		$racy  = $this->createMock( \Affibloom\Domain\Product\ProductRepository::class );
		// The product "Two" is published for the up-front check and gone by the time it would be written.
		$racy->method( 'get' )->willReturnCallback(
			static function ( int $id ) use ( $store, $two, &$seen ) {
				if ( $id === $two && ++$seen > 1 ) {
					return null;
				}

				return $store->get( $id );
			}
		);

		$answer = ( new GroupService( $this->groups, $racy ) )->add_all( $group->id, array( $one, $two ) );

		self::assertSame( array( 'added' => array( $one, $two ), 'already' => array() ), $answer );
		self::assertSame( array( $one, $two ), $this->groups->member_ids( $group->id ) );
		self::assertSame( array( $one, $two ), $this->groups->saved_order( $group->id ) );
	}
}
