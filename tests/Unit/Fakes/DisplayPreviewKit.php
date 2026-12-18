<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Application\Box\BoxBuilder;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Icons\IconService;
use Affibloom\Application\Icons\SiteIcons;
use Affibloom\Domain\Box\LayoutFamily;
use Affibloom\Domain\Icons\IconRepository;
use Affibloom\Domain\Icons\IconSet;
use Affibloom\Infrastructure\WordPress\BoxDetector;
use Affibloom\Interface\Front\BoxAssets;
use Affibloom\Interface\Front\BoxHtml;
use Affibloom\Interface\Front\DisplayHtml;
use Affibloom\Interface\IconStyles;
use Affibloom\Interface\Preview\DisplayPreviewBuilder;
use Affibloom\Interface\Rest\DisplayPreviewController;
use Brain\Monkey\Functions;

/**
 * The Display preview built on in-memory parts, for the tests of the route, the builder and preview-display. The box
 * template prints "BOX <title> | <price>", the grid "GRID <cards> [<disclosure>]: <cards>" and the list "LIST <cards>: <titles>".
 */
final class DisplayPreviewKit {

	public InMemorySettingsRepository $settings;
	public InMemoryDisplaySettingsRepository $stored;
	public DisplaySettingsService $display;

	public function __construct( array $settings = array() ) {
		$this->settings = new InMemorySettingsRepository( $settings );
		$this->stored   = new InMemoryDisplaySettingsRepository();
		$this->display  = new DisplaySettingsService( $this->stored, $this->settings );
	}

	/**
	 * The WordPress functions the preview calls (Brain Monkey).
	 */
	public static function stub(): void {
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_get_custom_css' )->justReturn( '' );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'add_query_arg' )->alias( static fn( string $key, string $value, string $url ): string => $url . '?' . $key . '=' . $value );
	}

	/** @return array{BoxBuilder, BoxHtml, BoxAssets, IconStyles, DisplayHtml} */
	private function parts(): array {
		$dir = sys_get_temp_dir() . '/affibloom-display-preview-test/';
		if ( ! is_dir( $dir . 'assets/front' ) ) {
			mkdir( $dir . 'assets/front', 0777, true );
		}
		foreach ( LayoutFamily::cases() as $family ) {
			file_put_contents( $dir . $family->value . '.php', '<?php echo "BOX " . $view->title . " | " . $view->price;' );
		}
		file_put_contents( $dir . 'grid.php', '<?php echo "GRID " . count( $grid->cards ) . " [" . ( $grid->disclosure ?? "none" ) . "]:"; foreach ( $grid->cards as $c ) { $card( $c ); echo ";"; } echo " M:" . ( $grid->wrapper["data-layout-m-align"] ?? "" ) . "/" . ( $grid->wrapper["data-layout-m-image-fit"] ?? "" ); echo " HIDE:" . implode( ",", array_map( static fn( string $k ): string => substr( $k, 10 ), array_filter( array_keys( $grid->wrapper ), static fn( string $k ): bool => str_starts_with( $k, "data-hide-" ) ) ) );' );
		file_put_contents( $dir . 'list.php', '<?php echo "LIST " . count( $group_list->cards ) . ":"; foreach ( $group_list->cards as $c ) { echo $c->title . ";"; }' );
		foreach ( array( 'box.css', 'box-layout.css', 'box-layout.js' ) as $file ) {
			touch( $dir . 'assets/front/' . $file, 1000 );
		}
		$assets = new BoxAssets( $dir, 'https://site.test/', '0.1.0', $this->display, $this->settings, new BoxDetector() );
		$icons  = new IconService(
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
		$html   = new BoxHtml( $dir, $assets );

		return array( new BoxBuilder( 'https://site.test/no.webp' ), $html, $assets, new IconStyles( $icons ), new DisplayHtml( $dir, $html, $assets ) );
	}

	public function builder(): DisplayPreviewBuilder {
		[ $builder, $html, $assets, $icons, $displays ] = $this->parts();

		return new DisplayPreviewBuilder( $this->display, $this->settings, $builder, $html, $assets, 'https://site.test/images/', $icons, $displays );
	}

	public function controller(): DisplayPreviewController {
		return new DisplayPreviewController( $this->builder() );
	}
}
