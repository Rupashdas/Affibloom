<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Shell\JobBoard;
use Affibloom\Application\Shell\JobStatus;
use Affibloom\Domain\Shell\JobProgress;
use Affibloom\Interface\Rest\JobsController;
use Affibloom\Tests\Unit\TestCase;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG11: what GET /jobs answers, pinned before the board gave the rows itself.
 */
final class JobsControllerTest extends TestCase {

	private function job( ?JobProgress $progress ): JobStatus {
		return new class( $progress ) implements JobStatus {
			public function __construct( private ?JobProgress $progress ) {}
			public function progress(): ?JobProgress {
				return $this->progress;
			}
		};
	}

	public function test_the_answer_is_count_and_jobs(): void {
		$board = new JobBoard(
			array(
				$this->job( new JobProgress( 'Bulk Add Links', 3, 10 ) ),
				$this->job( null ),
				$this->job( new JobProgress( 'Scan all links', 1, 4 ) ),
			)
		);

		$response = ( new JobsController( $board ) )->list();

		self::assertSame( 200, $response->get_status() );
		self::assertSame(
			array(
				'count' => 2,
				'jobs'  => array(
					array(
						'name'  => 'Bulk Add Links',
						'done'  => 3,
						'total' => 10,
						'line'  => 'Bulk Add Links (3/10)',
					),
					array(
						'name'  => 'Scan all links',
						'done'  => 1,
						'total' => 4,
						'line'  => 'Scan all links (1/4)',
					),
				),
			),
			$response->get_data()
		);
	}

	public function test_no_job_running_is_zero_and_an_empty_list(): void {
		$response = ( new JobsController( new JobBoard( array( $this->job( null ) ) ) ) )->list();

		self::assertSame(
			array(
				'count' => 0,
				'jobs'  => array(),
			),
			$response->get_data()
		);
	}
}
