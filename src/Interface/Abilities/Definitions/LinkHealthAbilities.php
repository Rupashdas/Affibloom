<?php
/**
 * The abilities that check links and run stuck jobs.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Jobs\DueJobsRun;
use Affibloom\Application\LinkHealth\CheckOutcome;
use Affibloom\Application\LinkHealth\LinkCheckService;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\LinkHealth\IssueDefinitions;
use Affibloom\Domain\LinkHealth\IssueType;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Cron\LinkCheckCron;
use Closure;

/**
 * Link health by hand (Phase A design 5.6; Task AG42): check one product's link now, as `wp affibloom check-links
 * --product` and the link check's cron event do, and run the due background jobs where WP-Cron cannot, as the admin
 * pages' poll does (`POST /jobs/run-due`). Both go through the same LinkCheckService and DueJobsRun.
 */
final class LinkHealthAbilities implements AbilityDefinitions {

	/** What check-product-link answers as `result`. */
	private const RESULTS = array( 'ok', 'broken', 'out_of_stock', 'not_sent', 'skipped' );

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): LinkCheckService $checks   Builds the link check when an ability runs.
	 * @param Closure(): ProductService   $products Builds the product service when an ability runs.
	 * @param Closure(): DueJobsRun       $due_jobs Builds the due-jobs runner when an ability runs.
	 * @param Closure(): GuardedCatalog   $quota    Builds the Amazon quota guard when an ability runs.
	 * @param Closure(): int              $now      The time now, as a Unix time.
	 */
	public function __construct( private Closure $checks, private Closure $products, private Closure $due_jobs, private Closure $quota, private Closure $now ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->check_product_link(), $this->run_due_jobs() );
	}

	/**
	 * The check-product-link ability.
	 */
	private function check_product_link(): Ability {
		$text = array( 'type' => 'string' );

		return new Ability(
			'affibloom/check-product-link',
			__( 'Check a product\'s link now', 'affibloom' ),
			__( 'Checks one product\'s link now, as `wp affibloom check-links --product` and the link check\'s cron event do, and stores what it finds on the product\'s link-health row (the Dashboard\'s broken and out-of-stock lists read it). A link that answers 200 is ok. Anything else is broken: a link that fails, one that has no address, or an Amazon item the product API does not find. An Amazon item the product API lists as out of stock is out_of_stock. not_sent means the check could not be made (WordPress refused to send the request, or Amazon did not answer: throttled, out of quota or an error): nothing changed, try again later. skipped means the check does not cover this product: an Amazon product while the Amazon API is not set up (or one with no ASIN), or a link to Amazon that Affibloom never requests; nothing is asked. A first failure is not an issue yet: result is broken, issue says "second check due in an hour" and since is empty, and the second check is scheduled one hour later as a WP-Cron event, as the cron does for a failure it finds (if WP-Cron cannot run it, run-due-jobs does). A second failure at least an hour after the first opens the issue, dated by the first failure; a link that answers 200 clears it. issue is the open issue as its code and label (for example "404 Not Found"), "second check due in an hour" for a first failure, or an empty string; since is the date the open issue began (Y-m-d) or an empty string. Send the product id. An id that is not a published product is a 404 (code affibloom_product_not_found) and nothing is checked. It asks the merchant\'s site, so every call counts towards the 30 outside calls a minute a user may make: more is refused with 429 affibloom_rate_limited and retry_after (seconds). Checking an Amazon product with an ASIN while the Amazon API is set up asks Amazon and spends the day\'s request quota (quota_left_today says what is left): that call is refused with 429 affibloom_quota_low once the day\'s quota is down to the reserve kept for people on the screens, and every other link can still be checked at the end of the day. A missing id, an unknown key or a value of the wrong type is core\'s 400 ability_invalid_input. It needs the products right.', 'affibloom' ),
			Category::Products,
			new Annotations( false, false, false, true ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The id of a published product.', 'affibloom' ),
					),
				),
				'required'             => array( 'id' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'result'           => array(
						'type'        => 'string',
						'enum'        => self::RESULTS,
						'description' => __( 'What the check found: ok, broken, out_of_stock, not_sent (the check could not be made) or skipped (the check does not cover this product).', 'affibloom' ),
					),
					'issue'            => array(
						'type'        => 'string',
						'description' => __( 'The open issue ("404 Not Found"), "second check due in an hour" after a first failure, or empty.', 'affibloom' ),
					),
					'since'            => array(
						'type'        => 'string',
						'description' => __( 'The date the open issue began (Y-m-d), or empty.', 'affibloom' ),
					),
					'quota_left_today' => array( 'type' => 'integer' ),
				),
				'required'   => array( 'result', 'issue', 'since', 'quota_left_today' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$id = (int) ( $input['id'] ?? 0 );
				if ( ! ( $this->products )()->exists( $id ) ) {
					$this->refuse( Errors::not_found( 'affibloom_product_not_found', __( 'This product does not exist.', 'affibloom' ) ) );
				}
				$outcome = ( $this->checks )()->check( $id );
				if ( null === $outcome ) {
					return $this->answer( 'skipped', '', '' );
				}
				if ( $outcome->second_check_due() ) {
					// The cron's own event, an hour from now (D4).
					LinkCheckCron::schedule_second_check( $id );
				}

				return $this->answer( self::result_of( $outcome ), ...self::issue_of( $outcome ) );
			},
			array( 'cli:wp affibloom check-links', 'cron:affibloom_link_check_product' ),
			array(),
			Confirm::Never,
			null,
			'would_remove',
			null,
			true,
			false,
			// Only an Amazon product with an ASIN, while the Amazon API is set up, asks Amazon: any other link is checked at the end of the day too.
			fn( array $input ): bool => ( $this->products )()->may_check_amazon( (int) ( $input['id'] ?? 0 ) )
		);
	}

	/**
	 * The run-due-jobs ability.
	 */
	private function run_due_jobs(): Ability {
		return new Ability(
			'affibloom/run-due-jobs',
			__( 'Run due background jobs where WP-Cron is broken', 'affibloom' ),
			__( 'Runs Affibloom\'s due background jobs now, when WP-Cron cannot run, as the admin pages\' poll does (POST /jobs/run-due) to unstick Bulk Add, the link check and the other jobs. It runs only when WP-Cron is broken (DISABLE_WP_CRON is on, or an event has waited over 15 minutes past its time; the answer is kept for ten minutes when WP-Cron works and an hour when it does not). When WP-Cron works it runs nothing and answers ran as an empty list and cron_works true: that is an answer, not a refusal. When it is broken it runs the due events of Affibloom\'s own hooks, the oldest first, and answers their hook names in ran and cron_works false; events of other plugins are left alone. At most the Maximum cronjobs at a time of Settings, General (1 to 3) run in one call: limit (1 to 3) asks for fewer, and cannot raise that setting. Sends limit or nothing. It is background work that is treated as spending Amazon\'s request quota (a job it runs may ask Amazon): it is refused with 429 affibloom_quota_low once the day\'s quota is down to the reserve kept for people on the screens (quota_left_today says what is left), with 429 affibloom_busy when both of Affibloom\'s background slots are taken by other jobs, and with 429 affibloom_rate_limited (retry_after seconds) past 30 outside calls a minute; each of these is answered before anything runs. A limit outside 1 to 3, an unknown key or a value of the wrong type is core\'s 400 ability_invalid_input. It needs the products right.', 'affibloom' ),
			Category::System,
			new Annotations( false, false, false, true ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'limit' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 3,
						'description' => __( 'Run at most this many jobs (1 to 3); the Maximum cronjobs at a time setting is still the ceiling. Leave it out to use the setting.', 'affibloom' ),
					),
				),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'ran'              => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => __( 'The hooks of the jobs that ran, oldest first; empty when WP-Cron works.', 'affibloom' ),
					),
					'cron_works'       => array(
						'type'        => 'boolean',
						'description' => __( 'Whether WP-Cron can run here; nothing is run when it can.', 'affibloom' ),
					),
					'quota_left_today' => array( 'type' => 'integer' ),
				),
				'required'   => array( 'ran', 'cron_works', 'quota_left_today' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$limit = is_int( $input['limit'] ?? null ) ? $input['limit'] : null;
				$run   = ( $this->due_jobs )()->run( ( $this->now )(), $limit );

				return array(
					'ran'              => $run['ran'] ?? array(),
					'cron_works'       => $run['status'],
					'quota_left_today' => ( $this->quota )()->left_today(),
				);
			},
			array( 'rest:POST /jobs/run-due' ),
			array(),
			Confirm::Never,
			null,
			'would_remove',
			null,
			true,
			true
		);
	}

	/**
	 * What check-product-link answers.
	 *
	 * @param string $result One of RESULTS.
	 * @param string $issue  The issue text.
	 * @param string $since  The date the issue began.
	 * @return array{result: string, issue: string, since: string, quota_left_today: int}
	 */
	private function answer( string $result, string $issue, string $since ): array {
		return array(
			'result'           => $result,
			'issue'            => $issue,
			'since'            => $since,
			'quota_left_today' => ( $this->quota )()->left_today(),
		);
	}

	/**
	 * What one check found, in the ability's five words. A product the check does not cover (`check()` answers null) is
	 * `skipped` and never reaches here.
	 *
	 * @param CheckOutcome $outcome The check.
	 */
	private static function result_of( CheckOutcome $outcome ): string {
		return match ( true ) {
			! $outcome->result->was_checked() => 'not_sent',
			$outcome->result->is_ok() => 'ok',
			IssueType::OUT_OF_STOCK === $outcome->result->type => 'out_of_stock',
			default => 'broken',
		};
	}

	/**
	 * The issue text and the date it began, from the row after the check (as the CLI prints them).
	 *
	 * @param CheckOutcome $outcome The check.
	 * @return array{string, string}
	 */
	private static function issue_of( CheckOutcome $outcome ): array {
		$row = $outcome->row;
		if ( null !== $row && $row->is_open() ) {
			return array( $row->issue_type . ' ' . IssueDefinitions::label( $row->issue_type ), null === $row->detection_date ? '' : $row->detection_date->format( 'Y-m-d' ) );
		}

		return array( null !== $row && $row->failures > 0 ? 'second check due in an hour' : '', '' );
	}

	/**
	 * Throws a failure the agent should hear about.
	 *
	 * @param AbilityFailure $failure What to answer.
	 * @throws AbilityFailure Always.
	 */
	private function refuse( AbilityFailure $failure ): never {
		throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
	}
}
