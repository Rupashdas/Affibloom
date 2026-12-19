<?php
namespace Affibloom\Tests\Unit\Application\Monetize;

use Affibloom\Application\Monetize\FailedLinks;
use Affibloom\Tests\Unit\Fakes\InMemoryFailureStore;
use PHPUnit\Framework\TestCase;

/**
 * Item 8: the small capped record of detected links whose product could not be made.
 */
final class FailedLinksTest extends TestCase {

	private InMemoryFailureStore $store;

	private int $now = 1000000;

	protected function setUp(): void {
		$this->store = new InMemoryFailureStore();
	}

	private function record(): FailedLinks {
		return new FailedLinks( $this->store, fn(): int => $this->now );
	}

	public function test_a_failed_link_is_skipped_until_its_back_off_has_passed(): void {
		$record = $this->record();
		$record->failed( 5 );

		$this->assertSame( array( 5 ), $record->skipped() );
		$this->now += 3599;
		$this->assertSame( array( 5 ), $record->skipped() );
		$this->now += 1;
		$this->assertSame( array(), $record->skipped(), 'One hour after the first failure it is tried again.' );
	}

	public function test_the_back_off_grows_with_each_failure_up_to_a_week(): void {
		$record = $this->record();
		$delays = array();
		for ( $n = 1; $n <= 7; $n++ ) {
			$record->failed( 5 );
			$delays[] = FailedLinks::delay( $n );
		}

		$this->assertSame( array( 3600, 14400, 57600, 230400, 604800, 604800, 604800 ), $delays );
		$this->assertSame( 7, $this->store->data[5]['failures'] );
	}

	public function test_a_link_that_succeeded_leaves_the_record(): void {
		$record = $this->record();
		$record->failed( 5 );
		$record->failed( 6 );
		$record->forget( array( 5 ) );

		$this->assertSame( array( 6 ), array_keys( $this->store->data ) );
	}

	public function test_the_record_never_holds_more_than_its_cap_and_drops_the_oldest(): void {
		$record = $this->record();
		for ( $id = 1; $id <= FailedLinks::CAP + 20; $id++ ) {
			++$this->now;
			$record->failed( $id );
		}

		$this->assertCount( FailedLinks::CAP, $this->store->data );
		$this->assertArrayNotHasKey( 1, $this->store->data );
		$this->assertArrayNotHasKey( 20, $this->store->data );
		$this->assertArrayHasKey( 21, $this->store->data );
		$this->assertArrayHasKey( FailedLinks::CAP + 20, $this->store->data );
	}

	public function test_the_ids_that_are_due_again_are_listed_apart_from_the_skipped(): void {
		$record = $this->record();
		$record->failed( 5 );
		$this->now += 4000;
		$record->failed( 6 );

		$this->assertSame( array( 6 ), $record->skipped() );
		$this->assertSame( array( 5 ), $record->due() );
	}

	public function test_a_damaged_record_is_read_as_far_as_it_is_sound(): void {
		$this->store->data = array(
			5 => array(
				'failures'       => 2,
				'last_failed_at' => $this->now,
			),
			7 => array( 'failures' => 'x' ),
		);

		$this->assertSame( array( 5 ), $this->record()->skipped() );
	}

	public function test_one_read_with_one_clock_value_sorts_each_link_into_exactly_one_list(): void {
		$this->store->data[5] = array(
			'failures'       => 1,
			'last_failed_at' => $this->now - 3599,
		);
		$ticks                = 0;
		$record               = new FailedLinks(
			$this->store,
			function () use ( &$ticks ): int {
				++$ticks;

				// The second call would be a second later, past the back-off.
				return $this->now + ( $ticks - 1 );
			}
		);

		$lists = $record->snapshot();

		$this->assertSame( 1, $ticks, 'The clock is read once.' );
		$this->assertSame( array( 5 ), $lists['skip'] );
		$this->assertSame( array(), $lists['due'] );
	}

	public function test_a_snapshot_lists_the_due_links_apart_from_the_skipped(): void {
		$this->store->data[5] = array(
			'failures'       => 1,
			'last_failed_at' => $this->now - 3600,
		);
		$this->store->data[6] = array(
			'failures'       => 1,
			'last_failed_at' => $this->now,
		);

		$this->assertSame(
			array(
				'skip' => array( 6 ),
				'due'  => array( 5 ),
			),
			$this->record()->snapshot()
		);
	}
}
