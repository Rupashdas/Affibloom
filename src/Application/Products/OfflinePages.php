<?php
/**
 * A page fetcher that never fetches.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Products;

/**
 * Answers "no page" to every link, so a LinkResolver over it keeps a link as typed and no request goes out. The abilities
 * that only read (the preview) use it: a read never spends a request (Phase A, Part 2).
 */
final class OfflinePages implements PageFetcher {

	/**
	 * No page, ever.
	 *
	 * @param string $url An http(s) link.
	 */
	public function fetch( string $url ): ?FetchedPage {
		return null;
	}
}
