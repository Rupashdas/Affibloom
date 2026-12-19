<?php
namespace Affibloom\Tests\Unit\Interface\Front;

use Affibloom\Interface\Front\BoxAssets;
use PHPUnit\Framework\TestCase;

/**
 * The AMP stylesheet (F4 R75) and the Font Awesome config (R49).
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

	public function test_the_font_awesome_config_follows_the_setting(): void {
		// The line, without a tag of its own: wp_add_inline_script() writes the tag (the review of 2026-11-28).
		self::assertSame( 'window.FontAwesomeConfig = { autoReplaceSvg: true };', BoxAssets::font_awesome_config( true ) );
		self::assertStringContainsString( 'autoReplaceSvg: false }', BoxAssets::font_awesome_config( false ) );
	}
}
