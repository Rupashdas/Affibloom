<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Jobs\JobSlots;
use Affibloom\Application\Jobs\RunNow;
use Affibloom\Application\LinkHealth\LinkCheckService;
use Affibloom\Application\Logs\Logger;
use Affibloom\Domain\Amazon\RequestLog;
use Affibloom\Domain\LinkHealth\CheckPass;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Infrastructure\Logs\FileLog;
use Affibloom\Infrastructure\WordPress\TableClickStore;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AgentLog;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\SystemWriteAbilities;
use Affibloom\Interface\Abilities\RateGuard;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\CronKit;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\InMemoryRequestLedger;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG50: run-background-task and run-cleanup-task, over the real RunNow with fakes behind it (no test asks
 * Amazon, and the clean-up tests use the real click store behind a recording `$wpdb` and the real log files in a temp
 * folder, so "writes nothing" is checked at the query and the file).
 */
final class SystemWriteAbilitiesTest extends TestCase {

	private CronKit $kit;

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_settings' );

	/** @var array<string, mixed> The transients the rate limit keeps. */
	private array $transients = array();

	/** @var list<string> The services the definitions were asked to build. */
	private array $built = array();

	/** @var list<string> Every line the agent log was asked to write. */
	public array $log_lines = array();

	/** @var list<string> The SQL the click table was asked. */
	public array $queries = array();

	/** The Amazon requests used today. */
	private int $used = 100;

	private string $dir = '';

	private ?FileLog $files = null;

	protected function setUp(): void {
		parent::setUp();
		$this->kit        = new CronKit( array( 'auto_monetize_amazon' => true, 'update_pricing_daily' => true, 'keep_genius_formatting' => false ) );
		$this->caps       = array( 'affibloom_settings' );
		$this->transients = array();
		$this->built      = array();
		$this->log_lines  = array();
		$this->queries    = array();
		$this->used       = 100;
		$this->files      = null;
		Functions\when( '__' )->returnArg();
		Functions\when( '_n' )->alias( static fn( string $one, string $many, int $count ): string => 1 === $count ? $one : $many );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
		Functions\when( 'get_transient' )->alias( fn( string $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $name, $value ): bool {
				$this->transients[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_date' )->justReturn( '2026-12-19' );
		$this->dir = sys_get_temp_dir() . '/affibloom-system-' . uniqid();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		foreach ( (array) glob( $this->dir . '/{,.}*', GLOB_BRACE ) as $file ) {
			if ( is_file( (string) $file ) ) {
				unlink( (string) $file );
			}
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir );
		}
		parent::tearDown();
	}

	/** @return list<Ability> */
	private function abilities(): array {
		return ( new SystemWriteAbilities(
			function (): RunNow {
				$this->built[] = 'run_now';

				return $this->kit->run_now( $this->files, $this->files ? new TableClickStore() : null );
			},
			function (): GuardedCatalog {
				$this->built[] = 'quota';

				return $this->quota();
			},
			function (): LinkCheckService {
				$this->built[] = 'link_checks';

				return $this->kit->link_check_service();
			},
			static function (): never {
				throw new LogicException( 'table setup is not part of this test' );
			},
			static function (): never {
				throw new LogicException( 'the upgrader is not part of this test' );
			}
		) )->abilities();
	}

	private function quota(): GuardedCatalog {
		return new GuardedCatalog( new FakeAmazonCatalog(), new InMemoryRequestLedger( new RequestLog( gmdate( 'Y-m-d', CronKit::NOW ), $this->used, 0.0, 0 ) ), static fn(): float => (float) CronKit::NOW );
	}

	private function ability( string $name ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( 'affibloom/' . $name === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( "$name is not defined" );
	}

	private function runner(): Runner {
		$logger = new class( $this ) implements Logger {
			public function __construct( private SystemWriteAbilitiesTest $test ) {}

			public function write( LogType $type, string $message, bool $force = false ): void {
				$this->test->log_lines[] = $type->name . ' ' . $message;
			}
		};
		$guard  = new RateGuard( $this->quota(), new JobSlots( $this->kit->slots, $this->kit->settings ), static fn(): int => CronKit::NOW );

		return new Runner( new AgentLog( $logger, static fn(): string => 'admin', static fn(): bool => true ), static fn(): RateGuard => $guard );
	}

	/** @param array<string, mixed> $input The call's input. */
	private function call( string $name, array $input ): mixed {
		return $this->runner()->execute( $this->ability( $name ) )( $input );
	}

	private function assertRefused( mixed $answer, string $code, int $status ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( $status, $answer->get_error_data()['status'] );

		return $answer;
	}

	/** @param array<string, mixed> $input The call's input. */
	private static function accepts( Ability $ability, array $input ): bool {
		return array() === ProductWriteAbilitiesTest::problems( $ability->input_schema, $input );
	}

	/** @param array<string, mixed> $answer A successful answer. */
	private function assertFitsOutput( string $name, array $answer ): void {
		$this->assertSame( array(), ProductWriteAbilitiesTest::problems( $this->ability( $name )->output_schema, (array) json_decode( (string) json_encode( $answer ), true ) ) );
	}

	/** The click table behind a `$wpdb` that records its SQL, and old logs in a temp folder. */
	private function real_cleanups(): void {
		$test = $this;
		$GLOBALS['wpdb'] = new class( $test ) {
			public string $prefix = 'wp_';

			public function __construct( private SystemWriteAbilitiesTest $test ) {}

			public function prepare( string $query, ...$args ): string {
				foreach ( $args as $arg ) {
					$query = (string) preg_replace( '/%[is]/', "'" . $arg . "'", $query, 1 );
				}

				return $query;
			}

			public function query( string $sql ): int {
				$this->test->queries[] = $sql;

				return 4;
			}

			public function get_var( string $sql ): string {
				$this->test->queries[] = $sql;

				return '4';
			}
		};
		$this->files = new FileLog( $this->dir, static fn(): bool => true, static fn(): int => CronKit::NOW );
		foreach ( array( '2026-11-01', '2026-11-02' ) as $day ) {
			( new FileLog( $this->dir, static fn(): bool => true, static fn(): int => (int) strtotime( $day . ' 12:00:00 UTC' ) ) )->write( LogType::Amazon, 'old' );
		}
		( new FileLog( $this->dir, static fn(): bool => true, static fn(): int => CronKit::NOW - 86400 ) )->write( LogType::Amazon, 'recent' );
		$this->kit->clock = CronKit::NOW;
	}

	/** A log file's name without the part no one can guess. */
	private static function day_and_type( string $file ): string {
		return (string) preg_replace( '/-[a-f0-9]{32}\.log$/', '', basename( $file ) );
	}

	/** @return list<string> The log files in the folder, by day and type. */
	private function log_files(): array {
		$names = array_map( self::day_and_type( ... ), (array) glob( $this->dir . '/*.log' ) );
		sort( $names );

		return $names;
	}

	// What the abilities are.

	public function test_the_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$task    = $this->ability( 'run-background-task' );
		$cleanup = $this->ability( 'run-cleanup-task' );

		$this->assertSame( array( 'cli:wp affibloom check-links', 'cron:affibloom_daily', 'cron:affibloom_link_check_batch', 'cron:affibloom_amazon_refresh', 'cron:affibloom_amazon_refresh_pass', 'cron:affibloom_amazon_import', 'cron:affibloom_genius_cleanup', 'cron:affibloom_link_index_daily' ), $task->covers );
		$this->assertSame( array( 'cron:affibloom_daily' ), $cleanup->covers, 'The click_retention and log_prune notes are comments in the ledger: a cron key has no per-task form' );
		// W O: it writes and asks outside sites (Amazon, merchants); a repeat does more work, so it is not idempotent.
		$this->assertSame( array( false, false, false, true ), array( $task->annotations->readonly, $task->annotations->destructive, $task->annotations->idempotent, $task->annotations->open_world ) );
		// D: it deletes; a repeat finds nothing more to delete.
		$this->assertSame( array( false, true, true, false ), array( $cleanup->annotations->readonly, $cleanup->annotations->destructive, $cleanup->annotations->idempotent, $cleanup->annotations->open_world ) );
		$this->assertSame( array( true, true ), array( $task->spends_quota, $task->background ) );
		$this->assertNotNull( $task->spends_quota_when );
		$this->assertSame( array( false, false ), array( $cleanup->spends_quota, $cleanup->background ) );
		$this->assertSame( Confirm::Never, $task->confirm );
		$this->assertNull( $task->preview );
		$this->assertSame( Confirm::Always, $cleanup->confirm );
		$this->assertNotNull( $cleanup->preview );
		$this->assertSame( array( 'task' ), $task->input_schema['required'] );
		$this->assertSame( array( 'task' ), $cleanup->input_schema['required'] );
		$this->assertSame( RunNow::PASSES, $task->input_schema['properties']['task']['enum'] );
		$this->assertSame( RunNow::CLEANUPS, $cleanup->input_schema['properties']['task']['enum'] );
	}

	public function test_the_descriptions_say_what_is_true_by_code_and_status(): void {
		$task = $this->ability( 'run-background-task' )->description;
		foreach ( array( 'amazon_import', 'price_refresh', 'link_check_pass', 'link_index_daily', 'genius_cleanup', 'ran', 'reason', 'locked', 'busy', 'slots_full', 'off', 'progress', 'quota_left_today', 'affibloom_quota_low', 'affibloom_busy', '429', 'affibloom_rate_limited', 'retry_after', '30 outside calls', 'ability_invalid_input', '400', 'settings right', 'WP-Cron', 'Keep Geni.us Formatting', 'Auto-Monetization', 'get-system-status', 'not an error', 'running (price_refresh only', '25 hours', 'affibloom_link_index_indexed', 'outside this call\'s reserve check', 'retried' ) as $words ) {
			$this->assertStringContainsString( $words, $task, $words );
		}
		$cleanup = $this->ability( 'run-cleanup-task' )->description;
		foreach ( array( 'click_retention', 'log_prune', '400 days', '14 days', 'deleted', 'dry_run', 'would_delete', 'files', 'affibloom_confirm_required', 'confirm: true', '400', 'ability_invalid_input', 'settings right', 'cannot be undone', 'no outside call' ) as $words ) {
			$this->assertStringContainsString( $words, $cleanup, $words );
		}
	}

	public function test_the_input_schemas_take_what_the_abilities_say(): void {
		$task    = $this->ability( 'run-background-task' );
		$cleanup = $this->ability( 'run-cleanup-task' );

		foreach ( RunNow::PASSES as $name ) {
			$this->assertTrue( self::accepts( $task, array( 'task' => $name ) ), $name );
		}
		$this->assertFalse( self::accepts( $task, array() ), 'task is required' );
		$this->assertNotContains( 'click_retention', $task->input_schema['properties']['task']['enum'], 'A clean-up is the other ability' );
		$this->assertFalse( self::accepts( $task, array( 'task' => 'amazon_import', 'dry_run' => true ) ), 'No dry run: the task has no preview' );
		$this->assertFalse( self::accepts( $task, array( 'task' => 'amazon_import', 'confirm' => true ) ), 'No confirm: the task deletes nothing' );
		$this->assertTrue( self::accepts( $cleanup, array( 'task' => 'log_prune', 'dry_run' => true, 'confirm' => false ) ) );
		$this->assertNotContains( 'amazon_import', $cleanup->input_schema['properties']['task']['enum'], 'A background task is the other ability' );
		$this->assertFalse( self::accepts( $cleanup, array( 'task' => 'log_prune', 'confirm' => 'yes' ) ) );
		$this->assertFalse( self::accepts( $cleanup, array( 'dry_run' => true ) ) );
	}

	public function test_permission_is_the_settings_right_and_nothing_is_built_to_decide_it(): void {
		foreach ( array( 'run-background-task' => array( 'task' => 'amazon_import' ), 'run-cleanup-task' => array( 'task' => 'log_prune' ) ) as $name => $input ) {
			$permit = $this->runner()->permit( $this->ability( $name ) );
			$this->assertTrue( $permit( $input ), "$name for the settings right" );
			foreach ( array( array( 'affibloom_products' ), array( 'manage_options' ), array() ) as $caps ) {
				$this->caps = $caps;
				$this->assertFalse( $permit( $input ), "$name for " . json_encode( $caps ) );
			}
			$this->caps = array( 'affibloom_settings' );
		}
		$this->assertSame( array(), $this->built );
	}

	// run-background-task.

	public function test_a_task_runs_one_pass_and_answers_it_with_the_quota_left(): void {
		$this->kit->import_rows->amazon = array( array( 'asin' => 'B00TEST123', 'country' => 'us', 'domain' => 'amazon.com', 'tag' => '' ) );

		$answer = $this->call( 'run-background-task', array( 'task' => 'amazon_import' ) );

		$this->assertSame(
			array(
				'task'             => 'amazon_import',
				'ran'              => true,
				'progress'         => array(
					'running'   => false,
					'total'     => 1,
					'completed' => 1,
					'made'      => 1,
				),
				'quota_left_today' => GuardedCatalog::DAILY_LIMIT - 100,
			),
			$answer
		);
		$this->assertFitsOutput( 'run-background-task', $answer );
		$this->assertContains( 'Agent admin affibloom/run-background-task ok', $this->log_lines );
	}

	public function test_every_task_answers_a_result_that_fits_the_output_schema(): void {
		$this->kit->pass                  = CheckPass::from_array( null );
		$this->kit->price_due             = array( array( 'asin' => 'B0AAAAAAAA', 'country' => 'us', 'link' => 'l' ) );
		$this->kit->genius_products       = \Mockery::mock( \Affibloom\Domain\Product\ProductRepository::class );
		$this->kit->genius_products->shouldReceive( 'genius_ids' )->andReturn( array() );
		foreach ( RunNow::PASSES as $name ) {
			$answer = $this->call( 'run-background-task', array( 'task' => $name ) );

			$this->assertIsArray( $answer, $name );
			$this->assertSame( $name, $answer['task'] );
			$this->assertTrue( $answer['ran'], $name );
			$this->assertFitsOutput( 'run-background-task', $answer );
		}
	}

	public function test_a_held_lock_is_an_answer_and_not_an_error(): void {
		$this->kit->lock->held_by_other = true;

		foreach ( array( 'amazon_import', 'link_check_pass' ) as $name ) {
			$answer = $this->call( 'run-background-task', array( 'task' => $name ) );

			$this->assertIsArray( $answer, $name );
			$this->assertSame( array( $name, false, 'locked' ), array( $answer['task'], $answer['ran'], $answer['reason'] ), $name );
			$this->assertFitsOutput( 'run-background-task', $answer );
		}
		$this->assertContains( 'Agent admin affibloom/run-background-task ok', $this->log_lines );
	}

	public function test_the_geni_us_pass_and_a_going_price_refresh_are_answers_that_fit_the_schema(): void {
		$this->kit->genius_lock->held_by_other = true;
		$answer                                = $this->call( 'run-background-task', array( 'task' => 'genius_cleanup' ) );
		$this->assertSame( array( false, 'locked' ), array( $answer['ran'], $answer['reason'] ) );
		$this->assertFitsOutput( 'run-background-task', $answer );

		$this->kit->price_run = new \Affibloom\Domain\Amazon\RefreshRun( array( array( 'asin' => 'B0BBBBBBBB', 'country' => 'us', 'link' => 'l' ) ), CronKit::NOW );
		$answer               = $this->call( 'run-background-task', array( 'task' => 'price_refresh' ) );
		$this->assertSame( array( false, 'running' ), array( $answer['ran'], $answer['reason'] ) );
		$this->assertFitsOutput( 'run-background-task', $answer );
	}

	public function test_a_task_that_is_switched_off_or_a_busy_server_is_an_answer_too(): void {
		$off = new CronKit( array( 'auto_monetize_amazon' => false ) );
		$this->kit = $off;
		$answer    = $this->call( 'run-background-task', array( 'task' => 'amazon_import' ) );
		$this->assertSame( array( false, 'off' ), array( $answer['ran'], $answer['reason'] ) );
		$this->assertFitsOutput( 'run-background-task', $answer );

		$this->kit = new CronKit();
		$this->kit->busy();
		$answer = $this->call( 'run-background-task', array( 'task' => 'link_check_pass' ) );
		$this->assertSame( array( false, 'busy' ), array( $answer['ran'], $answer['reason'] ) );
	}

	public function test_the_amazon_tasks_are_refused_at_the_quota_reserve_and_nothing_runs(): void {
		$this->used = GuardedCatalog::DAILY_LIMIT - GuardedCatalog::RESERVE;
		$this->kit->import_rows->amazon = array( array( 'asin' => 'B00TEST123', 'country' => 'us', 'domain' => 'amazon.com', 'tag' => '' ) );
		$this->kit->price_due           = array( array( 'asin' => 'B0AAAAAAAA', 'country' => 'us', 'link' => 'l' ) );

		foreach ( array( 'amazon_import', 'price_refresh' ) as $name ) {
			$this->transients = array();
			$this->assertRefused( $this->call( 'run-background-task', array( 'task' => $name ) ), 'affibloom_quota_low', 429 );
		}

		$this->assertSame( 0, $this->kit->lock->acquired, 'The import did not even take its lock' );
		$this->assertSame( array(), $this->kit->import_rows->tied );
		$this->assertSame( array(), $this->kit->amazon->batches, 'Amazon was not asked' );
		$this->assertContains( 'Agent admin affibloom/run-background-task refused affibloom_quota_low', $this->log_lines );
	}

	public function test_the_tasks_that_ask_amazon_nothing_still_run_at_the_reserve(): void {
		$this->used                 = GuardedCatalog::DAILY_LIMIT - GuardedCatalog::RESERVE;
		$this->kit->genius_products = \Mockery::mock( \Affibloom\Domain\Product\ProductRepository::class );
		$this->kit->genius_products->shouldReceive( 'genius_ids' )->andReturn( array( 12, 11 ) );
		$this->kit->genius_products->shouldReceive( 'get' )->andReturn( null );

		// The geni.us clean-up asks Amazon only while the product API is set up (its resave may fetch the item).
		foreach ( array( 'link_index_daily', 'genius_cleanup' ) as $name ) {
			$this->transients = array();
			$answer           = $this->call( 'run-background-task', array( 'task' => $name ) );

			$this->assertIsArray( $answer, $name );
			$this->assertTrue( $answer['ran'], $name );
		}
		// The link check asks Amazon only while the product API is set up.
		$this->transients = array();
		$this->kit->pass  = CheckPass::from_array( null );
		$answer           = $this->call( 'run-background-task', array( 'task' => 'link_check_pass' ) );
		$this->assertIsArray( $answer );
		$this->assertTrue( $answer['ran'] );
		$this->assertSame( GuardedCatalog::RESERVE, $answer['quota_left_today'] );

		$this->transients             = array();
		$this->kit->amazon_configured = true;
		$this->assertRefused( $this->call( 'run-background-task', array( 'task' => 'link_check_pass' ) ), 'affibloom_quota_low', 429 );

		$this->transients = array();
		$this->kit->genius_told = array();
		$this->assertRefused( $this->call( 'run-background-task', array( 'task' => 'genius_cleanup' ) ), 'affibloom_quota_low', 429 );
		$this->assertSame( array(), $this->kit->genius_told, 'Nothing was run or taken over' );
		$this->assertSame( 1, $this->kit->genius_lock->acquired, 'Only the run before the Amazon API was set up took the lock' );
	}

	public function test_taken_job_slots_refuse_the_task_with_429_busy_and_nothing_runs(): void {
		$this->kit->slots_full();
		$this->kit->pass = CheckPass::from_array( null );

		$this->assertRefused( $this->call( 'run-background-task', array( 'task' => 'link_check_pass' ) ), 'affibloom_busy', 429 );

		$this->assertSame( 0, $this->kit->lock->acquired );
		$this->assertSame( '', $this->kit->pass->date, 'Nothing was started' );
	}

	public function test_the_31st_call_in_a_minute_is_refused_with_retry_after(): void {
		$this->transients['affibloom_ability_rate_7'] = array(
			'start' => CronKit::NOW - 20,
			'count' => 30,
		);

		$error = $this->assertRefused( $this->call( 'run-background-task', array( 'task' => 'link_index_daily' ) ), 'affibloom_rate_limited', 429 );

		$this->assertSame( 40, $error->get_error_data()['retry_after'] );
	}

	// run-cleanup-task.

	public function test_a_cleanup_with_confirm_deletes_and_says_how_many(): void {
		$this->real_cleanups();

		$clicks = $this->call( 'run-cleanup-task', array( 'task' => 'click_retention', 'confirm' => true ) );
		$logs   = $this->call( 'run-cleanup-task', array( 'task' => 'log_prune', 'confirm' => true ) );

		$this->assertSame( array( 'deleted' => 4 ), $clicks );
		$this->assertSame( array( 'deleted' => 2 ), $logs );
		$this->assertFitsOutput( 'run-cleanup-task', $clicks );
		$this->assertFitsOutput( 'run-cleanup-task', $logs );
		$this->assertSame( array( gmdate( 'Y_m_d', CronKit::NOW - 86400 ) . '_amazon' ), $this->log_files(), 'The two logs older than 14 days went, the recent one stayed' );
		$this->assertCount( 1, array_filter( $this->queries, static fn( string $sql ): bool => str_starts_with( $sql, 'DELETE FROM' ) ) );
		$this->assertContains( 'Agent admin affibloom/run-cleanup-task ok', $this->log_lines );
	}

	public function test_cleanup_dry_run_writes_nothing(): void {
		$this->real_cleanups();
		$before = $this->log_files();

		$clicks  = $this->call( 'run-cleanup-task', array( 'task' => 'click_retention', 'dry_run' => true ) );
		$logs    = $this->call( 'run-cleanup-task', array( 'task' => 'log_prune', 'dry_run' => true, 'confirm' => true ) );

		$this->assertSame(
			array(
				'would_delete' => 4,
				'dry_run'      => true,
			),
			$clicks
		);
		$this->assertSame( array( 'would_delete', 'files', 'dry_run' ), array_keys( $logs ) );
		$this->assertSame( array( 2, array( '2026_11_01_amazon', '2026_11_02_amazon' ), true ), array( $logs['would_delete'], array_map( self::day_and_type( ... ), $logs['files'] ), $logs['dry_run'] ) );
		$this->assertFitsOutput( 'run-cleanup-task', $clicks );
		$this->assertFitsOutput( 'run-cleanup-task', $logs );
		$this->assertSame( array(), array_filter( $this->queries, static fn( string $sql ): bool => ! str_starts_with( $sql, 'SELECT COUNT(*)' ) ), 'Only the COUNT ran: no DELETE query' );
		$this->assertCount( 1, $this->queries );
		$this->assertSame( $before, $this->log_files(), 'No file was removed' );
		$this->assertCount( 3, $before );
		$this->assertContains( 'Agent admin affibloom/run-cleanup-task ok dry_run', $this->log_lines );
	}

	public function test_cleanup_without_confirm_lists_the_count(): void {
		$this->real_cleanups();

		$clicks = $this->assertRefused( $this->call( 'run-cleanup-task', array( 'task' => 'click_retention' ) ), 'affibloom_confirm_required', 400 );
		$logs   = $this->assertRefused( $this->call( 'run-cleanup-task', array( 'task' => 'log_prune', 'confirm' => false ) ), 'affibloom_confirm_required', 400 );

		$this->assertSame( 4, $clicks->get_error_data()['would_delete'] );
		$this->assertSame( 2, $logs->get_error_data()['would_delete'] );
		$this->assertSame( array( '2026_11_01_amazon', '2026_11_02_amazon' ), array_map( self::day_and_type( ... ), $logs->get_error_data()['files'] ) );
		$this->assertSame( array(), array_filter( $this->queries, static fn( string $sql ): bool => ! str_starts_with( $sql, 'SELECT COUNT(*)' ) ), 'Nothing was deleted' );
		$this->assertCount( 3, $this->log_files() );
		$this->assertContains( 'Agent admin affibloom/run-cleanup-task refused affibloom_confirm_required', $this->log_lines );
	}

	public function test_a_dry_run_is_not_counted_against_the_rate_limit_and_a_cleanup_is_closed_world(): void {
		$this->real_cleanups();
		$this->transients['affibloom_ability_rate_7'] = array(
			'start' => CronKit::NOW - 20,
			'count' => 30,
		);

		$this->assertSame( array( 'would_delete' => 4, 'dry_run' => true ), $this->call( 'run-cleanup-task', array( 'task' => 'click_retention', 'dry_run' => true ) ) );
		$this->assertSame( array( 'deleted' => 4 ), $this->call( 'run-cleanup-task', array( 'task' => 'click_retention', 'confirm' => true ) ), 'A clean-up asks no outside site: the 30-call limit does not meet it' );
	}
}
