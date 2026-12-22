<?php
/**
 * Every attribute the `[affibloom]` shortcode reads.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Shortcode;

use Affibloom\Domain\Box\BoxOverrides;
use Affibloom\Domain\Display\OverrideCatalog;
use Affibloom\Domain\Display\ShortcodeFormat;
use Affibloom\Domain\Shortcode\DisplayKind;
use Affibloom\Domain\Shortcode\FieldPart;
use Affibloom\Domain\Shortcode\GroupAttributes;

/**
 * The one catalogue of the shortcode's attributes (Phase A design 5.4, Task AG14): its name, the display kinds it applies
 * to, its type, the values it takes and whether the block can keep it. What a class already holds is read from it
 * (`DisplayKind`, `OverrideCatalog` with its choices, `GroupAttributes`, `BoxOverrides`, `FieldPart`) and whether
 * the block keeps a name is asked of `ShortcodeFormat::lost()`, so none of it can drift from what the renderer reads; the
 * rest, which no class lists, is written once here. `ShortcodeSpecTest` fails when the renderer reads a name this lacks.
 *
 * Each row also says whether it names the display's target (`target`: `type`, `id`, `group`, `categories`, `category`,
 * `table_id`; an agent gives those as `kind`, `product`, `group` or `table`, never as attributes) and, for the two names
 * that stand for `group`, which (`alias_of`).
 *
 * Types: `string`, `integer`, `url`, `enum` (a closed list in `values`), and `toggle` (`values` holds the one that
 * switches it off or on; the renderer takes other texts too, such as a price, but the block keeps only that one).
 */
final class ShortcodeSpec {

	/** The names that write the display's target, which `build-shortcode` takes from its `kind`, `product`, `group` and `table`. */
	private const TARGETS = array( 'type', 'id', 'group', 'categories', 'category', 'table_id' );

	/** The names that stand for the `group` target (GroupAttributes::slug walks all three). */
	private const GROUP_ALIASES = array( 'categories', 'category' );

	/**
	 * The names BoxOverrides::from_shortcode reads. DisplayRequest::of builds those overrides for every product kind and
	 * ShortcodeRenderer::view passes them to BoxBuilder::applied(), which retags the link (`tracking_id`), relinks it
	 * (`primary_url`) and so on, whatever the kind; the link takes its text from `title`, and templates/front/image.php
	 * prints `image_alt`. `ShortcodeSpecTest` fails when this list and from_shortcode differ.
	 */
	private const OVERRIDES = array(
		'badge',
		'description',
		'title',
		'title_url',
		'title_type',
		'image_url',
		'image_alt',
		'theme',
		'primary_url',
		'primary_text',
		'secondary_url',
		'secondary_text',
		'tracking_id',
		'disclosure_text',
		'anchor_id',
		'link_id',
		'style',
		'origin',
		'price',
		'prime',
		'basis_price',
		'rating',
		'pros',
		'cons',
		'pros_label',
		'cons_label',
		'field',
		'fields',
		'show_pros_cons',
		'sitestripe',
		'sitestripe_style',
	);

	/**
	 * The attributes that name no override and no target, by the kinds that read them (the reference table, runtime audit 4.1).
	 * Each is `array( kinds, type, values )`.
	 */
	private const OTHER = array(
		'image_alt'             => array( array( 'single' ), 'string', array() ),
		'tracking_id'           => array( array( 'single' ), 'string', array() ),
		'link_id'               => array( array( 'single' ), 'string', array() ),
		'style'                 => array( array( 'single', 'image' ), 'enum', array( 'mobile', 'desktop', 'image' ) ),
		'origin'                => array( array( 'single' ), 'enum', array( 'widget' ) ),
		'prime'                 => array( array( 'single' ), 'string', array() ),
		'basis_price'           => array( array( 'single' ), 'string', array() ),
		'pros'                  => array( array( 'single' ), 'string', array() ),
		'cons'                  => array( array( 'single' ), 'string', array() ),
		'pros_label'            => array( array( 'single' ), 'string', array() ),
		'cons_label'            => array( array( 'single' ), 'string', array() ),
		'show_pros_cons'        => array( array( 'single' ), 'string', array() ),
		'fields'                => array( array( 'single', 'grid', 'list' ), 'enum', array( BoxOverrides::HIDE, 'demo' ) ),
		'sitestripe'            => array( array( 'single' ), 'string', array() ),
		'sitestripe_style'      => array( array( 'single' ), 'string', array() ),
		'schema_review'         => array( array( 'single' ), 'enum', array( 'enable' ) ),
		'schema_pros_cons'      => array( array( 'single' ), 'enum', array( 'enable' ) ),
		'schema_price'          => array( array( 'single' ), 'string', array() ),
		'schema_price_currency' => array( array( 'single' ), 'string', array() ),
		'label'                 => array( array( 'link' ), 'string', array() ),
		'image_size'            => array( array( 'field' ), 'string', array() ),
		'image_class'           => array( array( 'field' ), 'string', array() ),
		'image_align'           => array( array( 'field' ), 'string', array() ),
		'image_width'           => array( array( 'field' ), 'string', array() ),
		'image_height'          => array( array( 'field' ), 'string', array() ),
		'latest'                => array( array( 'grid', 'list', 'gallery' ), 'enum', array( 'true' ) ),
		'prompt'                => array( array( 'ai-text' ), 'string', array() ),
		'format'                => array( array( 'ai-text' ), 'enum', array( 'html', 'text' ) ),
	);

	/**
	 * The attributes, by name.
	 *
	 * @var array<string, array{name: string, kinds: list<string>, type: string, values: list<string>, block: bool, block_kinds: list<string>, target: bool, alias_of: string}>|null
	 */
	private static ?array $all = null;

	/**
	 * Every attribute, in the order the reference lists them: the target, the overrides in a fixed order, then the rest.
	 *
	 * @return list<array{name: string, kinds: list<string>, type: string, values: list<string>, block: bool, block_kinds: list<string>, target: bool, alias_of: string}>
	 */
	public static function attributes(): array {
		return array_values( self::table() );
	}

	/**
	 * One attribute, or null for a name the shortcode does not read.
	 *
	 * @param string $name The attribute's name.
	 * @return array{name: string, kinds: list<string>, type: string, values: list<string>, block: bool, block_kinds: list<string>, target: bool, alias_of: string}|null
	 */
	public static function find( string $name ): ?array {
		return self::table()[ $name ] ?? null;
	}

	/**
	 * The attribute names, in the reference's order.
	 *
	 * @return list<string>
	 */
	public static function names(): array {
		return array_keys( self::table() );
	}

	/**
	 * Each display kind, what names its target (`product`, `group`, `table` or the `prompt`) and whether the Product box
	 * block can draw it.
	 *
	 * @return list<array{kind: string, target: string, block: bool}>
	 */
	public static function kinds(): array {
		$kinds = array();
		foreach ( DisplayKind::cases() as $kind ) {
			$kinds[] = array(
				'kind'   => $kind->value,
				'target' => self::target( $kind->value ),
				'block'  => array_key_exists( $kind->value, OverrideCatalog::all() ),
			);
		}

		return $kinds;
	}

	/**
	 * What names a kind's target.
	 *
	 * @param string $kind A DisplayKind's value.
	 * @return 'product'|'group'|'table'|'prompt'
	 */
	public static function target( string $kind ): string {
		return match ( $kind ) {
			DisplayKind::Grid->value, DisplayKind::List->value, DisplayKind::Gallery->value => 'group',
			DisplayKind::Table->value  => 'table',
			DisplayKind::AiText->value => 'prompt',
			default                    => 'product',
		};
	}

	/**
	 * The catalogue, built once.
	 *
	 * @return array<string, array{name: string, kinds: list<string>, type: string, values: list<string>, block: bool, block_kinds: list<string>, target: bool, alias_of: string}>
	 */
	private static function table(): array {
		if ( null !== self::$all ) {
			return self::$all;
		}

		$product = array( DisplayKind::Single->value, DisplayKind::Button->value, DisplayKind::Image->value, DisplayKind::Link->value, DisplayKind::Field->value );
		$group   = array( DisplayKind::Grid->value, DisplayKind::List->value, DisplayKind::Gallery->value );
		$table   = DisplayKind::Table->value;
		$types   = array_values( array_diff( array_map( static fn( DisplayKind $kind ): string => $kind->value, DisplayKind::cases() ), array( DisplayKind::AiText->value ) ) );
		$rows    = array();
		$add     = static function ( string $name, array $kinds, string $type, array $values = array() ) use ( &$rows ): void {
			$rows[ $name ] = array(
				'name'        => $name,
				'kinds'       => $kinds,
				'type'        => $type,
				'values'      => $values,
				'block'       => false,
				'block_kinds' => array(),
				'target'      => in_array( $name, self::TARGETS, true ),
				'alias_of'    => in_array( $name, self::GROUP_ALIASES, true ) ? 'group' : '',
			);
		};

		$add( 'id', array( ...$product, $table ), 'integer' );
		$add( 'slug', $product, 'string' );
		$add( 'amazon_url', $product, 'url' );
		$add( 'geni_url', $product, 'url' );
		$add( 'type', $types, 'enum', array( ...$types, 'image-link' ) );
		foreach ( array( 'group', 'categories', 'category' ) as $name ) {
			$add( $name, $group, 'string' );
		}
		$add( 'table_id', array( $table ), 'integer' );

		$of = array();
		foreach ( OverrideCatalog::all() as $type => $fields ) {
			foreach ( $fields as $field ) {
				$of[ $field ][] = $type;
			}
		}
		foreach ( $of as $field => $kinds ) {
			$field = (string) $field;
			switch ( OverrideCatalog::kind( $field ) ) {
				case 'toggle':
					$add( $field, $kinds, 'toggle', 'compact' === $field ? GroupAttributes::COMPACT : array( OverrideCatalog::stored_value( $field ) ) );
					break;
				case 'select':
					$add( $field, $kinds, 'enum', OverrideCatalog::choices( $field ) );
					break;
				case 'number':
					$add( $field, $kinds, 'integer' );
					break;
				case 'url':
					$add( $field, $kinds, 'url' );
					break;
				default:
					$add( $field, $kinds, 'string' );
			}
		}
		// A comparison table reads `theme` though the block holds no override for it (ShortcodeRenderer::table).
		$rows['theme']['kinds'][] = $table;
		// The overrides' lists (Theme::NAMES, BoxOverrides::TITLE_TAGS, GroupAttributes::COLUMNS, ListBullets) come through OverrideCatalog::choices().
		foreach ( self::OTHER as $name => $row ) {
			$add( $name, $row[0], $row[1], $row[2] );
		}
		$add( 'value', array( DisplayKind::Field->value ), 'enum', array_map( static fn( FieldPart $part ): string => $part->value, FieldPart::cases() ) );

		// Every product kind reads the overrides: they all go through BoxBuilder::applied().
		$kinds = array_map( static fn( DisplayKind $kind ): string => $kind->value, DisplayKind::cases() );
		foreach ( self::OVERRIDES as $name ) {
			$have                   = array_merge( $rows[ $name ]['kinds'] ?? array(), $product );
			$rows[ $name ]['kinds'] = array_values( array_intersect( $kinds, $have ) );
		}

		// Whether the block keeps a name is the block's own rule (ShortcodeFormat::lost), asked of each kind it draws.
		foreach ( $rows as $name => $row ) {
			$sample = 'toggle' === $row['type'] ? OverrideCatalog::stored_value( $name ) : 'x';
			foreach ( $row['kinds'] as $kind ) {
				if ( array_key_exists( $kind, OverrideCatalog::all() ) && array() === ShortcodeFormat::lost( $kind, array( $name => $sample ) ) ) {
					$rows[ $name ]['block_kinds'][] = $kind;
				}
			}
			$rows[ $name ]['block'] = array() !== $rows[ $name ]['block_kinds'];
		}

		self::$all = $rows;

		return $rows;
	}
}
