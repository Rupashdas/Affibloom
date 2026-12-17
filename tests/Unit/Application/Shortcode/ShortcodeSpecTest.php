<?php
namespace Affibloom\Tests\Unit\Application\Shortcode;

use Affibloom\Application\Shortcode\ShortcodeSpec;
use Affibloom\Domain\Display\OverrideCatalog;
use Affibloom\Domain\Display\ShortcodeFormat;
use Affibloom\Domain\Shortcode\DisplayKind;
use Affibloom\Domain\Shortcode\FieldPart;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG14: the catalogue of the shortcode's attributes names every one the renderer reads, and takes what a
 * class already holds from that class.
 */
final class ShortcodeSpecTest extends TestCase {

	/** The classes that read a shortcode's attributes to draw a display. */
	private const RENDERER = array(
		'src/Application/Shortcode/ShortcodeRenderer.php',
		'src/Interface/Front/AffibloomShortcode.php',
		'src/Domain/Box/BoxOverrides.php',
		'src/Domain/Shortcode/GroupAttributes.php',
		'src/Domain/Shortcode/Address.php',
		'src/Domain/Shortcode/DisplayKind.php',
		'src/Domain/Shortcode/DisplayRequest.php',
		'src/Interface/Front/SchemaMarkup.php',
	);

	/** Read from the same array as the shortcode's, but a block attribute, not a shortcode one. */
	private const NOT_SHORTCODE = array( 'overrides' );

	/** @return list<string> Every name the renderer classes read from the attributes. */
	private static function read_by_the_renderer(): array {
		$root  = dirname( __DIR__, 4 );
		$names = array();
		foreach ( self::RENDERER as $file ) {
			$code = (string) file_get_contents( $root . '/' . $file );
			// `$attributes['name']`, `$request->attributes['name']`, and BoxOverrides' `$text( 'name' )`.
			preg_match_all( "/(?:\\\$attributes|\\\$request->attributes)\[\s*'([a-z_]+)'\s*\]|\\\$text\(\s*'([a-z_]+)'\s*\)/", $code, $found );
			// GroupAttributes::slug() walks the three names a group can go by.
			if ( preg_match( '/foreach \( array\( ([^)]*) \) as \$name \)/', $code, $walked ) ) {
				preg_match_all( "/'([a-z_]+)'/", $walked[1], $listed );
				$names = array_merge( $names, $listed[1] );
			}
			$names = array_merge( $names, array_filter( $found[1] ), array_filter( $found[2] ) );
		}

		return array_values( array_diff( array_unique( $names ), self::NOT_SHORTCODE ) );
	}

	public function test_every_attribute_the_renderer_reads_is_listed(): void {
		$read = self::read_by_the_renderer();

		$this->assertGreaterThan( 55, count( $read ), 'The scan found too few names; it no longer reads the renderer.' );
		$this->assertSame( array(), array_values( array_diff( $read, ShortcodeSpec::names() ) ), 'The renderer reads these, and ShortcodeSpec does not list them.' );
	}

	public function test_a_name_is_listed_once_for_kinds_that_exist(): void {
		$names = ShortcodeSpec::names();
		$kinds = array_map( static fn( DisplayKind $kind ): string => $kind->value, DisplayKind::cases() );

		$this->assertSame( $names, array_values( array_unique( $names ) ) );
		foreach ( ShortcodeSpec::attributes() as $row ) {
			$this->assertSame( array(), array_diff( $row['kinds'], $kinds ), $row['name'] );
			$this->assertNotSame( array(), $row['kinds'], $row['name'] );
			$this->assertContains( $row['type'], array( 'string', 'integer', 'url', 'enum', 'toggle' ), $row['name'] );
			$this->assertSame( array(), array_diff( $row['block_kinds'], $row['kinds'] ), $row['name'] );
		}
	}

	public function test_every_override_is_listed_for_the_types_that_offer_it_with_the_catalogue_s_values(): void {
		foreach ( OverrideCatalog::all() as $type => $fields ) {
			foreach ( $fields as $field ) {
				$row = ShortcodeSpec::find( $field );

				$this->assertNotNull( $row, $field );
				$this->assertContains( $type, $row['kinds'], "$field for $type" );
				if ( 'select' === OverrideCatalog::kind( $field ) ) {
					$this->assertSame( OverrideCatalog::choices( $field ), $row['values'], $field );
					$this->assertSame( 'enum', $row['type'] );
				}
			}
		}
		$this->assertSame( array( 'hide' ), ShortcodeSpec::find( 'price' )['values'] );
		$this->assertSame( 'toggle', ShortcodeSpec::find( 'price' )['type'] );
		$this->assertSame( 'integer', ShortcodeSpec::find( 'limit' )['type'] );
		$this->assertSame( 'url', ShortcodeSpec::find( 'title_url' )['type'] );
	}

	public function test_the_inline_value_takes_the_field_parts_and_the_target_names_come_from_the_address(): void {
		$this->assertSame( array_map( static fn( FieldPart $part ): string => $part->value, FieldPart::cases() ), ShortcodeSpec::find( 'value' )['values'] );
		$this->assertContains( 'image-link', ShortcodeSpec::find( 'type' )['values'] );
		$this->assertNotContains( 'ai-text', ShortcodeSpec::find( 'type' )['values'] );
		foreach ( array( 'slug', 'amazon_url', 'geni_url' ) as $name ) {
			$this->assertSame( array( 'single', 'button', 'image', 'link', 'field' ), ShortcodeSpec::find( $name )['kinds'] );
			$this->assertFalse( ShortcodeSpec::find( $name )['block'], $name );
		}
		$this->assertSame( array( 'grid', 'list', 'gallery' ), ShortcodeSpec::find( 'categories' )['kinds'] );
	}

	public function test_the_block_flag_is_the_block_s_own_rule(): void {
		foreach ( ShortcodeSpec::attributes() as $row ) {
			foreach ( $row['block_kinds'] as $kind ) {
				$sample = 'toggle' === $row['type'] ? OverrideCatalog::stored_value( $row['name'] ) : 'x';
				$this->assertSame( array(), ShortcodeFormat::lost( $kind, array( $row['name'] => $sample ) ), $row['name'] . ' in ' . $kind );
			}
			$this->assertSame( array() !== $row['block_kinds'], $row['block'] );
		}
		foreach ( array( 'badge', 'columns', 'schema_review', 'id', 'type' ) as $kept ) {
			$this->assertTrue( ShortcodeSpec::find( $kept )['block'], $kept );
		}
		foreach ( array( 'tracking_id', 'pros', 'prime', 'basis_price', 'sitestripe', 'label', 'value', 'prompt', 'table_id', 'image_alt' ) as $lost ) {
			$this->assertFalse( ShortcodeSpec::find( $lost )['block'], $lost );
		}
		// A table keeps its id only.
		$this->assertNotContains( 'table', ShortcodeSpec::find( 'anchor_id' )['block_kinds'] );
	}

	public function test_each_kind_names_its_target_and_whether_the_block_draws_it(): void {
		$kinds = array_column( ShortcodeSpec::kinds(), null, 'kind' );

		$this->assertCount( count( DisplayKind::cases() ), $kinds );
		$this->assertSame( 'product', $kinds['single']['target'] );
		$this->assertSame( 'group', $kinds['gallery']['target'] );
		$this->assertSame( 'table', $kinds['table']['target'] );
		$this->assertSame( 'prompt', $kinds['ai-text']['target'] );
		$this->assertTrue( $kinds['grid']['block'] );
		foreach ( array( 'link', 'field', 'ai-text' ) as $kind ) {
			$this->assertFalse( $kinds[ $kind ]['block'], $kind );
		}
	}
}
