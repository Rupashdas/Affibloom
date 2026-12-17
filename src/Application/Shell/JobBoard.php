<?php
/**
 * Every background job that is running.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Shell;

use Affibloom\Domain\Shell\JobProgress;

/**
 * Automations' list (F38 R40-R42, D13; Task ON3): the running jobs of the features that registered one, in their order.
 */
final class JobBoard {

	/**
	 * Builds the board.
	 *
	 * @param list<JobStatus> $jobs Each feature's job.
	 */
	public function __construct( private array $jobs ) {}

	/**
	 * The jobs that are running now.
	 *
	 * @return list<JobProgress>
	 */
	public function running(): array {
		$running = array();
		foreach ( $this->jobs as $job ) {
			$progress = $job->progress();
			if ( null !== $progress ) {
				$running[] = $progress;
			}
		}

		return $running;
	}

	/**
	 * The running jobs as the Jobs route, the Dashboard summary and the abilities answer them. Read from stored state;
	 * no job is woken.
	 *
	 * @return list<array{name: string, done: int, total: int, line: string}>
	 */
	public function rows(): array {
		return array_map(
			static fn( JobProgress $job ): array => array(
				'name'  => $job->name,
				'done'  => $job->done,
				'total' => $job->total,
				'line'  => $job->line(),
			),
			$this->running()
		);
	}
}
