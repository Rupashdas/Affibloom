<?php
namespace Affibloom\Tests\Unit\Application\LinkIndex;

use Affibloom\Application\LinkIndex\LinkIndexStatus;
use Affibloom\Domain\LinkIndex\LinkIndexStats;
use Affibloom\Domain\LinkIndex\LinkLocationRepository;
use Affibloom\Domain\LinkIndex\RebuildState;
use Affibloom\Domain\LinkIndex\RebuildStateRepository;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * The Link Index card's figures (Task 9J) and the fuller answer the get-link-index-status ability gives (Task AG24).
 */
final class LinkIndexStatusTest extends TestCase {

	protected function tearDown(): void {
		Mockery::close();
		parent::tearDown();
	}

	private function status( RebuildState $state, LinkIndexStats $stats ): LinkIndexStatus {
		$states = new class( $state ) implements RebuildStateRepository {
			public int $saves = 0;
			public function __construct( private RebuildState $state ) {}
			public function get(): RebuildState {
				return $this->state;
			}
			public function save( RebuildState $state ): void {
				++$this->saves;
			}
		};
		$rows   = Mockery::mock( LinkLocationRepository::class );
		$rows->shouldReceive( 'stats' )->andReturn( $stats );

		return new LinkIndexStatus( $states, $rows );
	}

	public function test_figures_idle_running_and_never_indexed(): void {
		$stats = new LinkIndexStats( 3, 40, 12, 5, array( 'amazon' => 30 ), '2026-12-01 10:00:00' );

		$idle = $this->status( new RebuildState(), $stats )->figures( 1000 );
		self::assertSame(
			array(
				'status'        => 'idle',
				'done'          => 0,
				'total'         => 0,
				'eta'           => null,
				'last_updated'  => '2026-12-01 10:00:00',
				'links_indexed' => 40,
			),
			$idle
		);

		// 100 posts of 400 done in 100 seconds: 300 posts left at one second each.
		$started = gmdate( 'Y-m-d H:i:s', 5000 );
		$running = $this->status( new RebuildState( RebuildState::RUNNING, RebuildState::FULL, 100, 400, $started ), $stats )->figures( 5100 );
		self::assertSame( 'running', $running['status'] );
		self::assertSame( 100, $running['done'] );
		self::assertSame( 400, $running['total'] );
		self::assertSame( 300, $running['eta'] );

		// Running but no batch finished yet: no ETA.
		$first = $this->status( new RebuildState( RebuildState::RUNNING, RebuildState::FULL, 0, 400, $started ), $stats )->figures( 5100 );
		self::assertNull( $first['eta'] );

		// Never indexed.
		$never = $this->status( new RebuildState(), new LinkIndexStats() )->figures( 1000 );
		self::assertSame( '', $never['last_updated'] );
		self::assertSame( 0, $never['links_indexed'] );
	}

	public function test_details_add_the_index_s_counts_and_leave_the_card_s_figures_as_they_are(): void {
		$stats  = new LinkIndexStats(
			3,
			40,
			12,
			5,
			array(
				'amazon' => 30,
				'other'  => 10,
			),
			'2026-12-01 10:00:00'
		);
		$status = $this->status( new RebuildState(), $stats );

		$details = $status->details( 1000 );

		self::assertSame(
			$status->figures( 1000 ) + array(
				'tied'     => 12,
				'hosts'    => 3,
				'products' => 5,
				'by_type'  => array(
					'amazon' => 30,
					'other'  => 10,
				),
			),
			$details
		);
		self::assertSame( array( 'status', 'done', 'total', 'eta', 'last_updated', 'links_indexed', 'tied', 'hosts', 'products', 'by_type' ), array_keys( $details ) );
	}
}
