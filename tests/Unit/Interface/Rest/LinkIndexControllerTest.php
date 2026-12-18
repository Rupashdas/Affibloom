<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\LinkIndex\LinkIndexStatus;
use Affibloom\Domain\LinkIndex\RebuildState;
use Affibloom\Interface\Rest\LinkIndexController;
use Affibloom\Tests\Unit\Fakes\LinkIndexKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_Error;
use WP_REST_Response;

/**
 * Phase A, Task AG49: what `POST /affibloom/v1/link-index/rebuild` answers, pinned before the rebuild-link-index ability
 * starts the same rebuild (a characterization test: it passes on the code as it was).
 */
final class LinkIndexControllerTest extends TestCase {

	private LinkIndexKit $kit;

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new LinkIndexKit();
		Functions\when( '__' )->returnArg();
		Functions\when( 'number_format_i18n' )->alias( static fn( $number ): string => number_format( (float) $number ) );
		Functions\when( 'human_time_diff' )->justReturn( '1 min' );
		Functions\when( 'get_option' )->justReturn( '' );
		Functions\when( 'get_date_from_gmt' )->justReturn( '' );
	}

	private function controller(): LinkIndexController {
		$state = new class( $this->kit ) implements \Affibloom\Domain\LinkIndex\RebuildStateRepository {
			public function __construct( private LinkIndexKit $kit ) {}
			public function get(): RebuildState {
				return $this->kit->state;
			}
			public function save( RebuildState $state ): void {
				$this->kit->state = $state;
			}
		};

		return new LinkIndexController( new LinkIndexStatus( $state, $this->kit->rows ), $this->kit->rebuild() );
	}

	public function test_a_rebuild_starts_in_the_background_and_answers_202_with_the_card(): void {
		$answer = $this->controller()->rebuild();

		$this->assertInstanceOf( WP_REST_Response::class, $answer );
		$this->assertSame( 202, $answer->get_status() );
		$data = $answer->get_data();
		$this->assertSame( 'Rebuild started.', $data['message'] );
		$this->assertSame( array( 'running', 0, 2 ), array( $data['status']['status'], $data['status']['done'], $data['status']['total'] ) );
		$this->assertSame( 1, $this->kit->dispatched, 'The first batch is queued' );
		$this->assertSame( array(), $this->kit->rows->calls, 'Nothing is indexed in the request' );
	}

	public function test_a_rebuild_while_one_runs_is_a_409_and_changes_nothing(): void {
		$running         = new RebuildState( RebuildState::RUNNING, RebuildState::FULL, 1, 2, '2026-12-01 10:00:00' );
		$this->kit->state = $running;

		$answer = $this->controller()->rebuild();

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_rebuild_running', $answer->get_error_code() );
		$this->assertSame( 'A rebuild is already running.', $answer->get_error_message() );
		$this->assertSame( array( 'status' => 409 ), $answer->get_error_data() );
		$this->assertSame( 0, $this->kit->dispatched );
		$this->assertSame( $running, $this->kit->state );
	}
}
