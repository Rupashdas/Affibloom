<?php
/**
 * One run of Auto-Detect Affiliate Links.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Monetize;

use Affibloom\Application\Upgrade\RenewableLock;
use Affibloom\Application\Upgrade\UpgradeLock;
use Affibloom\Domain\Settings\SettingsRepository;

/**
 * The body of the Auto-Detect cron (F35 R13, D5, D23; Task C2C), shared by the cron and the ability that starts a run:
 * while "Auto-Detect Affiliate Links" is on, makes products for up to 100 detected links still without one, behind a lock
 * so two runs never make the same product, and stops as soon as the setting is switched off.
 */
final class AutoDetectRun {

	/** Links a run takes (the batch size). */
	public const BATCH = 100;

	/**
	 * Builds the run.
	 *
	 * @param AffiliateDetector  $detector The detector, which makes the products.
	 * @param UpgradeLock        $lock     One run at a time.
	 * @param SettingsRepository $settings The site's settings.
	 */
	public function __construct( private AffiliateDetector $detector, private UpgradeLock $lock, private SettingsRepository $settings ) {}

	/**
	 * Makes the products, one run at a time.
	 *
	 * @return array{created: int, locked: bool, off: bool} How many products were made; `locked` when another run holds the lock (nothing was done); `off` when the setting is off (nothing was done, and the lock was not asked for).
	 */
	public function run(): array {
		if ( ! $this->on() ) {
			return array(
				'created' => 0,
				'locked'  => false,
				'off'     => true,
			);
		}
		if ( ! $this->lock->acquire() ) {
			return array(
				'created' => 0,
				'locked'  => true,
				'off'     => false,
			);
		}
		try {
			$created = $this->detector->create_products( self::BATCH, fn(): bool => $this->keep_lock() && $this->on() );
		} finally {
			$this->lock->release();
		}

		return array(
			'created' => $created,
			'locked'  => false,
			'off'     => false,
		);
	}

	/**
	 * Renews the lock before the next link, so a long run of slow fetches stays inside it; false when the lock is no longer
	 * this run's, and the run stops with the rest left for the next one. A lock that cannot be renewed is left as it is.
	 */
	private function keep_lock(): bool {
		return ! $this->lock instanceof RenewableLock || $this->lock->renew();
	}

	/**
	 * Whether "Auto-Detect Affiliate Links" is on, read afresh.
	 */
	private function on(): bool {
		return $this->settings->get()->bool( 'auto_detect_links' );
	}
}
