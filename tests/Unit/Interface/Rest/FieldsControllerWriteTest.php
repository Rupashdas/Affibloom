<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Domain\Fields\FieldLibrary;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Rest\FieldsController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_Error;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG35: what the field write routes answer (create, update and rename, delete), pinned before the logic
 * moved into FieldsService::change(). They must pass before and after the move.
 */
final class FieldsControllerWriteTest extends TestCase {

	private InMemoryFieldRepository $library;
	private InMemoryProductRepository $products;

	/** @var list<array{id: int, title: string}> The tables that show every field. */
	private array $tables = array();

	protected function setUp(): void {
		parent::setUp();
		$this->library  = new InMemoryFieldRepository();
		$this->products = new InMemoryProductRepository();
		Functions\when( '__' )->returnArg();
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias(
			static function ( $key, $value, $url = null ): string {
				$args = is_array( $key ) ? $key : array( $key => $value );
				$url  = is_array( $key ) ? $value : $url;

				return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . urldecode( http_build_query( $args ) );
			}
		);
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'affibloom_products' === $cap );
	}

	private function service(): FieldsService {
		return new FieldsService( $this->library, $this->products, new InMemoryFieldUsage( $this->products ), null, fn( int $id ): array => $this->tables );
	}

	private function controller(): FieldsController {
		$template = new Template( sys_get_temp_dir() . '/affibloom-fields-write-test', new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) );

		return new FieldsController( $this->service(), $template );
	}

	/** A created field, made through the service. */
	private function field( string $name = 'Weight', string $type = 'text', string $description = 'Grams.' ): int {
		return $this->service()->create( $name, $type, $description )->id;
	}

	private function assertRefused( mixed $answer, string $code, int $status ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( $status, $answer->get_error_data()['status'] );

		return $answer;
	}

	/** @return array<string, array<int, array<string, mixed>>> */
	private function routes(): array {
		$routes = array();
		Functions\when( 'register_rest_route' )->alias(
			static function ( string $ns, string $route, array $args ) use ( &$routes ): void {
				$routes[ $route ] = $args;
			}
		);
		$this->controller()->routes();

		return $routes;
	}

	public function test_the_write_routes_their_methods_and_arguments(): void {
		$seen = array();
		foreach ( $this->routes() as $route => $handlers ) {
			foreach ( $handlers as $handler ) {
				$seen[] = $route . ' ' . $handler['methods'] . ' ' . $handler['callback'][1] . ' ' . implode( ',', array_keys( $handler['args'] ?? array() ) );
			}
		}

		$this->assertSame(
			array(
				'/fields/(?P<id>\d+) POST, PUT, PATCH update name,type,description',
				'/fields/(?P<id>\d+) DELETE delete ',
				'/fields/list GET list search,page',
				'/fields GET library search,page,for,per_page,omit',
				'/fields POST create name,type,description',
			),
			$seen
		);
	}

	public function test_every_write_route_needs_the_products_capability(): void {
		foreach ( $this->routes() as $route => $handlers ) {
			foreach ( $handlers as $handler ) {
				Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'affibloom_products' === $cap );
				$this->assertTrue( ( $handler['permission_callback'] )(), $route );
				Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'affibloom_insert_boxes' === $cap );
				$this->assertFalse( ( $handler['permission_callback'] )(), $route );
			}
		}
	}

	public function test_create_answers_201_with_the_row_and_where_the_list_is(): void {
		$response = $this->controller()->create( new WP_REST_Request( array( 'name' => ' Weight ', 'type' => 'number', 'description' => ' Grams. ' ) ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame(
			array(
				'data' => array(
					'id'          => 100,
					'name'        => 'Weight',
					'type'        => 'number',
					'type_label'  => 'Number',
					'description' => 'Grams.',
					'redirect_to' => 'https://site.test/wp-admin/admin.php?page=affibloom-fields&affibloom_notice=field-saved',
				),
			),
			$response->get_data()
		);
	}

	public function test_create_refuses_a_bad_name_or_type_with_422_and_stores_nothing(): void {
		foreach ( array( array( '   ', 'text', 'name' ), array( str_repeat( 'a', 81 ), 'text', 'name' ), array( 'Weight', 'nope', 'type' ) ) as [ $name, $type, $key ] ) {
			$error = $this->assertRefused( $this->controller()->create( new WP_REST_Request( array( 'name' => $name, 'type' => $type, 'description' => '' ) ) ), 'affibloom_invalid_field', 422 );
			$this->assertSame( array( $key ), array_keys( $error->get_error_data()['fields'] ) );
		}
		$this->assertNull( $this->library->stored );
	}

	public function test_update_changes_name_type_and_description_of_a_created_field(): void {
		$id = $this->field();

		$response = $this->controller()->update( new WP_REST_Request( array( 'id' => (string) $id, 'name' => ' Mass ', 'type' => 'rating', 'description' => ' Kilos. ' ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'data' => array( 'id' => $id, 'name' => 'Mass', 'type' => 'rating', 'type_label' => 'Rating', 'description' => 'Kilos.' ) ), $response->get_data() );
		$this->assertSame( 'Mass', $this->service()->get( $id )->name );
	}

	public function test_update_with_every_key_sent_empty_clears_the_description_and_refuses_an_empty_type(): void {
		$id = $this->field();

		$cleared = $this->controller()->update( new WP_REST_Request( array( 'id' => (string) $id, 'name' => 'Weight', 'type' => 'text', 'description' => '' ) ) );
		$this->assertSame( '', $cleared->get_data()['data']['description'] );

		$error = $this->assertRefused( $this->controller()->update( new WP_REST_Request( array( 'id' => (string) $id, 'name' => 'Weight', 'type' => '', 'description' => '' ) ) ), 'affibloom_invalid_field', 422 );
		$this->assertSame( array( 'type' ), array_keys( $error->get_error_data()['fields'] ) );
	}

	public function test_update_refuses_a_kind_only_built_in_fields_have_and_a_blank_name(): void {
		$id = $this->field();

		$this->assertRefused( $this->controller()->update( new WP_REST_Request( array( 'id' => (string) $id, 'name' => 'Weight', 'type' => 'button', 'description' => '' ) ) ), 'affibloom_invalid_field', 422 );
		$error = $this->assertRefused( $this->controller()->update( new WP_REST_Request( array( 'id' => (string) $id, 'name' => '  ', 'type' => 'text', 'description' => '' ) ) ), 'affibloom_invalid_field', 422 );
		$this->assertSame( array( 'name' ), array_keys( $error->get_error_data()['fields'] ) );
		$this->assertSame( 'Weight', $this->service()->get( $id )->name );
		$this->assertSame( 'text', $this->service()->get( $id )->type->value );
	}

	public function test_update_of_a_built_in_field_renames_it_and_ignores_the_kind_and_description(): void {
		$before = $this->service()->get( 99990 );

		$response = $this->controller()->update( new WP_REST_Request( array( 'id' => '99990', 'name' => 'Title', 'type' => 'rating', 'description' => 'Other words.' ) ) );

		$row = $response->get_data()['data'];
		$this->assertSame( 'Title', $row['name'] );
		$this->assertSame( $before->type->value, $row['type'] );
		$this->assertSame( $before->description, $row['description'] );
		$this->assertTrue( $this->service()->get( 99990 )->built_in );
	}

	public function test_update_of_an_unknown_field_is_404(): void {
		$error = $this->assertRefused( $this->controller()->update( new WP_REST_Request( array( 'id' => '4242', 'name' => 'X', 'type' => 'text', 'description' => '' ) ) ), 'affibloom_not_found', 404 );

		$this->assertSame( 'That field does not exist.', $error->get_error_message() );
	}

	public function test_delete_removes_an_unused_created_field_and_answers_where_the_list_is(): void {
		$id = $this->field();

		$response = $this->controller()->delete( new WP_REST_Request( array( 'id' => (string) $id ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'data' => array( 'redirect_to' => 'https://site.test/wp-admin/admin.php?page=affibloom-fields&affibloom_notice=field-deleted' ) ), $response->get_data() );
		$this->assertNull( $this->service()->get( $id ) );
	}

	public function test_delete_of_a_built_in_field_is_409_and_of_a_field_a_product_has_is_409(): void {
		$id      = $this->field();
		$product = (int) $this->products->save( Product::draft( 'One', AffiliateUrl::from_string( 'https://www.example.com/one' ), Settings::from_array( array() ) ) )->id;
		$this->service()->attach( $product, $id );

		$built_in = $this->assertRefused( $this->controller()->delete( new WP_REST_Request( array( 'id' => '99990' ) ) ), 'affibloom_field_built_in', 409 );
		$in_use   = $this->assertRefused( $this->controller()->delete( new WP_REST_Request( array( 'id' => (string) $id ) ) ), 'affibloom_field_in_use', 409 );

		$this->assertSame( "This is a built-in field, so it can't be deleted.", $built_in->get_error_message() );
		$this->assertSame( "You can't delete a Field if there are Links using it. Remove all Links using this Field first.", $in_use->get_error_message() );
		$this->assertNotNull( $this->service()->get( $id ) );
	}

	public function test_delete_of_a_field_a_comparison_table_shows_is_409_naming_the_tables(): void {
		$id           = $this->field();
		$this->tables = array(
			array( 'id' => 7, 'title' => 'Best kettles' ),
			array( 'id' => 9, 'title' => 'Toasters' ),
		);

		$error = $this->assertRefused( $this->controller()->delete( new WP_REST_Request( array( 'id' => (string) $id ) ) ), 'affibloom_field_in_table', 409 );

		$this->assertSame( 'This field is used by comparison tables. Remove it from them first: Best kettles, Toasters', $error->get_error_message() );
		$this->assertSame( $this->tables, $error->get_error_data()['tables'] );
		$this->assertNotNull( $this->service()->get( $id ) );
	}

	public function test_the_refusal_lists_at_most_five_table_titles_and_counts_the_rest_but_data_keeps_all(): void {
		$id = $this->field();
		foreach ( range( 1, 8 ) as $n ) {
			$this->tables[] = array( 'id' => $n, 'title' => 'Table ' . $n );
		}
		Functions\when( '_n' )->alias( static fn( string $one, string $many, int $count ): string => 1 === $count ? $one : $many );

		$error = $this->assertRefused( $this->controller()->delete( new WP_REST_Request( array( 'id' => (string) $id ) ) ), 'affibloom_field_in_table', 409 );

		$this->assertSame( 'This field is used by comparison tables. Remove it from them first: Table 1, Table 2, Table 3, Table 4, Table 5 and 3 more', $error->get_error_message() );
		$this->assertCount( 8, $error->get_error_data()['tables'] );
	}

	public function test_delete_of_an_unknown_field_is_404(): void {
		$this->assertRefused( $this->controller()->delete( new WP_REST_Request( array( 'id' => '4242' ) ) ), 'affibloom_not_found', 404 );
	}
}
