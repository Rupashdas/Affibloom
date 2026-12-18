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
}
