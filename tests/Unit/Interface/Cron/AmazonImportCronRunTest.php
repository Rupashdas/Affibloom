<?php
namespace Affibloom\Tests\Unit\Interface\Cron;

use Affibloom\Interface\Cron\AmazonImportCron;
use Affibloom\Tests\Unit\Fakes\CronKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG50 (characterization, written before the body moved into RunNow): what one run of the Amazon import's
 * event does. It has a lock, and no Processes Execute Limit slot and no CPU guard; its next run is the recurring
 * five-minute event, which the run does not touch.
 */
final class AmazonImportCronRunTest extends TestCase {

	private CronKit $kit;

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new CronKit( array( 'auto_monetize_amazon' => true ) );
		Functions\when( 'get_option' )->alias( fn( string $name, $default = false ) => $this->kit->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->kit->options[ $name ] = $value;

				return true;
			}
		);
		$this->kit->options['affibloom_settings'] = array( 'auto_monetize_amazon' => true ); // What the run re-reads before each link.
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\expect( 'wp_schedule_event' )->never();
		Functions\expect( 'wp_schedule_single_event' )->never();
	}

	public function test_a_run_takes_the_lock_asks_the_import_for_a_batch_gives_the_lock_back_and_keeps_its_figures(): void {
		$this->kit->import_rows->amazon = array( array( 'asin' => 'B00TEST123', 'country' => 'us', 'domain' => 'amazon.com', 'tag' => '' ) );

		$this->kit->amazon_import_cron()->run();

		self::assertSame( array( 1, 1 ), array( $this->kit->lock->acquired, $this->kit->lock->released ) );
		self::assertFalse( $this->kit->lock->taken );
		self::assertSame(
			array(
				'running'   => false,
				'total'     => 1,
				'completed' => 1,
			),
			$this->kit->options[ AmazonImportCron::STATE ]
		);
		self::assertCount( 1, $this->kit->import_rows->tied, 'The link was tied to a product' );
		self::assertSame( array(), $this->kit->dispatched, 'It queues no batch of its own' );
	}

	public function test_a_run_with_nothing_queued_still_records_an_empty_batch(): void {
		$this->kit->amazon_import_cron()->run();

		self::assertSame(
			array(
				'running'   => false,
				'total'     => 0,
				'completed' => 0,
			),
			$this->kit->options[ AmazonImportCron::STATE ]
		);
	}

	public function test_a_run_does_nothing_while_the_setting_is_off_and_does_not_ask_for_the_lock(): void {
		$kit        = new CronKit( array( 'auto_monetize_amazon' => false ) );
		$this->kit  = $kit;
		$kit->import_rows->amazon = array( array( 'asin' => 'B00TEST123', 'country' => 'us', 'domain' => 'amazon.com', 'tag' => '' ) );

		$kit->amazon_import_cron()->run();

		self::assertSame( array( 0, 0 ), array( $kit->lock->acquired, $kit->lock->released ) );
		self::assertArrayNotHasKey( AmazonImportCron::STATE, $kit->options );
		self::assertSame( array(), $kit->import_rows->tied );
	}

	public function test_a_run_does_nothing_while_another_holds_the_lock_and_does_not_release_it(): void {
		$this->kit->lock->held_by_other = true;
		$this->kit->import_rows->amazon = array( array( 'asin' => 'B00TEST123', 'country' => 'us', 'domain' => 'amazon.com', 'tag' => '' ) );

		$this->kit->amazon_import_cron()->run();

		self::assertSame( array( 0, 0 ), array( $this->kit->lock->acquired, $this->kit->lock->released ) );
		self::assertArrayNotHasKey( AmazonImportCron::STATE, $this->kit->options, 'Not even the "running" flag' );
		self::assertSame( array(), $this->kit->import_rows->tied );
	}

	public function test_the_run_ignores_the_cpu_guard_and_the_job_slots(): void {
		$this->kit->busy();
		$this->kit->slots_full();

		$this->kit->amazon_import_cron()->run();

		self::assertSame( 1, $this->kit->lock->acquired, 'It ran: it asks neither' );
		self::assertSame( array( 0, 0 ), array( $this->kit->slots[0]->acquired, $this->kit->slots[1]->acquired ) );
	}
}
