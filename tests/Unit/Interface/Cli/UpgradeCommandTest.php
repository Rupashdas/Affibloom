<?php
namespace Affibloom\Tests\Unit\Interface\Cli;

use Affibloom\Application\Upgrade\Migrations;
use Affibloom\Application\Upgrade\StepFailed;
use Affibloom\Application\Upgrade\UpgradeLock;
use Affibloom\Application\Upgrade\Upgrader;
use Affibloom\Application\Upgrade\UpgradeResult;
use Affibloom\Interface\Cli\UpgradeCommand;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname( __DIR__, 2 ) . '/Fakes/WpCliRecorder.php';

/**
 * wp affibloom upgrade (Task TL2): what it says for each outcome, and whether that is an error. Task AG51 characterized the
 * command's own run (`__invoke`) over the real Upgrader before the run-upgrade ability went in beside it.
 */
final class UpgradeCommandTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::$lines = array();
	}

	/**
	 * The real Upgrader over a lock and steps the test controls.
	 *
	 * @param bool           $pending Whether a step is pending.
	 * @param bool           $free    Whether the lock can be taken.
	 * @param StepFailed|null $fails  The failure the steps end in.
	 */
	private static function command( bool $pending, bool $free = true, ?StepFailed $fails = null ): UpgradeCommand {
		$lock  = new class( $free ) implements UpgradeLock {
			public function __construct( private bool $free ) {}
			public function acquire(): bool {
				return $this->free;
			}
			public function release(): void {}
			public function is_held(): bool {
				return false;
			}
		};
		$steps = new class( $pending, $fails ) implements Migrations {
			public function __construct( private bool $pending, private ?StepFailed $fails ) {}
			public function pending(): bool {
				return $this->pending;
			}
			public function run(): array {
				if ( null !== $this->fails ) {
					throw $this->fails;
				}

				return array( 1, 2 );
			}
		};

		return new UpgradeCommand( new Upgrader( $lock, $steps ) );
	}

	public function test_each_outcome_has_its_words(): void {
		self::assertSame(
			array( false, 'Nothing to do: the database is up to date.' ),
			UpgradeCommand::report( UpgradeResult::nothing() )
		);
		self::assertSame(
			array( false, 'Ran 2 steps (1, 2). The database is up to date.' ),
			UpgradeCommand::report( UpgradeResult::done( array( 1, 2 ) ) )
		);
		self::assertSame(
			array( true, 'Another upgrade is running. Try again in five minutes.' ),
			UpgradeCommand::report( UpgradeResult::locked() )
		);
		self::assertSame(
			array( true, 'Step 3 failed: Table full. Steps before it are kept; the next run starts at step 3.' ),
			UpgradeCommand::report( UpgradeResult::failed( 3, 'Table full' ) )
		);
		self::assertSame(
			array( false, 'Ran 1 step (4). The database is up to date.' ),
			UpgradeCommand::report( UpgradeResult::done( array( 4 ) ) )
		);
	}

	public function test_running_it_prints_success_when_nothing_is_pending(): void {
		self::command( false )();

		self::assertSame( array( 'Success: Nothing to do: the database is up to date.' ), \WP_CLI::$lines );
	}

	public function test_running_it_prints_the_steps_it_ran(): void {
		self::command( true )();

		self::assertSame( array( 'Success: Ran 2 steps (1, 2). The database is up to date.' ), \WP_CLI::$lines );
	}

	public function test_a_held_lock_is_an_error(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Another upgrade is running. Try again in five minutes.' );

		self::command( true, false )();
	}

	public function test_a_failed_step_is_an_error_naming_the_step_and_its_message(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Step 3 failed: Table full. Steps before it are kept; the next run starts at step 3.' );

		self::command( true, true, new StepFailed( 3, new RuntimeException( 'Table full' ) ) )();
	}
}
