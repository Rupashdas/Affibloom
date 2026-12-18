<?php
/**
 * The ability categories Affibloom registers.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

/**
 * The ability categories Affibloom registers with WordPress (`wp_register_ability_category`), one an area of the
 * plugin. A case is added with the first ability that uses it.
 */
enum Category: string {

	case System   = 'affibloom-system';
	case Groups   = 'affibloom-groups';
	case Fields   = 'affibloom-fields';
	case Products = 'affibloom-products';
	case Reports  = 'affibloom-reports';
	case Tables   = 'affibloom-tables';
	case Content  = 'affibloom-content';
	case Displays = 'affibloom-displays';
	case Settings = 'affibloom-settings';
	case Amazon   = 'affibloom-amazon';

	/**
	 * The category's name, as WordPress lists it.
	 */
	public function label(): string {
		return match ( $this ) { // phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- an enum method; the sniff reads this enum as plain code (as in Permission).
			self::System => __( 'Affibloom system', 'affibloom' ),
			self::Groups => __( 'Affibloom groups', 'affibloom' ),
			self::Fields => __( 'Affibloom fields', 'affibloom' ),
			self::Products => __( 'Affibloom products', 'affibloom' ),
			self::Reports => __( 'Affibloom reports', 'affibloom' ),
			self::Tables => __( 'Affibloom tables', 'affibloom' ),
			self::Content => __( 'Affibloom content', 'affibloom' ),
			self::Displays => __( 'Affibloom displays', 'affibloom' ),
			self::Settings => __( 'Affibloom settings', 'affibloom' ),
			self::Amazon => __( 'Affibloom Amazon', 'affibloom' ),
		};
	}

	/**
	 * What the category's abilities do.
	 */
	public function description(): string {
		return match ( $this ) { // phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- an enum method; the sniff reads this enum as plain code (as in Permission).
			self::System => __( "Affibloom's version, requirements, database and background work.", 'affibloom' ),
			self::Groups => __( 'Groups of products, and the products in each, in display order.', 'affibloom' ),
			self::Fields => __( 'The custom fields products can carry, and the products that have each.', 'affibloom' ),
			self::Products => __( 'The products in the library: their links, fields, variants, link health and Amazon data.', 'affibloom' ),
			self::Reports => __( 'The Dashboard\'s figures: the library at a glance, clicks, saved views and the background jobs running.', 'affibloom' ),
			self::Tables => __( 'Comparison tables: their products, rows and cells, and the posts that show them.', 'affibloom' ),
			self::Content => __( 'The posts and pages that hold Affibloom links and displays, and where each stands.', 'affibloom' ),
			self::Displays => __( 'The [affibloom] shortcode and the Product box block: reading and writing them, and what they accept.', 'affibloom' ),
			self::Settings => __( 'The Settings screens: every field with its value, default and what it accepts, and how each display type looks.', 'affibloom' ),
			self::Amazon => __( 'Amazon: whether the Product Data API is set up, the day\'s quota, and the bulk sync, import and price refresh state.', 'affibloom' ),
		};
	}
}
