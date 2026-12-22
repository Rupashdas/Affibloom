<?php
namespace Affibloom\Tests\Unit\Interface\Front;

use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Infrastructure\WordPress\BoxDetector;
use Affibloom\Interface\Front\BoxAssets;
use Affibloom\Tests\Unit\Fakes\InMemoryDisplaySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * The AMP stylesheet (F4 R75).
 */
final class BoxAssetsTest extends TestCase {

	/**
	 * AMP pages take the boxes' CSS inline (F4 R75, Task ED4): every theme and display type is styled, and nothing AMP
	 * refuses is in it.
	 */
	public function test_the_amp_stylesheet_styles_every_theme_and_display_type(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 4 ) . '/assets/front/box-amp.css' );
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );

		foreach ( array( 'cactus', 'cutter', 'flow', 'geek', 'lab', 'llama', 'money', 'splash', 'grid-row', 'list', 'fields-pros', 'stars', 'image-container' ) as $part ) {
			self::assertStringContainsString( '.affibloom-' . $part . ' ', $css, $part );
		}
		self::assertStringNotContainsString( '!important', $css );
		self::assertStringNotContainsString( 'lasso', $css );
		self::assertDoesNotMatchRegularExpression( '#url\(\'(?!images/)#', $css );
	}

	/**
	 * wp_kses() rewrites "<", ">" and "&", so neither the stylesheet nor what is added to it may hold one.
	 */
	public function test_the_amp_css_is_printed_through_wp_kses_with_nothing_for_it_to_rewrite(): void {
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\expect( 'wp_kses' )->once()->andReturnUsing(
			function ( string $css, array $allowed ): string {
				self::assertSame( array(), $allowed );
				self::assertDoesNotMatchRegularExpression( '/[<>&]/', $css );

				return $css;
			}
		);
		$settings = new InMemorySettingsRepository( array() );
		$display  = new DisplaySettingsService( new InMemoryDisplaySettingsRepository(), $settings );
		$assets   = new BoxAssets( dirname( __DIR__, 4 ) . '/', 'https://site.test/a&b/', '0.1.0', $display, $settings, new BoxDetector() );

		ob_start();
		$assets->print_amp_css();
		$css = (string) ob_get_clean();

		self::assertStringContainsString( ':root{--affibloom-main:', $css );
		self::assertStringContainsString( "url('https://site.test/a%26b/assets/front/images/", $css );
	}
}
