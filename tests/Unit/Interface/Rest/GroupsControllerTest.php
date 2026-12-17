<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Interface\Rest\GroupsController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG5: what GET /groups answers, pinned before the list moved into the service.
 */
final class GroupsControllerTest extends TestCase {

	private InMemoryGroupRepository $groups;

	protected function setUp(): void {
		parent::setUp();
		$this->groups = new InMemoryGroupRepository();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text ): string => htmlspecialchars_decode( $text, ENT_QUOTES ) );
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ): string => $url . '?' . urldecode( http_build_query( $args ) ) );
	}

	private function controller(): GroupsController {
		$dir = sys_get_temp_dir() . '/affibloom-groups-controller-test';
		if ( ! is_dir( $dir . '/admin/partials' ) ) {
			mkdir( $dir . '/admin/partials', 0777, true );
		}
		file_put_contents( $dir . '/admin/partials/groups-list.php', '<?php echo "LIST " . count( $view["groups"]->items ) . " [" . $view["term"] . "] " . $view["url"];' );
		$template = new Template( $dir, new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) );

		return new GroupsController( new GroupService( $this->groups, new InMemoryProductRepository() ), $template );
	}

	private function request( array $params = array() ): WP_REST_Request {
		return new WP_REST_Request(
			$params + array(
				'search'   => '',
				'page'     => 1,
				'per_page' => 10,
			)
		);
	}

	public function test_the_list_answers_items_term_page_total_and_url(): void {
		$this->groups->create( 'Shoes & Socks', 'Warm.' );
		$this->groups->create( 'Hats', '' );
		$this->groups->groups[1] = new \Affibloom\Domain\Group\Group( 1, 'Shoes &amp; Socks', 'shoes-socks', 'Warm.', 3 );

		$response = $this->controller()->list( $this->request() );
		$data     = $response->get_data()['data'];

		$this->assertSame( array( 'data' ), array_keys( $response->get_data() ) );
		$this->assertSame( array( 'html', 'term', 'page', 'pages', 'total', 'items', 'url' ), array_keys( $data ) );
		$this->assertSame( 'LIST 2 [] https://site.test/wp-admin/admin.php?page=affibloom-groups', $data['html'] );
		$this->assertSame( '', $data['term'] );
		$this->assertSame( 1, $data['page'] );
		$this->assertSame( 1, $data['pages'] );
		$this->assertSame( 2, $data['total'] );
		$this->assertSame(
			array(
				array(
					'id'    => 2,
					'name'  => 'Hats',
					'count' => 0,
				),
				array(
					'id'    => 1,
					'name'  => 'Shoes & Socks',
					'count' => 3,
				),
			),
			$data['items']
		);
		$this->assertSame( 'https://site.test/wp-admin/admin.php?page=affibloom-groups', $data['url'] );
	}

	public function test_a_search_is_cleaned_and_carried_in_the_term_and_the_url(): void {
		$data = $this->controller()->list( $this->request( array( 'search' => 'wave  momentum' ) ) )->get_data()['data'];

		$this->assertSame( 'wave momentum', $data['term'] );
		$this->assertSame( 'https://site.test/wp-admin/admin.php?page=affibloom-groups&s=wave%20momentum', $data['url'] );
		$this->assertSame( array( 'wave momentum', 1, 10 ), $this->groups->asked );
	}

	public function test_per_page_is_capped_at_fifty(): void {
		$routes = $this->routes();
		$args   = $routes['/groups'][0]['args']['per_page'];

		$this->assertSame( 50, $args['maximum'] );
		$this->assertSame( 1, $args['minimum'] );
		$this->assertSame( 10, $args['default'] );
		$this->controller()->list( $this->request( array( 'per_page' => 50 ) ) );
		$this->assertSame( array( '', 1, 50 ), $this->groups->asked );
	}

	public function test_an_author_may_list(): void {
		$routes = $this->routes();
		$list   = $routes['/groups'][0];

		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'edit_posts' === $cap );
		$this->assertSame( 'GET', $list['methods'] );
		$this->assertTrue( ( $list['permission_callback'] )() );
		// Creating still needs the products capability.
		$this->assertFalse( ( $routes['/groups'][1]['permission_callback'] )() );
	}

	/** @return array<string, list<array<string, mixed>>> */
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
}
