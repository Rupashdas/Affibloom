<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Dashboard\SavedViewService;
use Affibloom\Domain\Dashboard\SavedViews;
use Affibloom\Domain\Dashboard\SavedViewRepository;
use Affibloom\Domain\Group\Group;
use Affibloom\Domain\LinkHealth\AlertListing;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Domain\Product\ProductPage;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Admin\PerPage;
use Affibloom\Interface\Rest\DashboardController;
use Affibloom\Interface\Template;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Tests\Unit\Fakes\DashboardKit;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG10: what GET /dashboard/products answers, pinned before the list's logic moved into DashboardQuery.
 */
final class DashboardControllerTest extends TestCase {

	/** @var list<array<int, mixed>> Every page() call: term, link kind, page, per page, group, post, alerts, placement, order, tables. */
	private array $asked = array();

	/** @var list<array{list<int>, bool}> Every counts_for() call of the opportunities. */
	private array $opportunity_calls = array();

	private DashboardKit $kit;

	private int $product_id = 0;

	/** @var list<array<int, mixed>> */
	private array $meta_writes = array();

	protected function setUp(): void {
		parent::setUp();
		$store            = new InMemoryProductRepository();
		$product          = $store->save( \Affibloom\Domain\Product\Product::draft( 'Boots', \Affibloom\Domain\Product\AffiliateUrl::from_string( 'https://www.example.com/boots' ), \Affibloom\Domain\Settings\Settings::from_array( array() ) )->with( array( 'slug' => 'boots' ) ) );
		$this->product_id = (int) $product->id;
		$products         = $this->createMock( ProductRepository::class );
		$products->method( 'page' )->willReturnCallback(
			function ( ...$args ) use ( $product ): ProductPage {
				$this->asked[] = $args;
				return new ProductPage( array( $product ), 31, $args[2], $args[3] );
			}
		);
		$products->method( 'count' )->willReturn( 77 );
		$opportunities = $this->createMock( OpportunityRepository::class );
		$opportunities->method( 'counts_for' )->willReturnCallback(
			function ( array $ids, bool $hosts ): array {
				$this->opportunity_calls[] = array( $ids, $hosts );
				return array_fill_keys( $ids, 3 );
			}
		);
		$this->kit                     = new DashboardKit( $products, $opportunities );
		$this->kit->groups->groups[5]  = new Group( 5, 'Shoes', 'shoes', '', 1 );
		$this->kit->groups->members[5] = array( $this->product_id );
		$this->kit->clicks             = array( $this->product_id => 4 );
		$this->kit->settings           = new \Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
		Functions\when( 'get_current_user_id' )->justReturn( 9 );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'update_user_meta' )->alias(
			function ( ...$args ): void {
				$this->meta_writes[] = $args;
			}
		);
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ): string => $url . '?' . urldecode( http_build_query( $args ) ) );
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
	}

	private function controller(): DashboardController {
		$dir = sys_get_temp_dir() . '/affibloom-dashboard-controller-test';
		if ( ! is_dir( $dir . '/admin/partials' ) ) {
			mkdir( $dir . '/admin/partials', 0777, true );
		}
		file_put_contents(
			$dir . '/admin/partials/product-list.php',
			'<?php echo "LIST " . count( $view["products"]->items ) . " [" . $view["term"] . "] " . $view["url"] . " " . json_encode( $view["args"] )'
			. ' . " alerts=" . json_encode( array_map( static fn( $state ) => $state->kind, $view["alerts_of"] ) )'
			. ' . " groups=" . json_encode( array_map( static fn( $groups ) => array_map( static fn( $group ) => $group->name, $groups ), $view["groups_of"] ) )'
			. ' . " links=" . json_encode( $view["links_of"] ) . " locations=" . json_encode( $view["locations"] ) . " known=" . json_encode( $view["known"] )'
			. ' . " clicks=" . json_encode( $view["clicks"] ) . " opps=" . json_encode( $view["opportunities"] ) . " tab=" . $view["listing"]->tab . " sort=" . $view["order"]->column . ":" . $view["order"]->direction;'
		);
		$template = new Template( $dir, new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) );
		$views    = new SavedViewService(
			new class() implements SavedViewRepository {
				public function for_user( int $user ): SavedViews {
					return new SavedViews( array() );
				}
				public function save( int $user, SavedViews $views ): void {}
			}
		);

		return new DashboardController( $this->kit->product_service(), new PerPage(), $views, $template, $this->kit->group_service(), $this->kit->public_links(), $this->kit->alerts(), $this->kit->location_counts(), $this->kit->click_report(), $this->kit->opportunity_service() );
	}

	private function request( array $params = array() ): WP_REST_Request {
		return new WP_REST_Request(
			$params + array(
				's'                => '',
				'link_type'        => '',
				'group'            => 0,
				'placements'       => '',
				'comparison_table' => '',
				'per_page'         => 0,
				'paged'            => 1,
				'post_id'          => 0,
				'orderby'          => '',
				'order'            => '',
				'filter'           => '',
			)
		);
	}

	/** The call that asked for the page itself: the one with a real page size. */
	private function list_call(): array {
		foreach ( $this->asked as $call ) {
			if ( $call[3] > 0 ) {
				return $call;
			}
		}
		$this->fail( 'The list was never asked for.' );
	}

	public function test_the_answer_keys(): void {
		$data = $this->controller()->products(
			$this->request(
				array(
					's'         => ' boots ',
					'link_type' => 'amazon',
					'per_page'  => 25,
					'paged'     => 2,
				)
			)
		)->get_data()['data'];

		$this->assertSame( array( 'html', 'term', 'link_type', 'group', 'placements', 'comparison_table', 'page', 'per_page', 'total', 'library', 'post_id', 'orderby', 'order', 'filter', 'notice', 'alerts', 'url' ), array_keys( $data ) );
		$id   = $this->product_id;
		$args = '{"s":"boots","link_type":"amazon","per_page":"25"}';
		$this->assertSame(
			"LIST 1 [boots] https://site.test/wp-admin/admin.php?page=affibloom&s=boots&link_type=amazon&per_page=25 $args alerts={\"$id\":\"none\"} groups={\"$id\":[\"Shoes\"]} links={\"$id\":\"https:\\/\\/site.test\\/boots\\/\"} locations={\"$id\":0} known=true clicks={\"$id\":4} opps={\"$id\":3} tab= sort=:",
			$data['html']
		);
		$this->assertSame( 'boots', $data['term'] );
		$this->assertSame( 'amazon', $data['link_type'] );
		$this->assertSame( 0, $data['group'] );
		$this->assertSame( '', $data['placements'] );
		$this->assertSame( '', $data['comparison_table'] );
		$this->assertSame( 2, $data['page'] );
		$this->assertSame( 25, $data['per_page'] );
		$this->assertSame( 31, $data['total'] );
		$this->assertSame( 77, $data['library'] );
		$this->assertSame( 0, $data['post_id'] );
		$this->assertSame( '', $data['orderby'] );
		$this->assertSame( '', $data['order'] );
		$this->assertSame( '', $data['filter'] );
		$this->assertSame( '', $data['notice'] );
		$this->assertSame(
			array(
				'broken'        => 31,
				'out_of_stock'  => 31,
				'opportunities' => 31,
				'warm_up'       => false,
				'amazon_api'    => false,
			),
			$data['alerts']
		);
		$this->assertSame( 'https://site.test/wp-admin/admin.php?page=affibloom&s=boots&link_type=amazon&per_page=25&paged=2', $data['url'] );
		$this->assertSame( array( array( 9, 'affibloom_per_page', 25 ) ), $this->meta_writes, 'The size just chosen is remembered by the route.' );
	}

	public function test_group_minus_one_is_not_in_a_group_and_an_unknown_group_is_all(): void {
		foreach ( array( array( -1, -1 ), array( 5, 5 ), array( 4242, 0 ), array( 0, 0 ) ) as list( $asked, $used ) ) {
			$this->asked = array();

			$data = $this->controller()->products( $this->request( array( 'group' => $asked ) ) )->get_data()['data'];

			$this->assertSame( $used, $data['group'], "group $asked" );
			$this->assertSame( $used, $this->list_call()[4], "group $asked reaches the list" );
		}
	}

	public function test_post_id_placements_and_table_filters_reach_the_list(): void {
		$data = $this->controller()->products(
			$this->request(
				array(
					'post_id'          => 12,
					'placements'       => 'has_placements',
					'comparison_table' => 'in_table',
				)
			)
		)->get_data()['data'];

		$call = $this->list_call();
		$this->assertSame( 12, $call[5] );
		$this->assertSame( 'has_placements', $call[7]->value );
		$this->assertSame( 'in_table', $call[9]->value );
		$this->assertSame( 12, $data['post_id'] );
		$this->assertSame( 'has_placements', $data['placements'] );
		$this->assertSame( 'in_table', $data['comparison_table'] );
		$this->assertStringContainsString( 'post_id=12', $data['url'] );
		$this->assertStringContainsString( 'placements=has_placements', $data['url'] );
		$this->assertStringContainsString( 'comparison_table=in_table', $data['url'] );
	}

	public function test_each_orderby_and_its_tab_fallback(): void {
		$cases = array(
			array( 'alert', 'asc', '', 'alert', 'asc', false ),
			array( 'locations', 'desc', '', 'locations', 'desc', false ),
			array( 'clicks', 'asc', '', 'clicks', 'asc', false ),
			array( 'opportunity_count', 'desc', 'opportunities', 'opportunity_count', 'desc', false ),
			array( 'opportunity_count', 'desc', '', '', '', true ),
			array( 'opportunity_count', 'desc', 'broken-links', '', '', true ),
			array( '', '', '', '', '', false ),
		);
		foreach ( $cases as list( $by, $dir, $tab, $column, $direction, $downgraded ) ) {
			$this->asked = array();

			$data = $this->controller()->products(
				$this->request(
					array(
						'orderby' => $by,
						'order'   => $dir,
						'filter'  => $tab,
					)
				)
			)->get_data()['data'];

			$this->assertSame( $column, $data['orderby'], "$by on '$tab'" );
			$this->assertSame( $direction, $data['order'], "$by on '$tab'" );
			$this->assertSame( $column, $this->list_call()[8]->column );
			$this->assertSame( $downgraded ? 'Sorting by Opportunities is only available on the Opportunities tab. Showing All Links sorted by Last Updated instead.' : '', $data['notice'], "$by on '$tab'" );
			if ( 'alert' === $by ) {
				$this->assertSame( 'asc', $this->list_call()[6]->order, 'The Alert sort is the alert listing\'s.' );
			}
		}
	}

	public function test_the_alert_tab_filters(): void {
		foreach ( AlertListing::TABS as $tab ) {
			$this->asked             = array();
			$this->opportunity_calls = array();

			$data = $this->controller()->products( $this->request( array( 'filter' => $tab ) ) )->get_data()['data'];

			$this->assertSame( $tab, $data['filter'] );
			$this->assertSame( $tab, $this->list_call()[6]->tab );
			$this->assertSame( array( array( array( $this->product_id ), AlertListing::OPPORTUNITIES === $tab ) ), $this->opportunity_calls, 'Posts on the Opportunities tab, rows elsewhere.' );
		}

		$data = $this->controller()->products( $this->request( array( 'filter' => '' ) ) )->get_data()['data'];
		$this->assertSame( '', $data['filter'] );
	}

	public function test_counts_follow_the_filters(): void {
		$this->controller()->products(
			$this->request(
				array(
					's'                => 'boots',
					'link_type'        => 'non_amazon',
					'group'            => 5,
					'post_id'          => 12,
					'placements'       => 'no_placements',
					'comparison_table' => 'not_in_table',
					'filter'           => 'broken-links',
				)
			)
		);

		$counts = array_values( array_filter( $this->asked, static fn( array $call ): bool => 0 === $call[3] ) );
		$this->assertSame( array( 'broken-links', 'out-of-stock', 'opportunities' ), array_map( static fn( array $call ): string => $call[6]->tab, $counts ), 'One count for each tab, whichever tab is on.' );
		foreach ( $counts as $call ) {
			$this->assertSame( 'boots', $call[0]->text() );
			$this->assertSame( 'non_amazon', $call[1]->value );
			$this->assertSame( 1, $call[2] );
			$this->assertSame( array( 5, 12, 'no_placements', 'not_in_table' ), array( $call[4], $call[5], $call[7]->value, $call[9]->value ) );
		}
	}

	public function test_an_author_is_refused(): void {
		$can = array( 'edit_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);

		$this->assertFalse( $this->controller()->can_manage() );

		$can = array( 'affibloom_products' );
		$this->assertTrue( $this->controller()->can_manage() );
	}
}
