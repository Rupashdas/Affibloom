<?php
namespace Affibloom\Tests\Unit\Extension;

use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Domain\LinkIndex\LocationKey;
use Affibloom\Extension\OpportunityAccess;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG41, step 1: what the Extension API's opportunity operations do, pinned before the abilities were built
 * beside them. They are the Migrator's operations: a link is found by its post and URL and every place the post holds it
 * counts, and none of the screen's rules (a published product, a link tied in content) apply. This file is not edited
 * when the abilities are added.
 */
final class OpportunityAccessTest extends TestCase {

	private const URL   = 'https://shop.example/boots';
	private const OTHER = 'https://shop.example/hat';

	private InMemoryLinkLocations $locations;

	private OpportunityAccess $access;

	protected function setUp(): void {
		$this->locations = new InMemoryLinkLocations();
		$this->access    = new OpportunityAccess( $this->locations );
	}

	/**
	 * A row of the index.
	 *
	 * @param int    $occurrence 1 for the first such link in the post.
	 * @param int    $product    The product the link's own address ties it to.
	 * @param int    $assigned   The product an editor assigned.
	 * @param string $url        The link.
	 * @param int    $host       The post.
	 */
	private static function row( int $occurrence = 1, int $product = 0, int $assigned = 0, string $url = self::URL, int $host = 7 ): LinkLocation {
		return ( new LinkLocation( $host, 'https://site.example/p/', 'content', $occurrence, $product, $product > 0 ? 'product' : 'external', 'Text', $url, LocationKey::md5( $url ), original_url: $url ) )->keeping( $url, false, $assigned );
	}

	public function test_a_link_the_index_does_not_have_is_unknown_and_nothing_is_dismissed(): void {
		$this->locations->replace_host( 7, array( self::row() ) );

		$this->assertNull( $this->access->dismissed( 7, self::OTHER ) );
		$this->assertNull( $this->access->dismissed( 8, self::URL ) );
		$this->assertSame( 0, $this->access->dismiss( 7, self::OTHER ) );
		$this->assertSame( 0, $this->access->dismiss( 8, self::URL ) );
		$this->assertSame( array(), $this->locations->ignored );
	}

	public function test_dismiss_marks_every_place_the_post_holds_the_link_and_counts_them(): void {
		$this->locations->replace_host( 7, array( self::row( 1 ), self::row( 2 ), self::row( 1, 0, 0, self::OTHER ) ) );

		$this->assertFalse( $this->access->dismissed( 7, self::URL ) );
		$this->assertSame( 2, $this->access->dismiss( 7, self::URL ) );

		$this->assertSame( array( 1 => true, 2 => true ), $this->locations->ignored );
		$this->assertFalse( $this->access->dismissed( 7, self::OTHER ), 'The other link is still on the list' );
	}

	public function test_a_trailing_slash_does_not_make_another_link(): void {
		$this->locations->replace_host( 7, array( self::row() ) );

		$this->assertSame( 1, $this->access->dismiss( 7, self::URL . '/' ) );
	}

	public function test_dismissed_is_true_only_when_every_place_is(): void {
		$this->locations->replace_host( 7, array( self::row( 1 ), self::row( 2 ) ) );
		$this->locations->set_ignored( 1, true );
		$this->assertFalse( $this->access->dismissed( 7, self::URL ) );

		$this->locations->rows[7][0] = $this->locations->rows[7][0]->keeping( self::URL, true, 0 );
		$this->locations->rows[7][1] = $this->locations->rows[7][1]->keeping( self::URL, true, 0 );
		$this->assertTrue( $this->access->dismissed( 7, self::URL ) );
	}

	public function test_tie_assigns_a_place_its_own_address_ties_elsewhere_or_nowhere_and_keeps_an_editors_choice(): void {
		$this->locations->replace_host(
			7,
			array(
				self::row( 1, 0 ),
				self::row( 2, 4 ),
				self::row( 3, 4 ),
				self::row( 4, 0, 6 ),
			)
		);

		// Untied places and places tied to another product (4) are tied; the one an editor assigned to 6 keeps that.
		$this->assertSame( 3, $this->access->tie( 7, self::URL, 5 ) );
		$this->assertSame( array( 1 => 5, 2 => 5, 3 => 5 ), $this->locations->assigned );
		$this->assertSame( 0, $this->access->tie( 7, self::URL, 0 ), 'Product 0 ties nothing' );
	}

	public function test_tie_has_none_of_the_screens_rules(): void {
		// A product that is not published, and a link its own address ties to another product, are tied all the same.
		$this->locations->replace_host( 7, array( self::row( 1, 4 ) ) );

		$this->assertSame( 1, $this->access->tie( 7, self::URL, 999 ) );
		$this->assertSame( array( 1 => 999 ), $this->locations->assigned );
	}

	public function test_a_place_already_tied_to_the_product_is_not_tied_again(): void {
		$this->locations->replace_host( 7, array( self::row( 1, 5 ) ) );

		$this->assertSame( 0, $this->access->tie( 7, self::URL, 5 ) );
		$this->assertSame( array(), $this->locations->assigned );
	}

	public function test_untie_clears_only_the_places_assigned_to_that_product(): void {
		$this->locations->replace_host(
			7,
			array(
				self::row( 1, 5, 5 ),
				self::row( 2, 6, 6 ),
				self::row( 3, 4 ),
			)
		);

		$this->assertSame( 1, $this->access->untie( 7, self::URL, 5 ) );
		$this->assertSame( array( 1 => 0 ), $this->locations->assigned );
		$this->assertSame( 0, $this->access->untie( 7, self::URL, 0 ), 'Product 0 clears nothing' );
		$this->assertSame( 0, $this->access->untie( 7, self::URL, 5 ), 'A second call changes nothing more' );
	}

	public function test_ties_lists_each_place_with_its_product_assignment_and_original(): void {
		$this->locations->replace_host( 7, array( self::row( 1, 4 ), self::row( 2, 0, 6 ) ) );

		$this->assertSame(
			array(
				array(
					'product'  => 4,
					'assigned' => 0,
					'original' => false,
				),
				array(
					'product'  => 6,
					'assigned' => 6,
					'original' => false,
				),
			),
			$this->access->ties( 7, self::URL )
		);
		$this->assertSame( array(), $this->access->ties( 7, self::OTHER ) );
	}
}
