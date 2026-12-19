<?php
namespace Affibloom\Tests\Unit\Interface\Admin;

use Affibloom\Interface\Admin\AdminMenu;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * The flower in the admin menu is drawn in Affibloom's own green, not the admin colour scheme's colour: a lighter green
 * on every scheme but Light, the brand green on Light.
 */
final class AdminMenuIconTest extends TestCase {
	private string $handle = '';
	private string $css    = '';

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_add_inline_style' )->alias(
			function ( string $handle, string $css ): bool {
				$this->handle = $handle;
				$this->css    = $css;
				return true;
			}
		);
		( new \ReflectionClass( AdminMenu::class ) )->newInstanceWithoutConstructor()->menu_icon();
	}

	public function test_the_style_goes_to_the_admin_menu_sheet(): void {
		self::assertSame( 'admin-menu', $this->handle );
	}

	public function test_the_flower_is_filled_with_the_green_for_dark_menus(): void {
		self::assertMatchesRegularExpression( '/#adminmenu #toplevel_page_affibloom \.wp-menu-image::before\{[^}]*background-color:#2d9f6a;/', $this->css );
	}

	public function test_the_light_scheme_gets_the_brand_green(): void {
		self::assertMatchesRegularExpression( '/\.admin-color-light #adminmenu #toplevel_page_affibloom \.wp-menu-image::before\{background-color:#1e6b47;\}/', $this->css );
	}

	public function test_the_fill_no_longer_follows_the_scheme(): void {
		self::assertStringNotContainsStringIgnoringCase( 'currentColor', $this->css );
	}

	public function test_only_affibloom_s_own_item_is_targeted(): void {
		preg_match_all( '/([^{}]+)\{/', $this->css, $found );
		self::assertNotEmpty( $found[1] );
		foreach ( $found[1] as $selector ) {
			self::assertStringContainsString( '#toplevel_page_affibloom', $selector );
		}
	}
}
