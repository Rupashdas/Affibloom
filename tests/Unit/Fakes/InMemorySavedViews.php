<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Domain\Dashboard\SavedViewRepository;
use Affibloom\Domain\Dashboard\SavedViews;

/**
 * Saved Dashboard views kept in an array, one list per user, as user meta keeps them.
 */
final class InMemorySavedViews implements SavedViewRepository {
	/** @var array<int, SavedViews> */
	public array $by_user = array();
	public int $saves     = 0;

	public function for_user( int $user ): SavedViews {
		return $this->by_user[ $user ] ?? new SavedViews( array() );
	}

	public function save( int $user, SavedViews $views ): void {
		++$this->saves;
		$this->by_user[ $user ] = $views;
	}
}
