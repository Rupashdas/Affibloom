<?php
/**
 * Amazon's request quota and the background job slots, as an agent meets them.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Jobs\JobSlots;
use Closure;
use WP_Error;

/**
 * Refuses calls that reach outside the site too often, spend the last of the day's Amazon quota or add to a full queue
 * (Phase A plan part 3, "Quota and jobs"). Every `open_world` ability meets the per-user rate limit (30 calls a minute);
 * one that spends quota is also refused at the quota reserve (`GuardedCatalog::RESERVE`, kept for people working on the
 * screens, which still use it), and background work also when the job slots are full. Asking the quota and the slots only
 * reads; the rate limit counts the call it lets through.
 */
final class RateGuard {

	/** Calls a user may make in one window. */
	public const LIMIT = 30;

	/** The window, in seconds, counted from the user's first call in it. */
	public const WINDOW = 60;

	/** The transient of a user's count: the window's start and the calls so far. */
	private const TRANSIENT_PREFIX = 'affibloom_ability_rate_';

	/**
	 * The time now as a Unix time.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Builds the guard.
	 *
	 * @param GuardedCatalog        $catalog Knows how many item calls are left today.
	 * @param JobSlots              $slots   The two background slots.
	 * @param (Closure(): int)|null $clock   The time now as a Unix time; null reads the real clock (tests move it).
	 */
	public function __construct( private GuardedCatalog $catalog, private JobSlots $slots, ?Closure $clock = null ) {
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * The refusal for a call that reaches outside the site, or null when it may go ahead. The rate limit comes first and
	 * counts the call; then the quota reserve, then the job slots.
	 *
	 * @param bool $spends_quota Whether this call may spend Amazon quota (an ability that spends it, and `spends_quota_when` allows it for this input): refused at or below the reserve.
	 * @param bool $background   Whether the call is background work (a job, a batch) rather than something a person asked for now: its slots must be free.
	 */
	public function check( bool $spends_quota, bool $background ): ?AbilityFailure {
		$limited = $this->rate_limit();
		if ( null !== $limited ) {
			return $limited;
		}
		if ( $spends_quota && $this->catalog->left_today() <= GuardedCatalog::RESERVE ) {
			if ( $background ) {
				return self::refusal( new WP_Error( 'affibloom_quota_low', __( 'Amazon\'s request quota for today is nearly used up, and what is left is kept for people adding and refreshing products. Try again tomorrow (UTC), or add the products one by one.', 'affibloom' ), array( 'status' => 429 ) ) );
			}

			return self::refusal( new WP_Error( 'affibloom_quota_low', __( 'Amazon\'s request quota for today is nearly used up, and what is left is kept for people working on the Affibloom screens. Try again tomorrow (UTC), or use the screens.', 'affibloom' ), array( 'status' => 429 ) ) );
		}
		if ( $background && $this->slots->is_full() ) {
			return self::refusal( new WP_Error( 'affibloom_busy', __( 'Affibloom is busy with other background work. Wait a few minutes and try again.', 'affibloom' ), array( 'status' => 429 ) ) );
		}

		return null;
	}

	/**
	 * Counts this call for the signed-in user, or refuses it when the user already made 30 in the window. A refused call
	 * changes nothing, so it does not move the window.
	 */
	private function rate_limit(): ?AbilityFailure {
		$now    = ( $this->clock )();
		$name   = self::TRANSIENT_PREFIX . get_current_user_id();
		$stored = get_transient( $name );
		$start  = $now;
		$count  = 0;
		if ( is_array( $stored ) && is_int( $stored['start'] ?? null ) && is_int( $stored['count'] ?? null ) && $now - $stored['start'] < self::WINDOW ) {
			$start = $stored['start'];
			$count = $stored['count'];
		}
		$left = max( 1, self::WINDOW - ( $now - $start ) );
		if ( $count >= self::LIMIT ) {
			/* translators: %d: seconds to wait. */
			$message = sprintf( _n( 'Too many calls that reach outside the site. Wait %d second and try again.', 'Too many calls that reach outside the site. Wait %d seconds and try again.', $left, 'affibloom' ), $left );

			return self::refusal(
				new WP_Error(
					'affibloom_rate_limited',
					$message,
					array(
						'status'      => 429,
						'retry_after' => $left,
					)
				)
			);
		}
		set_transient(
			$name,
			array(
				'start' => $start,
				'count' => $count + 1,
			),
			$left
		);

		return null;
	}

	/**
	 * The failure for an error written as a `WP_Error`, so its code stays on a `new WP_Error(` line.
	 *
	 * @param WP_Error $error The refusal.
	 */
	private static function refusal( WP_Error $error ): AbilityFailure {
		$data   = (array) $error->get_error_data();
		$status = (int) ( $data['status'] ?? 429 );
		unset( $data['status'] );

		return new AbilityFailure( $error->get_error_code(), $error->get_error_message(), $status, $data );
	}
}
