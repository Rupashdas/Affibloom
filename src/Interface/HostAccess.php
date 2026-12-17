<?php
/**
 * Who may see a post that a product's Locations name.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface;

/**
 * The one rule behind a product's Locations: the Locations tab, its REST list, the location preview and the agents'
 * list show a host post's title, address and text only to a user who may read that post. `affibloom_products` can be
 * given to roles below Editor, who may not read drafts or private posts.
 */
final class HostAccess {

	/**
	 * Whether the current user may read the post.
	 *
	 * @param int $post_id The host post.
	 */
	public static function can_read( int $post_id ): bool {
		return current_user_can( 'read_post', $post_id );
	}
}
