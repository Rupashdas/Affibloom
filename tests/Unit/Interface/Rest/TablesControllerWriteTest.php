<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Domain\Table\TableStyle;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Rest\TablesController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\TableKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_Error;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG37: what the table create, update, clone and delete routes answer, and the answers of the builder writes'
 * shared `write()` (stale revision, a rule broken, a table that is gone), pinned before the controller switched to the
 * ability's `Errors::from` map. They must pass before and after the switch.
 */
final class TablesControllerWriteTest extends TestCase {

	private TableKit $kit;

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new TableKit();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ) );
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ): string => $url . '?' . urldecode( http_build_query( $args ) ) );
	}

	private function controller(): TablesController {
		$dir = sys_get_temp_dir() . '/affibloom-tables-write-test';
		if ( ! is_dir( $dir . '/admin/partials' ) ) {
			mkdir( $dir . '/admin/partials', 0777, true );
		}
		file_put_contents( $dir . '/admin/partials/table-builder.php', '<?php echo "BUILDER " . $view["table"]->name . " r" . $view["table"]->revision;' );

		return new TablesController( $this->kit->service(), new Template( $dir, new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) ) );
	}

	private function table( string $name = 'Shoes' ): int {
		return (int) $this->kit->service()->create( $name, TableStyle::Column )->id;
	}

	private function assertRefused( mixed $answer, string $code, int $status, string $message ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( array( 'status' => $status ), $answer->get_error_data() );
		$this->assertSame( $message, $answer->get_error_message() );

		return $answer;
	}

	public function test_create_answers_201_with_the_id_and_where_to_go(): void {
		$answer = $this->controller()->create( new WP_REST_Request( array( 'title' => '  <b>Shoes</b> ', 'style' => 'row' ) ) );

		$this->assertSame( 201, $answer->get_status() );
		$this->assertSame(
			array( 'data' => array( 'id' => 1, 'redirect_to' => 'https://site.test/wp-admin/admin.php?page=affibloom-table&id=1' ) ),
			$answer->get_data()
		);
		$this->assertSame( 'Shoes', $this->kit->tables->stored[1]->name );
		$this->assertSame( TableStyle::Row, $this->kit->tables->stored[1]->style );
		$this->assertSame( 1, $this->kit->tables->stored[1]->revision );
	}

	public function test_create_with_a_blank_title_is_422_and_makes_nothing(): void {
		$answer = $this->controller()->create( new WP_REST_Request( array( 'title' => ' <i></i> ', 'style' => 'column' ) ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_invalid_field', $answer->get_error_code() );
		$this->assertSame( 'Please fill out "Table Name" field', $answer->get_error_message() );
		$this->assertSame( array( 'status' => 422, 'fields' => array( 'title' => 'Please fill out "Table Name" field' ) ), $answer->get_error_data() );
		$this->assertSame( array(), $this->kit->tables->stored );
	}

	public function test_update_saves_the_sent_settings_and_answers_the_new_revision_and_the_builder(): void {
		$id = $this->table();

		$answer = $this->controller()->update(
			new WP_REST_Request(
				array(
					'id'              => (string) $id,
					'revision'        => 1,
					'title'           => ' <b>Hats</b> ',
					'style'           => 'row',
					'theme'           => 'flow',
					'show_headers'    => false,
					'show_field_name' => false,
				)
			)
		);

		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame(
			array( 'data' => array( 'id' => $id, 'revision' => 2, 'title' => 'Hats', 'style' => 'row', 'html' => 'BUILDER Hats r2' ) ),
			$answer->get_data()
		);
		$saved = $this->kit->tables->stored[ $id ];
		$this->assertSame( array( 'Hats', TableStyle::Row, 'Flow', false, false, 2 ), array( $saved->name, $saved->style, $saved->theme, $saved->show_headers, $saved->show_field_name, $saved->revision ) );
	}

	public function test_update_with_one_setting_keeps_the_others(): void {
		$id     = $this->table();
		$before = $this->kit->tables->stored[ $id ];

		$this->controller()->update( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => 1, 'theme' => 'Geek' ) ) );

		$saved = $this->kit->tables->stored[ $id ];
		$this->assertSame( array( 'Shoes', TableStyle::Column, 'Geek', true, true ), array( $saved->name, $saved->style, $saved->theme, $saved->show_headers, $saved->show_field_name ) );
		$this->assertSame( 2, $saved->revision );
		$this->assertSame( 1, $before->revision );
	}

	public function test_update_with_a_stale_revision_is_409_and_writes_nothing(): void {
		$id = $this->table();

		$answer = $this->controller()->update( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => 7, 'title' => 'Hats' ) ) );

		$this->assertRefused( $answer, 'affibloom_table_changed', 409, 'This table was changed in another window. Reload to see the latest version.' );
		$this->assertSame( 'Shoes', $this->kit->tables->stored[ $id ]->name );
		$this->assertSame( 1, $this->kit->tables->stored[ $id ]->revision );
	}

	public function test_update_of_a_table_that_is_gone_is_404_and_a_blank_title_422(): void {
		$id = $this->table();

		$this->assertRefused( $this->controller()->update( new WP_REST_Request( array( 'id' => '99', 'revision' => 1, 'title' => 'Hats' ) ) ), 'affibloom_table_not_found', 404, 'That table does not exist.' );

		$blank = $this->controller()->update( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => 1, 'title' => '  ' ) ) );
		$this->assertInstanceOf( WP_Error::class, $blank );
		$this->assertSame( 'affibloom_invalid_field', $blank->get_error_code() );
		$this->assertSame( array( 'status' => 422, 'fields' => array( 'title' => 'Please input table name' ) ), $blank->get_error_data() );
		$this->assertSame( 'Shoes', $this->kit->tables->stored[ $id ]->name );
		$this->assertSame( 1, $this->kit->tables->stored[ $id ]->revision );
	}

	public function test_clone_answers_201_with_the_new_id_and_its_page_and_names_it_copy(): void {
		$id = $this->table();

		$answer = $this->controller()->clone( new WP_REST_Request( array( 'id' => (string) $id ) ) );

		$this->assertSame( 201, $answer->get_status() );
		$this->assertSame( array( 'data' => array( 'id' => 2, 'page' => 1 ) ), $answer->get_data() );
		$this->assertSame( 'Shoes - Copy', $this->kit->tables->stored[2]->name );
	}

	public function test_clone_of_a_table_that_is_gone_is_404(): void {
		$this->assertRefused( $this->controller()->clone( new WP_REST_Request( array( 'id' => '99' ) ) ), 'affibloom_table_not_found', 404, 'Table is not found' );
	}

	public function test_delete_removes_a_table_no_content_shows_and_answers_the_list_address(): void {
		$id = $this->table();

		$answer = $this->controller()->delete( new WP_REST_Request( array( 'id' => (string) $id ) ) );

		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame( array( 'data' => array( 'redirect_to' => 'https://site.test/wp-admin/admin.php?page=affibloom-tables' ) ), $answer->get_data() );
		$this->assertSame( array(), $this->kit->tables->stored );
	}

	public function test_delete_of_a_table_in_use_is_409_and_keeps_it(): void {
		$id                                  = $this->table();
		$this->kit->locations->posts[ $id ] = array(
			array(
				'id'    => 5,
				'title' => 'A post',
			),
		);

		$answer = $this->controller()->delete( new WP_REST_Request( array( 'id' => (string) $id ) ) );

		$this->assertRefused( $answer, 'affibloom_table_in_use', 409, "You can't delete a Table if it is in use on your site. Remove this Table from your content first." );
		$this->assertArrayHasKey( $id, $this->kit->tables->stored );
	}

	public function test_delete_of_a_table_that_is_gone_is_404(): void {
		$this->assertRefused( $this->controller()->delete( new WP_REST_Request( array( 'id' => '99' ) ) ), 'affibloom_table_not_found', 404, 'Table is not found' );
	}

	/** The builder writes answer through one `write()`: each refusal, as the screens' builder reads it. */
	public function test_the_builder_writes_answer_a_stale_revision_a_missing_table_and_each_broken_rule(): void {
		$controller = $this->controller();
		$empty      = $this->table( 'Empty' );
		$full       = $this->table( 'Full' );
		$product    = $this->kit->product( 'One' );
		$controller->add_product( new WP_REST_Request( array( 'id' => (string) $full, 'revision' => 1, 'product' => $product, 'group' => 0 ) ) );
		$revision = $this->kit->tables->stored[ $full ]->revision;

		$cases = array(
			'stale'           => array( 'add_line', array( 'id' => (string) $full, 'revision' => 99 ), 'affibloom_table_changed', 409, 'This table was changed in another window. Reload to see the latest version.' ),
			'gone'            => array( 'add_line', array( 'id' => '99', 'revision' => 1 ), 'affibloom_table_not_found', 404, 'That table does not exist.' ),
			'product_exists'  => array( 'add_product', array( 'id' => (string) $full, 'revision' => $revision, 'product' => $product, 'group' => 0 ), 'affibloom_table_product_exists', 409, 'This product already exists, please select another product' ),
			'product_invalid' => array( 'add_product', array( 'id' => (string) $full, 'revision' => $revision, 'product' => 999, 'group' => 0 ), 'affibloom_table_product_invalid', 422, 'That product does not exist.' ),
			'group_invalid'   => array( 'add_product', array( 'id' => (string) $full, 'revision' => $revision, 'product' => 0, 'group' => 999 ), 'affibloom_table_group_invalid', 422, 'That group does not exist.' ),
			'no_products'     => array( 'add_line', array( 'id' => (string) $empty, 'revision' => 1 ), 'affibloom_table_no_products', 409, 'Please add a Product before adding a field' ),
			'field_invalid'   => array( 'add_field', array( 'id' => (string) $full, 'revision' => $revision, 'group' => 'x', 'field' => 99 ), 'affibloom_table_field_invalid', 422, 'That field does not exist.' ),
			'group_missing'   => array( 'remove_group', array( 'id' => (string) $full, 'revision' => $revision, 'group' => 'zz' ), 'affibloom_table_field_missing', 404, 'That field is no longer in this table. Reload to see the latest version.' ),
			'product_missing' => array( 'remove_product', array( 'id' => (string) $full, 'revision' => $revision, 'product' => 999 ), 'affibloom_table_product_missing', 404, 'That product is no longer in this table. Reload to see the latest version.' ),
			'cell_missing'    => array( 'set_value', array( 'id' => (string) $full, 'revision' => $revision, 'product' => $product, 'field' => 99, 'value' => 'x' ), 'affibloom_table_cell_missing', 404, 'Unexpected error. Please contact your developer' ),
			'invalid_order'   => array( 'order', array( 'id' => (string) $full, 'revision' => $revision ), 'affibloom_table_invalid_order', 409, 'Invalid data' ),
			'field_exists'    => array( 'move_field', array( 'id' => (string) $full, 'revision' => $revision, 'group' => 'g', 'field' => 1, 'to_group' => 'g', 'position' => 0 ), 'affibloom_table_field_exists', 409, 'This field already exists, please select another field' ),
		);
		$before = $this->kit->tables->stored;
		foreach ( $cases as $name => [ $method, $params, $code, $status, $message ] ) {
			$answer = $controller->$method( new WP_REST_Request( $params ) );
			$this->assertRefused( $answer, $code, $status, $message );
		}
		$this->assertEquals( $before, $this->kit->tables->stored, 'No refused write changed a table.' );
	}

	public function test_an_empty_row_waiting_refuses_another(): void {
		$controller = $this->controller();
		$id         = $this->table();
		$product    = $this->kit->product( 'One' );
		$controller->add_product( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => 1, 'product' => $product, 'group' => 0 ) ) );
		$first = $controller->add_line( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => 2 ) ) );
		$this->assertSame( 3, $first->get_data()['data']['revision'] );

		$this->assertRefused( $controller->add_line( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => 3 ) ) ), 'affibloom_table_empty_group', 409, 'Please add a Field to the empty column before adding another' );
	}

	public function test_a_successful_builder_write_answers_the_revision_and_the_builder(): void {
		$controller = $this->controller();
		$id         = $this->table();
		$product    = $this->kit->product( 'One' );

		$answer = $controller->add_product( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => 1, 'product' => $product, 'group' => 0 ) ) );

		$this->assertSame( array( 'data' => array( 'revision' => 2, 'html' => 'BUILDER Shoes r2', 'product_count' => 1 ) ), $answer->get_data() );
	}

	/** The cleaners the product and cell routes call, as WordPress cleans: tags out except the ones named. */
	private function cleaners(): void {
		Functions\when( 'wp_kses' )->alias( static fn( string $text, array $allowed ): string => strip_tags( $text, array_map( static fn( string $tag ): string => "<$tag>", array_keys( $allowed ) ) ) );
		Functions\when( 'wp_kses_post' )->alias( static fn( string $text ): string => strip_tags( $text, '<span><b>' ) );
		Functions\when( 'esc_url_raw' )->alias( static fn( string $url ): string => trim( $url ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( mixed $data, int $flags = 0 ): string|false => json_encode( $data, $flags ) );
	}

	/**
	 * A table with one product in it.
	 *
	 * @return array{TablesController, int, int, int} The controller, the table, the product and the table's revision.
	 */
	private function table_with_a_product(): array {
		$controller = $this->controller();
		$id         = $this->table();
		$product    = $this->kit->product( 'One', array( 'badge' => 'Best' ) );
		$controller->add_product( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => 1, 'product' => $product, 'group' => 0 ) ) );

		return array( $controller, $id, $product, $this->kit->tables->stored[ $id ]->revision );
	}

	public function test_add_product_puts_the_product_last_with_its_own_badge_and_counts_them(): void {
		[ $controller, $id, $first, $revision ] = $this->table_with_a_product();
		$second                                 = $this->kit->product( 'Two' );

		$answer = $controller->add_product( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => $revision, 'product' => $second, 'group' => 0 ) ) );

		$this->assertSame( array( 'data' => array( 'revision' => 3, 'html' => 'BUILDER Shoes r3', 'product_count' => 2 ) ), $answer->get_data() );
		$saved = $this->kit->tables->stored[ $id ];
		$this->assertSame( array( $first, $second ), $saved->product_ids() );
		$this->assertSame( 'Best', $saved->products[0]->badge );
	}

	public function test_badge_cleans_the_text_to_icon_spans_and_answers_the_revision(): void {
		$this->cleaners();
		[ $controller, $id, $product, $revision ] = $this->table_with_a_product();

		$answer = $controller->badge( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => $revision, 'product' => (string) $product, 'badge' => '  <script>bad()</script><span class="medal-icon"></span> Top <b>pick</b> ' ) ) );

		$this->assertSame( array( 'data' => array( 'revision' => $revision + 1 ) ), $answer->get_data() );
		$this->assertSame( '<span class="medal-icon"></span> Top pick', $this->kit->tables->stored[ $id ]->products[0]->badge );
	}

	public function test_badge_of_a_product_not_in_the_table_is_404_and_a_stale_revision_409(): void {
		$this->cleaners();
		[ $controller, $id, $product, $revision ] = $this->table_with_a_product();

		$this->assertRefused( $controller->badge( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => $revision, 'product' => '999', 'badge' => 'x' ) ) ), 'affibloom_table_product_missing', 404, 'That product is no longer in this table. Reload to see the latest version.' );
		$this->assertRefused( $controller->badge( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => 99, 'product' => (string) $product, 'badge' => 'x' ) ) ), 'affibloom_table_changed', 409, 'This table was changed in another window. Reload to see the latest version.' );
		$this->assertSame( 'Best', $this->kit->tables->stored[ $id ]->products[0]->badge );
	}

	public function test_remove_product_takes_it_out_and_the_last_one_takes_the_layout_with_it(): void {
		[ $controller, $id, $first, $revision ] = $this->table_with_a_product();
		$second                                 = $this->kit->product( 'Two' );
		$controller->add_product( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => $revision, 'product' => $second, 'group' => 0 ) ) );

		$answer = $controller->remove_product( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => 3, 'product' => (string) $first ) ) );

		$this->assertSame( array( 'data' => array( 'revision' => 4, 'html' => 'BUILDER Shoes r4', 'product_count' => 1 ) ), $answer->get_data() );
		$this->assertSame( array( $second ), $this->kit->tables->stored[ $id ]->product_ids() );
		$this->assertArrayNotHasKey( $first, $this->kit->tables->stored[ $id ]->values );
		$this->assertNotSame( array(), $this->kit->tables->stored[ $id ]->groups );

		$last = $controller->remove_product( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => 4, 'product' => (string) $second ) ) );

		$this->assertSame( 0, $last->get_data()['data']['product_count'] );
		$this->assertSame( array(), $this->kit->tables->stored[ $id ]->groups );
		$this->assertSame( array(), $this->kit->tables->stored[ $id ]->values );
	}

	public function test_set_value_cleans_a_cell_for_its_field_and_answers_the_stored_value(): void {
		$this->cleaners();
		[ $controller, $id, $product, $revision ] = $this->table_with_a_product();

		$rating = $controller->set_value( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => $revision, 'product' => (string) $product, 'field' => '1', 'value' => ' 4.26 ' ) ) );
		$this->assertSame( array( 'data' => array( 'revision' => $revision + 1, 'value' => '4.3' ) ), $rating->get_data() );
		$this->assertSame( '4.3', $this->kit->tables->stored[ $id ]->values[ $product ][1] );

		$high = $controller->set_value( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => $revision + 1, 'product' => (string) $product, 'field' => '1', 'value' => '9' ) ) );
		$this->assertSame( '5', $high->get_data()['data']['value'] );

		$text = $controller->set_value( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => $revision + 2, 'product' => (string) $product, 'field' => '99990', 'value' => ' <i>x</i><b>Boots</b> ' ) ) );
		$this->assertSame( 'x<b>Boots</b>', $text->get_data()['data']['value'] );

		$image = $controller->set_value( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => $revision + 3, 'product' => (string) $product, 'field' => '99991', 'value' => ' https://site.test/a.png ' ) ) );
		$this->assertSame( 'https://site.test/a.png', $image->get_data()['data']['value'] );
	}

	public function test_set_value_of_a_cell_the_table_has_not_is_404(): void {
		$this->cleaners();
		[ $controller, $id, , $revision ] = $this->table_with_a_product();

		$this->assertRefused( $controller->set_value( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => $revision, 'product' => '999', 'field' => '1', 'value' => '3' ) ) ), 'affibloom_table_cell_missing', 404, 'Unexpected error. Please contact your developer' );
	}

	public function test_set_value_of_a_button_saves_its_text_and_address_and_redraws_the_builder(): void {
		$this->cleaners();
		[ $controller, $id, $product, $revision ] = $this->table_with_a_product();
		$before                                   = json_decode( $this->kit->tables->stored[ $id ]->values[ $product ][99992], true );

		$answer = $controller->set_value( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => $revision, 'product' => (string) $product, 'field' => '99992', 'value' => '{"button_text":" <i>x</i><span class=\"i\"></span>Buy now ","url":"https://other.test/"}' ) ) );

		$this->assertSame( array( 'data' => array( 'revision' => $revision + 1, 'html' => 'BUILDER Shoes r' . ( $revision + 1 ) ) ), $answer->get_data() );
		$saved = json_decode( $this->kit->tables->stored[ $id ]->values[ $product ][99992], true );
		$this->assertSame( 'x<span class="i"></span>Buy now', $saved['button_text'] );
		$this->assertSame( $before['url'], $saved['url'], 'The Primary Button keeps the product link.' );
	}

	public function test_set_value_of_a_button_with_no_text_or_no_secondary_address_is_422_and_writes_nothing(): void {
		$this->cleaners();
		[ $controller, $id, $product, $revision ] = $this->table_with_a_product();
		$before                                   = $this->kit->tables->stored;

		$text = $controller->set_value( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => $revision, 'product' => (string) $product, 'field' => '99992', 'value' => '{"button_text":"  ","url":"https://other.test/"}' ) ) );
		$this->assertInstanceOf( WP_Error::class, $text );
		$this->assertSame( array( 'affibloom_invalid_field', 422 ), array( $text->get_error_code(), $text->get_error_data()['status'] ) );
		$this->assertSame( array( 'button_text' ), array_keys( $text->get_error_data()['fields'] ) );

		$url = $controller->set_value( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => $revision, 'product' => (string) $product, 'field' => '99993', 'value' => '{"button_text":"Buy","url":""}' ) ) );
		$this->assertInstanceOf( WP_Error::class, $url );
		$this->assertSame( array( 'affibloom_invalid_field', 422 ), array( $url->get_error_code(), $url->get_error_data()['status'] ) );
		$this->assertSame( array( 'button_url' ), array_keys( $url->get_error_data()['fields'] ) );

		$garbage = $controller->set_value( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => $revision, 'product' => (string) $product, 'field' => '99992', 'value' => 'not json' ) ) );
		$this->assertInstanceOf( WP_Error::class, $garbage );
		$this->assertSame( 'affibloom_invalid_field', $garbage->get_error_code() );
		$this->assertEquals( $before, $this->kit->tables->stored );
		$this->assertSame( array( 'Missing the "Button Text" information', 'Missing the "Button URL" information' ), array( $text->get_error_message(), $url->get_error_message() ) );
	}

	private const MISSING = 'That field is no longer in this table. Reload to see the latest version.';

	/**
	 * A table with one product and its starting layout: the table, the controller, the product, the three groups' ids.
	 *
	 * @return array{int, TablesController, int, list<string>}
	 */
	private function with_a_layout(): array {
		[ $controller, $id, $product ] = $this->table_with_a_product();
		$groups                        = array_column( $this->kit->tables->stored[ $id ]->groups, 'id' );

		return array( $id, $controller, $product, $groups );
	}

	/** @param array<string, mixed> $params What the route is called with. */
	private function call( TablesController $controller, string $method, int $id, array $params = array() ): mixed {
		return $controller->$method( new WP_REST_Request( array( 'id' => (string) $id, 'revision' => $this->kit->tables->stored[ $id ]->revision ) + $params ) );
	}

	public function test_add_line_adds_an_empty_row_last_and_answers_the_revision_and_the_builder(): void {
		[ $id, $controller ] = $this->with_a_layout();

		$answer = $this->call( $controller, 'add_line', $id );

		$this->assertSame( array( 'data' => array( 'revision' => 3, 'html' => 'BUILDER Shoes r3' ) ), $answer->get_data() );
		$groups = $this->kit->tables->stored[ $id ]->groups;
		$this->assertCount( 4, $groups );
		$this->assertSame( array(), $groups[3]['fields'] );
		$this->assertMatchesRegularExpression( '/^g_[0-9a-f]{12}$/', $groups[3]['id'] );
	}

	public function test_remove_group_takes_a_row_out_keeps_its_values_and_refuses_the_heading_row_and_an_unknown_one(): void {
		[ $id, $controller, $product, $groups ] = $this->with_a_layout();

		$answer = $this->call( $controller, 'remove_group', $id, array( 'group' => $groups[1] ) );

		$this->assertSame( array( 'data' => array( 'revision' => 3, 'html' => 'BUILDER Shoes r3' ) ), $answer->get_data() );
		$saved = $this->kit->tables->stored[ $id ];
		$this->assertSame( array( $groups[0], $groups[2] ), array_column( $saved->groups, 'id' ) );
		$this->assertArrayHasKey( 99990, $saved->values[ $product ], 'The row\'s values stay (D7).' );
		$before = $this->kit->tables->stored;
		$this->assertRefused( $this->call( $controller, 'remove_group', $id, array( 'group' => $groups[0] ) ), 'affibloom_table_field_missing', 404, self::MISSING );
		$this->assertRefused( $this->call( $controller, 'remove_group', $id, array( 'group' => 'nope' ) ), 'affibloom_table_field_missing', 404, self::MISSING );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}

	public function test_add_field_puts_a_field_in_a_row_for_every_product_and_refuses_each_rule(): void {
		[ $id, $controller, $product, $groups ] = $this->with_a_layout();

		$answer = $this->call( $controller, 'add_field', $id, array( 'group' => $groups[1], 'field' => 2 ) );

		$this->assertSame( array( 'data' => array( 'revision' => 3, 'html' => 'BUILDER Shoes r3' ) ), $answer->get_data() );
		$saved = $this->kit->tables->stored[ $id ];
		$this->assertSame( array( 99990, 1, 99994, 2 ), $saved->groups[1]['fields'] );
		$this->assertArrayHasKey( 2, $saved->values[ $product ] );
		$before = $this->kit->tables->stored;
		$this->assertRefused( $this->call( $controller, 'add_field', $id, array( 'group' => $groups[2], 'field' => 2 ) ), 'affibloom_table_field_exists', 409, 'This field already exists, please select another field' );
		$this->assertRefused( $this->call( $controller, 'add_field', $id, array( 'group' => $groups[2], 'field' => 3 + 99999 ) ), 'affibloom_table_field_invalid', 422, 'That field does not exist.' );
		$this->assertRefused( $this->call( $controller, 'add_field', $id, array( 'group' => 'nope', 'field' => 3 ) ), 'affibloom_table_field_missing', 404, self::MISSING );
		$empty = $this->table( 'Empty' );
		$this->assertRefused( $this->call( $controller, 'add_field', $empty, array( 'group' => 'x', 'field' => 3 ) ), 'affibloom_table_no_products', 409, 'Please add a Product before adding a field' );
		$this->assertEquals( $before, array_intersect_key( $this->kit->tables->stored, $before ) );
	}

	public function test_remove_field_keeps_its_values_drops_a_row_left_empty_and_refuses_one_not_there(): void {
		[ $id, $controller, $product, $groups ] = $this->with_a_layout();

		$answer = $this->call( $controller, 'remove_field', $id, array( 'group' => $groups[2], 'field' => 99992 ) );

		$this->assertSame( array( 'data' => array( 'revision' => 3, 'html' => 'BUILDER Shoes r3' ) ), $answer->get_data() );
		$saved = $this->kit->tables->stored[ $id ];
		$this->assertSame( array( $groups[0], $groups[1] ), array_column( $saved->groups, 'id' ) );
		$this->assertArrayHasKey( 99992, $saved->values[ $product ], 'The values stay (D7).' );
		$before = $this->kit->tables->stored;
		$this->assertRefused( $this->call( $controller, 'remove_field', $id, array( 'group' => $groups[1], 'field' => 99992 ) ), 'affibloom_table_field_missing', 404, self::MISSING );
		$this->assertRefused( $this->call( $controller, 'remove_field', $id, array( 'group' => 'nope', 'field' => 1 ) ), 'affibloom_table_field_missing', 404, self::MISSING );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}

	public function test_move_field_puts_a_field_in_another_row_at_a_place_and_refuses_each_rule(): void {
		[ $id, $controller, , $groups ] = $this->with_a_layout();

		$answer = $this->call( $controller, 'move_field', $id, array( 'group' => $groups[1], 'field' => 1, 'to_group' => $groups[2], 'position' => 0 ) );

		$this->assertSame( array( 'data' => array( 'revision' => 3, 'html' => 'BUILDER Shoes r3' ) ), $answer->get_data() );
		$saved = $this->kit->tables->stored[ $id ];
		$this->assertSame( array( array( 99990, 99994 ), array( 1, 99992 ) ), array( $saved->groups[1]['fields'], $saved->groups[2]['fields'] ) );
		$before = $this->kit->tables->stored;
		$this->assertRefused( $this->call( $controller, 'move_field', $id, array( 'group' => $groups[2], 'field' => 1, 'to_group' => $groups[2], 'position' => 0 ) ), 'affibloom_table_field_exists', 409, 'This field already exists, please select another field' );
		$this->assertRefused( $this->call( $controller, 'move_field', $id, array( 'group' => $groups[2], 'field' => 1, 'to_group' => 'nope', 'position' => 0 ) ), 'affibloom_table_field_missing', 404, self::MISSING );
		$this->assertRefused( $this->call( $controller, 'move_field', $id, array( 'group' => $groups[1], 'field' => 1, 'to_group' => $groups[2], 'position' => 0 ) ), 'affibloom_table_field_missing', 404, self::MISSING );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}

	public function test_order_puts_the_products_the_rows_or_a_rows_fields_in_a_new_order_and_refuses_a_wrong_list(): void {
		[ $id, $controller, $first, $groups ] = $this->with_a_layout();
		$second                               = $this->kit->product( 'Two' );
		$this->call( $controller, 'add_product', $id, array( 'product' => $second, 'group' => 0 ) );

		$this->call( $controller, 'order', $id, array( 'products' => array( $second, $first ) ) );
		$this->assertSame( array( $second, $first ), $this->kit->tables->stored[ $id ]->product_ids() );

		$answer = $this->call( $controller, 'order', $id, array( 'groups' => array( $groups[2], $groups[1] ) ) );
		$this->assertSame( array( 'data' => array( 'revision' => 5, 'html' => 'BUILDER Shoes r5' ) ), $answer->get_data() );
		$this->assertSame( array( $groups[0], $groups[2], $groups[1] ), array_column( $this->kit->tables->stored[ $id ]->groups, 'id' ) );

		$this->call( $controller, 'order', $id, array( 'cell' => array( 'group' => $groups[1], 'fields' => array( 99994, 1, 99990 ) ) ) );
		$this->assertSame( array( 99994, 1, 99990 ), $this->kit->tables->stored[ $id ]->groups[2]['fields'] );

		$before = $this->kit->tables->stored;
		$invalid = array(
			array( 'products' => array( $first ) ),
			array( 'groups' => array( $groups[1], 'nope' ) ),
			array( 'cell' => array( 'group' => $groups[1], 'fields' => array( 1 ) ) ),
			array(),
		);
		foreach ( $invalid as $order ) {
			$this->assertRefused( $this->call( $controller, 'order', $id, $order ), 'affibloom_table_invalid_order', 409, 'Invalid data' );
		}
		$this->assertRefused( $this->call( $controller, 'order', $id, array( 'cell' => array( 'group' => 'nope', 'fields' => array( 1 ) ) ) ), 'affibloom_table_field_missing', 404, self::MISSING );
		$this->assertEquals( $before, $this->kit->tables->stored );
	}
}
