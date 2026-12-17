<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Rest\FieldsController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG6: what GET /fields and GET /fields/list answer, pinned before the shaping moved into the service.
 */
final class FieldsControllerTest extends TestCase {

	private InMemoryFieldRepository $library;

	protected function setUp(): void {
		parent::setUp();
		$this->library = new InMemoryFieldRepository();
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ): string => $url . '?' . urldecode( http_build_query( $args ) ) );
		Functions\when( '__' )->returnArg();
	}

	private function controller(): FieldsController {
		$dir = sys_get_temp_dir() . '/affibloom-fields-controller-test';
		if ( ! is_dir( $dir . '/admin/partials' ) ) {
			mkdir( $dir . '/admin/partials', 0777, true );
		}
		file_put_contents( $dir . '/admin/partials/fields-list.php', '<?php echo "LIST " . count( $view["listing"]->page->items ) . " [" . $view["term"] . "] " . $view["url"];' );
		$template = new Template( $dir, new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) );
		$products = new InMemoryProductRepository();

		return new FieldsController( new FieldsService( $this->library, $products, new InMemoryFieldUsage( $products ) ), $template );
	}

	private function request( array $params = array() ): WP_REST_Request {
		return new WP_REST_Request(
			$params + array(
				'search'   => '',
				'page'     => 1,
				'for'      => 'product',
				'per_page' => 10,
				'omit'     => array(),
			)
		);
	}

	/** @return list<int> */
	private function ids( array $data ): array {
		return array_column( $data['items'], 'id' );
	}

	public function test_the_library_leaves_out_table_fields_unless_asked(): void {
		$product = $this->controller()->library( $this->request() )->get_data()['data'];
		$table   = $this->controller()->library( $this->request( array( 'for' => 'table' ) ) )->get_data()['data'];

		$this->assertSame( array( 1, 2, 3 ), $this->ids( $product ) );
		$this->assertSame( 3, $product['total'] );
		$this->assertSame( array( 1, 2, 3, 99989, 99990, 99991, 99992, 99993, 99994 ), $this->ids( $table ) );
		$this->assertSame( 9, $table['total'] );
	}

	public function test_omit_drops_ids(): void {
		$data = $this->controller()->library(
			$this->request(
				array(
					'for'  => 'table',
					'omit' => array( '1', '99994' ),
				)
			)
		)->get_data()['data'];

		$this->assertSame( array( 2, 3, 99989, 99990, 99991, 99992, 99993 ), $this->ids( $data ) );
		$this->assertSame( 7, $data['total'] );
	}

	public function test_the_library_items_shape(): void {
		$response = $this->controller()->library( $this->request( array( 'per_page' => 2 ) ) );
		$data     = $response->get_data();

		$this->assertSame( array( 'data' ), array_keys( $data ) );
		$this->assertSame( array( 'items', 'total', 'page', 'pages' ), array_keys( $data['data'] ) );
		$this->assertSame(
			array(
				'id'          => 1,
				'name'        => 'Primary Rating',
				'type'        => 'rating',
				'type_label'  => 'Rating',
				'description' => 'Editor Rating. Position in display is fixed.',
			),
			$data['data']['items'][0]
		);
		$this->assertSame( array( 3, 1, 2 ), array( $data['data']['total'], $data['data']['page'], $data['data']['pages'] ) );
		$this->assertCount( 2, $data['data']['items'] );
	}

	public function test_the_list_answers_html_term_page_total_url(): void {
		$data = $this->controller()->list( $this->request( array( 'search' => 'pri rat' ) ) )->get_data()['data'];

		$this->assertSame( array( 'html', 'term', 'page', 'total', 'url' ), array_keys( $data ) );
		$this->assertSame( 'LIST 1 [pri rat] https://site.test/wp-admin/admin.php?page=affibloom-fields&s=pri%20rat', $data['html'] );
		$this->assertSame( 'pri rat', $data['term'] );
		$this->assertSame( 1, $data['page'] );
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( 'https://site.test/wp-admin/admin.php?page=affibloom-fields&s=pri%20rat', $data['url'] );
	}
}
