<?php
/**
 * The sample products the Display preview draws.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Display;

use Affibloom\Domain\Box\BoxOverrides;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;

/**
 * The samples for Settings → Display (F5 R95):
 * an invented bottle, $15.99 with a $18.99 basis price, Prime, badge "Our Pick", its description, the demo Pros & Cons
 * and a second button; Grid and List add a lamp and a charger with their own prices and no badge (Grid: one per column,
 * at most 3). The second button's link is `#` (D9; no outside site is linked). Each is built from
 * the attributes of a demo item: BoxOverrides on a product that exists nowhere.
 */
final class PreviewProduct {

	/**
	 * The samples, all invented (no real product, brand or artwork): the picture's file name, name, price, basis price,
	 * description and badge (`hide`: none).
	 *
	 * @var list<array{image: string, name: string, price: string, basis: string, description: string, badge: string}>
	 */
	private const SAMPLES = array(
		array(
			'image'       => 'sample-bottle.svg',
			'name'        => 'Harbor Trail Insulated Bottle',
			'price'       => '$15.99',
			'basis'       => '$18.99',
			'description' => 'A sample product for this preview. A steel bottle that keeps drinks cold through a long walk and fits a standard cup holder.',
			'badge'       => 'Our Pick',
		),
		array(
			'image'       => 'sample-lamp.svg',
			'name'        => 'Lumen Arc Desk Lamp',
			'price'       => '$10.99',
			'basis'       => '$12.99',
			'description' => 'A sample product for this preview. A jointed lamp that puts warm light where you work and folds away when you are done.',
			'badge'       => 'hide',
		),
		array(
			'image'       => 'sample-charger.svg',
			'name'        => 'Cedar Dock Wireless Charger',
			'price'       => '$14.99',
			'basis'       => '$16.99',
			'description' => 'A sample product for this preview. A wooden stand that charges your phone upright, so the screen stays in view on your desk.',
			'badge'       => 'hide',
		),
	);

	/**
	 * How many samples a Grid preview draws (R95): one per column, at most the three samples.
	 *
	 * @param int $columns The grid's column count.
	 */
	public static function in_grid( int $columns ): int {
		return min( count( self::SAMPLES ), max( 1, $columns ) );
	}

	/**
	 * How many samples a List preview draws (R95): all three.
	 */
	public static function in_list(): int {
		return count( self::SAMPLES );
	}

	/**
	 * A sample product.
	 *
	 * @param string $images The folder holding the samples' pictures, ending in `/`.
	 * @param int    $sample The sample, from 0 (the bottle).
	 */
	public static function product( string $images, int $sample = 0 ): Product {
		$values = self::SAMPLES[ $sample ];

		return new Product(
			id: 0,
			name: $values['name'],
			// The preview's links are inert (R98); a product link must still be a valid address.
			url: AffiliateUrl::from_string( 'https://example.com/' . basename( $values['image'], '.svg' ) ),
			type: ProductType::Other,
			new_tab: true,
			nofollow: true,
			sponsored: false,
			show_disclosure: true,
			image_url: $images . $values['image'],
			slug: basename( $values['image'], '.svg' ),
		);
	}

	/**
	 * The attributes for a sample (R95): Single draws Pros & Cons, Grid does not.
	 *
	 * @param string $theme  The theme being previewed.
	 * @param bool   $grid   Whether the Grid type is previewed.
	 * @param int    $sample The sample, from 0 (the bottle).
	 */
	public static function overrides( string $theme, bool $grid, int $sample = 0 ): BoxOverrides {
		$values = self::SAMPLES[ $sample ];

		return BoxOverrides::from_shortcode(
			array(
				'id'             => 0,
				'theme'          => $theme,
				'price'          => $values['price'],
				'prime'          => 'true',
				'description'    => $values['description'],
				'badge'          => $values['badge'],
				'show_pros_cons' => $grid ? 'false' : 'true',
				'basis_price'    => $values['basis'],
				'secondary_url'  => '#',
				'fields'         => 'demo',
			)
		);
	}
}
