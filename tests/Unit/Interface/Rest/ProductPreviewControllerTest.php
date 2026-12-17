<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Box\BoxBuilder;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Icons\IconService;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Box\LayoutFamily;
use Affibloom\Domain\Display\DisplaySettingsRepository;
use Affibloom\Domain\Icons\IconRepository;
use Affibloom\Domain\Icons\IconSet;
use Affibloom\Application\Icons\SiteIcons;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Front\BoxAssets;
use Affibloom\Infrastructure\WordPress\BoxDetector;
use Affibloom\Interface\Front\BoxHtml;
use Affibloom\Interface\IconStyles;
use Affibloom\Interface\Preview\ProductPreviewBuilder;
use Affibloom\Interface\Rest\ProductPreviewController;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryDisplaySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_Error;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG9: what POST /products/{id}/preview answers, pinned before the body moved into a builder.
 */
final class ProductPreviewControllerTest extends TestCase {

	private InMemoryProductRepository $products;

	private InMemoryAmazonProducts $amazon;

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$this->amazon   = new InMemoryAmazonProducts();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_get_custom_css' )->justReturn( '' );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'add_query_arg' )->alias( static fn( string $key, string $value, string $url ): string => $url . '?' . $key . '=' . $value );
	}

	private function controller(): ProductPreviewController {
		$dir = sys_get_temp_dir() . '/affibloom-product-preview-test/';
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}
		foreach ( LayoutFamily::cases() as $family ) {
			file_put_contents( $dir . $family->value . '.php', '<?php echo "BOX " . $view->title . " | " . $view->price;' );
		}
		if ( ! is_dir( $dir . 'assets/front' ) ) {
			mkdir( $dir . 'assets/front', 0777, true );
		}
		foreach ( array( 'box.css', 'box-layout.css', 'box-layout.js' ) as $file ) {
			touch( $dir . 'assets/front/' . $file, 1000 );
		}
		$settings = new InMemorySettingsRepository();
		$display  = new DisplaySettingsService( new InMemoryDisplaySettingsRepository(), $settings );
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );
		$service  = new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$assets   = new BoxAssets( $dir, 'https://site.test/', '0.1.0', $display, $settings, new BoxDetector() );
		$icons    = new IconService(
			new class() implements IconRepository {
				public function load(): ?IconSet {
					return new IconSet( array() );
				}
				public function save( IconSet $set ): void {}
			},
			new class() implements SiteIcons {
				public function found(): array {
					return array();
				}
			}
		);

		return new ProductPreviewController( new ProductPreviewBuilder( $service, $this->products, new InMemoryFieldRepository(), $this->amazon, $display, $settings, new BoxBuilder( 'https://site.test/no.webp' ), new BoxHtml( $dir, $assets ), $assets, new IconStyles( $icons ) ) );
	}

	private function request( array $params ): WP_REST_Request {
		return new WP_REST_Request( $params );
	}

	private function product( array $changes = array() ): Product {
		return $this->products->save( Product::draft( 'Boots', AffiliateUrl::from_string( 'https://www.example.com/boots' ), Settings::from_array( array() ) )->with( array( 'slug' => 'boots' ) + $changes ) );
	}

	public function test_a_product_previews_with_html_styles_script_and_root(): void {
		$product = $this->product();

		$data = $this->controller()->preview(
			$this->request(
				array(
					'id'    => $product->id,
					'name'  => 'Changed name',
					'price' => '$19.00',
				)
			)
		)->get_data();

		$this->assertSame( array( 'html', 'styles', 'script', 'root' ), array_keys( $data ) );
		$this->assertSame( 'BOX Changed name | $19.00', $data['html'] );
		$this->assertMatchesRegularExpression( '#^https://site\.test/assets/front/box\.css\?ver=\d+$#', $data['styles'][0] );
		$this->assertMatchesRegularExpression( '#^https://site\.test/assets/front/box-layout\.js\?ver=\d+$#', $data['script'] );
		$this->assertStringContainsString( ':root', $data['root'] );
		// Nothing is saved.
		$this->assertSame( 'Boots', $this->products->get( (int) $product->id )->name );
		$this->assertSame( '', $this->products->get( (int) $product->id )->price );
	}

	public function test_an_amazon_product_brings_its_stored_data(): void {
		$product                             = $this->product(
			array(
				'type'           => ProductType::Amazon,
				'asin'           => 'B0PREVIEW1',
				'amazon_country' => 'us',
			)
		);
		$this->amazon->rows['B0PREVIEW1|us'] = new AmazonProduct( 'B0PREVIEW1', 'us', 'Boots', '$42.00', 'USD', 'https://www.amazon.com/dp/B0PREVIEW1', 'https://www.amazon.com/dp/B0PREVIEW1?tag=t-20', '', false, '', 0, '', array(), 'creators', gmdate( 'Y-m-d H:i:s' ), false, 42.0 );

		$data = $this->controller()->preview( $this->request( array( 'id' => $product->id ) ) )->get_data();

		$this->assertSame( 'BOX Boots | $42.00', $data['html'] );
	}

	public function test_invalid_changes_fall_back_to_the_stored_product(): void {
		$product = $this->product();

		$data = $this->controller()->preview(
			$this->request(
				array(
					'id'    => $product->id,
					'name'  => '',
					'price' => '$5.00',
				)
			)
		)->get_data();

		$this->assertSame( 'BOX Boots | ', $data['html'] );
	}

	public function test_url_and_groups_are_ignored(): void {
		$product = $this->product();

		$data = $this->controller()->preview(
			$this->request(
				array(
					'id'     => $product->id,
					'url'    => 'https://www.other.test/elsewhere',
					'groups' => array( 3, 'New' ),
					'name'   => 'Renamed',
				)
			)
		)->get_data();

		$this->assertSame( 'BOX Renamed | ', $data['html'] );
		$this->assertSame( 'https://www.example.com/boots', $this->products->get( (int) $product->id )->url->value() );
	}

	public function test_a_missing_product_is_404(): void {
		$gone = $this->controller()->preview( $this->request( array( 'id' => 4242 ) ) );

		$this->assertInstanceOf( WP_Error::class, $gone );
		$this->assertSame( 'affibloom_not_found', $gone->get_error_code() );
		$this->assertSame( array( 'status' => 404 ), $gone->get_error_data() );
	}
}
