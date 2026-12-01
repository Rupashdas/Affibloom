<?php
/**
 * What the extension API may do with saved Dashboard views and the Dashboard tour.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Extension;

use Affibloom\Application\Amazon\BulkSyncService;
use Affibloom\Application\Dashboard\SavedViewService;
use Affibloom\Application\Shell\TourState;
use Affibloom\Domain\Dashboard\SavedView;
use Affibloom\Domain\InvalidField;
use Closure;
use InvalidArgumentException;

/**
 * What the extension API may do with saved Dashboard views (Task 26M): read a user's views and save one, through the
 * Save View dialog's rules; read or end the Dashboard's first-visit tour; and read or set the dismissals of the bulk
 * Amazon sync banner and the SiteStripe notice (staging, 2026-12-02: both showed again after the migration, though
 * live's editors had closed Lasso's).
 */
final class ViewAccess {

	/**
	 * Builds the access.
	 *
	 * @param SavedViewService     $views            The saved views' rules.
	 * @param TourState            $tour             Whether the Dashboard tour was ended.
	 * @param BulkSyncService|null $bulk_sync        The bulk Amazon sync banner: its pending set and dismissals.
	 * @param Closure|null         $notice_dismissed Whether the SiteStripe notice was dismissed: fn (): bool.
	 * @param Closure|null         $dismiss_notice   Dismisses it for the site: fn (): void.
	 */
	public function __construct( private SavedViewService $views, private TourState $tour, private ?BulkSyncService $bulk_sync = null, private ?Closure $notice_dismissed = null, private ?Closure $dismiss_notice = null ) {}

	/**
	 * The products the bulk Amazon sync banner offers, lowest ID first.
	 *
	 * @return list<int>
	 */
	public function bulk_sync_pending(): array {
		return null === $this->bulk_sync ? array() : $this->bulk_sync->pending_ids();
	}

	/**
	 * Whether the banner is hidden for a user: nothing is pending, or they dismissed this pending set.
	 *
	 * @param int $user The user's ID.
	 */
	public function bulk_sync_dismissed( int $user ): bool {
		return null === $this->bulk_sync || null === $this->bulk_sync->banner( $user );
	}

	/**
	 * Hides the banner for a user until the pending set changes, as its × does.
	 *
	 * @param int $user The user's ID.
	 */
	public function dismiss_bulk_sync( int $user ): void {
		$this->bulk_sync?->dismiss( $user );
	}

	/**
	 * Whether the "Migrating from Amazon SiteStripe?" notice was dismissed for the site.
	 */
	public function sitestripe_notice_dismissed(): bool {
		return null !== $this->notice_dismissed && true === ( $this->notice_dismissed )();
	}

	/**
	 * Dismisses the SiteStripe notice for the site, as its × does.
	 */
	public function dismiss_sitestripe_notice(): void {
		if ( null !== $this->dismiss_notice ) {
			( $this->dismiss_notice )();
		}
	}

	/**
	 * A user's views in their stored shape.
	 *
	 * @param int $user The user's ID.
	 * @return list<array{id: string, name: string, filters: array<string, string|int>}>
	 */
	public function views( int $user ): array {
		return array_map( static fn ( SavedView $view ): array => $view->to_stored(), $this->views->list( $user )->all() );
	}

	/**
	 * Saves a view for a user, replacing the one with its ID or adding it.
	 *
	 * @param int          $user The user's ID.
	 * @param array<mixed> $row  The view in its stored shape.
	 * @throws InvalidArgumentException When the row is not a view, or the name or the count is refused.
	 */
	public function save( int $user, array $row ): void {
		$view = SavedView::from_stored( $row );
		if ( null === $view ) {
			throw new InvalidArgumentException( 'view: invalid' );
		}
		try {
			$this->views->save( $user, $view );
		} catch ( InvalidField $refused ) {
			throw new InvalidArgumentException( esc_html( $refused->field . ': ' . $refused->reason ) );
		}
	}

	/**
	 * Whether the Dashboard tour was ended for every user.
	 */
	public function tour_done(): bool {
		return $this->tour->done();
	}

	/**
	 * Ends the Dashboard tour for every user, as its Skip does.
	 */
	public function finish_tour(): void {
		$this->tour->finish();
	}
}
