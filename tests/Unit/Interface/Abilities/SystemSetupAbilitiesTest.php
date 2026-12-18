<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Logs\Logger;
use Affibloom\Application\Shell\TableSetup;
use Affibloom\Application\Upgrade\Migrations;
use Affibloom\Application\Upgrade\StepFailed;
use Affibloom\Application\Upgrade\Upgrader;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Domain\Schema\Tables;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AgentLog;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\SystemWriteAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\RecordingLock;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use RuntimeException;
use WP_Error;

/**
 * Phase A, Task AG51: repair-database (S) and run-upgrade (M), over the real TableSetup and Upgrader with fakes behind
 * them. A user with the settings right but not manage_options is refused run-upgrade before anything is built.
 */
final class SystemSetupAbilitiesTest extends TestCase {

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_settings', 'manage_options' );

	/** @var list<string> The services the definitions were asked to build. */
	public array $built = array();

	/** @var list<string> Every line the agent log was asked to write. */
	public array $log_lines = array();

	/** @var list<array{table: string, changes: list<string>, error: string}> What the tables answer. */
	private array $rows = array();

	/** How often the tables were repaired. */
	public int $repaired = 0;

	private RecordingLock $lock;

	private bool $pending = true;

	/** @var list<int> The steps the migrations run. */
	private array $steps = array( 15, 16 );

	private ?StepFailed $fails = null;

	/** How often the steps were run. */
	public int $ran = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->caps      = array( 'affibloom_settings', 'manage_options' );
		$this->built     = array();
		$this->log_lines = array();
		$this->rows      = array(
			array( 'table' => 'wp_affibloom_clicks', 'changes' => array(), 'error' => '' ),
			array( 'table' => 'wp_affibloom_variants', 'changes' => array( 'Created table wp_affibloom_variants' ), 'error' => '' ),
			array( 'table' => 'wp_affibloom_issues', 'changes' => array(), 'error' => 'The table wp_affibloom_issues could not be created: Disk full' ),
		);
		$this->repaired  = 0;
		$this->lock      = new RecordingLock();
		$this->pending   = true;
		$this->steps     = array( 15, 16 );
		$this->fails     = null;
		$this->ran       = 0;
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$test = $this;

		return ( new SystemWriteAbilities(
			static function (): never {
				throw new LogicException( 'run-now is not part of this test' );
			},
			static function (): never {
				throw new LogicException( 'quota is not part of this test' );
			},
			static function (): never {
				throw new LogicException( 'link checks are not part of this test' );
			},
			function () use ( $test ): TableSetup {
				$test->built[] = 'table_setup';

				return new TableSetup(
					new class( $test, $this->rows ) implements Tables {
						/** @param list<array{table: string, changes: list<string>, error: string}> $rows */
						public function __construct( private SystemSetupAbilitiesTest $test, private array $rows ) {}
						public function repair(): array {
							++$this->test->repaired;

							return $this->rows;
						}
					}
				);
			},
			function () use ( $test ): Upgrader {
				$test->built[] = 'upgrader';

				return new Upgrader(
					$this->lock,
					new class( $test, $this->pending, $this->steps, $this->fails ) implements Migrations {
						/** @param list<int> $steps */
						public function __construct( private SystemSetupAbilitiesTest $test, private bool $pending, private array $steps, private ?StepFailed $fails ) {}
						public function pending(): bool {
							return $this->pending;
						}
						public function run(): array {
							++$this->test->ran;
							if ( null !== $this->fails ) {
								throw $this->fails;
							}

							return $this->steps;
						}
					}
				);
			}
		) )->abilities();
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
			public function __construct( private SystemSetupAbilitiesTest $test ) {}

			public function write( LogType $type, string $message, bool $force = false ): void {
				$this->test->log_lines[] = $type->name . ' ' . $message;
			}
		};

		return new Runner( new AgentLog( $logger, static fn(): string => 'admin', static fn(): bool => true ) );
	}

	/** @param array<string, mixed> $input The call's input. */
	private function call( string $name, array $input = array() ): mixed {
		return $this->runner()->execute( $this->ability( $name ) )( $input );
	}

	/** @param array<string, mixed> $answer A successful answer. */
	private function assertFitsOutput( string $name, array $answer ): void {
		$this->assertSame( array(), ProductWriteAbilitiesTest::problems( $this->ability( $name )->output_schema, (array) json_decode( (string) json_encode( $answer ), true ) ) );
	}

	private function failure( StepFailed $failure ): WP_Error {
		$this->fails = $failure;
		$answer      = $this->call( 'run-upgrade' );
		$this->assertInstanceOf( WP_Error::class, $answer );

		return $answer;
	}

	public function test_the_abilities_follow_the_catalog_rules_and_say_what_they_cover(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$repair  = $this->ability( 'repair-database' );
		$upgrade = $this->ability( 'run-upgrade' );

		$this->assertSame( array( 'screen:db-status' ), $repair->covers );
		$this->assertSame( array( 'cli:wp affibloom upgrade' ), $upgrade->covers );
		// W I: it writes, and a repeat changes nothing more.
		$this->assertSame( array( false, false, true, false ), array( $repair->annotations->readonly, $repair->annotations->destructive, $repair->annotations->idempotent, $repair->annotations->open_world ) );
		// W: it writes; a repeat after a failed step goes on from it, so it is not idempotent.
		$this->assertSame( array( false, false, false, false ), array( $upgrade->annotations->readonly, $upgrade->annotations->destructive, $upgrade->annotations->idempotent, $upgrade->annotations->open_world ) );
		foreach ( array( $repair, $upgrade ) as $ability ) {
			$this->assertSame( Confirm::Never, $ability->confirm, $ability->name );
			$this->assertNull( $ability->preview, $ability->name );
			$this->assertFalse( $ability->spends_quota, $ability->name );
			$this->assertFalse( $ability->background, $ability->name );
			$this->assertArrayNotHasKey( 'properties', $ability->input_schema, $ability->name . ' takes no input' );
		}
	}

	public function test_the_descriptions_say_what_is_true_by_code_and_status(): void {
		$repair = $this->ability( 'repair-database' )->description;
		foreach ( array( 'DB Status', 'missing', 'adds', 'never drops', 'unchanged', 'changed', 'failed', 'lines', 'does not stop', 'repeat', 'table', 'result', 'get-system-status', 'settings right' ) as $words ) {
			$this->assertStringContainsString( $words, $repair, $words );
		}
		$upgrade = $this->ability( 'run-upgrade' )->description;
		foreach ( array( 'nothing', 'locked', 'done', 'steps', 'failed', 'affibloom_upgrade_failed', '500', 'step', 'message', 'not an error', 'five minutes', 'recorded', 'next admin page', 'manage_options', 'get-system-status', 'upgrade_pending', 'not wrapped in a transaction' ) as $words ) {
			$this->assertStringContainsString( $words, $upgrade, $words );
		}
	}

	public function test_the_input_schemas_take_no_input(): void {
		foreach ( array( 'repair-database', 'run-upgrade' ) as $name ) {
			$ability = $this->ability( $name );
			$this->assertSame( array(), ProductWriteAbilitiesTest::problems( $ability->input_schema, array() ), $name );
			foreach ( array( array( 'confirm' => true ), array( 'dry_run' => true ), array( 'step' => 3 ) ) as $input ) {
				$this->assertNotSame( array(), ProductWriteAbilitiesTest::problems( $ability->input_schema, $input ), $name . ' ' . json_encode( $input ) );
			}
		}
	}

	public function test_repair_database_needs_the_settings_right_and_run_upgrade_needs_manage_options_and_nothing_is_built(): void {
		$repair  = $this->runner()->permit( $this->ability( 'repair-database' ) );
		$upgrade = $this->runner()->permit( $this->ability( 'run-upgrade' ) );

		$this->assertTrue( $repair( array() ) );
		$this->assertTrue( $upgrade( array() ) );

		// The settings right without manage_options (Settings, Permissions opens S to an Editor): repair yes, upgrade no.
		$this->caps = array( 'affibloom_settings' );
		$this->assertTrue( $repair( array() ) );
		$this->assertFalse( $upgrade( array() ), 'a settings-right non-admin is refused run-upgrade' );

		foreach ( array( array( 'affibloom_products' ), array( 'manage_options' ), array() ) as $caps ) {
			$this->caps = $caps;
			if ( array( 'manage_options' ) !== $caps ) {
				$this->assertFalse( $repair( array() ), json_encode( $caps ) );
			}
			$this->assertSame( array( 'manage_options' ) === $caps, $upgrade( array() ), json_encode( $caps ) );
		}
		$this->assertSame( array(), $this->built, 'Nothing was built to decide who may call' );
		$this->assertSame( 0, $this->repaired );
		$this->assertSame( 0, $this->ran );
	}

	// repair-database.

	public function test_repair_answers_one_row_per_table_with_its_result_and_lines(): void {
		$answer = $this->call( 'repair-database' );

		$this->assertSame(
			array(
				'tables' => array(
					array( 'table' => 'wp_affibloom_clicks', 'result' => 'unchanged', 'lines' => array() ),
					array( 'table' => 'wp_affibloom_variants', 'result' => 'changed', 'lines' => array( 'Created table wp_affibloom_variants' ) ),
					array( 'table' => 'wp_affibloom_issues', 'result' => 'failed', 'lines' => array( 'The table wp_affibloom_issues could not be created: Disk full' ) ),
				),
			),
			$answer
		);
		$this->assertFitsOutput( 'repair-database', $answer );
		$this->assertSame( 1, $this->repaired );
		$this->assertContains( 'Agent admin affibloom/repair-database ok', $this->log_lines );
	}

	public function test_a_failed_tables_reason_goes_through_the_cleaner_and_the_others_lines_are_untouched(): void {
		$this->rows = array(
			array( 'table' => 'wp_affibloom_clicks', 'changes' => array( "Added column `x` to wp_affibloom_clicks" ), 'error' => '' ),
			array( 'table' => 'wp_affibloom_issues', 'changes' => array(), 'error' => "The table wp_affibloom_issues could not be created: CREATE command denied to user 'wp'@'localhost' for table 'wp_affibloom_issues'" ),
			array( 'table' => 'wp_affibloom_variants', 'changes' => array(), 'error' => "The table wp_affibloom_variants could not be created: cannot write /home/john/My Sites/db/x.ibd" ),
		);

		$answer = $this->call( 'repair-database' );

		$this->assertSame( array( 'Added column `x` to wp_affibloom_clicks' ), $answer['tables'][0]['lines'] );
		$this->assertSame( array( "The table wp_affibloom_issues could not be created: CREATE command denied to user '...'@'...' for table '...'" ), $answer['tables'][1]['lines'] );
		$this->assertSame( array( 'The table wp_affibloom_variants could not be created: cannot write [path]' ), $answer['tables'][2]['lines'] );
		$this->assertFitsOutput( 'repair-database', $answer );
	}

	public function test_a_failed_table_is_still_an_answer_and_not_an_error(): void {
		$answer = $this->call( 'repair-database' );

		$this->assertIsArray( $answer );
		$this->assertNotInstanceOf( WP_Error::class, $answer );
	}

	public function test_a_site_whose_tables_are_all_current_answers_unchanged_for_each(): void {
		$this->rows = array(
			array( 'table' => 'wp_affibloom_clicks', 'changes' => array(), 'error' => '' ),
			array( 'table' => 'wp_affibloom_variants', 'changes' => array(), 'error' => '' ),
		);

		$first  = $this->call( 'repair-database' );
		$second = $this->call( 'repair-database' );

		$this->assertSame( array( 'unchanged', 'unchanged' ), array_column( $first['tables'], 'result' ) );
		$this->assertSame( $first, $second, 'A repeat changes nothing more' );
	}

	// run-upgrade.

	public function test_nothing_pending_answers_nothing_and_takes_no_lock(): void {
		$this->pending = false;

		$answer = $this->call( 'run-upgrade' );

		$this->assertSame( array( 'result' => 'nothing' ), $answer );
		$this->assertFitsOutput( 'run-upgrade', $answer );
		$this->assertSame( array( 0, 0 ), array( $this->lock->acquired, $this->ran ) );
	}

	public function test_pending_steps_run_and_the_answer_lists_them(): void {
		$answer = $this->call( 'run-upgrade' );

		$this->assertSame( array( 'result' => 'done', 'steps' => array( 15, 16 ) ), $answer );
		$this->assertFitsOutput( 'run-upgrade', $answer );
		$this->assertSame( array( 1, 1, 1 ), array( $this->lock->acquired, $this->lock->released, $this->ran ) );
		$this->assertContains( 'Agent admin affibloom/run-upgrade ok', $this->log_lines );
	}

	public function test_a_held_lock_is_an_answer_and_not_an_error_and_runs_nothing(): void {
		$this->lock->held_by_other = true;

		$answer = $this->call( 'run-upgrade' );

		$this->assertSame( array( 'result' => 'locked' ), $answer );
		$this->assertFitsOutput( 'run-upgrade', $answer );
		$this->assertSame( 0, $this->ran );
		$this->assertContains( 'Agent admin affibloom/run-upgrade ok', $this->log_lines );
	}

	public function test_a_failed_step_is_a_500_affibloom_upgrade_failed_naming_the_step(): void {
		$answer = $this->failure( new StepFailed( 3, new RuntimeException( 'Table full' ) ) );

		$this->assertSame( 'affibloom_upgrade_failed', $answer->get_error_code() );
		$this->assertSame( 'Step 3 failed: Table full. Steps before it are kept; the next run starts at step 3.', $answer->get_error_message() );
		$this->assertSame( array( 'result' => 'failed', 'step' => 3, 'message' => 'Table full', 'status' => 500 ), $answer->get_error_data() );
		$this->assertSame( 1, $this->lock->released, 'The lock is given back however the run ends' );
		$this->assertContains( 'Agent admin affibloom/run-upgrade refused affibloom_upgrade_failed', $this->log_lines );
	}

	/** @return array<string, array{string, list<string>}> */
	public static function unsafe_messages(): array {
		return array(
			'a unix path'            => array( 'Could not write /var/www/html/wp-content/uploads/affibloom/secret.log now', array( '/var/www', 'secret.log' ) ),
			'a windows path'         => array( 'Argument #1 must be of type int, called in C:\\xampp\\htdocs\\wp-content\\plugins\\affibloom\\src\\X.php on line 12', array( 'xampp', 'X.php' ) ),
			'a duplicate value'      => array( "Duplicate entry 'jane@example.com' for key 'email'", array( 'jane', 'example.com' ) ),
			'a query with its data'  => array( "WordPress database error Data too long; query: INSERT INTO wp_x (a) VALUES ('hunter2')", array( 'INSERT', 'hunter2' ) ),
			'a double-quoted value'  => array( 'Bad value "my-private-note" in column', array( 'my-private-note' ) ),
			'a secret in the text'   => array( 'Request failed with secret=abc123XYZ and password: hunter2', array( 'abc123XYZ', 'hunter2' ) ),
			'an api key'             => array( 'api_key=AKIA-LEAK-1234 was refused', array( 'AKIA-LEAK-1234' ) ),
		);
	}

	/**
	 * @dataProvider unsafe_messages
	 *
	 * @param list<string> $leaks What must not be in the message.
	 */
	public function test_the_failure_message_never_carries_sql_data_paths_or_secrets( string $message, array $leaks ): void {
		$answer = $this->failure( new StepFailed( 5, new RuntimeException( $message ) ) );

		$shown = $answer->get_error_message() . json_encode( $answer->get_error_data() );
		foreach ( $leaks as $leak ) {
			$this->assertStringNotContainsString( $leak, $shown, $leak );
		}
		$this->assertSame( 5, $answer->get_error_data()['step'] );
		$this->assertStringStartsWith( 'Step 5 failed: ', $answer->get_error_message() );
	}

	public function test_a_plain_message_is_kept_and_a_long_or_empty_one_is_cut_or_replaced(): void {
		$plain = $this->failure( new StepFailed( 2, new RuntimeException( 'The table wp_affibloom_issues could not be created: Disk full' ) ) );
		$this->assertSame( 'The table wp_affibloom_issues could not be created: Disk full', $plain->get_error_data()['message'] );

		$long = $this->failure( new StepFailed( 2, new RuntimeException( str_repeat( 'a long reason ', 60 ) ) ) );
		$this->assertLessThanOrEqual( 200, strlen( $long->get_error_data()['message'] ) );

		$empty = $this->failure( new StepFailed( 2, new RuntimeException( '' ) ) );
		$this->assertSame( 'The step failed.', $empty->get_error_data()['message'] );

		$lines = $this->failure( new StepFailed( 2, new RuntimeException( "first line\nsecond   line" ) ) );
		$this->assertSame( 'first line second line', $lines->get_error_data()['message'] );
	}
}
