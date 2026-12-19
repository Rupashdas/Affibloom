<?php
namespace Affibloom\Tests\Unit\Extension;

use Affibloom\Application\LinkHealth\AlertDismissals;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\LinkHealth\LinkIssue;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Domain\LinkIndex\LocationKey;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Extension\AmazonAccess;
use Affibloom\Extension\IssueAccess;
use Affibloom\Extension\OpportunityAccess;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkIssues;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Phase A, Task AG54: what the Extension adapters behind import-amazon-data, import-link-issue and set-original-link do to
 * data that is already stored, pinned before the abilities were written on top of them (they are not changed: the Lasso
 * Migrator and other helper plugins call them). These are the overwrite rules the abilities' descriptions state.
 */
final class MigrationDataAdaptersTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'esc_html' )->returnArg();
	}

	private static function creators_row(): AmazonProduct {
		return new AmazonProduct( 'B0TEST0001', 'us', 'Amazon title', '$50.00', 'USD', 'https://www.amazon.com/dp/B0TEST0001', 'https://www.amazon.com/dp/B0TEST0001?tag=x-20', 'https://img.example/a.jpg', true, '$5', 10, '$55', array( 'Light' ), 'creators', '2026-12-01 10:00:00', true, 50.0, 55.0 );
	}

	// Amazon data.

	public function test_an_import_replaces_the_stored_row_of_that_asin_and_store_even_one_a_refresh_stored(): void {
		$store = new InMemoryAmazonProducts();
		$store->save( self::creators_row() );

		( new AmazonAccess( $store ) )->import( 'B0TEST0001', 'us', array( 'name' => 'Imported', 'last_updated' => '2026-10-01 00:00:00' ) );

		$row = $store->find( 'B0TEST0001', 'us' );
		self::assertSame( 'imported', $row->source );
		self::assertSame( 'Imported', $row->name );
		self::assertSame( '2026-10-01 00:00:00', $row->last_updated, 'The refresh\'s newer time is replaced by the given one' );
		self::assertSame( '', $row->base_url );
		self::assertSame( '', $row->monetized_url );
		self::assertFalse( $row->out_of_stock );
		self::assertSame( '', $row->savings_amount );
		self::assertSame( 0, $row->savings_percent );
		self::assertSame( array(), $row->features );
		// What the store keeps of the older row when the new one has none: the price (and its number), the image, the Prime flag.
		self::assertSame( '$50.00', $row->price );
		self::assertSame( 50.0, $row->price_amount );
		self::assertSame( 'https://img.example/a.jpg', $row->image );
		self::assertTrue( $row->is_prime );
		self::assertNull( $row->basis_amount );
	}

	public function test_an_import_for_one_asin_touches_no_other_asin_or_store(): void {
		$store = new InMemoryAmazonProducts();
		$store->save( self::creators_row() );
		$other = new AmazonProduct( 'B0TEST0001', 'ca', 'Canada', '', 'CAD', '', '', '', false, '', 0, '', array(), 'creators', '2026-12-01 10:00:00' );
		$store->save( $other );

		( new AmazonAccess( $store ) )->import( 'B0TEST0002', 'us', array( 'name' => 'New' ) );
		( new AmazonAccess( $store ) )->import( 'B0TEST0001', 'us', array( 'name' => 'Imported' ) );

		self::assertSame( $other, $store->find( 'B0TEST0001', 'ca' ) );
		self::assertSame( 'New', $store->find( 'B0TEST0002', 'us' )->name );
	}

	public function test_an_import_stores_a_partial_row_with_no_completeness_check_and_a_repeat_changes_nothing(): void {
		$store  = new InMemoryAmazonProducts();
		$access = new AmazonAccess( $store );

		$access->import( 'B0TEST0001', 'us', array() );
		$once = $store->find( 'B0TEST0001', 'us' );
		$access->import( 'B0TEST0001', 'us', array() );

		self::assertFalse( $once->complete() );
		self::assertSame( 'imported', $once->source );
		self::assertSame( '', $once->name );
		self::assertEquals( $once, $store->find( 'B0TEST0001', 'us' ) );
	}

	public function test_a_bad_asin_or_store_is_refused_and_stores_nothing(): void {
		$store = new InMemoryAmazonProducts();

		foreach ( array( array( 'b0test0001', 'us' ), array( 'B0TEST000', 'us' ), array( 'B0TEST0001', 'USA' ), array( 'B0TEST0001', '' ) ) as $case ) {
			try {
				( new AmazonAccess( $store ) )->import( $case[0], $case[1], array( 'name' => 'x' ) );
				self::fail( 'Not refused.' );
			} catch ( InvalidArgumentException $refused ) {
				self::assertSame( "Not an ASIN and store: {$case[0]}, {$case[1]}.", $refused->getMessage() );
			}
		}
		self::assertSame( array(), $store->rows );
	}

	// Link issues.

	private static function issue_access( InMemoryLinkIssues $issues, InMemoryProductRepository $products ): IssueAccess {
		$dismissals = new class() implements AlertDismissals {
			public function until( int $product_id, string $bar ): int {
				return 0;
			}
			public function close( int $product_id, string $bar, int $until ): void {}
		};

		return new IssueAccess( $issues, $dismissals, $products );
	}

	public function test_an_issue_import_replaces_the_whole_stored_row_including_a_waiting_failure(): void {
		$products = new InMemoryProductRepository();
		$id       = (int) $products->save( Product::draft( 'Shoe', AffiliateUrl::from_string( 'https://a.example/shoe' ), Settings::from_array( array() ) ) )->id;
		$issues   = new InMemoryLinkIssues();
		$utc      = new DateTimeZone( 'UTC' );
		$issues->save( new LinkIssue( $id, '404', 'https://a.example/checked', new DateTimeImmutable( '2026-11-01 00:00:00', $utc ), false, null, new DateTimeImmutable( '2026-12-01 00:00:00', $utc ), 1, new DateTimeImmutable( '2026-12-01 00:00:00', $utc ), '500' ) );

		self::issue_access( $issues, $products )->import( $id, array( 'issue_type' => '200', 'checked_url' => '', 'detection_date' => '', 'resolved' => true, 'resolved_at' => '', 'last_checked_at' => '2026-10-01 09:00:00' ) );

		$row = $issues->get( $id );
		self::assertSame( '200', $row->issue_type );
		self::assertSame( '', $row->checked_url, 'The address the check stored is replaced' );
		self::assertNull( $row->detection_date );
		self::assertTrue( $row->resolved );
		self::assertSame( '2026-10-01 09:00:00', $row->last_checked_at->format( 'Y-m-d H:i:s' ) );
		self::assertSame( 0, $row->failures, 'A failure waiting for its second check is forgotten' );
		self::assertNull( $row->first_failed_at );
		self::assertNull( $row->pending_type );
	}

	public function test_an_issue_import_for_a_trashed_product_or_a_page_is_refused_and_stores_nothing(): void {
		$products = new InMemoryProductRepository();
		$id       = (int) $products->save( Product::draft( 'Shoe', AffiliateUrl::from_string( 'https://a.example/shoe' ), Settings::from_array( array() ) ) )->id;
		$products->trash( $id );
		$issues = new InMemoryLinkIssues();
		$row    = array( 'issue_type' => '404', 'last_checked_at' => '2026-10-01 09:00:00' );

		foreach ( array( $id, 555 ) as $product ) {
			try {
				self::issue_access( $issues, $products )->import( $product, $row );
				self::fail( 'Not refused.' );
			} catch ( InvalidArgumentException $refused ) {
				self::assertSame( "No product $product.", $refused->getMessage() );
			}
		}
		self::assertSame( array(), $issues->rows );
	}

	// Original links.

	private static function place( int $occurrence, string $url, string $original ): LinkLocation {
		return ( new LinkLocation( 7, 'https://site.example/p/', 'content', $occurrence, 0, 'product', 'Text', $url, LocationKey::md5( $url ), original_url: $original ) );
	}

	public function test_an_original_url_is_given_only_to_places_that_have_none_and_only_of_that_post_and_link(): void {
		$locations = new InMemoryLinkLocations();
		$locations->replace_host( 7, array( self::place( 1, 'https://go.example/a', 'https://go.example/a' ), self::place( 2, 'https://go.example/a', 'https://old.example/kept' ), self::place( 1, 'https://go.example/b', 'https://go.example/b' ) ) );
		$locations->replace_host( 8, array( self::place( 1, 'https://go.example/a', 'https://go.example/a' ) ) );

		$updated = ( new OpportunityAccess( $locations ) )->set_original_url( 7, 'https://go.example/a/', 'https://orig.example/a' );

		self::assertSame( 1, $updated, 'Only the place with no original yet; the trailing slash does not matter' );
		self::assertSame( 'https://orig.example/a', $locations->rows[7][0]->original_url );
		self::assertSame( 'https://old.example/kept', $locations->rows[7][1]->original_url, 'An original given before is kept' );
		self::assertSame( 'https://go.example/b', $locations->rows[7][2]->original_url, 'Another link of the post is untouched' );
		self::assertSame( 'https://go.example/a', $locations->rows[8][0]->original_url, 'Another post is untouched' );
	}

	public function test_a_post_the_index_does_not_hold_answers_0_and_an_empty_original_never_reaches_the_index(): void {
		$locations = new InMemoryLinkLocations();
		$access    = new OpportunityAccess( $locations );

		self::assertSame( 0, $access->set_original_url( 999, 'https://go.example/a', 'https://orig.example/a' ) );
		self::assertSame( 0, $access->set_original_url( 7, 'https://go.example/a', '   ' ) );
		self::assertSame( array( array( 999, 'https://go.example/a', 'https://orig.example/a' ) ), $locations->original_urls );
	}
}
