<?php
/**
 * The abilities that run a background job's pass or a clean-up now.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Jobs\RunNow;
use Affibloom\Application\LinkHealth\LinkCheckService;
use Affibloom\Application\Shell\TableSetup;
use Affibloom\Application\Upgrade\Upgrader;
use Affibloom\Application\Upgrade\UpgradeResult;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Reversibility;
use Affibloom\Interface\Abilities\Schemas;
use Closure;

/**
 * Background work by hand (Phase A design 5.8; Task AG50): `run-background-task` runs one bounded pass of a job that
 * WP-Cron runs (the Amazon import, the scheduled price refresh, the link check, the link index's daily pass, the geni.us
 * clean-up), through the same `RunNow` bodies as the cron handlers, behind the same lock, job slots and CPU guard;
 * `run-cleanup-task` deletes the click rows over 400 days or the logs over 14 days now, as the daily event does, with a
 * preview that only counts. Task AG51 adds `repair-database` (the DB Status page's table repair, S) and `run-upgrade` (the
 * pending upgrade steps now, M).
 */
final class SystemWriteAbilities implements AbilityDefinitions {

	/** The tasks that ask Amazon whatever the site's set-up. */
	private const ASKS_AMAZON = array( 'amazon_import', 'price_refresh' );

	/** The tasks that ask Amazon only while the product API is set up: the link check, and the geni.us clean-up (its resave may fetch the item and queues a link check). */
	private const ASKS_AMAZON_WITH_API = array( 'link_check_pass', 'genius_cleanup' );

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): RunNow           $run_now      Builds the runner when an ability runs.
	 * @param Closure(): GuardedCatalog   $quota        Builds the Amazon quota guard when an ability runs.
	 * @param Closure(): LinkCheckService $link_checks  Builds the link check (to tell whether a pass may ask Amazon) when an ability runs.
	 * @param Closure(): TableSetup       $table_setup  Builds the table repair when an ability runs.
	 * @param Closure(): Upgrader         $upgrader     Builds the upgrade routine when an ability runs.
	 */
	public function __construct( private Closure $run_now, private Closure $quota, private Closure $link_checks, private Closure $table_setup, private Closure $upgrader ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->run_background_task(), $this->run_cleanup_task(), $this->repair_database(), $this->run_upgrade() );
	}

	/**
	 * The run-background-task ability.
	 */
	private function run_background_task(): Ability {
		$integer = array( 'type' => 'integer' );
		$bool    = array( 'type' => 'boolean' );
		$text    = array( 'type' => 'string' );

		return new Ability(
			'affibloom/run-background-task',
			__( 'Run one pass of a background job now', 'affibloom' ),
			__( 'Runs one bounded pass of a job that WP-Cron runs in the background, now, through the code the cron event runs, so a pass here and a cron run exclude each other where the job has a lock. task is one of amazon_import (makes products for up to 100 Amazon links found in posts, while Auto-Monetization is on, behind the import\'s lock; it stops after the current link if Auto-Monetization is switched off meanwhile), price_refresh (the scheduled Amazon refresh, while "Update Amazon pricing daily" is on: when no run is going it starts a run with the rows due for a refresh and does its first pass, with no usable Amazon credentials it starts nothing; while a run is going it does no work and answers ran false, reason running, because the run\'s own pass event goes on with it and a pass here beside it could ask for the same rows twice), link_check_pass (starts today\'s link check pass if it has not started today and checks up to 100 of the queued products, about 10 seconds of work, behind the 60-second lock, the CPU guard and a job slot; WP-Cron goes on with the rest), link_index_daily (the link index\'s daily pass: removes the stored links of posts that are no longer indexed, indexes the posts changed in the last 25 hours, which fires affibloom_link_index_indexed (Auto-Detect may record the links it finds and later make products in the background, and Amazon tracking IDs may be learned into the whitelist), and gives a running rebuild whose next batch was lost its batch back; it takes no lock) and genius_cleanup (while Keep Geni.us Formatting is off: saves again up to ten products whose Primary URL is a geni.us link, newest first, or below where the queued run waits, which this call takes over so the chain is not doubled, and queues the next ten itself; it takes the clean-up\'s lock, so while a run holds it this call answers locked; each save may fetch the Amazon item of a product whose link changed and queues a link check that asks Amazon, so it counts as asking Amazon while the Amazon API is set up; the follow-up runs it queues happen in WP-Cron, outside this call\'s reserve check, as the clean-up has always run, and a cron run that finds the lock held is retried a minute later). It answers task, ran, progress and quota_left_today. ran true means the pass was run; progress says where the job stands afterwards, by task: amazon_import running, total, completed and made (products made); price_refresh enabled, running, remaining and started_at (a Unix time, 0 when no run); link_check_pass date, total, checked and remaining; link_index_daily the rebuild\'s status, done and total; genius_cleanup handled (products gone through) and next_run_queued. ran false is an answer, not an error, and says why in reason: locked (another run of the job holds its lock, which for genius_cleanup is a cron run or a pass in progress; nothing was started), running (price_refresh only: a refresh run is going and its pass event goes on with it; nothing was done), busy (link_check_pass only: the server is busier than the CPU threshold), slots_full (link_check_pass only: the two job slots were taken in the moment between the check below and the pass) or off (the setting the job needs is off: Auto-Monetization, Update Amazon pricing daily, or Keep Geni.us Formatting is on for genius_cleanup); nothing was changed, and a later call may run. The Amazon tasks ask Amazon, and a link check pass asks merchants\' sites and, while the Amazon API is set up, Amazon, so every call counts towards the 30 outside calls a minute a user may make (more is refused with 429 affibloom_rate_limited and retry_after, in seconds). amazon_import and price_refresh, and link_check_pass and genius_cleanup while the Amazon API is set up, spend the day\'s Amazon requests and are refused with 429 affibloom_quota_low once the quota is down to the reserve kept for people on the screens (quota_left_today says what is left), before anything starts; link_index_daily, and link_check_pass and genius_cleanup without the Amazon API, still run. While both of the two job slots are taken (Settings, General, Processes Execute Limit on) every task is refused with 429 affibloom_busy before anything starts. A missing task, a task that is not one of the five, an unknown key or a value of the wrong type is core\'s 400 ability_invalid_input. The rest of the work goes on by WP-Cron; get-system-status shows each queue. It needs the settings right.', 'affibloom' ),
			Category::System,
			new Annotations( false, false, false, true ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'task' => array(
						'type'        => 'string',
						'enum'        => RunNow::PASSES,
						'description' => __( 'The background job to run one pass of.', 'affibloom' ),
					),
				),
				'required'             => array( 'task' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'task'             => $text,
					'ran'              => array(
						'type'        => 'boolean',
						'description' => __( 'Whether the pass was run. False is an answer, not an error: reason says why.', 'affibloom' ),
					),
					'reason'           => array(
						'type'        => 'string',
						'enum'        => array( 'off', RunNow::LOCKED, RunNow::RUNNING, RunNow::BUSY, RunNow::SLOTS_FULL ),
						'description' => __( 'Only when ran is false: why nothing was run.', 'affibloom' ),
					),
					'progress'         => array(
						'type'        => 'object',
						'description' => __( 'Where the job stands afterwards; the keys depend on the task.', 'affibloom' ),
						'properties'  => array(
							'running'         => $bool,
							'total'           => $integer,
							'completed'       => $integer,
							'made'            => $integer,
							'enabled'         => $bool,
							'remaining'       => $integer,
							'started_at'      => $integer,
							'date'            => $text,
							'checked'         => $integer,
							'status'          => $text,
							'done'            => $integer,
							'handled'         => $integer,
							'next_run_queued' => $bool,
						),
					),
					'quota_left_today' => $integer,
				),
				'required'   => array( 'task', 'ran', 'progress', 'quota_left_today' ),
			),
			Permissions::settings(),
			function ( array $input ): array {
				$task = is_string( $input['task'] ?? null ) ? $input['task'] : '';

				return ( $this->run_now )()->pass( $task ) + array( 'quota_left_today' => ( $this->quota )()->left_today() );
			},
			array( 'cli:wp affibloom check-links', 'cron:affibloom_daily', 'cron:affibloom_link_check_batch', 'cron:affibloom_amazon_refresh', 'cron:affibloom_amazon_refresh_pass', 'cron:affibloom_amazon_import', 'cron:affibloom_genius_cleanup', 'cron:affibloom_link_index_daily' ),
			array(),
			Confirm::Never,
			null,
			'would_remove',
			null,
			true,
			true,
			// The Amazon tasks, and a link check pass or a geni.us clean-up while the Amazon API is set up (the check asks Amazon about Amazon products; the clean-up's resave may fetch the item and queues a link check).
			fn( array $input ): bool => in_array( $input['task'] ?? null, self::ASKS_AMAZON, true ) || ( in_array( $input['task'] ?? null, self::ASKS_AMAZON_WITH_API, true ) && ( $this->link_checks )()->amazon_api() )
		);
	}

	/**
	 * The run-cleanup-task ability.
	 */
	private function run_cleanup_task(): Ability {
		$integer = array( 'type' => 'integer' );

		return new Ability(
			'affibloom/run-cleanup-task',
			__( 'Run a clean-up task now', 'affibloom' ),
			__( 'Runs one of the clean-ups the daily event runs, now, and deletes what it covers. task is click_retention (deletes the click rows of days older than 400 days, today counting as day 0, as Affibloom\'s daily job does) or log_prune (deletes the stored log files of days older than 14 days, as the daily clean-up does). It answers deleted: how many click rows, or log files, were deleted. Deleted rows and files cannot be undone, so without confirm: true the call is refused with 400 affibloom_confirm_required and nothing is deleted; data.would_delete says how many it would delete (and data.files lists the log files for log_prune), to put to the user, and you repeat the call with confirm: true as the first sentence says. Send dry_run: true to see the count without deleting anything: it answers dry_run: true and would_delete (with files for log_prune), counts the rows with one read query and lists the files, needs no confirm, and the dry run wins when confirm: true is sent with it. A repeat of the same call, with no day gone by, deletes nothing more. It makes no outside call and spends no Amazon quota, so it is not counted in the 30 outside calls a minute. A missing task, a task that is not click_retention or log_prune, an unknown key or a value of the wrong type is core\'s 400 ability_invalid_input. It needs the settings right.', 'affibloom' ),
			Category::System,
			new Annotations( false, true, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'task'    => array(
						'type'        => 'string',
						'enum'        => RunNow::CLEANUPS,
						'description' => __( 'The clean-up to run: click_retention (click rows over 400 days) or log_prune (logs over 14 days).', 'affibloom' ),
					),
					'dry_run' => Schemas::dry_run(),
					'confirm' => Schemas::confirm(),
				),
				'required'             => array( 'task' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'deleted'      => $integer + array( 'description' => __( 'How many click rows, or log files, were deleted. Not in a dry run.', 'affibloom' ) ),
					'would_delete' => $integer + array( 'description' => __( 'A dry run only: how many would be deleted.', 'affibloom' ) ),
					'files'        => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => __( 'A dry run of log_prune only: the log files that would be deleted, by name.', 'affibloom' ),
					),
					'dry_run'      => array(
						'type'        => 'boolean',
						'description' => __( 'True for a dry run, which deletes nothing.', 'affibloom' ),
					),
				),
			),
			Permissions::settings(),
			fn( array $input ): array => ( $this->run_now )()->cleanup( is_string( $input['task'] ?? null ) ? $input['task'] : '' ),
			array( 'cron:affibloom_daily' ),
			array(),
			Confirm::Always,
			null,
			'would_remove',
			// Only reads: a COUNT of the click rows, the log files listed, never the delete.
			fn( array $input ): array => ( $this->run_now )()->cleanup_count( is_string( $input['task'] ?? null ) ? $input['task'] : '' ),
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The repair-database ability.
	 */
	private function repair_database(): Ability {
		$text = array( 'type' => 'string' );

		return new Ability(
			'affibloom/repair-database',
			__( 'Repair Affibloom\'s database tables', 'affibloom' ),
			__( 'Creates every Affibloom database table that is missing and adds the columns and keys a table lacks, as the DB Status page\'s Check and repair tables button does: each table\'s definition is given to WordPress\'s dbDelta, which never drops a table, a column or a row; where a column\'s type differs from the definition (a column widened by hand, say) it may change the type back to the definition, which can cut values that no longer fit. It makes no outside call and spends no Amazon quota. It answers tables: one row per table, in a fixed order, with table (its full name, with the site\'s prefix), result and lines. result is unchanged (the table was already as defined; nothing was changed and lines is empty), changed (the table was created, or columns or keys were added; lines says what dbDelta did) or failed (the table could not be made; lines holds the database\'s reason, with any user, host, value or file path in it taken out). A table that fails does not stop the others, and the call still succeeds, so read every row\'s result. A repeat call changes nothing more. Use get-system-status first to see which tables are missing; to run pending upgrade steps, which also create tables, use run-upgrade. It takes no input and needs the settings right.', 'affibloom' ),
			Category::System,
			new Annotations( false, false, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'tables' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'table'  => $text + array( 'description' => __( 'The table\'s full name, with the site\'s prefix.', 'affibloom' ) ),
								'result' => array(
									'type'        => 'string',
									'enum'        => array( TableSetup::UNCHANGED, TableSetup::CHANGED, TableSetup::FAILED ),
									'description' => __( 'unchanged, changed (created, or columns or keys added) or failed (could not be made).', 'affibloom' ),
								),
								'lines'  => array(
									'type'        => 'array',
									'items'       => $text,
									'description' => __( 'What dbDelta did (changed), or why the table could not be made (failed); empty when unchanged.', 'affibloom' ),
								),
							),
							'required'   => array( 'table', 'result', 'lines' ),
						),
					),
				),
				'required'   => array( 'tables' ),
			),
			Permissions::settings(),
			fn(): array => array(
				'tables' => array_map(
					// The database's reason may name a user, a host or a path: a failed row's line is cleaned as run-upgrade's message is.
					static fn( array $row ): array => TableSetup::FAILED === $row['result']
						? array_merge( $row, array( 'lines' => array_map( static fn( string $line ): string => Errors::safe_reason( $line, 'The table could not be made.' ), $row['lines'] ) ) )
						: $row,
					( $this->table_setup )()->repair()
				),
			),
			array( 'screen:db-status' )
		);
	}

	/**
	 * The run-upgrade ability.
	 */
	private function run_upgrade(): Ability {
		return new Ability(
			'affibloom/run-upgrade',
			__( 'Run Affibloom\'s pending database upgrade now', 'affibloom' ),
			__( 'Runs the numbered database steps the site has not run yet, now, as the next admin page and wp affibloom upgrade would. The steps are Affibloom\'s own: they create or extend its tables (nothing is dropped), rebuild derived data (the index of its buttons\' links, and every product\'s domain, which is set again from the product\'s own link, so a domain that came from a redirect\'s destination is replaced by the link\'s own) and remove the stored values of settings Affibloom retired, which nothing reads. They are not wrapped in a transaction. It runs one at a time behind a lock that a request that died gives up after five minutes. It answers result: nothing (no step is pending, so nothing was run or changed, and no lock was taken), locked (another upgrade holds the lock; nothing was run, and a later call may run: this is an answer, not an error) or done (with steps, the numbers of the steps that ran, in order; each is recorded as soon as it finishes). get-system-status says whether one is pending (upgrade_pending). If a step fails the call is refused with 500 affibloom_upgrade_failed: step is its number and message its error, made safe to show (quoted values, SQL after "query:" or "for query", file paths and secrets are taken out, and it is cut at 200 characters), also as data.step and data.message. The steps before it stay done and recorded; the failed step may have changed part of what it was doing before it failed, and the next call, or the next admin page, starts again at it, so its steps are written to be run again. It takes no input, makes no outside call and spends no Amazon quota. It needs manage_options (an administrator), which is more than the settings right.', 'affibloom' ),
			Category::System,
			new Annotations( false, false, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'result' => array(
						'type'        => 'string',
						'enum'        => array( UpgradeResult::NOTHING, UpgradeResult::LOCKED, UpgradeResult::DONE ),
						'description' => __( 'nothing (none pending), locked (another upgrade is running) or done. A failed step is the 500 error, not an answer.', 'affibloom' ),
					),
					'steps'  => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'integer' ),
						'description' => __( 'Only when result is done: the numbers of the steps that ran.', 'affibloom' ),
					),
				),
				'required'   => array( 'result' ),
			),
			Permissions::admin(),
			function (): array {
				$result = ( $this->upgrader )()->run();
				if ( UpgradeResult::FAILED === $result->status ) {
					$failure = Errors::upgrade_failed( $result->failed_step, $result->message );
					throw $failure;
				}

				return UpgradeResult::DONE === $result->status ? array(
					'result' => $result->status,
					'steps'  => $result->steps,
				) : array( 'result' => $result->status );
			},
			array( 'cli:wp affibloom upgrade' )
		);
	}
}
