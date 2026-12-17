<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Application\Box\BoxBuilder;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Icons\IconService;
use Affibloom\Application\Icons\SiteIcons;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Box\LayoutFamily;
use Affibloom\Domain\Icons\IconRepository;
use Affibloom\Domain\Icons\IconSet;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Infrastructure\WordPress\BoxDetector;
use Affibloom\Interface\Front\BoxAssets;
use Affibloom\Interface\Front\BoxHtml;
use Affibloom\Interface\IconStyles;
use Affibloom\Interface\Preview\ProductPreviewBuilder;
use Brain\Monkey\Functions;

/**
 * A ProductPreviewBuilder built on in-memory parts, for the tests of the builder and of preview-product. Its box
 * template prints "BOX <title> | <price>"; the pieces stay public so a test can fill them.
 */
final class ProductPreviewKit {

	public InMemoryProductRepository $products;
	public InMemoryAmazonProducts $amazon;

	public function __construct() {
		$this->products = new InMemoryProductRepository();
		$this->amazon   = new InMemoryAmazonProducts();
	}

	/**
	 * The WordPress functions the preview calls (Brain Monkey).
	 */
	public static function stub(): void {
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_get_custom_css' )->justReturn( '' );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'add_query_arg' )->alias( static fn( string $key, string $value, string $url ): string => $url . '?' . $key . '=' . $value );
	}

	public function builder(): ProductPreviewBuilder {
		$dir = sys_get_temp_dir() . '/affibloom-product-preview-test/';
		if ( ! is_dir( $dir . 'assets/front' ) ) {
			mkdir( $dir . 'assets/front', 0777, true );
		}
		foreach ( LayoutFamily::cases() as $family ) {
			file_put_contents( $dir . $family->value . '.php', '<?php echo "BOX " . $view->title . " | " . $view->price;' );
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

		return new ProductPreviewBuilder( $service, $this->products, new InMemoryFieldRepository(), $this->amazon, $display, $settings, new BoxBuilder( 'https://site.test/no.webp' ), new BoxHtml( $dir, $assets ), $assets, new IconStyles( $icons ) );
	}

	public function product( array $changes = array() ): Product {
		return $this->products->save( Product::draft( 'Boots', AffiliateUrl::from_string( 'https://www.example.com/boots' ), Settings::from_array( array() ) )->with( array( 'slug' => 'boots' ) + $changes ) );
	}
}
