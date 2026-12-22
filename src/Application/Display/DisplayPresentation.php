<?php
/**
 * How a display type's settings reach a box's wrapper: its data attributes and its custom properties.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Display;

use Affibloom\Domain\Display\DisplayConfig;
use Affibloom\Domain\Display\Elements;
use Affibloom\Domain\Display\Layout;

/**
 * The advanced wrapper of a box (F5 R54-R58; F16's contract), under
 * Affibloom's names (ADR-6): hidden elements are `data-hide-<element>` and the custom properties
 * are `--affibloom-*`; layouts and densities use `data-layout-*` and `data-density-*`. The stylesheet (Task 18B) and the
 * phone script (18C) key on them.
 */
final class DisplayPresentation {

	/**
	 * Layout keys and their attribute names, in print order.
	 *
	 * @var array<string, string>
	 */
	private const LAYOUT = array(
		'orientation'    => 'orientation',
		'imagePosition'  => 'image-position',
		'align'          => 'align',
		'buttonAlign'    => 'button-align',
		'ctaWidth'       => 'cta-width',
		'mobileOverflow' => 'mobile-overflow',
		'imageFit'       => 'image-fit',
	);

	/**
	 * Palette keys and their property names, in print order.
	 *
	 * @var array<string, string>
	 */
	private const COLOURS = array(
		'main'             => 'main',
		'title'            => 'title',
		'button'           => 'button',
		'secondary_button' => 'secondary-button',
		'button_text'      => 'button-text',
		'background'       => 'background',
		'pros'             => 'pros',
		'cons'             => 'cons',
	);

	/**
	 * Density keys and their property names, in print order; the line clamps are counts, the rest pixels.
	 *
	 * @var array<string, string>
	 */
	private const DENSITY = array(
		'gap'          => 'gap',
		'padding'      => 'padding',
		'spaceBetween' => 'space-between',
		'titleSize'    => 'title-size',
		'titleLines'   => 'title-lines',
		'descSize'     => 'desc-size',
		'descLines'    => 'desc-lines',
		'priceSize'    => 'price-size',
		'buttonSize'   => 'button-size',
		'imageHeight'  => 'image-height',
	);

	/**
	 * The wrapper's attributes, in print order, ending with `style`.
	 *
	 * @param DisplayConfig     $config           The display type's settings.
	 * @param int               $columns          The grid's column count (site-wide).
	 * @param bool              $disclosure_shown Whether this box shows its disclosure (R25).
	 * @param list<string>|null $hidden       The hidden elements as the box decides them (ElementVisibility: the switches,
	 *                                        the box's hides and a product's own Show Price, R28, R60); null: the switches.
	 * @return array<string, string>
	 */
	public static function wrapper( DisplayConfig $config, int $columns, bool $disclosure_shown, ?array $hidden = null ): array {
		$layout     = $config->layout();
		$desktop    = $layout->desktop();
		$attributes = array();
		foreach ( self::LAYOUT as $key => $name ) {
			$attributes[ 'data-layout-' . $name ] = $desktop[ $key ];
		}

		$attributes['data-density-title-lines'] = (string) $config->density()->value( 'titleLines' );
		$attributes['data-density-desc-lines']  = (string) $config->density()->value( 'descLines' );

		$phone = $layout->phone_effective();
		foreach ( Layout::PHONE_KEYS as $key ) {
			$attributes[ 'data-layout-m-' . self::LAYOUT[ $key ] ] = $phone[ $key ];
		}

		foreach ( Elements::KEYS as $element ) {
			if ( null === $hidden ? ! $config->elements()->visible( $element ) : in_array( $element, $hidden, true ) ) {
				$attributes[ 'data-hide-' . $element ] = '1';
			}
		}
		if ( ! $disclosure_shown ) {
			$attributes['data-hide-disclosure'] = '1';
		}

		$attributes['style'] = implode( ' ', self::properties( $config, $columns ) );

		return $attributes;
	}

	/**
	 * The page's `:root` block (F5 R43): the same properties as a
	 * wrapper's, for the boxes' own CSS and the site's Additional CSS, which key on them. The colours come from
	 * the Single type, so this is called with the Single type's settings.
	 *
	 * @param DisplayConfig $config    The Single type's settings.
	 * @param int           $columns   The grid's column count.
	 * @param bool          $important Each value `!important`, as the `<head>` block and late net print it (not on AMP,
	 *                                 which allows no `!important`).
	 */
	public static function root( DisplayConfig $config, int $columns, bool $important ): string {
		$declarations = self::properties( $config, $columns );
		if ( $important ) {
			$declarations = array_map( static fn( string $line ): string => substr( $line, 0, -1 ) . ' !important;', $declarations );
		}

		return ':root{' . implode( '', $declarations ) . '}';
	}

	/**
	 * The custom properties, one `--affibloom-<name>: <value>;` each: the colours, then the density, then the column
	 * count.
	 *
	 * @param DisplayConfig $config  The display type's settings.
	 * @param int           $columns The grid's column count.
	 * @return list<string>
	 */
	private static function properties( DisplayConfig $config, int $columns ): array {
		$properties = array();
		foreach ( self::COLOURS as $key => $name ) {
			// Stored colours are printed into a style element, so only what a hex, named, rgb() or hsl() colour is written with stays.
			$properties[ $name ] = (string) preg_replace( '~[^a-zA-Z0-9#(),.%/\s-]~', '', $config->palette()->value( $key ) );
		}

		$density                      = $config->density();
		$properties['density-preset'] = $density->preset_name();
		foreach ( self::DENSITY as $key => $name ) {
			$value                            = (string) $density->value( $key );
			$properties[ 'density-' . $name ] = in_array( $key, array( 'titleLines', 'descLines' ), true ) ? $value : $value . 'px';
		}
		$properties['layout-columns'] = (string) $columns;

		$declarations = array();
		foreach ( $properties as $name => $value ) {
			$declarations[] = '--affibloom-' . $name . ': ' . $value . ';';
		}

		return $declarations;
	}
}
