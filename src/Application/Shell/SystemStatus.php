<?php
/**
 * What get-system-status reports.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Shell;

use Affibloom\Application\Jobs\BackgroundTaskStatus;
use Affibloom\Application\Schema\Schema;
use Affibloom\Application\Upgrade\Migrations;
use Closure;

/**
 * Affibloom's health on this site (Phase A design 5.8; Tasks AG2, AG50): versions against the requirements, WP-Cron, a
 * pending upgrade or update, each table, setup and tour state, every background queue, the Amazon requests left today
 * and the SiteStripe notice. It changes no data and wakes no job; the WP-Cron check may refresh its own cached answer (a
 * transient).
 */
final class SystemStatus {

	/** The PHP version Affibloom needs (`Requires PHP` in affibloom.php). */
	public const MIN_PHP = '8.3';

	/** The WordPress version Affibloom needs (`Requires at least` in affibloom.php). */
	public const MIN_WP = '7.1.4';

	/**
	 * Builds the report.
	 *
	 * @param array{version: string, php: string, wp: string}  $environment    Affibloom's, PHP's and WordPress's versions.
	 * @param Schema                                           $schema         Affibloom's tables.
	 * @param Migrations                                       $migrations     The numbered upgrade steps.
	 * @param UpdateSource                                     $updates        WordPress's list of plugin updates.
	 * @param SetupState                                       $setup          The setup wizard's state.
	 * @param TourState                                        $tour           The Dashboard tour's state.
	 * @param Closure(): bool                                  $cron_works     Whether WP-Cron runs.
	 * @param BackgroundTaskStatus                             $queues         Where each background queue stands.
	 * @param Closure(): int                                   $quota_left     Amazon item requests left today (UTC).
	 * @param Closure(): array{dismissed: bool, showing: bool} $sitestripe     The SiteStripe notice: dismissed for the site, and shown now.
	 */
	public function __construct(
		private array $environment,
		private Schema $schema,
		private Migrations $migrations,
		private UpdateSource $updates,
		private SetupState $setup,
		private TourState $tour,
		private Closure $cron_works,
		private BackgroundTaskStatus $queues,
		private Closure $quota_left,
		private Closure $sitestripe
	) {}

	/**
	 * The report.
	 *
	 * @return array{version: string, php_version: string, wp_version: string, requirements_met: bool, wp_cron_works: bool, upgrade_pending: bool, update_available: bool, tables: list<array{name: string, exists: bool}>, setup: string, tour_done: bool, queues: list<array{name: string, state: string, pending?: int}>, quota_left_today: int, sitestripe_notice: array{dismissed: bool, showing: bool}}
	 */
	public function read(): array {
		$tables = array();
		foreach ( $this->schema->exists() as $name => $exists ) {
			$tables[] = array(
				'name'   => (string) $name,
				'exists' => $exists,
			);
		}

		return array(
			'version'           => $this->environment['version'],
			'php_version'       => $this->environment['php'],
			'wp_version'        => $this->environment['wp'],
			'requirements_met'  => version_compare( $this->environment['php'], self::MIN_PHP, '>=' ) && version_compare( $this->environment['wp'], self::MIN_WP, '>=' ),
			'wp_cron_works'     => ( $this->cron_works )(),
			'upgrade_pending'   => $this->migrations->pending(),
			'update_available'  => $this->updates->available(),
			'tables'            => $tables,
			'setup'             => $this->setup->state(),
			'tour_done'         => $this->tour->done(),
			'queues'            => $this->queues->queues(),
			'quota_left_today'  => ( $this->quota_left )(),
			'sitestripe_notice' => ( $this->sitestripe )(),
		);
	}
}
