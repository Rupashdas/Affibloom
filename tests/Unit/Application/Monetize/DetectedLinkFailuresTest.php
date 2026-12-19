<?php
namespace Affibloom\Tests\Unit\Application\Monetize;

use Affibloom\Application\Monetize\AffiliateDetector;
use Affibloom\Application\Monetize\FailedLinks;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Monetize\NetworkRegistry;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryDetectedLinks;
use Affibloom\Tests\Unit\Fakes\InMemoryFailureStore;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryRunCursor;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use PHPUnit\Framework\TestCase;

/**
 * Item 8: links whose product cannot be made no longer hold back the newer ones.
 */
final class DetectedLinkFailuresTest extends TestCase {

	private InMemoryDetectedLinks $detected;

	private InMemoryFailureStore $store;

	private InMemoryProductRepository $products;

	private InMemoryRunCursor $cursor;

	private int $now = 2000000;

	private AffiliateDetector $detector;

	protected function setUp(): void {
		$this->products = new InMemoryProductRepository();
		$this->detected = new InMemoryDetectedLinks();
		$this->store    = new InMemoryFailureStore();
		$this->cursor   = new InMemoryRunCursor();
		$settings       = new InMemorySettingsRepository();
		$resolver       = new LinkResolver( new FakePageFetcher() );
		$links          = new LinkNormaliser( $resolver, $settings );
		$service        = new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$networks       = NetworkRegistry::from_array( require dirname( __DIR__, 4 ) . '/resources/networks.php' );
		$failures       = new FailedLinks( $this->store, fn(): int => $this->now );
		$this->detector = new AffiliateDetector( $networks, $this->detected, $service, $failures, $this->cursor );
	}

	/** Rows whose link the add path refuses (not a link at all). */
	private function bad_rows( int $count ): void {
		for ( $i = 1; $i <= $count; $i++ ) {
			$this->detected->rows[ $i ] = array(
				'url'     => 'not a link ' . $i,
				'network' => 'x',
				'product' => 0,
			);
		}
	}

	private function good_row( int $id, string $url ): void {
		$this->detected->rows[ $id ] = array(
			'url'     => $url,
			'network' => 'x',
			'product' => 0,
		);
	}

	public function test_always_failing_old_links_do_not_hold_back_a_newer_one(): void {
		$this->bad_rows( 3 );
		$this->good_row( 4, 'https://mizunousa.sjv.io/jR4ZQP' );

		// A batch of three: the three old failing links fill it, the first run.
		$this->assertSame( 0, $this->detector->create_products( 3, fn(): bool => true ) );
		$this->assertSame( 0, $this->detected->rows[4]['product'] );

		// The second run, straight after: the failing links are skipped, the newer one gets its turn.
		$this->assertSame( 1, $this->detector->create_products( 3, fn(): bool => true ) );
		$this->assertGreaterThan( 0, $this->detected->rows[4]['product'] );
	}

	public function test_a_failed_link_is_tried_again_after_its_back_off(): void {
		$this->bad_rows( 1 );
		$attempts = 0;
		$this->detector->create_products( 10, fn(): bool => true );
		$this->assertSame( 1, $this->store->data[1]['failures'] );

		$this->detector->create_products( 10, fn(): bool => true );
		$this->assertSame( 1, $this->store->data[1]['failures'], 'Inside the back-off it is not tried.' );

		$this->now += 3600;
		$this->detector->create_products( 10, fn(): bool => true );
		$this->assertSame( 2, $this->store->data[1]['failures'], 'After it, it is tried and fails again.' );
		unset( $attempts );
	}

	public function test_a_link_that_later_succeeds_leaves_the_record(): void {
		$this->good_row( 1, 'https://mizunousa.sjv.io/jR4ZQP' );
		$this->store->data[1] = array(
			'failures'       => 2,
			'last_failed_at' => $this->now - 100000,
		);

		$this->assertSame( 1, $this->detector->create_products( 10, fn(): bool => true ) );
		$this->assertSame( array(), $this->store->data );
	}

	public function test_a_link_whose_row_is_gone_leaves_the_record(): void {
		$this->good_row( 1, 'https://mizunousa.sjv.io/jR4ZQP' );
		$this->store->data[9] = array(
			'failures'       => 3,
			'last_failed_at' => $this->now - 1000000,
		);

		$this->detector->create_products( 10, fn(): bool => true );

		$this->assertArrayNotHasKey( 9, $this->store->data );
	}

	public function test_a_link_still_in_back_off_stays_in_the_record(): void {
		$this->bad_rows( 1 );
		$this->detector->create_products( 10, fn(): bool => true );
		$this->detector->create_products( 10, fn(): bool => true );

		$this->assertArrayHasKey( 1, $this->store->data );
	}

	public function test_newer_links_are_reached_though_hundreds_of_older_ones_always_fail(): void {
		$this->bad_rows( 400 );
		$this->good_row( 401, 'https://mizunousa.sjv.io/jR4ZQP' );

		$runs = 0;
		while ( $runs < 6 && 0 === $this->detected->rows[401]['product'] ) {
			$this->detector->create_products( 100, fn(): bool => true );
			++$runs;
		}

		$this->assertGreaterThan( 0, $this->detected->rows[401]['product'], 'The newer link is reached within a few runs.' );
		$this->assertLessThanOrEqual( 5, $runs );
	}

	public function test_every_link_gets_its_turn_when_the_failing_ones_outnumber_the_record(): void {
		$this->bad_rows( 700 );
		$this->good_row( 701, 'https://mizunousa.sjv.io/jR4ZQP' );

		for ( $run = 1; $run <= 12 && 0 === $this->detected->rows[701]['product']; $run++ ) {
			$this->detector->create_products( 100, fn(): bool => true );
		}

		$this->assertGreaterThan( 0, $this->detected->rows[701]['product'] );
	}

	public function test_a_run_goes_on_from_the_cursor_and_wraps_round_to_fill_the_batch(): void {
		$this->good_row( 1, 'https://mizunousa.sjv.io/jR4ZQP' );
		$this->good_row( 2, 'https://mizunousa.sjv.io/QYX4zz' );
		$this->good_row( 3, 'https://mizunousa.sjv.io/abc123' );
		$this->cursor->id = 2;

		$this->assertSame( 2, $this->detector->create_products( 2, fn(): bool => true ) );

		$this->assertGreaterThan( 0, $this->detected->rows[3]['product'], 'Above the cursor first.' );
		$this->assertGreaterThan( 0, $this->detected->rows[1]['product'], 'Then round to the start.' );
		$this->assertSame( 0, $this->detected->rows[2]['product'] );
		$this->assertSame( 1, $this->cursor->id, 'The cursor is the last link handled.' );
	}

	public function test_the_cursor_follows_the_highest_link_handled(): void {
		$this->bad_rows( 3 );

		$this->detector->create_products( 10, fn(): bool => true );

		$this->assertSame( 3, $this->cursor->id );
	}

	public function test_a_failed_query_forgets_nothing_and_keeps_the_cursor(): void {
		$this->good_row( 1, 'https://mizunousa.sjv.io/jR4ZQP' );
		$this->store->data[1] = array(
			'failures'       => 2,
			'last_failed_at' => $this->now - 1000000,
		);
		$this->cursor->id     = 5;
		$this->detected->failing = true;

		$this->assertSame( 0, $this->detector->create_products( 10, fn(): bool => true ) );

		$this->assertArrayHasKey( 1, $this->store->data );
		$this->assertSame( 5, $this->cursor->id );
	}

	public function test_a_remembered_link_outside_the_range_scanned_is_not_forgotten(): void {
		$this->bad_rows( 10 );
		$this->cursor->id     = 3;
		$this->store->data[50] = array(
			'failures'       => 2,
			'last_failed_at' => $this->now - 1000000,
		);

		// The batch of two is full (4, 5), so nothing above 5 was looked at.
		$this->detector->create_products( 2, fn(): bool => true );

		$this->assertArrayHasKey( 50, $this->store->data );
	}

	public function test_a_remembered_link_whose_row_is_gone_is_forgotten_wherever_the_cursor_is(): void {
		$this->good_row( 4, 'https://mizunousa.sjv.io/jR4ZQP' );
		$this->cursor->id     = 3;
		$this->store->data[2]  = array(
			'failures'       => 2,
			'last_failed_at' => $this->now - 1000000,
		);
		$this->store->data[50] = array(
			'failures'       => 2,
			'last_failed_at' => $this->now - 1000000,
		);

		$this->detector->create_products( 10, fn(): bool => true );

		$this->assertSame( array(), $this->store->data, 'Both ranges were scanned to the end, and neither row came back.' );
	}

	public function test_a_remembered_link_that_still_has_no_product_below_the_cursor_is_kept(): void {
		$this->bad_rows( 2 );
		$this->cursor->id     = 2;
		$this->store->data[1] = array(
			'failures'       => 1,
			'last_failed_at' => $this->now - 3600,
		);

		$this->detector->create_products( 10, fn(): bool => true );

		$this->assertSame( 2, $this->store->data[1]['failures'], 'It came back from the wrap-round, failed again, and is not forgotten.' );
	}
}
