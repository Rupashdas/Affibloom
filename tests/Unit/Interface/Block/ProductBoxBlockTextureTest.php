<?php
namespace Affibloom\Tests\Unit\Interface\Block;

use Affibloom\Interface\Block\ProductBoxBlock;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Task 29A: Lasso's box was never texturized (its block drew through its shortcode, after wptexturize); Affibloom's
 * block, drawn before it, waits behind a numbered shortcode, only inside the_content with do_shortcode to come.
 */
final class ProductBoxBlockTextureTest extends TestCase {

	private const BOX = "<div class=\"affibloom-box\"><a class=\"affibloom-button-1\">Buy Now Women's Shoe</a></div>";

	public function test_inside_the_content_the_box_goes_past_wptexturize(): void {
		Functions\when( 'doing_filter' )->justReturn( true );
		Functions\when( 'has_filter' )->justReturn( 11 );

		$first  = ProductBoxBlock::past_texturize( self::BOX );
		$second = ProductBoxBlock::past_texturize( '<b>second</b>' );

		self::assertMatchesRegularExpression( '/^\[affibloom_box_html box="\d+"\]$/', $first );
		self::assertNotSame( $first, $second );
		self::assertSame( self::BOX, ProductBoxBlock::raw( array( 'box' => (string) preg_replace( '/\D/', '', $first ) ) ) );
		self::assertSame( '<b>second</b>', ProductBoxBlock::raw( array( 'box' => (string) preg_replace( '/\D/', '', $second ) ) ) );
		self::assertSame( array( 'code', 'affibloom_box_html' ), ProductBoxBlock::untextured( array( 'code' ) ) );
	}

	/**
	 * 1.1.1: the shortcode is registered for everyone, so one typed into a post prints nothing: no text it encloses, and
	 * no box this request has not drawn.
	 */
	public function test_the_shortcode_typed_into_a_post_prints_nothing(): void {
		self::assertSame( '', ProductBoxBlock::raw( '' ) );
		self::assertSame( '', ProductBoxBlock::raw( array( 'box' => '99999' ) ) );
		self::assertSame( '', ProductBoxBlock::raw( array( 'box' => '<script>' ) ) );
		self::assertSame( 1, ( new \ReflectionMethod( ProductBoxBlock::class, 'raw' ) )->getNumberOfParameters(), 'The enclosed text is never read' );
	}

	public function test_elsewhere_or_without_do_shortcode_the_box_is_returned_as_drawn(): void {
		Functions\when( 'doing_filter' )->justReturn( false );
		Functions\when( 'has_filter' )->justReturn( 11 );
		self::assertSame( self::BOX, ProductBoxBlock::past_texturize( self::BOX ) );

		Functions\when( 'doing_filter' )->justReturn( true );
		Functions\when( 'has_filter' )->justReturn( false );
		self::assertSame( self::BOX, ProductBoxBlock::past_texturize( self::BOX ) );
		self::assertSame( '', ProductBoxBlock::past_texturize( '' ) );
	}
}
