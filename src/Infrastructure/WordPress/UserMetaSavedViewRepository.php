<?php
/**
 * Saved Dashboard views in user meta.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

use Affibloom\Domain\Dashboard\SavedView;
use Affibloom\Domain\Dashboard\SavedViewRepository;
use Affibloom\Domain\Dashboard\SavedViews;

/**
 * Saved Dashboard views in user meta, one list per editor, as `id`, `name`, `filters`.
 * Nobody on the live site has a view saved elsewhere, so there is nothing to carry over.
 */
final class UserMetaSavedViewRepository implements SavedViewRepository {

	public const META_KEY = 'affibloom_saved_views';

	/**
	 * This editor's views. A stored row that is not a view is skipped.
	 *
	 * @param int $user The editor's user ID.
	 */
	public function for_user( int $user ): SavedViews {
		$raw   = get_user_meta( $user, self::META_KEY, true );
		$views = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			$view = is_array( $row ) ? SavedView::from_stored( $row ) : null;
			if ( null !== $view ) {
				$views[] = $view;
			}
		}

		return new SavedViews( $views );
	}

	/**
	 * Stores this editor's views.
	 *
	 * @param int        $user  The editor's user ID.
	 * @param SavedViews $views The views.
	 */
	public function save( int $user, SavedViews $views ): void {
		update_user_meta(
			$user,
			self::META_KEY,
			array_map( static fn( SavedView $view ): array => $view->to_stored(), $views->all() )
		);
	}
}
