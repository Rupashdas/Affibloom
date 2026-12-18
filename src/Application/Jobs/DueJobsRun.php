<?php
/**
 * The answer of the "run due jobs" poll.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Jobs;

use Closure;

/**
 * What `POST /jobs/run-due` and the run-due-jobs ability answer (F11 R34, D22; Phase A Task AG42), Lasso's words:
 * where WP-Cron works, "Cron is working well." and nothing runs (the poll stops); where it does not, the due Affibloom
 * jobs run here, up to the manual limit, and "WP cron is disabled" with the hooks that ran. Without the runner or the
 * health check (a screen with no job runner wired) WP-Cron counts as working.
 */
final class DueJobsRun {

	/** What the poll is told where WP-Cron works. */
	public const WORKING = 'Cron is working well.';

	/** What the poll is told where it does not. */
	public const BROKEN = 'WP cron is disabled';

	/**
	 * Builds the answer.
	 *
	 * @param DueJobs|null           $due   Runs the due jobs.
	 * @param (Closure(): bool)|null $works Whether WP-Cron can run (WpCronHealth::works).
	 */
	public function __construct( private ?DueJobs $due, private ?Closure $works ) {}

	/**
	 * Runs the due jobs when WP-Cron cannot.
	 *
	 * @param int      $now   Unix time.
	 * @param int|null $limit Run at most this many (1-3); the manual limit still applies. Null runs the manual limit.
	 * @return array{status: bool, message: string, ran?: list<string>} `ran` is there only where WP-Cron does not work.
	 */
	public function run( int $now, ?int $limit = null ): array {
		if ( null === $this->due || null === $this->works || ( $this->works )() ) {
			return array(
				'status'  => true,
				'message' => self::WORKING,
			);
		}

		return array(
			'status'  => false,
			'message' => self::BROKEN,
			'ran'     => $this->due->run_due( $now, $limit ),
		);
	}
}
