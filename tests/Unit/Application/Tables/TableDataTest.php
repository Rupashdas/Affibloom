<?php
namespace Affibloom\Tests\Unit\Application\Tables;

use Affibloom\Application\Tables\TableData;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Domain\Table\StartingLayout;
use Affibloom\Domain\Table\Table;
use Affibloom\Domain\Table\TableStyle;
use Affibloom\Tests\Unit\Fakes\TableKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG12: the tables as plain data for the REST routes and the agents.
 */
final class TableDataTest extends TestCase {

	private TableKit $kit;

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new TableKit();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text ): string => htmlspecialchars_decode( $text, ENT_QUOTES ) );
		Functions\when( 'get_edit_post_link' )->alias( static fn( int $id ): string => 'https://site.test/wp-admin/post.php?post=' . $id . '&action=edit' );
		Functions\when( 'get_permalink' )->alias( static fn( int $id ): string => 'https://site.test/?p=' . $id );
	}

	private function data( ?\Closure $can_read = null, ?\Closure $can_edit = null ): TableData {
		return new TableData( $this->kit->service(), $can_read, $can_edit );
	}

	private function located( int $table, int $posts ): void {
		for ( $id = 100 + $posts; $id > 100; --$id ) {
			$this->kit->locations->posts[ $table ][] = array(
				'id'    => $id,
				'title' => 'Post ' . $id,
			);
		}
	}

	public function test_the_list_holds_each_tables_layout_products_and_locations(): void {
		$service = $this->kit->service();
		$shoes   = $service->create( 'Shoes &amp; Socks', TableStyle::Row );
		$service->create( 'Hats', TableStyle::Column );
		$service->add_product( (int) $shoes->id, $shoes->revision, $this->kit->product( 'Boot' ) );
		$this->located( (int) $shoes->id, 3 );

		$list = $this->data()->list( SearchTerm::from_input( '' ), 1, 10 );

		$this->assertSame( array( 'items', 'total', 'page', 'per_page', 'pages' ), array_keys( $list ) );
		$this->assertSame(
			array(
				'id'            => 1,
				'title'         => 'Shoes & Socks',
				'style'         => 'row',
				'theme'         => 'Cactus',
				'product_count' => 1,
				'locations'     => 3,
			),
			$list['items'][0]
		);
		$this->assertSame( array( 'Hats', 0, 0 ), array( $list['items'][1]['title'], $list['items'][1]['product_count'], $list['items'][1]['locations'] ) );
		$this->assertSame( array( 2, 1, 10, 1 ), array( $list['total'], $list['page'], $list['per_page'], $list['pages'] ) );
		$this->assertSame( array( 1 ), array_column( $this->data()->list( SearchTerm::from_input( 'shoes' ), 1, 10 )['items'], 'id' ) );
		$this->assertSame( array( 2, 2 ), array( $this->data()->list( SearchTerm::from_input( '' ), 2, 1 )['pages'], $this->data()->list( SearchTerm::from_input( '' ), 9, 1 )['page'] ) );
	}

	public function test_a_table_answers_its_settings_revision_products_rows_and_cells(): void {
		$service = $this->kit->service();
		$table   = $service->create( 'Shoes', TableStyle::Column );
		$amazon  = $this->kit->product(
			'Amazon Boot',
			array(
				'asin'        => 'B000000001',
				'price'       => '$49',
				'button_text' => 'See Price',
			)
		);
		$plain   = $this->kit->product( 'Plain &amp; Simple' );
		$table   = $service->add_product( (int) $table->id, $table->revision, $amazon ) ?? $table;
		$table   = $service->set_badge( (int) $table->id, $table->revision, $amazon, 'Best Pick' ) ?? $table;
		$table   = $service->add_product( (int) $table->id, $table->revision, $plain ) ?? $table;

		$data = $this->data()->of( (int) $table->id );

		$this->assertNotNull( $data );
		$this->assertSame( array( 'id', 'title', 'style', 'theme', 'show_headers', 'show_field_name', 'revision', 'products', 'rows', 'values', 'buttons' ), array_keys( $data ) );
		$this->assertSame( array( 'Shoes', 'column', 'Cactus', true, true ), array( $data['title'], $data['style'], $data['theme'], $data['show_headers'], $data['show_field_name'] ) );
		$this->assertSame( $table->revision, $data['revision'] );
		$this->assertSame(
			array(
				array(
					'id'           => $amazon,
					'name'         => 'Amazon Boot',
					'badge'        => 'Best Pick',
					'amazon_price' => '$49',
				),
				array(
					'id'           => $plain,
					'name'         => 'Plain & Simple',
					'badge'        => '',
					'amazon_price' => '',
				),
			),
			$data['products']
		);
		$this->assertCount( 3, $data['rows'] );
		$this->assertSame(
			array(
				'id'   => StartingLayout::IMAGE,
				'name' => 'Product Image',
				'kind' => 'image',
			),
			$data['rows'][0]['fields'][0]
		);
		$this->assertSame( array( StartingLayout::PRODUCT_NAME, StartingLayout::PRIMARY_RATING, StartingLayout::PRICE ), array_column( $data['rows'][1]['fields'], 'id' ) );
		$this->assertSame( 'Amazon Boot', $data['values'][ $amazon ][ StartingLayout::PRODUCT_NAME ] );
	}

	public function test_a_button_cell_is_decoded_from_its_json(): void {
		$service = $this->kit->service();
		$table   = $service->create( 'Shoes', TableStyle::Column );
		$boot    = $this->kit->product( 'Boot', array( 'button_text' => 'See Price' ) );
		$table   = $service->add_product( (int) $table->id, $table->revision, $boot ) ?? $table;

		$data = $this->data()->of( (int) $table->id );

		$this->assertSame( 'See Price', $data['values'][ $boot ][ StartingLayout::PRIMARY_BUTTON ] );
		$this->assertSame(
			array(
				'button_text' => 'See Price',
				'url'         => 'https://site.test/go/' . $boot . '/',
			),
			$data['buttons'][ $boot ][ StartingLayout::PRIMARY_BUTTON ]
		);
		$this->assertArrayNotHasKey( StartingLayout::PRICE, $data['buttons'][ $boot ] );
	}

	public function test_using_field_finds_a_table_past_the_first_page(): void {
		for ( $number = 1; $number <= 52; ++$number ) {
			$this->kit->tables->save( new Table( null, 'Table ' . $number, groups: array( array( 'id' => 'g', 'fields' => array( 51 === $number || 52 === $number ? 777 : 1 ) ) ) ) );
		}

		$this->assertSame(
			array(
				array( 'id' => 51, 'title' => 'Table 51' ),
				array( 'id' => 52, 'title' => 'Table 52' ),
			),
			$this->data()->using_field( 777 )
		);
		$this->assertSame( array(), $this->data()->using_field( 888 ) );
	}

	public function test_an_unknown_table_is_null_for_both_reads(): void {
		$this->assertNull( $this->data()->of( 99 ) );
		$this->assertNull( $this->data()->places( 99, 1 ) );
	}

	public function test_places_are_six_a_page_with_the_clamp_and_a_blank_title(): void {
		$table = $this->kit->service()->create( 'Shoes', TableStyle::Column );
		$this->located( (int) $table->id, 8 );
		$this->kit->locations->posts[ (int) $table->id ][7]['title'] = '';

		$first = $this->data()->places( (int) $table->id, 1 );
		$last  = $this->data()->places( (int) $table->id, 9 );

		$this->assertSame( array( 'items', 'total', 'page', 'per_page', 'pages' ), array_keys( $first ) );
		$this->assertCount( 6, $first['items'] );
		$this->assertSame(
			array(
				'post_id'  => 108,
				'title'    => 'Post 108',
				'edit_url' => 'https://site.test/wp-admin/post.php?post=108&action=edit',
				'url'      => 'https://site.test/?p=108',
			),
			$first['items'][0]
		);
		$this->assertSame( array( 8, 6, 2 ), array( $first['total'], $first['per_page'], $first['pages'] ) );
		$this->assertSame( array( 2, 2 ), array( $last['page'], count( $last['items'] ) ) );
		$this->assertSame( '(no title)', $last['items'][1]['title'] );
	}

	public function test_a_post_the_user_cannot_read_keeps_its_row_without_title_or_addresses(): void {
		$table = $this->kit->service()->create( 'Shoes', TableStyle::Column );
		$this->located( (int) $table->id, 3 );

		$places = $this->data( static fn( int $post ): bool => 102 !== $post )->places( (int) $table->id, 1 );

		$this->assertSame( 3, $places['total'] );
		$this->assertSame( array( 103, 102, 101 ), array_column( $places['items'], 'post_id' ) );
		$this->assertSame(
			array(
				'post_id'  => 102,
				'title'    => '',
				'edit_url' => '',
				'url'      => '',
			),
			$places['items'][1]
		);
		$this->assertSame( 'Post 103', $places['items'][0]['title'] );
	}

	public function test_the_edit_address_is_only_for_a_post_the_user_may_edit(): void {
		$table = $this->kit->service()->create( 'Shoes', TableStyle::Column );
		$this->located( (int) $table->id, 2 );

		$places = $this->data( static fn(): bool => true, static fn( int $post ): bool => 102 === $post )->places( (int) $table->id, 1 );

		$this->assertSame( array( 'https://site.test/wp-admin/post.php?post=102&action=edit', '' ), array( $places['items'][0]['edit_url'], $places['items'][1]['edit_url'] ) );
		$this->assertSame( 'https://site.test/?p=101', $places['items'][1]['url'] );
	}
}
