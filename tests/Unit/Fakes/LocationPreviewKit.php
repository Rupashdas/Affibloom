<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Icons\IconService;
use Affibloom\Application\Icons\SiteIcons;
use Affibloom\Application\LinkIndex\ContentSource;
use Affibloom\Application\Locations\LocationPreview;
use Affibloom\Domain\Icons\IconRepository;
use Affibloom\Domain\Icons\IconSet;
use Affibloom\Domain\LinkIndex\HostContent;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Infrastructure\WordPress\BoxDetector;
use Affibloom\Interface\Front\BoxAssets;
use Affibloom\Interface\IconStyles;
use Affibloom\Interface\Preview\LocationPreviewBuilder;
use Brain\Monkey\Functions;
use Closure;

/**
 * A LocationPreviewBuilder built on in-memory parts, for the tests of the builder's two callers: the location preview
 * route and the preview-location ability. One index row, in host 7 (row id 1).
 */
final class LocationPreviewKit {

	/**
	 * The WordPress functions the preview calls (Brain Monkey).
	 */
	public static function stub(): void {
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_the_title' )->justReturn( 'Secret draft' );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_html' )->alias( 'htmlspecialchars' );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_get_custom_css' )->justReturn( '' );
		Functions\when( 'do_shortcode' )->returnArg();
		Functions\when( 'add_query_arg' )->alias( static fn( string $key, string $value, string $url ): string => $url . '?' . $key . '=' . $value );
	}

	/**
	 * The builder.
	 *
	 * @param callable(int): bool   $can_read Whether the user may read a host post.
	 * @param LinkLocation|null     $row      The index row (none: a Single display, `[affibloom id="5"]`).
	 * @param array<string, string> $sources  What the host post holds, by source (none: the content is gone).
	 */
	public static function builder( callable $can_read, ?LinkLocation $row = null, array $sources = array() ): LocationPreviewBuilder {
		$rows = new InMemoryLinkLocations();
		$rows->replace_host( 7, array( $row ?? new LinkLocation( 7, 'https://site.test/?p=7', 'content', 0, 5, 'shortcode', 'Single', '[affibloom id="5"]', md5( 'x' ) ) ) );
		$content  = new class( $sources ) implements ContentSource {
			/** @param array<string, string> $sources */
			public function __construct( private array $sources ) {}
			public function read( int $host_id ): ?HostContent {
				return array() === $this->sources ? null : new HostContent( $host_id, 'https://site.test/?p=7', $this->sources );
			}
		};
		$settings = new InMemorySettingsRepository();
		$display  = new DisplaySettingsService( new InMemoryDisplaySettingsRepository(), $settings );
		$dir      = sys_get_temp_dir() . '/affibloom-location-preview-test/';
		if ( ! is_dir( $dir . 'assets/front' ) ) {
			mkdir( $dir . 'assets/front', 0777, true );
		}
		foreach ( array( 'box.css', 'box-layout.css', 'box-layout.js' ) as $file ) {
			touch( $dir . 'assets/front/' . $file, 1000 );
		}
		$assets = new BoxAssets( $dir, 'https://site.test/', '0.1.0', $display, $settings, new BoxDetector() );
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

		return new LocationPreviewBuilder( new LocationPreview( $rows, $content ), $display, $settings, $assets, new IconStyles( $icons ), Closure::fromCallable( $can_read ) );
	}
}
