<?php
/**
 * The WP-Cron event of the Amazon import.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Cron;

use Affibloom\Application\Jobs\RunNow;
use Affibloom\Domain\Settings\SettingsRepository;
use Affibloom\Infrastructure\WordPress\AmazonImportSchedule;
use Affibloom\Infrastructure\WordPress\OptionSettingsRepository;
use Affibloom\Module;

/**
 * F35 R24, R25, D11, D23 (Task AM1): `affibloom_amazon_import` every five minutes while Auto-Monetization is on,
 * scheduled on `init` and cleared when the setting is switched off; each run makes products for up to 100 Amazon links
 * behind a lock, stops after the current link when the setting goes off, and keeps its batch's figures for the status
 * block (R29; `affibloom_amazon_import_batch`: total, completed, running). The run itself is `RunNow::amazon_import()`,
 * which the run-background-task ability also calls (Phase A, Task AG50).
 */
final class AmazonImportCron implements Module {

	/** Links a run takes (Lasso's batch). */
	public const BATCH = RunNow::IMPORT_BATCH;

	/** The batch's figures. */
	public const STATE = 'affibloom_amazon_import_batch';

	/**
	 * Every hook this module schedules, for the CronRegistry deactivation clears.
	 *
	 * @var list<string>
	 */
	public const HOOKS = array( AmazonImportSchedule::HOOK );

	/**
	 * Builds the module.
	 *
	 * @param AmazonImportSchedule $schedule Its event.
	 * @param RunNow               $now      One run, behind its lock (shared with the ability that runs one now).
	 * @param SettingsRepository   $settings The site's settings.
	 */
	public function __construct( private AmazonImportSchedule $schedule, private RunNow $now, private SettingsRepository $settings ) {}

	/**
	 * Hooks into WordPress.
	 */
	public function register(): void {
		add_filter( 'cron_schedules', array( AmazonImportSchedule::class, 'interval' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- Lasso's five minutes (D11), set in AmazonImportSchedule::interval().
		add_action( AmazonImportSchedule::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'keep_scheduled' ) );
		add_action( 'update_option_' . OptionSettingsRepository::OPTION, array( $this, 'switched' ), 10, 2 );
	}

	/**
	 * One run, while the setting is on.
	 */
	public function run(): void {
		$this->now->amazon_import();
	}

	/**
	 * The event while the setting is on; none while it is off.
	 */
	public function keep_scheduled(): void {
		if ( $this->on() ) {
			$this->schedule->start();
		} elseif ( false !== wp_next_scheduled( AmazonImportSchedule::HOOK ) ) {
			$this->schedule->stop();
		}
	}

	/**
	 * The settings were saved (Task AM3): Auto-Monetization switched on starts the import at once (D18), switched off
	 * stops it (D23).
	 *
	 * @param mixed $stored The option before.
	 * @param mixed $saved  The option now.
	 */
	public function switched( $stored, $saved ): void {
		if ( ! is_array( $saved ) || ! array_key_exists( 'auto_monetize_amazon', $saved ) ) {
			return;
		}
		$was = is_array( $stored ) && ! empty( $stored['auto_monetize_amazon'] );
		if ( ! $saved['auto_monetize_amazon'] ) {
			$this->schedule->stop();
		} elseif ( ! $was ) {
			$this->schedule->start_now();
		}
	}

	/**
	 * Whether Auto-Monetization is on.
	 */
	private function on(): bool {
		return $this->settings->get()->bool( 'auto_monetize_amazon' );
	}
}
