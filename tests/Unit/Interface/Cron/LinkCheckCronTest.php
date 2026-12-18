<?php
namespace Affibloom\Tests\Unit\Interface\Cron;

use Affibloom\Application\LinkHealth\AmazonProductCheck;
use Affibloom\Application\LinkHealth\LinkCheckService;
use Affibloom\Application\LinkHealth\LinkStatusChecker;
use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Domain\LinkHealth\CheckPass;
use Affibloom\Domain\LinkHealth\CheckPassRepository;
use Affibloom\Domain\LinkHealth\CheckResult;
use Affibloom\Domain\LinkHealth\IssueType;
use Affibloom\Domain\LinkHealth\LinkIssue;
use Affibloom\Interface\Cron\LinkCheckCron;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkIssues;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use DateTimeImmutable;
use Mockery;
use ReflectionClass;
use ReflectionProperty;

/**
 * The link check's catch-up (exit check finding, 2026-11-22) runs on admin_init, which WordPress also fires for a
 * visitor's admin-ajax.php and admin-post.php requests: as the link index's (37A, S4), a request without Affibloom's
 * capability reads nothing and queues nothing.
 */
final class LinkCheckCronTest extends TestCase {

	private const NOW = 1797588000;

	public function test_a_request_without_the_capability_queues_nothing(): void {
		Functions\expect( 'current_user_can' )->once()->with( 'affibloom_products' )->andReturn( false );
		Functions\expect( 'wp_next_scheduled' )->never();
		// Built without its parts: any use of one (the check, the job) would fail the test.
		$cron = ( new ReflectionClass( LinkCheckCron::class ) )->newInstanceWithoutConstructor();

		$cron->catch_up();

		self::assertTrue( true, 'returned before touching the pass' );
	}

	public function test_the_second_check_is_scheduled_an_hour_ahead_on_the_product_event(): void {
		$scheduled = array();
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		Functions\when( 'wp_schedule_single_event' )->alias(
			static function ( int $time, string $hook, array $args = array() ) use ( &$scheduled ): bool {
				$scheduled[] = array( $time, $hook, $args );

				return true;
			}
		);
		$before = time();

		LinkCheckCron::schedule_second_check( 42 );

		self::assertCount( 1, $scheduled );
		self::assertSame( 'affibloom_link_check_product', $scheduled[0][1] );
		self::assertSame( array( 42 ), $scheduled[0][2] );
		self::assertGreaterThanOrEqual( $before + 3600, $scheduled[0][0] );
		self::assertLessThanOrEqual( time() + 3600, $scheduled[0][0] );
	}

	public function test_the_waiting_second_check_is_cleared_before_the_new_one_is_scheduled(): void {
		$calls = array();
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			static function ( string $hook, array $args = array() ) use ( &$calls ): int {
				$calls[] = array( 'clear', $hook, $args );

				return 1;
			}
		);
		Functions\when( 'wp_schedule_single_event' )->alias(
			static function ( int $time, string $hook, array $args = array() ) use ( &$calls ): bool {
				$calls[] = array( 'schedule', $hook, $args );

				return true;
			}
		);

		LinkCheckCron::schedule_second_check( 42 );

		self::assertSame(
			array(
				array( 'clear', 'affibloom_link_check_product', array( 42 ) ),
				array( 'schedule', 'affibloom_link_check_product', array( 42 ) ),
			),
			$calls
		);
	}

	public function test_a_link_that_flaps_keeps_one_second_check_an_hour_after_the_latest_first_failure(): void {
		// WordPress drops an identical event within 10 minutes of a pending one (wp_schedule_single_event()).
		$queue = array();
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			static function ( string $hook, array $args = array() ) use ( &$queue ): int {
				$before = count( $queue );
				$queue  = array_values( array_filter( $queue, static fn( array $event ): bool => $event[1] !== $hook || $event[2] !== $args ) );

				return $before - count( $queue );
			}
		);
		Functions\when( 'wp_schedule_single_event' )->alias(
			static function ( int $time, string $hook, array $args = array() ) use ( &$queue ): bool {
				foreach ( $queue as $event ) {
					if ( $event[1] === $hook && $event[2] === $args && abs( $event[0] - $time ) < 600 ) {
						return false;
					}
				}
				$queue[] = array( $time, $hook, $args );

				return true;
			}
		);

		LinkCheckCron::schedule_second_check( 42 ); // Fails; the link is ok again; fails once more a few minutes later.
		$first = $queue[0][0];
		LinkCheckCron::schedule_second_check( 42 );

		self::assertCount( 1, $queue, 'One pending second check for the product' );
		self::assertGreaterThanOrEqual( $first, $queue[0][0], 'Set by the latest first failure, not the first' );
		self::assertGreaterThanOrEqual( time() + 3600 - 1, $queue[0][0] );
	}

	public function test_a_first_failure_found_by_the_product_event_schedules_the_second_check(): void {
		$fixture = $this->cron( array( 7 => 'https://shop.example/a' ) );
		$fixture['status']->answer = CheckResult::failed( 404 );
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( 'affibloom_link_check_product', array( 7 ) );
		Functions\expect( 'wp_schedule_single_event' )->once()->with( Mockery::type( 'int' ), 'affibloom_link_check_product', array( 7 ) );

		$fixture['cron']->product( '7' );

		self::assertSame( 1, $fixture['issues']->get( 7 )->failures );
	}

	public function test_a_result_that_changes_nothing_schedules_nothing(): void {
		$then    = new DateTimeImmutable( '@' . ( self::NOW - 60 ) );
		$fixture = $this->cron( array( 7 => 'https://shop.example/a' ) );
		$fixture['issues']->save( new LinkIssue( 7, IssueType::NONE, 'https://shop.example/a', null, false, null, $then, 1, $then, '404' ) );
		$fixture['status']->answer = CheckResult::failed( 404 );
		Functions\expect( 'wp_clear_scheduled_hook' )->never();
		Functions\expect( 'wp_schedule_single_event' )->never();

		$fixture['cron']->product( 7 );

		self::assertSame( 1, $fixture['status']->calls, 'It was checked, and nothing changed' );
	}

	public function test_a_product_the_check_does_not_cover_schedules_nothing(): void {
		$fixture = $this->cron( array() );
		Functions\expect( 'wp_clear_scheduled_hook' )->never();
		Functions\expect( 'wp_schedule_single_event' )->never();

		$fixture['cron']->product( 99 );

		self::assertSame( 0, $fixture['status']->calls, 'Nothing was asked' );
	}

	/**
	 * The cron over the real check service, on in-memory rows and a scripted link checker.
	 *
	 * @param array<int, string> $destinations Product ID => link the check covers.
	 * @return array{cron: LinkCheckCron, issues: InMemoryLinkIssues, status: object}
	 */
	private function cron( array $destinations ): array {
		$issues = new InMemoryLinkIssues( $destinations );
		$status = new class() implements LinkStatusChecker {
			public CheckResult $answer;

			public int $calls = 0;

			public function status( string $url ): CheckResult {
				++$this->calls;

				return $this->answer ?? CheckResult::ok();
			}
		};
		$passes = new class() implements CheckPassRepository {
			public function get(): CheckPass {
				return CheckPass::from_array( null );
			}

			public function save( CheckPass $pass ): void {}
		};
		$amazon = new class() implements AmazonProductCheck {
			public function is_configured(): bool {
				return false;
			}

			public function status( string $asin, string $country ): CheckResult {
				return CheckResult::not_executed();
			}
		};
		$job    = new class() implements BackgroundJob {
			public function dispatch( int $delay = 0 ): void {}
		};
		$checks = new LinkCheckService( $issues, $passes, $status, $amazon, $job, new InMemorySettingsRepository(), static fn(): DateTimeImmutable => new DateTimeImmutable( '@' . self::NOW ), static function ( int $id, string $url, string $type ): void {} );
		$cron   = ( new ReflectionClass( LinkCheckCron::class ) )->newInstanceWithoutConstructor();
		( new ReflectionProperty( LinkCheckCron::class, 'checks' ) )->setValue( $cron, $checks );

		return array(
			'cron'   => $cron,
			'issues' => $issues,
			'status' => $status,
		);
	}
}
