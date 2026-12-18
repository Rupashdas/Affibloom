<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Dashboard\SavedViewService;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Domain\Dashboard\SavedView;
use Affibloom\Domain\Dashboard\SavedViews;
use Affibloom\Domain\Group\Group;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Admin\PerPage;
use Affibloom\Interface\Rest\DashboardController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\DashboardKit;
use Affibloom\Tests\Unit\Fakes\InMemorySavedViews;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_Error;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG36: what POST /dashboard/views and DELETE /dashboard/views/{id} answer, pinned before the filter
 * choice moved into SavedViewInput. They must pass before and after the move.
 */
final class DashboardViewsControllerTest extends TestCase {

	private InMemorySavedViews $store;

	/** @var list<array<int, mixed>> Every update_user_meta() call. */
	private array $meta_writes = array();

	protected function setUp(): void {
		parent::setUp();
		$this->store = new InMemorySavedViews();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ): string => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) );
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'new-uuid' );
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
		Functions\when( 'get_current_user_id' )->justReturn( 9 );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'update_user_meta' )->alias(
			function ( ...$args ): void {
				$this->meta_writes[] = $args;
			}
		);
	}

	private function controller(): DashboardController {
		$kit                    = new DashboardKit( $this->createMock( ProductRepository::class ), $this->createMock( OpportunityRepository::class ) );
		$kit->groups->groups[5] = new Group( 5, 'Shoes', 'shoes', '', 1 );
		$dir                    = sys_get_temp_dir() . '/affibloom-dashboard-views-test';
		if ( ! is_dir( $dir . '/admin/partials' ) ) {
			mkdir( $dir . '/admin/partials', 0777, true );
		}
		file_put_contents(
			$dir . '/admin/partials/saved-views.php',
			'<?php echo json_encode( array( "views" => array_map( static fn( $saved ) => $saved->to_stored(), $view["views"]->all() ), "per_page" => $view["per_page"], "group" => $view["group"] ) );'
		);
		$template = new Template( $dir, new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) );

		return new DashboardController( $kit->product_service(), new PerPage(), new SavedViewService( $this->store ), $template, $kit->group_service(), $kit->public_links(), $kit->alerts(), $kit->location_counts(), $kit->click_report(), $kit->opportunity_service() );
	}

	/** @param array<string, mixed> $params */
	private function save( array $params ): mixed {
		return $this->controller()->save_view(
			new WP_REST_Request(
				$params + array(
					'id'               => '',
					's'                => '',
					'link_type'        => '',
					'group'            => 0,
					'placements'       => '',
					'comparison_table' => '',
					'per_page'         => 0,
					'orderby'          => '',
					'order'            => '',
					'filter'           => '',
				)
			)
		);
	}

	/** @return list<SavedView> */
	private function saved(): array {
		return $this->store->for_user( 9 )->all();
	}

	public function test_the_view_routes_their_methods_arguments_and_permission(): void {
		$routes = array();
		Functions\when( 'register_rest_route' )->alias(
			static function ( string $ns, string $route, array $args ) use ( &$routes ): void {
				$routes[ $route ] = $args;
			}
		);
		$this->controller()->routes();

		$post = $routes['/dashboard/views'][0];
		$this->assertSame( 'POST', $post['methods'] );
		$this->assertSame( 'save_view', $post['callback'][1] );
		$this->assertSame( array( 's', 'link_type', 'group', 'placements', 'comparison_table', 'per_page', 'orderby', 'order', 'filter', 'name', 'id' ), array_keys( $post['args'] ) );
		$this->assertTrue( $post['args']['name']['required'] );

		$delete = $routes['/dashboard/views/(?P<id>[A-Za-z0-9_-]{1,64})'][0];
		$this->assertSame( 'DELETE', $delete['methods'] );
		$this->assertSame( 'delete_view', $delete['callback'][1] );

		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'affibloom_products' === $cap );
		$this->assertTrue( ( $post['permission_callback'] )() );
		$this->assertTrue( ( $delete['permission_callback'] )() );
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertFalse( ( $post['permission_callback'] )() );
		$this->assertFalse( ( $delete['permission_callback'] )() );
	}

	public function test_save_keeps_the_filters_cleaned_and_answers_the_new_id(): void {
		$response = $this->save(
			array(
				'name'             => ' <b>Shoes</b> only ',
				's'                => ' boots ',
				'link_type'        => 'amazon',
				'group'            => 5,
				'placements'       => 'has_placements',
				'comparison_table' => 'in_table',
				'per_page'         => 25,
				'orderby'          => 'clicks',
				'order'            => 'desc',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'new-uuid', $response->get_data()['data']['id'] );
		$this->assertSame(
			array(
				'id'      => 'new-uuid',
				'name'    => 'Shoes only',
				'filters' => array(
					's'                => 'boots',
					'link_type'        => 'amazon',
					'per_page'         => 25,
					'group'            => 5,
					'filter'           => '',
					'placements'       => 'has_placements',
					'orderby'          => 'clicks',
					'order'            => 'desc',
					'comparison_table' => 'in_table',
				),
			),
			$this->saved()[0]->to_stored()
		);
	}

	public function test_save_turns_a_group_that_does_not_exist_into_all_groups_and_keeps_minus_one(): void {
		$this->save(
			array(
				'name'  => 'Gone',
				'group' => 777,
			)
		);
		$this->save(
			array(
				'name'  => 'None',
				'group' => -1,
				'id'    => 'other',
			)
		);
		$this->save(
			array(
				'name'  => 'Real',
				'group' => 5,
				'id'    => 'third',
			)
		);

		$this->assertSame( array( 0, -1, 5 ), array_map( static fn( SavedView $view ): int => $view->group, $this->saved() ) );
	}

	public function test_save_with_an_existing_id_replaces_that_view_and_with_a_new_id_adds_one(): void {
		$this->save(
			array(
				'name' => 'First',
				'id'   => 'abc',
				's'    => 'one',
			)
		);
		$this->save(
			array(
				'name' => 'Second',
				'id'   => 'def',
			)
		);

		$replaced = $this->save(
			array(
				'name' => 'First renamed',
				'id'   => 'abc',
			)
		);

		$this->assertSame( 'abc', $replaced->get_data()['data']['id'] );
		$this->assertSame( array( 'abc', 'def' ), array_map( static fn( SavedView $view ): string => $view->id, $this->saved() ) );
		$this->assertSame( array( 'First renamed', '' ), array( $this->saved()[0]->name, $this->saved()[0]->term ) );
	}

	public function test_save_refuses_a_blank_or_long_name_with_422_and_stores_nothing(): void {
		foreach ( array( '   ', str_repeat( 'a', 81 ) ) as $name ) {
			$error = $this->save( array( 'name' => $name ) );
			$this->assertInstanceOf( WP_Error::class, $error );
			$this->assertSame( 'affibloom_invalid_field', $error->get_error_code() );
			$this->assertSame( 422, $error->get_error_data()['status'] );
			$this->assertSame( 'Invalid view name.', $error->get_error_data()['fields']['name'] );
		}
		$this->assertSame( 0, $this->store->saves );
	}

	public function test_a_31st_view_is_refused_with_422_under_views_and_a_replace_at_30_still_works(): void {
		$full = array();
		for ( $i = 1; $i <= 30; ++$i ) {
			$full[] = new SavedView( "v$i", "View $i", '', LinkKind::All, 10 );
		}
		$this->store->by_user[9] = new SavedViews( $full );

		$error = $this->save( array( 'name' => 'One too many' ) );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'affibloom_invalid_field', $error->get_error_code() );
		$this->assertSame( 422, $error->get_error_data()['status'] );
		$this->assertSame( array( 'views' => 'Saved view limit reached.' ), $error->get_error_data()['fields'] );
		$this->assertCount( 30, $this->saved() );

		$this->save(
			array(
				'name' => 'Renamed',
				'id'   => 'v7',
			)
		);
		$this->assertCount( 30, $this->saved() );
		$this->assertSame( 'Renamed', $this->saved()[6]->name );
	}

	public function test_save_remembers_a_chosen_page_size_as_the_users_preference_and_a_bad_one_not(): void {
		$this->save(
			array(
				'name'     => 'Big',
				'per_page' => 50,
			)
		);
		$this->assertSame( array( array( 9, 'affibloom_per_page', 50 ) ), $this->meta_writes );

		$this->meta_writes = array();
		$this->save(
			array(
				'name'     => 'Odd',
				'per_page' => 7,
				'id'       => 'odd',
			)
		);
		$this->assertSame( array(), $this->meta_writes );
		$this->assertSame( 10, $this->saved()[1]->per_page );
	}

	public function test_save_answers_the_views_as_the_bar_prints_them(): void {
		$data = $this->save(
			array(
				'name'     => 'Shoes',
				'group'    => 5,
				'per_page' => 25,
			)
		)->get_data()['data'];

		$decoded = json_decode( $data['html'], true );
		$this->assertSame( array( 'Shoes' ), array_column( $decoded['views'], 'name' ) );
		$this->assertSame( array( 25, 5 ), array( $decoded['per_page'], $decoded['group'] ) );
	}

	public function test_delete_removes_the_view_and_leaves_the_others(): void {
		$this->save(
			array(
				'name' => 'First',
				'id'   => 'abc',
			)
		);
		$this->save(
			array(
				'name' => 'Second',
				'id'   => 'def',
			)
		);

		$response = $this->controller()->delete_view( new WP_REST_Request( array( 'id' => 'abc' ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '', $response->get_data()['data']['id'] );
		$this->assertSame( array( 'def' ), array_map( static fn( SavedView $view ): string => $view->id, $this->saved() ) );
	}

	public function test_delete_of_a_view_that_is_not_there_is_404_and_changes_nothing(): void {
		$this->save(
			array(
				'name' => 'First',
				'id'   => 'abc',
			)
		);
		$saves = $this->store->saves;

		$error = $this->controller()->delete_view( new WP_REST_Request( array( 'id' => 'nope' ) ) );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'affibloom_not_found', $error->get_error_code() );
		$this->assertSame( 404, $error->get_error_data()['status'] );
		$this->assertSame( 'Saved view not found.', $error->get_error_message() );
		$this->assertSame( $saves, $this->store->saves );
	}

	public function test_views_are_per_user_so_one_user_cannot_delete_or_replace_anothers(): void {
		$this->store->by_user[4] = new SavedViews( array( new SavedView( 'theirs', 'Theirs', 'x', LinkKind::All, 10 ) ) );

		$deleted = $this->controller()->delete_view( new WP_REST_Request( array( 'id' => 'theirs' ) ) );
		$this->assertSame( 404, $deleted->get_error_data()['status'] );
		$this->save(
			array(
				'name' => 'Mine',
				'id'   => 'theirs',
			)
		);

		$this->assertSame( array( 'Theirs', 'x' ), array( $this->store->for_user( 4 )->all()[0]->name, $this->store->for_user( 4 )->all()[0]->term ) );
		$this->assertSame( array( 'Mine' ), array_map( static fn( SavedView $view ): string => $view->name, $this->saved() ) );
	}
}
