<?php
namespace Affibloom\Tests\Unit\Interface;

use Affibloom\Interface\HostAccess;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * The one rule for who may see a post that a product's Locations name: the post's reader.
 */
final class HostAccessTest extends TestCase {

	public function test_a_post_is_readable_when_the_user_may_read_it(): void {
		Functions\when( 'current_user_can' )->alias( static fn( string $cap, int $post = 0 ): bool => 'read_post' === $cap && 9 === $post );

		self::assertTrue( HostAccess::can_read( 9 ) );
		self::assertFalse( HostAccess::can_read( 7 ) );
	}
}
