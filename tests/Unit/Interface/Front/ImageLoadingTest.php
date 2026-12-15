<?php
namespace Affibloom\Tests\Unit\Interface\Front;

use Affibloom\Interface\Front\ImageLoading;
use PHPUnit\Framework\TestCase;

/**
 * A box picture's lazy loading (F30 R27; Task DT5).
 */
final class ImageLoadingTest extends TestCase {

	/**
	 * The browser's, else Ezoic's class (checked first, as Lasso does), else WP Rocket's.
	 *
	 * The attribute is its name and its value apart, so the template escapes each for where it sits rather than
	 * echoing a built attribute.
	 */
	public function test_the_attribute_follows_the_lazy_load_plugins(): void {
		self::assertSame( array( 'loading', 'lazy' ), ImageLoading::of( false, false ) );
		self::assertSame( array( 'class', 'ezlazyload' ), ImageLoading::of( true, false ) );
		self::assertSame( array( 'class', 'ezlazyload' ), ImageLoading::of( true, true ) );
		self::assertSame( array( 'class', 'rocket-lazyload' ), ImageLoading::of( false, true ) );
	}
}
