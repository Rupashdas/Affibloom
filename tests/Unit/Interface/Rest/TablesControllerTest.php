<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Application\Tables\TableData;
use Affibloom\Domain\Table\TableStyle;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Admin\Capabilities;
use Affibloom\Interface\Rest\TablesController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\TableKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_Error;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG12: what GET /tables and GET /tables/{id}/locations answer, pinned before the shaping moved into
 * TableData.
 */
final class TablesControllerTest extends TestCase {

	private TableKit $kit;

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new TableKit();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text ): string => htmlspecialchars_decode( $text, ENT_QUOTES ) );
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ): string => $url . '?' . urldecode( http_build_query( $args ) ) );
		Functions\when( 'get_edit_post_link' )->alias( static fn( int $id ): string => 'https://site.test/wp-admin/post.php?post=' . $id . '&action=edit' );
		Functions\when( 'get_permalink' )->alias( static fn( int $id ): string => 'https://site.test/?p=' . $id );
	}

	private function template(): Template {
		$dir = sys_get_temp_dir() . '/affibloom-tables-controller-test';
		if ( ! is_dir( $dir . '/admin/partials' ) ) {
			mkdir( $dir . '/admin/partials', 0777, true );
		}
		file_put_contents( $dir . '/admin/partials/tables-list.php', '<?php echo "LIST " . count( $view["tables"]->items ) . " [" . $view["term"] . "] " . json_encode( $view["locations"] ) . " " . $view["url"];' );
		return new Template( $dir, new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) );
	}

	private function controller(): TablesController {
		return new TablesController( $this->kit->service(), $this->template() );
	}

	private function table( string $name ): int {
		return (int) $this->kit->service()->create( $name, TableStyle::Column )->id;
	}

	public function test_the_list_answer(): void {
		$first = $this->table( 'Shoes &amp; Socks' );
		$this->table( 'Hats' );
		$this->kit->locations->posts[ $first ] = array(
			array(
				'id'    => 5,
				'title' => 'A',
			),
			array(
				'id'    => 6,
				'title' => 'B',
			),
		);

		$response = $this->controller()->list(
			new WP_REST_Request(
				array(
					'search'   => '',
					'page'     => 1,
					'per_page' => 10,
					'order'    => 'asc',
				)
			)
		);
		$data     = $response->get_data()['data'];

		$this->assertSame( array( 'data' ), array_keys( $response->get_data() ) );
		$this->assertSame( array( 'html', 'items', 'term', 'page', 'pages', 'total', 'url' ), array_keys( $data ) );
		$this->assertSame( 'LIST 2 [] {"1":2,"2":0} https://site.test/wp-admin/admin.php?page=affibloom-tables', $data['html'] );
		$this->assertSame(
			array(
				array(
					'id'    => 1,
					'title' => 'Shoes & Socks',
				),
				array(
					'id'    => 2,
					'title' => 'Hats',
				),
			),
			$data['items']
		);
		$this->assertSame( array( '', 1, 1, 2 ), array( $data['term'], $data['page'], $data['pages'], $data['total'] ) );
		$this->assertSame( 'https://site.test/wp-admin/admin.php?page=affibloom-tables', $data['url'] );

		$newest = $this->controller()->list(
			new WP_REST_Request(
				array(
					'search'   => 'hat',
					'page'     => 1,
					'per_page' => 5,
					'order'    => 'desc',
				)
			)
		)->get_data()['data'];
		$this->assertSame( array( 2 ), array_column( $newest['items'], 'id' ) );
		$this->assertSame( 'hat', $newest['term'] );
		$this->assertSame( 'https://site.test/wp-admin/admin.php?page=affibloom-tables&s=hat', $newest['url'] );
	}

	public function test_places_answer_titles_links_and_the_clamp(): void {
		$table = $this->table( 'Shoes' );
		$posts = array();
		for ( $id = 20; $id >= 13; --$id ) {
			$posts[] = array(
				'id'    => $id,
				'title' => 13 === $id ? '' : 'Post &amp; ' . $id,
			);
		}
		$this->kit->locations->posts[ $table ] = $posts;

		$first = $this->controller()->places(
			new WP_REST_Request(
				array(
					'id'   => $table,
					'page' => 1,
				)
			)
		)->get_data()['data'];

		$this->assertSame( array( 'items', 'total', 'page', 'pages' ), array_keys( $first ) );
		$this->assertCount( 6, $first['items'] );
		$this->assertSame(
			array(
				'title'    => 'Post & 20',
				'edit_url' => 'https://site.test/wp-admin/post.php?post=20&action=edit',
				'url'      => 'https://site.test/?p=20',
			),
			$first['items'][0]
		);
		$this->assertSame( array( 8, 1, 2 ), array( $first['total'], $first['page'], $first['pages'] ) );

		// A page past the end answers the last page, as the dialog's "Next" would reach it.
		$last = $this->controller()->places(
			new WP_REST_Request(
				array(
					'id'   => $table,
					'page' => 9,
				)
			)
		)->get_data()['data'];
		$this->assertSame( array( 2, 2 ), array( $last['page'], $last['pages'] ) );
		$this->assertSame( array( '(no title)' ), array( $last['items'][1]['title'] ) );
		$this->assertCount( 2, $last['items'] );
	}

	/** Task AG12's ruling: the dialog is protected as the product Locations tab is. */
	public function test_a_post_the_user_cannot_read_keeps_its_row_without_its_title_or_links(): void {
		$table                                 = $this->table( 'Shoes' );
		$this->kit->locations->posts[ $table ] = array(
			array(
				'id'    => 7,
				'title' => 'Secret draft',
			),
			array(
				'id'    => 9,
				'title' => 'Socks',
			),
		);
		$service                               = $this->kit->service();
		$controller                            = new TablesController( $service, $this->template(), null, null, new TableData( $service, static fn( int $post ): bool => 9 === $post ) );

		$data = $controller->places(
			new WP_REST_Request(
				array(
					'id'   => $table,
					'page' => 1,
				)
			)
		)->get_data()['data'];

		$this->assertSame(
			array(
				'title'    => 'A post you cannot view',
				'edit_url' => '',
				'url'      => '',
			),
			$data['items'][0]
		);
		$this->assertSame( 'Socks', $data['items'][1]['title'] );
		$this->assertSame( 2, $data['total'] );
		$this->assertStringNotContainsString( 'Secret', (string) wp_json_encode( $data ) );
	}


	public function test_an_unknown_table_is_404(): void {
		$answer = $this->controller()->places(
			new WP_REST_Request(
				array(
					'id'   => 99,
					'page' => 1,
				)
			)
		);

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_table_not_found', $answer->get_error_code() );
		$this->assertSame( array( 'status' => 404 ), $answer->get_error_data() );
	}

	public function test_the_permission_callback_asks_for_the_products_capability(): void {
		Functions\expect( 'current_user_can' )->twice()->with( Capabilities::PRODUCTS )->andReturn( true, false );
		$controller = $this->controller();

		$this->assertTrue( $controller->can_manage() );
		$this->assertFalse( $controller->can_manage() );
	}
}
