<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Tables\TableCellInput;
use Affibloom\Application\Tables\TableData;
use Affibloom\Application\Tables\TableService;
use Affibloom\Application\Tables\TableValues;
use Affibloom\Domain\Fields\FieldLibrary;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Table\TableStyle;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\TableAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\TableKit;
use Affibloom\Tests\Unit\Fakes\TablePreviewKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG40: set-table-cell, over the real TableService on in-memory storage. The field library holds the built-in
 * fields and three created ones (100 Short Text, 101 Number, 102 Bulleted List).
 */
final class TableCellAbilitiesTest extends TestCase {

	private const RATING    = 1;
	private const PROS      = 2;
	private const NAME      = 99990;
	private const IMAGE     = 99991;
	private const PRIMARY   = 99992;
	private const SECONDARY = 99993;
	private const PRICE     = 99994;
	private const TEXT      = 100;
	private const NUMBER    = 101;
	private const LIST      = 102;

	private TableKit $kit;

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_products' );

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new TableKit();
		TablePreviewKit::stub();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ) );
		Functions\when( 'wp_kses' )->alias( static fn( string $text, array $allowed ): string => strip_tags( $text, array_map( static fn( string $tag ): string => "<$tag>", array_keys( $allowed ) ) ) );
		Functions\when( 'wp_kses_post' )->alias( static fn( string $text ): string => strip_tags( $text, '<span><b>' ) );
		Functions\when( 'esc_url_raw' )->alias( static fn( string $url ): string => trim( $url ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( mixed $data, int $flags = 0 ): string|false => json_encode( $data, $flags ) );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
	}

	private function service(): TableService {
		$kit = $this->kit;

		return new TableService(
			$kit->tables,
			$kit->locations,
			$kit->products,
			new TableValues( static fn( Product $product ): string => 'https://site.test/go/' . $product->id . '/' ),
			static fn(): FieldLibrary => FieldLibrary::from_array(
				array(
					array( 'id' => self::TEXT, 'name' => 'Origin', 'type' => 'text', 'description' => '' ),
					array( 'id' => self::NUMBER, 'name' => 'Weight', 'type' => 'number', 'description' => '' ),
					array( 'id' => self::LIST, 'name' => 'Includes', 'type' => 'bulleted_list', 'description' => '' ),
				)
			),
			new GroupService( $kit->groups, $kit->products )
		);
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$service = $this->service();
		$data    = new TableData( $service );

		return ( new TableAbilities( static fn() => $data, static fn() => null, static fn() => $service ) )->abilities();
	}

	private function ability( string $name = 'set-table-cell' ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( 'affibloom/' . $name === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( "$name is not defined" );
	}

	private function call( string $name, array $input ): mixed {
		return ( new Runner( AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	private function revision( int $table ): int {
		return $this->kit->tables->stored[ $table ]->revision;
	}

	private function accepts( array $input ): bool {
		return array() === ProductWriteAbilitiesTest::problems( $this->ability()->input_schema, $input );
	}

	private function assertRefused( mixed $answer, string $code, int $status ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( $status, $answer->get_error_data()['status'] );

		return $answer;
	}

	/**
	 * A table with one product in the starting layout (image; name, rating, price; primary button), and the created fields
	 * and Pros and the Secondary Button added to the last row.
	 *
	 * @return array{int, int} The table and the product.
	 */
	private function with_a_product(): array {
		$id      = (int) $this->service()->create( 'Shoes', TableStyle::Column )->id;
		$product = $this->kit->product( 'One' );
		$this->call( 'add-table-products', array( 'id' => $id, 'revision' => 1, 'product' => $product ) );
		$row = array_column( $this->kit->tables->stored[ $id ]->groups, 'id' )[1];
		foreach ( array( self::TEXT, self::NUMBER, self::LIST, self::PROS, self::SECONDARY ) as $field ) {
			$this->call( 'add-table-row-field', array( 'id' => $id, 'revision' => $this->revision( $id ), 'row' => $row, 'field' => $field ) );
		}

		return array( $id, $product );
	}

	/**
	 * @param array<string, mixed> $more What else the call sends (the value or the button).
	 * @return array<string, mixed>
	 */
	private function cell( int $id, int $product, int $field, array $more ): array {
		return array( 'id' => $id, 'revision' => $this->revision( $id ), 'product' => $product, 'field' => $field ) + $more;
	}

	public function test_the_ability_follows_the_catalog_rules_and_covers_its_rest_route(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$ability = $this->ability();

		$this->assertSame( array( 'rest:PUT /tables/(?P<id>\d+)/values/(?P<product>\d+)/(?P<field>\d+)' ), $ability->covers );
		$this->assertSame( Confirm::Never, $ability->confirm );
		$this->assertFalse( $ability->annotations->readonly );
		$this->assertFalse( $ability->annotations->destructive );
		$this->assertTrue( $ability->annotations->idempotent );
		$this->assertFalse( $ability->annotations->open_world );
		$this->assertNull( $ability->preview );
		$this->assertSame( array( 'id', 'revision', 'product', 'field' ), $ability->input_schema['required'] );
		$this->assertArrayNotHasKey( 'anyOf', $ability->input_schema );
		$this->assertArrayNotHasKey( 'oneOf', $ability->input_schema );
		$this->assertSame( TableCellInput::VALUE_MAX, $ability->input_schema['properties']['value']['maxLength'] );
	}

	public function test_the_description_says_what_the_call_cleans_and_refuses(): void {
		$description = $this->ability()->description;

		foreach ( array(
			'exactly one', 'value', 'button', 'affibloom_invalid_input', '400',
			'rating', '1 to 5', 'one decimal', 'Price', 'Number', 'image', 'address', 'lines', 'empty',
			'Secondary', 'Primary', 'affibloom_invalid_field', '422',
			'affibloom_table_cell_missing', '404', 'affibloom_table_changed', 'data.revision', 'affibloom_table_not_found',
			'10,000', 'ability_invalid_input',
			'the address the cell keeps', "product's current link",
			'checked before the table is looked up', 'rather than 404 (code affibloom_table_not_found) or 409',
		) as $needle ) {
			$this->assertStringContainsString( $needle, $description, $needle );
		}
		$this->assertStringContainsString( "product's current link", $this->ability()->input_schema['properties']['button']['properties']['url']['description'] );
	}

	public function test_the_schema_accepts_a_value_or_a_button(): void {
		$base = array( 'id' => 3, 'revision' => 0, 'product' => 4, 'field' => 5 );

		$this->assertTrue( $this->accepts( $base + array( 'value' => 'x' ) ) );
		$this->assertTrue( $this->accepts( $base + array( 'value' => '' ) ) );
		$this->assertTrue( $this->accepts( $base + array( 'value' => str_repeat( 'a', TableCellInput::VALUE_MAX ) ) ) );
		$this->assertTrue( $this->accepts( $base + array( 'button' => array( 'text' => 'Buy', 'url' => 'https://x.test/' ) ) ) );
		$this->assertTrue( $this->accepts( $base + array( 'button' => array( 'text' => 'Buy' ) ) ) );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function bad_inputs(): array {
		$base = array( 'id' => 1, 'revision' => 1, 'product' => 2, 'field' => 3, 'value' => 'x' );

		return array(
			'no id'                => array( array_diff_key( $base, array( 'id' => 1 ) ) ),
			'no revision'          => array( array_diff_key( $base, array( 'revision' => 1 ) ) ),
			'negative revision'    => array( array( 'revision' => -1 ) + $base ),
			'no product'           => array( array_diff_key( $base, array( 'product' => 1 ) ) ),
			'product zero'         => array( array( 'product' => 0 ) + $base ),
			'no field'             => array( array_diff_key( $base, array( 'field' => 1 ) ) ),
			'field zero'           => array( array( 'field' => 0 ) + $base ),
			'a number value'       => array( array( 'value' => 5 ) + $base ),
			'a null value'         => array( array( 'value' => null ) + $base ),
			'a value too long'     => array( array( 'value' => str_repeat( 'a', TableCellInput::VALUE_MAX + 1 ) ) + $base ),
			'button as a string'   => array( array_diff_key( $base, array( 'value' => 1 ) ) + array( 'button' => '{"button_text":"x"}' ) ),
			'button no text'       => array( array_diff_key( $base, array( 'value' => 1 ) ) + array( 'button' => array( 'url' => 'https://x.test/' ) ) ),
			'button REST names'    => array( array_diff_key( $base, array( 'value' => 1 ) ) + array( 'button' => array( 'button_text' => 'x', 'url' => 'https://x.test/' ) ) ),
			'button text too long' => array( array_diff_key( $base, array( 'value' => 1 ) ) + array( 'button' => array( 'text' => str_repeat( 'a', 1001 ) ) ) ),
			'button url too long'  => array( array_diff_key( $base, array( 'value' => 1 ) ) + array( 'button' => array( 'text' => 'x', 'url' => str_repeat( 'a', 2001 ) ) ) ),
			'confirm'              => array( $base + array( 'confirm' => true ) ),
			'dry_run'              => array( $base + array( 'dry_run' => true ) ),
			'an unknown key'       => array( $base + array( 'html' => 'x' ) ),
		);
	}

	/**
	 * @dataProvider bad_inputs
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_the_schema_rejects_bad_input( array $input ): void {
		$this->assertFalse( $this->accepts( $input ) );
	}

	public function test_a_products_user_is_let_in_and_anyone_else_refused(): void {
		$permit = ( new Runner( AgentLogTest::silent() ) )->permit( $this->ability() );
		$input  = array( 'id' => 1, 'revision' => 1, 'product' => 2, 'field' => 3, 'value' => 'x' );

		$this->caps = array( 'affibloom_products' );
		$this->assertTrue( $permit( $input ) );
		$this->caps = array( 'edit_posts', 'affibloom_insert_boxes', 'affibloom_settings', 'manage_options' );
		$this->assertFalse( $permit( $input ) );
		$this->caps = array();
		$this->assertFalse( $permit( $input ) );
	}

	public function test_no_service_is_built_before_the_permission_check(): void {
		$built = 0;
		$count = static function () use ( &$built ): never {
			++$built;
			throw new LogicException( 'built' );
		};
		$found = null;
		foreach ( ( new TableAbilities( $count, $count, $count ) )->abilities() as $candidate ) {
			if ( 'affibloom/set-table-cell' === $candidate->name ) {
				$found = $candidate;
			}
		}
		$this->caps = array();

		$this->assertFalse( ( new Runner( AgentLogTest::silent() ) )->permit( $found )( array( 'id' => 1, 'revision' => 1, 'product' => 2, 'field' => 3, 'value' => 'x' ) ) );
		$this->assertSame( 0, $built );
	}

	/** @return array<string, array{array<string, mixed>, mixed}> */
	public static function cleaned(): array {
		return array(
			'rating is clamped to 5 with one decimal'  => array( array( 'field' => self::RATING, 'value' => ' 4.26 ' ), '4.3' ),
			'rating above 5'                           => array( array( 'field' => self::RATING, 'value' => '9' ), '5' ),
			'rating below 1'                           => array( array( 'field' => self::RATING, 'value' => '-3' ), '1' ),
			'rating that is not a number is emptied'   => array( array( 'field' => self::RATING, 'value' => 'good' ), '' ),
			'number loses tags and extra spaces'       => array( array( 'field' => self::NUMBER, 'value' => ' <b>12</b>  apples ' ), '12 apples' ),
			'image is an address'                      => array( array( 'field' => self::IMAGE, 'value' => ' https://site.test/a.png ' ), 'https://site.test/a.png' ),
			'price keeps only price tags, rgb to hex'  => array( array( 'field' => self::PRICE, 'value' => '<script>bad()</script><p style="color: rgb(255, 0, 0)">$5 <a href="x">now</a></p><style>p{}</style>' ), '<p style="color: #ff0000">$5 now</p>' ),
			// In these two the stand-in wp_kses_post (strip_tags with <span><b>) removes <i>; the real one keeps it, so in production <i> stays.
			'short text keeps what a post may hold'    => array( array( 'field' => self::TEXT, 'value' => ' <span>Top</span> <b>pick</b><i>!</i> ' ), '<span>Top</span> <b>pick</b>!' ),
			'product name keeps what a post may hold'  => array( array( 'field' => self::NAME, 'value' => ' <i>x</i><b>Boots</b> ' ), 'x<b>Boots</b>' ),
			'long text loses its empty lines'          => array( array( 'field' => self::PROS, 'value' => "a\r\n\r\n b \n  \nc\n" ), "a\nb\nc" ),
			'bulleted list loses its empty lines'      => array( array( 'field' => self::LIST, 'value' => "\none\n\n two\n" ), "one\ntwo" ),
			'an empty value clears the cell'           => array( array( 'field' => self::TEXT, 'value' => '' ), '' ),
		);
	}

	/**
	 * @dataProvider cleaned
	 *
	 * @param array<string, mixed> $send     The field and value sent.
	 * @param string               $expected What is stored and answered.
	 */
	public function test_a_value_is_cleaned_for_its_fields_kind_and_answered_as_stored( array $send, string $expected ): void {
		[ $id, $product ] = $this->with_a_product();
		$revision         = $this->revision( $id );

		$answer = $this->call( 'set-table-cell', $this->cell( $id, $product, $send['field'], array( 'value' => $send['value'] ) ) );

		$this->assertSame( array( 'revision', 'value' ), array_keys( $answer ) );
		$this->assertSame( $revision + 1, $answer['revision'] );
		$this->assertSame( $expected, $answer['value'] );
		$this->assertSame( $expected, $this->kit->tables->stored[ $id ]->values[ $product ][ $send['field'] ] );
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
	}

	public function test_only_that_cell_changes(): void {
		[ $id, $product ] = $this->with_a_product();
		$other            = $this->kit->product( 'Two' );
		$this->call( 'add-table-products', array( 'id' => $id, 'revision' => $this->revision( $id ), 'product' => $other ) );
		$before = $this->kit->tables->stored[ $id ]->values;

		$this->call( 'set-table-cell', $this->cell( $id, $product, self::TEXT, array( 'value' => 'Italy' ) ) );

		$before[ $product ][ self::TEXT ] = 'Italy';
		$this->assertEquals( $before, $this->kit->tables->stored[ $id ]->values );
	}

	public function test_a_secondary_button_is_set_from_its_text_and_address_and_answers_them(): void {
		[ $id, $product ] = $this->with_a_product();
		$revision         = $this->revision( $id );

		$answer = $this->call( 'set-table-cell', $this->cell( $id, $product, self::SECONDARY, array( 'button' => array( 'text' => ' <i>x</i><span class="i"></span>Buy now ', 'url' => ' https://other.test/ ' ) ) ) );

		$this->assertSame( array( 'revision' => $revision + 1, 'value' => 'x<span class="i"></span>Buy now', 'url' => 'https://other.test/' ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
		$this->assertSame( array( 'button_text' => 'x<span class="i"></span>Buy now', 'url' => 'https://other.test/' ), json_decode( $this->kit->tables->stored[ $id ]->values[ $product ][ self::SECONDARY ], true ) );
	}

	public function test_the_primary_button_takes_a_new_text_and_keeps_the_products_link(): void {
		[ $id, $product ] = $this->with_a_product();
		$before           = json_decode( $this->kit->tables->stored[ $id ]->values[ $product ][ self::PRIMARY ], true );

		$answer = $this->call( 'set-table-cell', $this->cell( $id, $product, self::PRIMARY, array( 'button' => array( 'text' => 'Get it', 'url' => 'https://ignored.test/' ) ) ) );

		$this->assertSame( 'Get it', $answer['value'] );
		$this->assertSame( $before['url'], $answer['url'] );
		$this->assertSame( array( 'button_text' => 'Get it', 'url' => $before['url'] ), json_decode( $this->kit->tables->stored[ $id ]->values[ $product ][ self::PRIMARY ], true ) );
	}

	public function test_a_button_with_no_text_or_no_secondary_address_is_422_with_rests_words_and_writes_nothing(): void {
		[ $id, $product ] = $this->with_a_product();
		$before           = $this->kit->tables->stored;

		$blank = $this->assertRefused( $this->call( 'set-table-cell', $this->cell( $id, $product, self::SECONDARY, array( 'button' => array( 'text' => '  ', 'url' => 'https://other.test/' ) ) ) ), 'affibloom_invalid_field', 422 );
		// Not '<i></i>': the real wp_kses_post keeps <i>, so in production that text is accepted, as on the screen; the stand-in here removes it.
		$tags  = $this->assertRefused( $this->call( 'set-table-cell', $this->cell( $id, $product, self::PRIMARY, array( 'button' => array( 'text' => '<script></script>' ) ) ) ), 'affibloom_invalid_field', 422 );
		$none  = $this->assertRefused( $this->call( 'set-table-cell', $this->cell( $id, $product, self::SECONDARY, array( 'button' => array( 'text' => 'Buy' ) ) ) ), 'affibloom_invalid_field', 422 );
		$empty = $this->assertRefused( $this->call( 'set-table-cell', $this->cell( $id, $product, self::SECONDARY, array( 'button' => array( 'text' => 'Buy', 'url' => '' ) ) ) ), 'affibloom_invalid_field', 422 );

		$this->assertSame( array( 'button_text' ), array_keys( $blank->get_error_data()['fields'] ) );
		$this->assertSame( array( 'button_text' ), array_keys( $tags->get_error_data()['fields'] ) );
		$this->assertSame( array( 'button_url' ), array_keys( $none->get_error_data()['fields'] ) );
		$this->assertSame( array( 'button_url' ), array_keys( $empty->get_error_data()['fields'] ) );
		$this->assertSame( 'Missing the "Button Text" information', $blank->get_error_message() );
		$this->assertSame( 'Missing the "Button URL" information', $none->get_error_message() );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}

	public function test_a_value_for_a_button_field_or_a_button_for_another_kind_is_400_and_writes_nothing(): void {
		[ $id, $product ] = $this->with_a_product();
		$before           = $this->kit->tables->stored;

		$value  = $this->assertRefused( $this->call( 'set-table-cell', $this->cell( $id, $product, self::SECONDARY, array( 'value' => '{"button_text":"x","url":"https://x.test/"}' ) ) ), 'affibloom_invalid_input', 400 );
		$button = $this->assertRefused( $this->call( 'set-table-cell', $this->cell( $id, $product, self::TEXT, array( 'button' => array( 'text' => 'x', 'url' => 'https://x.test/' ) ) ) ), 'affibloom_invalid_input', 400 );

		$this->assertStringContainsString( 'button', $value->get_error_message() );
		$this->assertStringContainsString( 'value', $button->get_error_message() );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}

	public function test_both_or_neither_of_value_and_button_is_400_and_writes_nothing(): void {
		[ $id, $product ] = $this->with_a_product();
		$before           = $this->kit->tables->stored;

		foreach ( array( self::SECONDARY, self::TEXT ) as $field ) {
			$both    = $this->assertRefused( $this->call( 'set-table-cell', $this->cell( $id, $product, $field, array( 'value' => 'x', 'button' => array( 'text' => 'x', 'url' => 'https://x.test/' ) ) ) ), 'affibloom_invalid_input', 400 );
			$neither = $this->assertRefused( $this->call( 'set-table-cell', $this->cell( $id, $product, $field, array() ) ), 'affibloom_invalid_input', 400 );
			$this->assertStringContainsString( 'exactly one', $both->get_error_message() );
			$this->assertStringContainsString( 'exactly one', $neither->get_error_message() );
		}
		$this->assertEquals( $before, $this->kit->tables->stored );
	}

	public function test_a_cell_the_table_has_not_is_404_with_the_cell_code(): void {
		[ $id, $product ] = $this->with_a_product();
		$spare            = $this->kit->product( 'Spare' );
		$this->call( 'remove-table-row-field', array( 'id' => $id, 'revision' => $this->revision( $id ), 'row' => array_column( $this->kit->tables->stored[ $id ]->groups, 'id' )[1], 'field' => self::TEXT ) );
		$before = $this->kit->tables->stored;

		$misses = array(
			'a product not in the table'            => $this->cell( $id, $spare, self::RATING, array( 'value' => '3' ) ),
			'a product that does not exist'         => $this->cell( $id, 999, self::RATING, array( 'value' => '3' ) ),
			'a field that is not in a row'          => $this->cell( $id, $product, self::TEXT, array( 'value' => 'x' ) ),
			'a built-in field not in the table'     => $this->cell( $id, $product, 99989, array( 'value' => 'x' ) ),
			'a field that does not exist'           => $this->cell( $id, $product, 424242, array( 'value' => 'x' ) ),
			'a button of a field that does not exist' => $this->cell( $id, $product, 424242, array( 'button' => array( 'text' => 'x', 'url' => 'https://x.test/' ) ) ),
		);
		foreach ( $misses as $why => $input ) {
			$error = $this->assertRefused( $this->call( 'set-table-cell', $input ), 'affibloom_table_cell_missing', 404 );
			$this->assertStringContainsString( 'get-table', $error->get_error_message(), $why );
			$this->assertEquals( $before, $this->kit->tables->stored, $why );
		}
	}

	public function test_a_stale_revision_answers_the_current_one_and_writes_nothing(): void {
		[ $id, $product ] = $this->with_a_product();
		$current          = $this->revision( $id );
		$before           = $this->kit->tables->stored;

		$value  = $this->assertRefused( $this->call( 'set-table-cell', array( 'id' => $id, 'revision' => $current - 1, 'product' => $product, 'field' => self::TEXT, 'value' => 'x' ) ), 'affibloom_table_changed', 409 );
		$button = $this->assertRefused( $this->call( 'set-table-cell', array( 'id' => $id, 'revision' => $current - 1, 'product' => $product, 'field' => self::SECONDARY, 'button' => array( 'text' => 'x', 'url' => 'https://x.test/' ) ) ), 'affibloom_table_changed', 409 );

		$this->assertSame( $current, $value->get_error_data()['revision'] );
		$this->assertSame( $current, $button->get_error_data()['revision'] );
		$this->assertEquals( $before, $this->kit->tables->stored );
		$this->assertSame( $current + 1, $this->call( 'set-table-cell', array( 'id' => $id, 'revision' => $current, 'product' => $product, 'field' => self::TEXT, 'value' => 'x' ) )['revision'] );
	}

	public function test_an_unknown_table_is_404(): void {
		$error = $this->assertRefused( $this->call( 'set-table-cell', array( 'id' => 99, 'revision' => 1, 'product' => 2, 'field' => self::RATING, 'value' => '3' ) ), 'affibloom_table_not_found', 404 );

		$this->assertSame( 'That table does not exist.', $error->get_error_message() );
		$this->assertSame( array(), $this->kit->tables->stored );
	}
}
