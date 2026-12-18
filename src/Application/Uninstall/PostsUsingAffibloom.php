<?php
/**
 * The posts that still use Affibloom (Task 38).
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Uninstall;

/**
 * The posts that still use Affibloom (Task 38; F37 AC6, F9 AC16): the posts whose boxes, displays or links would stop
 * drawing if Affibloom's data were removed, for the Uninstall card.
 */
interface PostsUsingAffibloom {

	/**
	 * The newest posts, and how many there are in all.
	 *
	 * @param int $limit How many IDs to give.
	 * @return array{ids: list<int>, total: int}
	 */
	public function first( int $limit ): array;

	/**
	 * One page of the posts, newest first, and how many there are in all.
	 *
	 * @param int             $offset How many posts to skip.
	 * @param int             $limit  How many IDs to give.
	 * @param array<int, int> $hidden Posts to leave out whole (list, total and paging), as the agent ability does for posts its user may not read.
	 * @return array{ids: list<int>, total: int}
	 */
	public function page( int $offset, int $limit, array $hidden = array() ): array;
}
