<?php
namespace Affibloom\Tests\Unit\Application\Tables;

use Affibloom\Application\Tables\TableCellInput;
use Affibloom\Domain\Fields\Field;
use Affibloom\Domain\Fields\FieldType;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG38: how a table cell's value, a button and a badge are cleaned, the one place the table screen's REST routes
 * and the AI agents' abilities both read.
 */
final class TableCellInputTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ) );
		Functions\when( 'wp_kses' )->alias( static fn( string $text, array $allowed ): string => strip_tags( $text, array_map( static fn( string $tag ): string => "<$tag>", array_keys( $allowed ) ) ) );
		Functions\when( 'wp_kses_post' )->alias( static fn( string $text ): string => strip_tags( $text, '<span><b>' ) );
		Functions\when( 'esc_url_raw' )->alias( static fn( string $url ): string => trim( $url ) );
	}

	private static function field( FieldType $type ): Field {
		return new Field( 7, 'A field', $type, '' );
	}

	public function test_a_rating_is_a_number_from_one_to_five_with_one_decimal(): void {
		$rating = self::field( FieldType::Rating );

		$this->assertSame( '4.3', TableCellInput::value( $rating, ' 4.26 ' ) );
		$this->assertSame( '5', TableCellInput::value( $rating, '9' ) );
		$this->assertSame( '1', TableCellInput::value( $rating, '-3' ) );
		$this->assertSame( '', TableCellInput::value( $rating, 'good' ) );
		$this->assertSame( '', TableCellInput::value( $rating, '' ) );
	}

	public function test_a_number_loses_its_tags_and_an_image_is_an_address(): void {
		$this->assertSame( '12 apples', TableCellInput::value( self::field( FieldType::Number ), ' <b>12</b>  apples ' ) );
		$this->assertSame( 'https://site.test/a.png', TableCellInput::value( self::field( FieldType::Image ), ' https://site.test/a.png ' ) );
	}

	public function test_a_price_label_keeps_only_the_price_tags_and_its_colours_become_hex(): void {
		$price = self::field( FieldType::Label );

		$this->assertSame(
			'<p style="color: #ff0000">$5 <b>now</b> go</p>',
			TableCellInput::value( $price, ' <script>bad()</script><style>p{}</style><p style="color: rgb(255, 0, 0)">$5 <b>now</b> <a href="x">go</a></p> ' ),
			'The tag allowlist keeps p and b, drops the link, and PriceHtml::normalised drops script and style blocks and turns rgb to hex.'
		);
		$this->assertSame( 'color: #808080', TableCellInput::value( $price, 'color: rgba(0, 0, 0, 0.5)' ), 'An rgba colour is blended on white.' );
		$this->assertSame( '', TableCellInput::value( $price, ' <script>x()</script> ' ) );
	}

	public function test_long_text_and_lists_lose_their_empty_lines(): void {
		foreach ( array( FieldType::Textarea, FieldType::BulletedList, FieldType::NumberedList ) as $type ) {
			$this->assertSame( "a\nb\nc", TableCellInput::value( self::field( $type ), "a\r\n\r\n b \n  \nc\n" ), $type->value );
		}
	}

	public function test_any_other_kind_keeps_the_html_a_post_may_hold(): void {
		$this->assertSame( '<span>Top</span> <b>pick</b>', TableCellInput::value( self::field( FieldType::Text ), ' <span>Top</span> <b>pick</b><i></i> ' ) );
	}

	public function test_a_value_that_is_not_text_is_empty(): void {
		$text = self::field( FieldType::Text );

		$this->assertSame( '', TableCellInput::value( $text, array( 'a' ) ) );
		$this->assertSame( '', TableCellInput::value( $text, true ) );
		$this->assertSame( '', TableCellInput::value( $text, null ) );
		$this->assertSame( '7', TableCellInput::value( $text, 7 ) );
	}

	public function test_a_button_is_read_from_its_json_text_and_address(): void {
		$this->assertSame(
			array(
				'text' => '<span>Buy</span> now',
				'url'  => 'https://other.test/',
			),
			TableCellInput::button( '{"button_text":"<span>Buy</span> <i>now</i>","url":" https://other.test/ "}' )
		);
	}

	public function test_a_button_that_is_not_json_or_has_odd_parts_is_empty(): void {
		$empty = array(
			'text' => '',
			'url'  => '',
		);

		$this->assertSame( $empty, TableCellInput::button( 'not json' ) );
		$this->assertSame( $empty, TableCellInput::button( '' ) );
		$this->assertSame( $empty, TableCellInput::button( '"text"' ) );
		$this->assertSame( $empty, TableCellInput::button( '{"button_text":5,"url":["x"]}' ) );
		$this->assertSame( $empty, TableCellInput::button( null ) );
	}

	public function test_a_button_from_its_two_parts_is_cleaned_the_same(): void {
		$this->assertSame(
			array(
				'text' => '<b>Buy</b>',
				'url'  => 'https://other.test/',
			),
			TableCellInput::button_of( '<b>Buy</b><i></i>', ' https://other.test/ ' )
		);
		$this->assertSame(
			array(
				'text' => '',
				'url'  => '',
			),
			TableCellInput::button_of( 5, null )
		);
	}

	public function test_a_badge_keeps_icon_spans_and_drops_scripts_styles_and_other_tags(): void {
		$this->assertSame( '<span class="medal-icon"></span> Top pick', TableCellInput::badge( '<script>bad()</script><style>p{}</style><span class="medal-icon"></span> Top <b>pick</b>' ) );
		$this->assertSame( '', TableCellInput::badge( array( 'x' ) ) );
		$this->assertSame( '', TableCellInput::badge( true ) );
		$this->assertSame( '12', TableCellInput::badge( 12 ) );
	}

	public function test_the_badge_cap_is_the_abilitys_own_10000_as_neither_the_screen_nor_the_post_meta_sets_one(): void {
		$this->assertSame( 10000, TableCellInput::BADGE_MAX );
		$this->assertSame( 10000, TableCellInput::VALUE_MAX );
	}
}
