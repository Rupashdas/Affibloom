<?php
namespace Affibloom\Tests\Unit\Application\Display;

use Affibloom\Application\Box\BoxBuilder;
use Affibloom\Application\Display\PreviewProduct;
use Affibloom\Domain\Display\DisplaySettings;
use Affibloom\Domain\Settings\Settings;
use PHPUnit\Framework\TestCase;

/**
 * The Display preview sample (F5 R95; Task 10D).
 */
final class PreviewProductTest extends TestCase {

	/**
	 * The sample draws its values: name, picture, $15.99, Prime, badge, description, the demo Pros & Cons (not on
	 * Grid) and a second button to `#`.
	 */
	public function test_the_sample_draws_its_values(): void {
		$view = ( new BoxBuilder( 'https://site.test/no.webp' ) )->build(
			PreviewProduct::product( 'https://site.test/images/' ),
			DisplaySettings::defaults()->with_advanced( true ),
			Settings::from_array( array() ),
			PreviewProduct::overrides( 'Cactus', false )
		);

		self::assertSame( 'Harbor Trail Insulated Bottle', $view->title );
		self::assertSame( 'https://site.test/images/sample-bottle.svg', $view->image_src );
		self::assertSame( '$15.99', $view->price );
		self::assertTrue( $view->prime );
		self::assertSame( 'Our Pick', $view->badge );
		self::assertStringStartsWith( 'A sample product for this preview.', (string) $view->description );
		self::assertSame( array( 'Pros', 'Cons' ), array_map( static fn( $f ) => $f->name, $view->fields ) );
		self::assertSame( '#', $view->buttons[1]->attributes['href'] );
		self::assertStringContainsString( 'affibloom-cactus', $view->classes );
		self::assertFalse( PreviewProduct::overrides( 'Lab', true )->show_pros_cons );
	}

	/**
	 * Grid draws one sample per column, at most three, List all three (R95): the lamp and the charger follow the bottle with their
	 * own price and picture and no badge.
	 */
	public function test_grid_draws_a_sample_per_column(): void {
		self::assertSame( array( 1, 1, 2, 3, 3 ), array_map( array( PreviewProduct::class, 'in_grid' ), array( 0, 1, 2, 3, 4 ) ) );
		self::assertSame( 3, PreviewProduct::in_list() );

		$view = ( new BoxBuilder( 'https://site.test/no.webp' ) )->build(
			PreviewProduct::product( 'https://site.test/images/', 2 ),
			DisplaySettings::defaults()->with_advanced( true ),
			Settings::from_array( array() ),
			PreviewProduct::overrides( 'Cactus', true, 2 )
		);

		self::assertSame( 'Cedar Dock Wireless Charger', $view->title );
		self::assertSame( 'https://site.test/images/sample-charger.svg', $view->image_src );
		self::assertSame( '$14.99', $view->price );
		self::assertSame( '', $view->badge );
		self::assertSame( 'Lumen Arc Desk Lamp', PreviewProduct::product( '', 1 )->name );
	}
}
