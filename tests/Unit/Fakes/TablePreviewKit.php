<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Application\Box\BoxBuilder;
use Affibloom\Application\Box\RepointResolver;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Icons\IconService;
use Affibloom\Application\Icons\SiteIcons;
use Affibloom\Application\Shortcode\ShortcodeRenderer;
use Affibloom\Domain\Icons\IconRepository;
use Affibloom\Domain\Icons\IconSet;
use Affibloom\Infrastructure\WordPress\BoxDetector;
use Affibloom\Interface\Front\BoxAssets;
use Affibloom\Interface\Front\BoxHtml;
use Affibloom\Interface\Front\DisplayHtml;
use Affibloom\Interface\IconStyles;
use Affibloom\Interface\Preview\TablePreview;
use Brain\Monkey\Functions;

/**
 * A TablePreview built on in-memory parts, for the tests of the preview and of preview-table. Its table template prints
 * "TABLE <the wrapper's classes>"; the assets and icons it was built with stay public for comparing the frame.
 */
final class TablePreviewKit {

	public BoxAssets $assets;
	public IconStyles $icons;

	public function __construct( private TableKit $tables ) {}

	/**
	 * The WordPress functions the preview calls (Brain Monkey).
	 */
	public static function stub(): void {
		Functions\when( '__' )->returnArg();
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_get_custom_css' )->justReturn( '' );
		Functions\when( 'add_query_arg' )->alias( static fn( string $key, string $value, string $url ): string => $url . '?' . $key . '=' . $value );
	}

	public function preview(): TablePreview {
		$dir = sys_get_temp_dir() . '/affibloom-table-preview-test/';
		if ( ! is_dir( $dir . 'assets/front' ) ) {
			mkdir( $dir . 'assets/front', 0777, true );
		}
		file_put_contents( $dir . 'table.php', '<?php echo "TABLE " . $table->classes;' );
		foreach ( array( 'box.css', 'box-layout.css', 'box-layout.js', 'table.css' ) as $file ) {
			touch( $dir . 'assets/front/' . $file, 1000 );
		}
		$settings     = new InMemorySettingsRepository();
		$display      = new DisplaySettingsService( new InMemoryDisplaySettingsRepository(), $settings );
		$this->assets = new BoxAssets( $dir, 'https://site.test/', '0.1.0', $display, $settings, new BoxDetector() );
		$this->icons  = new IconStyles(
			new IconService(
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
			)
		);
		$products     = $this->tables->products;
		$renderer     = new ShortcodeRenderer( $products, new RepointResolver( $products ), new InMemoryFieldRepository(), new InMemoryAmazonProducts(), $display, $settings, new BoxBuilder( 'https://site.test/no.webp' ), new GroupService( new InMemoryGroupRepository(), $products ), $this->tables->service() );

		return new TablePreview( $renderer, new DisplayHtml( $dir, new BoxHtml( $dir, $this->assets ), $this->assets ), $this->assets, $this->icons, $display );
	}
}
