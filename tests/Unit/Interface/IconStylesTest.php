<?php
namespace Affibloom\Tests\Unit\Interface;

use Affibloom\Application\Icons\IconService;
use Affibloom\Application\Icons\SiteIcons;
use Affibloom\Domain\Icons\Icon;
use Affibloom\Domain\Icons\IconRepository;
use Affibloom\Domain\Icons\IconSet;
use Affibloom\Infrastructure\WordPress\OptionIconRepository;
use Affibloom\Interface\IconStyles;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

final class IconStylesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'esc_url_raw' )->returnArg();
	}

	public function test_only_added_icons_get_css_shaped_like_the_sites_own(): void {
		$set = ( new IconSet( array( Icon::imported( 'medal-icon', '/m.svg', 1 ) ) ) )->add( 'Star', 'https://example.com/s.svg', 2 );

		$css = IconStyles::css( $set );

		self::assertStringNotContainsString( 'medal-icon', $css );
		self::assertStringContainsString(
			'span.star-icon{content:url("https://example.com/s.svg");object-fit:contain;width:21px;height:21px;margin-right:3px;position:relative;top:2px}',
			$css
		);
		self::assertStringContainsString( '@media (max-width:768px){span.star-icon{width:15px;height:15px}}', $css );
	}

	public function test_no_added_icon_prints_nothing(): void {
		self::assertSame( '', IconStyles::css( new IconSet( array( Icon::imported( 'medal-icon', '/m.svg', 1 ) ) ) ) );
	}

	/**
	 * A preview frame (the product page's, Display's) gets the site's Additional CSS, which draws the imported icons,
	 * then the added icons' rules; nothing in it can close the frame's style element.
	 */
	public function test_a_preview_frame_gets_the_sites_css_and_the_added_icons(): void {
		Functions\when( 'wp_get_custom_css' )->justReturn( "span.medal-icon{content:url('/m.svg')}</style><script>" );
		$repo = new class() implements IconRepository {
			public function load(): ?IconSet {
				return ( new IconSet( array( Icon::imported( 'medal-icon', '/m.svg', 1 ) ) ) )->add( 'Star', 'https://example.com/s.svg', 2 );
			}
			public function save( IconSet $set ): void {}
		};
		$site = new class() implements SiteIcons {
			public function found(): array {
				return array();
			}
		};

		$css = ( new IconStyles( new IconService( $repo, $site ) ) )->preview_css();

		self::assertStringStartsWith( "span.medal-icon{content:url('/m.svg')}", $css );
		self::assertStringContainsString( 'span.star-icon{content:url("https://example.com/s.svg")', $css );
		self::assertStringNotContainsString( '<', $css );
	}

	private function site_with_one_imported_icon(): SiteIcons {
		return new class() implements SiteIcons {
			public function found(): array {
				return array( Icon::imported( 'medal-icon', '/m.svg', 1 ) );
			}
		};
	}

	/**
	 * An agent's read (render-display, preview-product, and every other preview frame) reads the icon set without
	 * storing it, on a site that never stored one.
	 */
	public function test_a_preview_frame_stores_nothing_on_a_site_that_never_stored_the_set(): void {
		Functions\when( 'wp_get_custom_css' )->justReturn( '' );
		Functions\when( 'get_option' )->justReturn( null );
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'add_option' )->never();
		$css = new IconStyles( new IconService( new OptionIconRepository(), $this->site_with_one_imported_icon() ) );

		$css->preview_css();
		$css->preview_css();
		$this->addToAssertionCount( 1 );
	}

	public function test_the_front_end_still_stores_the_set_the_first_time(): void {
		Functions\when( 'get_option' )->justReturn( null );
		Functions\expect( 'update_option' )->once();
		Functions\when( 'wp_register_style' )->justReturn( true );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_add_inline_style' )->justReturn( true );
		$css = new IconStyles( new IconService( new OptionIconRepository(), $this->site_with_one_imported_icon() ) );

		$css->enqueue();
		$this->addToAssertionCount( 1 );
	}
}
