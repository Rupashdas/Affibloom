<?php
/**
 * Whether WP-Cron can run on this site.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

/**
 * Whether WP-Cron runs here (F11 R34; Task 32D): it works when DISABLE_WP_CRON is off and no scheduled event has been
 * left waiting past its time for longer than WordPress's own spawn interval allows. Lasso requests wp-cron.php to find
 * out; reading WordPress's own list of due events answers the same question without a request to a hard-coded file.
 * A "no" is kept for an hour (`affibloom_cron_health`), as Lasso caches its test; a "yes" for ten minutes.
 */
final class WpCronHealth {

	/** The cached answer. */
	public const TRANSIENT = 'affibloom_cron_health';

	/** How long a due event may wait before WP-Cron counts as not running, in seconds. */
	private const LATE = 15 * MINUTE_IN_SECONDS;

	/**
	 * Whether WP-Cron can run.
	 */
	public function works(): bool {
		$cached = get_transient( self::TRANSIENT );
		if ( 'yes' === $cached || 'no' === $cached ) {
			return 'yes' === $cached;
		}
		$works = ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) && ! $this->late( time() );
		set_transient( self::TRANSIENT, $works ? 'yes' : 'no', $works ? 10 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS );

		return $works;
	}

	/**
	 * Whether an event due at least LATE seconds ago is still waiting to run.
	 *
	 * @param int $now The time, as a Unix timestamp.
	 */
	private function late( int $now ): bool {
		foreach ( array_keys( wp_get_ready_cron_jobs() ) as $timestamp ) {
			if ( (int) $timestamp <= $now - self::LATE ) {
				return true;
			}
		}

		return false;
	}
}
