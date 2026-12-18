<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Tables\TableData;
use Affibloom\Domain\Table\StartingLayout;
use Affibloom\Domain\Table\TableStyle;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\TableAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\TableKit;
use Affibloom\Tests\Unit\Fakes\TablePreviewKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Tasks AG12 and AG13: list-tables, get-table, list-table-locations and preview-table.
 */
final class TableAbilitiesTest extends TestCase {

	private TableKit $kit;
	private TablePreviewKit $frame;

	/** @var list<int> The posts the acting user may not read. */
	private array $hidden = array();

	protected function setUp(): void {
		parent::setUp();
		$this->kit   = new TableKit();
		$this->frame = new TablePreviewKit( $this->kit );
		TablePreviewKit::stub();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text ): string => htmlspecialchars_decode( $text, ENT_QUOTES ) );
		Functions\when( 'get_edit_post_link' )->alias( static fn( int $id ): string => 'https://site.test/wp-admin/post.php?post=' . $id . '&action=edit' );
		Functions\when( 'get_permalink' )->alias( static fn( int $id ): string => 'https://site.test/?p=' . $id );
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$data = new TableData( $this->kit->service(), fn( int $post ): bool => ! in_array( $post, $this->hidden, true ), static fn(): bool => true );

		return ( new TableAbilities( static fn() => $data, fn() => $this->frame->preview(), fn() => $this->kit->service() ) )->abilities();
	}

	private function ability( string $name ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( $name === $ability->name ) {
				return $ability;
			}
		}
		$this->fail( "No ability $name" );
	}

	private function run_ability( string $name, ?array $input ): mixed {

		return ( new Runner( AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	private function table( string $name ): int {
		return (int) $this->kit->service()->create( $name, TableStyle::Column )->id;
	}

	public function test_the_four_abilities_and_what_they_cover(): void {
		$this->assertCount( 18, $this->abilities() );
		// The four reads; the four writes of Task AG37 are in TableWriteAbilitiesTest, the three of Task AG38 in TableProductAbilitiesTest.
		$reads = array( 'affibloom/list-tables', 'affibloom/get-table', 'affibloom/list-table-locations', 'affibloom/preview-table' );
		foreach ( $this->abilities() as $ability ) {
			$this->assertSame( Category::Tables, $ability->category );
			$this->assertSame( in_array( $ability->name, $reads, true ), $ability->annotations->readonly, $ability->name );
		}
		$this->assertSame( array( 'rest:GET /tables' ), $this->ability( 'affibloom/list-tables' )->covers );
		$this->assertSame( array( 'ext:Api::table' ), $this->ability( 'affibloom/get-table' )->covers );
		$this->assertSame( array( 'rest:GET /tables/(?P<id>\d+)/locations' ), $this->ability( 'affibloom/list-table-locations' )->covers );
		$this->assertSame( array( 'rest:GET /tables/(?P<id>\d+)/preview' ), $this->ability( 'affibloom/preview-table' )->covers );
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );
	}

	public function test_list_tables_takes_a_bounded_search_and_a_page_of_up_to_fifty(): void {
		$schema = $this->ability( 'affibloom/list-tables' )->input_schema;

		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array(), $schema['default'] );
		$this->assertArrayNotHasKey( 'required', $schema );
		$this->assertSame( 200, $schema['properties']['search']['maxLength'] );
		$this->assertSame( 1, $schema['properties']['page']['minimum'] );
		$this->assertSame( array( 1, 50, 10 ), array( $schema['properties']['per_page']['minimum'], $schema['properties']['per_page']['maximum'], $schema['properties']['per_page']['default'] ) );
	}

	public function test_the_other_two_require_an_id_from_one(): void {
		foreach ( array( 'affibloom/get-table', 'affibloom/list-table-locations', 'affibloom/preview-table' ) as $name ) {
			$schema = $this->ability( $name )->input_schema;

			$this->assertFalse( $schema['additionalProperties'] );
			$this->assertSame( array( 'id' ), $schema['required'] );
			$this->assertSame( array( 'integer', 1 ), array( $schema['properties']['id']['type'], $schema['properties']['id']['minimum'] ) );
		}
		$this->assertSame( 1, $this->ability( 'affibloom/list-table-locations' )->input_schema['properties']['page']['minimum'] );
		$this->assertArrayNotHasKey( 'page', $this->ability( 'affibloom/get-table' )->input_schema['properties'] );
		$this->assertArrayNotHasKey( 'page', $this->ability( 'affibloom/preview-table' )->input_schema['properties'] );
	}

	public function test_list_tables_is_for_product_managers_and_box_placers_the_others_for_product_managers(): void {
		$can = array( 'edit_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);

		$this->assertTrue( ( $this->ability( 'affibloom/list-tables' )->permission )( array() ) );
		$this->assertFalse( ( $this->ability( 'affibloom/get-table' )->permission )( array( 'id' => 1 ) ) );
		$this->assertFalse( ( $this->ability( 'affibloom/list-table-locations' )->permission )( array( 'id' => 1 ) ) );
		$this->assertFalse( ( $this->ability( 'affibloom/preview-table' )->permission )( array( 'id' => 1 ) ) );

		$can = array( 'affibloom_products' );
		$this->assertTrue( ( $this->ability( 'affibloom/list-tables' )->permission )( array() ) );
		$this->assertTrue( ( $this->ability( 'affibloom/get-table' )->permission )( array( 'id' => 1 ) ) );
		$this->assertTrue( ( $this->ability( 'affibloom/list-table-locations' )->permission )( array( 'id' => 1 ) ) );
		$this->assertTrue( ( $this->ability( 'affibloom/preview-table' )->permission )( array( 'id' => 1 ) ) );

		$can = array( 'edit_posts' );
		$this->assertFalse( ( $this->ability( 'affibloom/preview-table' )->permission )( array( 'id' => 1 ) ) );

		$can = array( 'read' );
		$this->assertFalse( ( $this->ability( 'affibloom/list-tables' )->permission )( array() ) );
	}

	public function test_list_tables_asks_with_cleaned_input_and_defaults(): void {
		$this->table( 'Shoes' );
		$this->table( 'Hats' );
		$this->table( 'Shoe laces' );

		$found = $this->run_ability(
			'affibloom/list-tables',
			array(
				'search'   => 'shoe',
				'page'     => 2,
				'per_page' => 1,
			)
		);
		$this->assertSame( array( 2, 2, 1, 2 ), array( $found['total'], $found['page'], $found['per_page'], $found['pages'] ) );
		$this->assertSame( array( 3 ), array_column( $found['items'], 'id' ) );

		$default = $this->run_ability( 'affibloom/list-tables', array() );
		$this->assertSame( array( 3, 1, 10 ), array( $default['total'], $default['page'], $default['per_page'] ) );
	}

	public function test_the_list_answer_matches_its_output_schema(): void {
		$ability = $this->ability( 'affibloom/list-tables' );
		$empty   = $this->run_ability( 'affibloom/list-tables', array() );
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $empty ) );

		$this->table( 'Shoes &amp; Socks' );
		$answer = $this->run_ability( 'affibloom/list-tables', array() );

		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( 'Shoes & Socks', $answer['items'][0]['title'] );
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), $ability->output_schema['required'] );
	}

	public function test_the_table_answer_matches_its_output_schema_and_carries_the_revision(): void {
		$service = $this->kit->service();
		$id      = $this->table( 'Shoes' );
		$boot    = $this->kit->product( 'Boot', array( 'button_text' => 'See Price' ) );
		$table   = $service->get( $id );
		$service->add_product( $id, $table?->revision ?? 1, $boot );
		$ability = $this->ability( 'affibloom/get-table' );

		$answer = $this->run_ability( 'affibloom/get-table', array( 'id' => $id ) );

		$this->assertIsArray( $answer );
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( 2, $answer['revision'] );
		$this->assertSame( 'See Price', $answer['values'][ $boot ][ StartingLayout::PRIMARY_BUTTON ] );
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), $ability->output_schema['required'] );
		// A table with no products answers empty maps and lists that still pass.
		$bare = $this->run_ability( 'affibloom/get-table', array( 'id' => $this->table( 'Bare' ) ) );
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $bare ) );
		$this->assertStringContainsString( '"values":{},"buttons":{}', (string) json_encode( $bare ) );
	}

	public function test_the_locations_answer_matches_its_schema_and_never_names_a_post_the_user_cannot_read(): void {
		$id = $this->table( 'Shoes' );
		for ( $post = 8; $post >= 1; --$post ) {
			$this->kit->locations->posts[ $id ][] = array(
				'id'    => $post,
				'title' => 'Secret ' . $post,
			);
		}
		$this->hidden = array( 8, 3 );
		$ability      = $this->ability( 'affibloom/list-table-locations' );

		$first = $this->run_ability( 'affibloom/list-table-locations', array( 'id' => $id ) );

		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $first ) );
		$this->assertSame( array( 8, 6, 2, 6, 1 ), array( $first['total'], $first['per_page'], $first['pages'], count( $first['items'] ), $first['page'] ) );
		$this->assertSame(
			array(
				'post_id'  => 8,
				'title'    => '',
				'edit_url' => '',
				'url'      => '',
			),
			$first['items'][0]
		);
		$this->assertSame( 'Secret 7', $first['items'][1]['title'] );
		$this->assertStringNotContainsString( 'Secret 8', (string) json_encode( $first ) );
		$this->assertStringNotContainsString( '?p=8', (string) json_encode( $first ) );

		$last = $this->run_ability(
			'affibloom/list-table-locations',
			array(
				'id'   => $id,
				'page' => 40,
			)
		);
		$this->assertSame( array( 2, 2 ), array( $last['page'], count( $last['items'] ) ) );
		$this->assertSame( 'Secret 2', $last['items'][0]['title'] );
		$this->assertSame( '', $first['items'][5]['title'] );
	}

	public function test_the_preview_answers_the_frame_and_matches_its_output_schema(): void {
		$id      = $this->table( 'Shoes' );
		$ability = $this->ability( 'affibloom/preview-table' );

		$answer = $this->run_ability( 'affibloom/preview-table', array( 'id' => $id ) );

		$this->assertIsArray( $answer );
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), $ability->output_schema['required'] );
		$this->assertSame( $this->frame->preview()->of( $id ), $answer );
		$this->assertStringStartsWith( 'TABLE affibloom-display-table', $answer['html'] );
	}

	public function test_an_unknown_table_is_a_404_for_all_three_reads_that_take_one(): void {
		foreach ( array( 'affibloom/get-table', 'affibloom/list-table-locations', 'affibloom/preview-table' ) as $name ) {
			$result = $this->run_ability( $name, array( 'id' => 99 ) );

			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'affibloom_table_not_found', $result->get_error_code() );
			$this->assertSame( 'That table does not exist.', $result->get_error_message() );
			$this->assertSame( array( 'status' => 404 ), $result->get_error_data() );
		}
	}

	public function test_reading_changes_nothing(): void {
		$id    = $this->table( 'Shoes' );
		$boot  = $this->kit->product( 'Boot' );
		$table = $this->kit->service()->get( $id );
		$this->kit->service()->add_product( $id, $table?->revision ?? 1, $boot );
		$before = serialize( array( $this->kit->tables->stored, $this->kit->products->get( $boot ) ) );

		$this->run_ability( 'affibloom/list-tables', array() );
		$this->run_ability( 'affibloom/get-table', array( 'id' => $id ) );
		$this->run_ability( 'affibloom/list-table-locations', array( 'id' => $id ) );
		$this->run_ability( 'affibloom/preview-table', array( 'id' => $id ) );

		$this->assertSame( $before, serialize( array( $this->kit->tables->stored, $this->kit->products->get( $boot ) ) ) );
	}

	public function test_the_reader_is_built_only_when_called(): void {
		$built     = 0;
		$fail      = static function () use ( &$built ) {
			++$built;
			throw new LogicException( 'built' );
		};
		$abilities = ( new TableAbilities( $fail, $fail, $fail ) )->abilities();

		$this->assertCount( 18, $abilities );
		$this->assertSame( 0, $built );
	}
}
