<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Icons\IconService;
use Affibloom\Application\Icons\SiteIcons;
use Affibloom\Application\LinkIndex\ContentSource;
use Affibloom\Domain\LinkIndex\HostContent;
use Affibloom\Application\Locations\LocationPreview;
use Affibloom\Domain\Icons\IconRepository;
use Affibloom\Domain\Icons\IconSet;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Infrastructure\WordPress\BoxDetector;
use Affibloom\Interface\Front\BoxAssets;
use Affibloom\Interface\IconStyles;
use Affibloom\Interface\Rest\LocationPreviewController;
use Affibloom\Tests\Unit\Fakes\InMemoryDisplaySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_Error;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * GET /locations/{id}/preview shows a post's text, so a user who cannot read the host post is refused.
 */
final class LocationPreviewControllerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_the_title' )->justReturn( 'Secret draft' );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_get_custom_css' )->justReturn( '' );
		Functions\when( 'do_shortcode' )->returnArg();
		Functions\when( 'add_query_arg' )->alias( static fn( string $key, string $value, string $url ): string => $url . '?' . $key . '=' . $value );
	}

	private function controller( callable $can_read ): LocationPreviewController {
		$rows = new InMemoryLinkLocations();
		$rows->replace_host( 7, array( new LinkLocation( 7, 'https://site.test/?p=7', 'content', 0, 5, 'shortcode', 'Single', '[affibloom id="5"]', md5( 'x' ) ) ) );
		$content  = new class() implements ContentSource {
			public function read( int $host_id ): ?HostContent {
				return null;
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

		return new LocationPreviewController( new LocationPreview( $rows, $content ), $display, $settings, $assets, new IconStyles( $icons ), \Closure::fromCallable( $can_read ) );
	}

	public function test_a_location_in_a_post_the_user_cannot_read_is_refused_with_403(): void {
		$answer = $this->controller( static fn( int $post ): bool => false )->preview( new WP_REST_Request( array( 'id' => 1 ) ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'rest_forbidden', $answer->get_error_code() );
		$this->assertSame( array( 'status' => 403 ), $answer->get_error_data() );
		$this->assertStringNotContainsString( 'Secret draft', $answer->get_error_message() );
	}

	public function test_a_location_in_a_readable_post_is_previewed_as_before(): void {
		$asked  = array();
		$answer = $this->controller(
			static function ( int $post ) use ( &$asked ): bool {
				$asked[] = $post;
				return true;
			}
		)->preview( new WP_REST_Request( array( 'id' => 1 ) ) );

		$this->assertSame( array( 7 ), $asked );
		$this->assertSame( 'display', $answer->get_data()['kind'] );
		$this->assertSame( 'Secret draft', $answer->get_data()['host'] );
	}
}
