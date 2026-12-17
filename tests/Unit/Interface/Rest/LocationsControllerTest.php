<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Locations\LocationService;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Domain\LinkIndex\LocationHost;
use Affibloom\Domain\LinkIndex\LocationPage;
use Affibloom\Domain\LinkIndex\ProductLocation;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Rest\LocationsController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\FixedLocationClicks;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_Error;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG8: what GET /products/{id}/locations answers, pinned before the service gained `listing`.
 */
final class LocationsControllerTest extends TestCase {

	private InMemoryProductRepository $products;

	private InMemoryLinkLocations $rows;

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$this->rows     = new InMemoryLinkLocations();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ): string => $url . '?' . urldecode( http_build_query( $args ) ) );
	}

	private function controller(): LocationsController {
		$dir = sys_get_temp_dir() . '/affibloom-locations-controller-test';
		if ( ! is_dir( $dir . '/admin/partials' ) ) {
			mkdir( $dir . '/admin/partials', 0777, true );
		}
		file_put_contents( $dir . '/admin/partials/locations-list.php', '<?php echo "LIST " . count( $view["locations"]->items ) . " [" . $view["term"] . "] {" . $view["order"] . "} " . json_encode( $view["clicks"] ) . " " . $view["url"];' );
		$template = new Template( $dir, new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) );
		$settings = new InMemorySettingsRepository();
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );
		$products = new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$clicks   = new ClickReport( new FixedLocationClicks( array( 31 => 4 ) ) );

		return new LocationsController( $products, new LocationService( $this->rows, $clicks ), $template );
	}

	private function request( array $params = array() ): WP_REST_Request {
		return new WP_REST_Request(
			$params + array(
				'id'     => 0,
				'search' => '',
				'page'   => 1,
				'order'  => '',
			)
		);
	}

	private function product(): Product {
		return $this->products->save( Product::draft( 'Boots', AffiliateUrl::from_string( 'https://www.example.com/boots' ), Settings::from_array( array() ) )->with( array( 'slug' => 'boots' ) ) );
	}

	public function test_the_answer_keys_and_the_404(): void {
		$product             = $this->product();
		$this->rows->located = new LocationPage( array( new LocationHost( 7, 'Best boots', 'publish', 'https://site.test/best-boots/', array( new ProductLocation( 31, 'Text', 'https://www.example.com/boots', 'buy' ) ) ) ), 11, 2 );

		$data = $this->controller()->list(
			$this->request(
				array(
					'id'     => $product->id,
					'search' => ' boots ',
					'page'   => 2,
					'order'  => 'asc',
				)
			)
		)->get_data()['data'];

		$this->assertSame( array( 'html', 'term', 'page', 'order', 'total', 'url' ), array_keys( $data ) );
		$this->assertSame( 'LIST 1 [boots] {asc} {"31":4} https://site.test/wp-admin/admin.php?page=affibloom-product&id=' . $product->id . '?tab=locations&s=boots&order=asc', $data['html'] );
		$this->assertSame( 'boots', $data['term'] );
		$this->assertSame( 2, $data['page'] );
		$this->assertSame( 'asc', $data['order'] );
		$this->assertSame( 11, $data['total'] );
		$this->assertSame( 'https://site.test/wp-admin/admin.php?page=affibloom-product&id=' . $product->id . '?tab=locations&s=boots&paged=2&order=asc', $data['url'] );

		$gone = $this->controller()->list( $this->request( array( 'id' => 4242 ) ) );
		$this->assertInstanceOf( WP_Error::class, $gone );
		$this->assertSame( 'affibloom_product_not_found', $gone->get_error_code() );
		$this->assertSame( array( 'status' => 404 ), $gone->get_error_data() );
	}

	public function test_a_host_the_user_cannot_read_stays_a_row_without_its_title_or_address(): void {
		$product             = $this->product();
		$this->rows->located = new LocationPage(
			array(
				new LocationHost( 7, 'Secret draft', 'draft', 'https://site.test/?p=7', array( new ProductLocation( 31, 'Text', 'https://www.example.com/boots', 'buy' ) ) ),
				new LocationHost( 9, 'Socks', 'publish', 'https://site.test/socks/', array( new ProductLocation( 40, 'Image', 'https://www.example.com/boots' ) ) ),
			),
			11,
			2
		);
		$dir                 = sys_get_temp_dir() . '/affibloom-locations-controller-test-hosts';
		if ( ! is_dir( $dir . '/admin/partials' ) ) {
			mkdir( $dir . '/admin/partials', 0777, true );
		}
		file_put_contents( $dir . '/admin/partials/locations-list.php', '<?php foreach ( $view["locations"]->items as $h ) { echo $h->id . "|" . $h->title . "|" . $h->url . "|" . ( $h->readable ? "y" : "n" ) . ";"; } echo count( $view["locations"]->items[0]->places );' );
		$template = new Template( $dir, new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) );
		$settings = new InMemorySettingsRepository();
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );
		$products = new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$service  = new LocationService( $this->rows, null, static fn( int $post ): bool => 9 === $post );

		$data = ( new LocationsController( $products, $service, $template ) )->list( $this->request( array( 'id' => $product->id ) ) )->get_data()['data'];

		$this->assertSame( '7|||n;9|Socks|https://site.test/socks/|y;1', $data['html'] );
		$this->assertSame( 11, $data['total'] );
	}

	public function test_order_maps_asc_and_anything_else_to_desc(): void {
		$product = $this->product();

		foreach ( array( 'asc', 'desc', '' ) as $order ) {
			$this->controller()->list(
				$this->request(
					array(
						'id'    => $product->id,
						'order' => $order,
					)
				)
			);
		}

		$this->assertSame( array( 'asc', 'desc', 'desc' ), array_column( $this->rows->asked, 2 ) );
	}
}
