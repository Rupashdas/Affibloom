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
use WP_Error;

/**
 * Refuses work that would spend the day's Amazon quota or add to a full queue (Phase A plan part 3, "Quota and jobs"). A
 * person's call may use the last calls of the day (`GuardedCatalog::RESERVE` is kept for them); background work, which
 * the hourly refresh would otherwise run, stops short of it. It only reads: asking takes no slot and spends no request.
 */
final class RateGuard {

	/**
	 * Builds the guard.
	 *
	 * @param GuardedCatalog $catalog Knows how many item calls are left today.
	 * @param JobSlots       $slots   The two background slots.
	 */
	public function __construct( private GuardedCatalog $catalog, private JobSlots $slots ) {}

	/**
	 * The refusal for a call that spends quota, or null when it may go ahead.
	 *
	 * @param bool $background Whether the call is background work (a job, a batch) rather than something a person asked for now.
	 */
	public function check( bool $background ): ?AbilityFailure {
		if ( ! $background ) {
			return null;
		}
		if ( $this->catalog->left_today() <= GuardedCatalog::RESERVE ) {
			return self::refusal( new WP_Error( 'affibloom_quota_low', __( 'Amazon\'s request quota for today is nearly used up, and what is left is kept for people adding and refreshing products. Try again tomorrow (UTC), or add the products one by one.', 'affibloom' ), array( 'status' => 429 ) ) );
		}
		if ( $this->slots->is_full() ) {
			return self::refusal( new WP_Error( 'affibloom_busy', __( 'Affibloom is busy with other background work. Wait a few minutes and try again.', 'affibloom' ), array( 'status' => 429 ) ) );
		}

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

		return new AbilityFailure( $error->get_error_code(), $error->get_error_message(), $status );
	}
}
