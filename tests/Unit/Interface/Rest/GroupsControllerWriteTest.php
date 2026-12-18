<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Rest\GroupsController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_Error;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG34: what the group write routes answer (create, update, delete, member add, remove and reorder, and the
 * products-to-groups route), pinned before the logic moved into the service. They must pass before and after the move.
 */
final class GroupsControllerWriteTest extends TestCase {

	private InMemoryGroupRepository $groups;
	private InMemoryProductRepository $products;

	protected function setUp(): void {
		parent::setUp();
		$this->groups   = new InMemoryGroupRepository();
		$this->products = new InMemoryProductRepository();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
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

	private function controller(): GroupsController {
		$dir = sys_get_temp_dir() . '/affibloom-groups-write-test';
		if ( ! is_dir( $dir . '/admin/partials' ) ) {
			mkdir( $dir . '/admin/partials', 0777, true );
		}
		file_put_contents( $dir . '/admin/partials/group-member-row.php', '<?php echo "ROW " . $view["product"]->name;' );
		$template = new Template( $dir, new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) );

		return new GroupsController( new GroupService( $this->groups, $this->products ), $template );
	}

	private function product( string $name ): int {
		return (int) $this->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://www.example.com/' . strtolower( $name ) ), Settings::from_array( array() ) ) )->id;
	}

	private function group( string $name = 'Shoes', array $members = array() ): int {
		$id = $this->groups->create( $name, '' )->id;
		foreach ( $members as $product ) {
			$this->controller()->add_product( new WP_REST_Request( array( 'id' => (string) $id, 'product' => $product ) ) );
		}

		return $id;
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
		$routes = $this->routes();
		$seen   = array();
		foreach ( $routes as $route => $handlers ) {
			foreach ( $handlers as $handler ) {
				$seen[] = $route . ' ' . $handler['methods'] . ' ' . $handler['callback'][1] . ' ' . implode( ',', array_keys( $handler['args'] ?? array() ) );
			}
		}

		$this->assertSame(
			array(
				'/groups GET list search,page,per_page',
				'/groups POST create name,description',
				'/groups/(?P<id>\d+) POST, PUT, PATCH update name,description',
				'/groups/(?P<id>\d+) DELETE delete ',
				'/groups/(?P<id>\d+)/products POST add_product product',
				'/groups/(?P<id>\d+)/products DELETE remove_products ids',
				'/groups/(?P<id>\d+)/order POST, PUT, PATCH reorder ids',
				'/products/groups POST append ids,groups',
			),
			$seen
		);
		$this->assertTrue( $routes['/groups'][1]['args']['name']['required'] );
		$this->assertSame( '', $routes['/groups'][1]['args']['description']['default'] );
		$this->assertSame( 50, $routes['/products/groups'][0]['args']['ids']['maxItems'] );
		$this->assertSame( 1, $routes['/products/groups'][0]['args']['ids']['minItems'] );
	}

	public function test_every_write_route_needs_the_products_capability(): void {
		$routes = $this->routes();
		unset( $routes['/groups'][0] );
		foreach ( $routes as $route => $handlers ) {
			foreach ( $handlers as $handler ) {
				Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'affibloom_products' === $cap );
				$this->assertTrue( ( $handler['permission_callback'] )(), $route );
				Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'affibloom_insert_boxes' === $cap );
				$this->assertFalse( ( $handler['permission_callback'] )(), $route );
			}
		}
	}

	public function test_create_answers_201_with_the_id_and_where_the_details_tab_is(): void {
		$response = $this->controller()->create( new WP_REST_Request( array( 'name' => '  Best Shoes ', 'description' => ' For the court. ' ) ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame(
			array(
				'data' => array(
					'id'          => 1,
					'redirect_to' => 'https://site.test/wp-admin/admin.php?page=affibloom-group&id=1&tab=details&affibloom_notice=group-saved',
				),
			),
			$response->get_data()
		);
		$this->assertSame( 'Best Shoes', $this->groups->find( 1 )->name );
		$this->assertSame( 'For the court.', $this->groups->find( 1 )->description );
	}

	public function test_create_refuses_a_blank_or_taken_name_with_422_under_name(): void {
		$this->group( 'Shoes' );

		foreach ( array(
			array( '   ', 'Name is required.' ),
			array( 'shoes', 'A group with this name already exists.' ),
		) as [ $name, $message ] ) {
			$error = $this->controller()->create( new WP_REST_Request( array( 'name' => $name, 'description' => '' ) ) );

			$this->assertInstanceOf( WP_Error::class, $error );
			$this->assertSame( 'affibloom_invalid_field', $error->get_error_code() );
			$this->assertSame( $message, $error->get_error_message() );
			$this->assertSame( array( 'status' => 422, 'fields' => array( 'name' => $message ) ), $error->get_error_data() );
		}
		$this->assertCount( 1, $this->groups->groups );
	}

	public function test_update_changes_the_name_and_description_and_keeps_the_slug(): void {
		$id = $this->group( 'Shoes' );

		$response = $this->controller()->update( new WP_REST_Request( array( 'id' => (string) $id, 'name' => 'Best Shoes', 'description' => 'New text' ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'id' => $id, 'redirect_to' => 'https://site.test/wp-admin/admin.php?page=affibloom-group&id=1&tab=details&affibloom_notice=group-saved' ), $response->get_data()['data'] );
		$this->assertSame( 'Best Shoes', $this->groups->find( $id )->name );
		$this->assertSame( 'New text', $this->groups->find( $id )->description );
		$this->assertSame( 'shoes', $this->groups->find( $id )->slug );
	}

	public function test_update_answers_404_for_an_unknown_group_and_422_for_another_groups_name(): void {
		$one = $this->group( 'Shoes' );
		$this->group( 'Pads' );

		$missing = $this->controller()->update( new WP_REST_Request( array( 'id' => '99', 'name' => 'X', 'description' => '' ) ) );
		$taken   = $this->controller()->update( new WP_REST_Request( array( 'id' => (string) $one, 'name' => 'pads', 'description' => '' ) ) );

		$this->assertSame( 'affibloom_not_found', $missing->get_error_code() );
		$this->assertSame( 'This group does not exist.', $missing->get_error_message() );
		$this->assertSame( array( 'status' => 404 ), $missing->get_error_data() );
		$this->assertSame( 'affibloom_invalid_field', $taken->get_error_code() );
		$this->assertSame( 422, $taken->get_error_data()['status'] );
		$this->assertSame( 'Shoes', $this->groups->find( $one )->name );
	}

	public function test_delete_removes_an_empty_group_and_points_at_the_groups_screen(): void {
		$id = $this->group( 'Empty' );

		$response = $this->controller()->delete( new WP_REST_Request( array( 'id' => (string) $id ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'data' => array( 'redirect_to' => 'https://site.test/wp-admin/admin.php?page=affibloom-groups&affibloom_notice=group-deleted' ) ), $response->get_data() );
		$this->assertNull( $this->groups->find( $id ) );
	}

	public function test_delete_of_a_group_with_products_is_409_and_of_an_unknown_one_404(): void {
		$id = $this->group( 'Shoes', array( $this->product( 'One' ) ) );

		$in_use  = $this->controller()->delete( new WP_REST_Request( array( 'id' => (string) $id ) ) );
		$missing = $this->controller()->delete( new WP_REST_Request( array( 'id' => '99' ) ) );

		$this->assertSame( 'affibloom_group_in_use', $in_use->get_error_code() );
		$this->assertSame( "You can't delete a Group if it has associated Links. Remove all Links using this Group first.", $in_use->get_error_message() );
		$this->assertSame( array( 'status' => 409 ), $in_use->get_error_data() );
		$this->assertNotNull( $this->groups->find( $id ) );
		$this->assertSame( 'affibloom_not_found', $missing->get_error_code() );
		$this->assertSame( array( 'status' => 404 ), $missing->get_error_data() );
	}

	public function test_a_member_is_added_last_with_its_row_and_the_count(): void {
		$one = $this->product( 'One' );
		$two = $this->product( 'Two' );
		$id  = $this->group( 'Shoes', array( $one ) );

		$response = $this->controller()->add_product( new WP_REST_Request( array( 'id' => (string) $id, 'product' => $two ) ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( array( 'data' => array( 'html' => 'ROW Two', 'count' => 2 ) ), $response->get_data() );
		$this->assertSame( array( $one, $two ), $this->groups->member_ids( $id ) );
		$this->assertSame( array( $one, $two ), $this->groups->saved_order( $id ) );
	}

	public function test_adding_a_member_twice_is_409_and_an_unknown_group_or_product_404(): void {
		$one = $this->product( 'One' );
		$id  = $this->group( 'Shoes', array( $one ) );

		$twice        = $this->controller()->add_product( new WP_REST_Request( array( 'id' => (string) $id, 'product' => $one ) ) );
		$no_group     = $this->controller()->add_product( new WP_REST_Request( array( 'id' => '99', 'product' => $one ) ) );
		$no_product   = $this->controller()->add_product( new WP_REST_Request( array( 'id' => (string) $id, 'product' => 999 ) ) );

		$this->assertSame( 'affibloom_already_in_group', $twice->get_error_code() );
		$this->assertSame( 'Link already exists.', $twice->get_error_message() );
		$this->assertSame( array( 'status' => 409 ), $twice->get_error_data() );
		foreach ( array( $no_group, $no_product ) as $error ) {
			$this->assertSame( 'affibloom_not_found', $error->get_error_code() );
			$this->assertSame( 'This group does not exist.', $error->get_error_message() );
			$this->assertSame( array( 'status' => 404 ), $error->get_error_data() );
		}
		$this->assertSame( array( $one ), $this->groups->member_ids( $id ) );
	}

	public function test_removing_members_leaves_the_products_and_answers_the_ids_sent_and_the_count(): void {
		$one = $this->product( 'One' );
		$two = $this->product( 'Two' );
		$id  = $this->group( 'Shoes', array( $one, $two ) );

		$response = $this->controller()->remove_products( new WP_REST_Request( array( 'id' => (string) $id, 'ids' => array( '100', 999 ) ) ) );

		$this->assertSame( array( 'data' => array( 'removed' => array( 100, 999 ), 'count' => 1 ) ), $response->get_data() );
		$this->assertSame( array( $two ), $this->groups->member_ids( $id ) );
		$this->assertSame( array( $two ), $this->groups->saved_order( $id ) );
		$this->assertNotNull( $this->products->get( $one ) );
		$this->assertSame( 'affibloom_not_found', $this->controller()->remove_products( new WP_REST_Request( array( 'id' => '99', 'ids' => array( 1 ) ) ) )->get_error_code() );
	}

	public function test_reorder_stores_the_order_ignores_non_members_and_puts_a_left_out_member_last(): void {
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$three = $this->product( 'Three' );
		$id    = $this->group( 'Shoes', array( $one, $two, $three ) );

		$response = $this->controller()->reorder( new WP_REST_Request( array( 'id' => (string) $id, 'ids' => array( $three, 999, $one ) ) ) );

		$this->assertSame( array( 'data' => array( 'saved' => true ) ), $response->get_data() );
		$this->assertSame( array( $three, $one, $two ), $this->groups->saved_order( $id ) );
		$missing = $this->controller()->reorder( new WP_REST_Request( array( 'id' => '99', 'ids' => array( 1 ) ) ) );
		$this->assertSame( 'affibloom_not_found', $missing->get_error_code() );
	}

	public function test_products_to_groups_appends_by_id_or_name_and_counts_the_products_given(): void {
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$shoes = $this->group( 'Shoes', array( $one ) );

		$response = $this->controller()->append( new WP_REST_Request( array( 'ids' => array( $one, $two, 999 ), 'groups' => array( $shoes, ' Fresh ', 12345 ) ) ) );

		$this->assertSame( array( 'data' => array( 'updated' => 2 ) ), $response->get_data() );
		$fresh = $this->groups->find_id_by_name( 'Fresh' );
		$this->assertNotNull( $fresh );
		$this->assertSame( array( $one, $two ), $this->groups->member_ids( $shoes ) );
		$this->assertSame( array( $one, $two ), $this->groups->member_ids( $fresh ) );
		$this->assertSame( array( $one, $two ), $this->groups->saved_order( $fresh ) );
	}

	public function test_products_to_groups_reads_a_digit_string_as_a_group_id_in_the_route(): void {
		$one   = $this->product( 'One' );
		$shoes = $this->group( 'Shoes' );

		$this->controller()->append( new WP_REST_Request( array( 'ids' => array( $one ), 'groups' => array( (string) $shoes ) ) ) );

		$this->assertSame( array( $one ), $this->groups->member_ids( $shoes ) );
		$this->assertCount( 1, $this->groups->groups, 'No group named "' . $shoes . '" is made.' );
	}
}
