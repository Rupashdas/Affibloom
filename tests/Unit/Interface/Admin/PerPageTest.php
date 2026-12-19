<?php
namespace Affibloom\Tests\Unit\Interface\Admin;

use Affibloom\Interface\Admin\PerPage;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * F19 D3: how many products the Dashboard shows. The page's address only shows a size (1.1.1: it carries no nonce); the
 * REST routes, whose nonce WordPress checks, remember it.
 */
final class PerPageTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_current_user_id' )->justReturn( 9 );
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
		Functions\when( 'get_user_meta' )->justReturn( '50' );
	}

	public function test_the_address_shows_a_size_and_changes_nothing(): void {
		Functions\expect( 'update_user_meta' )->never();
		$sizes = new PerPage();

		self::assertSame( 25, $sizes->shown( 25 ) );
		self::assertSame( 50, $sizes->shown( 0 ), 'None asked for: the one chosen last' );
		self::assertSame( 50, $sizes->shown( 7 ), 'Not an offered size' );
	}

	public function test_the_routes_remember_the_size_chosen(): void {
		Functions\expect( 'update_user_meta' )->once()->with( 9, PerPage::META_KEY, 25 );

		self::assertSame( 25, ( new PerPage() )->choose( 25 ) );
		self::assertSame( 50, ( new PerPage() )->choose( 0 ) );
	}
}
