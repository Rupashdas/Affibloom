<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Icons\IconService;
use Affibloom\Application\Icons\IconUpload;
use Affibloom\Application\Icons\SiteIcons;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Domain\Icons\Icon;
use Affibloom\Domain\Icons\IconRepository;
use Affibloom\Domain\Icons\IconSet;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Admin\IconChoices;
use Affibloom\Interface\Rest\IconsController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG48: what POST /icons and DELETE /icons/{class} answer and store, pinned before the attachment checks
 * moved into IconUpload and before add-icon and remove-icon were built on the same code. The answers (the toast's words,
 * the failure flag, 200 either way) and what is stored must not change.
 */
final class IconsControllerTest extends TestCase {

	private string $templates;

	/** @var IconRepository The stored set. */
	private IconRepository $store;

	/** @var array<int, array{mime: string, image: bool, url: string, readable: bool}> The media library. */
	private array $media = array();

	protected function setUp(): void {
		parent::setUp();
		$this->store     = new class() implements IconRepository {
			public ?IconSet $stored = null;

			public function load(): ?IconSet {
				return $this->stored;
			}

			public function save( IconSet $set ): void {
				$this->stored = $set;
			}
		};
		$this->media     = array(
			10 => array(
				'mime'     => 'image/svg+xml',
				'image'    => true,
				'url'      => 'https://site.test/wp-content/uploads/medal.svg',
				'readable' => true,
			),
			11 => array(
				'mime'     => 'image/png',
				'image'    => true,
				'url'      => 'https://site.test/wp-content/uploads/star.png',
				'readable' => true,
			),
			12 => array(
				'mime'     => 'image/webp',
				'image'    => true,
				'url'      => 'https://site.test/wp-content/uploads/crown.webp',
				'readable' => true,
			),
			13 => array(
				'mime'     => 'image/gif',
				'image'    => true,
				'url'      => 'https://site.test/wp-content/uploads/spin.gif',
				'readable' => true,
			),
			14 => array(
				'mime'     => 'application/pdf',
				'image'    => false,
				'url'      => 'https://site.test/wp-content/uploads/guide.pdf',
				'readable' => true,
			),
			15 => array(
				'mime'     => 'image/png',
				'image'    => true,
				'url'      => 'https://site.test/wp-content/uploads/private.png',
				'readable' => false,
			),
			16 => array(
				'mime'     => 'image/png',
				'image'    => true,
				'url'      => 'https://site.test/wp-content/uploads/odd name (1).png',
				'readable' => true,
			),
		);
		$this->templates = sys_get_temp_dir() . '/affibloom-icons-rest-test-' . getmypid();
		mkdir( $this->templates . '/admin/partials', 0777, true );
		file_put_contents( $this->templates . '/admin/partials/icon-set-item.php', '<?php echo "row:" . $view["row"]["icon"]->css_class;' );
		file_put_contents( $this->templates . '/admin/partials/icon-menu-item.php', '<?php echo "item:" . $view["row"]["icon"]->css_class . ( $view["checked"] ? ":on" : ":off" );' );

		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ): string => (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) );
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
		Functions\when( 'esc_url_raw' )->alias( static fn( string $url ): string => str_replace( ' ', '%20', $url ) );
		Functions\when( 'current_user_can' )->alias( fn( string $cap, int $id = 0 ): bool => 'read_post' === $cap ? ( $this->media[ $id ]['readable'] ?? false ) : false );
		Functions\when( 'wp_attachment_is_image' )->alias( fn( int $id ): bool => $this->media[ $id ]['image'] ?? false );
		Functions\when( 'get_post_mime_type' )->alias( fn( int $id ) => $this->media[ $id ]['mime'] ?? false );
		Functions\when( 'wp_get_attachment_url' )->alias( fn( int $id ) => $this->media[ $id ]['url'] ?? false );
		Functions\when( 'get_attached_file' )->justReturn( '' );
		Functions\when( 'wp_get_upload_dir' )->justReturn(
			array(
				'baseurl' => 'https://site.test/wp-content/uploads',
				'basedir' => '/nonexistent/uploads',
			)
		);
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'https://site.test' . $path );
	}

	protected function tearDown(): void {
		foreach ( array( 'icon-set-item.php', 'icon-menu-item.php' ) as $file ) {
			@unlink( $this->templates . '/admin/partials/' . $file );
		}
		@rmdir( $this->templates . '/admin/partials' );
		@rmdir( $this->templates . '/admin' );
		@rmdir( $this->templates );
		parent::tearDown();
	}

	private function controller(): IconsController {
		$site     = new class() implements SiteIcons {
			public function found(): array {
				return array( Icon::imported( 'medal-icon', '/wp-content/themes/t/medal.svg', 0 ) );
			}
		};
		$service  = new IconService( $this->store, $site );
		$template = new Template( $this->templates, new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) );

		return new IconsController( $service, new IconChoices( $service ), $template, new IconUpload() );
	}

	/** @return list<string> The classes stored, in order. */
	private function stored_classes(): array {
		$set = $this->store->load();

		return null === $set ? array() : array_map( static fn( Icon $icon ): string => $icon->css_class, $set->all() );
	}

	public function test_the_routes_their_methods_permission_and_arguments(): void {
		$routes = array();
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'register_rest_route' )->alias(
			static function ( string $ns, string $route, array $args ) use ( &$routes ): void {
				$routes[ $ns . $route ] = $args;
			}
		);
		$this->controller()->routes();

		$this->assertSame( array( 'affibloom/v1/icons', 'affibloom/v1/icons/(?P<class>[a-z0-9_-]+)' ), array_keys( $routes ) );
		$this->assertSame( 'POST', $routes['affibloom/v1/icons']['methods'] );
		$this->assertSame( array( 'name', 'attachment' ), array_keys( $routes['affibloom/v1/icons']['args'] ) );
		$this->assertSame( 'DELETE', $routes['affibloom/v1/icons/(?P<class>[a-z0-9_-]+)']['methods'] );
	}

	public function test_only_a_user_who_changes_settings_may_change_the_icons(): void {
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'affibloom_settings' === $cap );
		$this->assertTrue( $this->controller()->can_change() );

		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertFalse( $this->controller()->can_change() );
	}

	public function test_an_svg_is_added_with_its_row_and_picker_item_and_stored(): void {
		$answer = $this->controller()->add( new WP_REST_Request( array( 'name' => 'Gold Medal', 'attachment' => 10 ) ) );

		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame(
			array(
				'data' => array(
					'message' => 'Icon added.',
					'failed'  => false,
					'class'   => 'gold-medal-icon',
					'row'     => 'row:gold-medal-icon',
					'item'    => 'item:gold-medal-icon:off',
				),
			),
			$answer->get_data()
		);
		$this->assertSame( array( 'medal-icon', 'gold-medal-icon' ), $this->stored_classes() );
		$added = $this->store->load()?->find( 'gold-medal-icon' );
		$this->assertSame( 'https://site.test/wp-content/uploads/medal.svg', $added?->url );
		$this->assertSame( 10, $added?->attachment );
		$this->assertFalse( $added?->imported );
	}

	public function test_a_png_and_a_webp_are_accepted(): void {
		$this->assertFalse( $this->controller()->add( new WP_REST_Request( array( 'name' => 'Star', 'attachment' => 11 ) ) )->get_data()['data']['failed'] );
		$this->assertFalse( $this->controller()->add( new WP_REST_Request( array( 'name' => 'Crown', 'attachment' => 12 ) ) )->get_data()['data']['failed'] );
		$this->assertSame( array( 'medal-icon', 'star-icon', 'crown-icon' ), $this->stored_classes() );
	}

	public function test_the_link_is_stored_as_esc_url_raw_gives_it_and_a_link_the_css_cannot_hold_is_refused(): void {
		// A space becomes %20 (the stand-in), a bracket cannot be kept: Icon's URL rule refuses it.
		$answer = $this->controller()->add( new WP_REST_Request( array( 'name' => 'Odd', 'attachment' => 16 ) ) );

		$this->assertTrue( $answer->get_data()['data']['failed'] );
		$this->assertSame( array( 'medal-icon' ), $this->stored_classes(), 'nothing is added for a refused icon' );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function refused(): array {
		return array(
			'no attachment'            => array( array( 'name' => 'Star' ) ),
			'an unknown attachment'    => array( array( 'name' => 'Star', 'attachment' => 99 ) ),
			'not an image'             => array( array( 'name' => 'Guide', 'attachment' => 14 ) ),
			'an image type not allowed' => array( array( 'name' => 'Spin', 'attachment' => 13 ) ),
			'an attachment not readable' => array( array( 'name' => 'Secret', 'attachment' => 15 ) ),
			'no name'                  => array( array( 'name' => '   ', 'attachment' => 11 ) ),
			'a name over 40 characters' => array( array( 'name' => str_repeat( 'a', 41 ), 'attachment' => 11 ) ),
		);
	}

	/**
	 * @dataProvider refused
	 * @param array<string, mixed> $params The request.
	 */
	public function test_a_refused_icon_answers_200_with_the_failure_flag_and_stores_nothing( array $params ): void {
		$answer = $this->controller()->add( new WP_REST_Request( $params ) );

		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame(
			array(
				'data' => array(
					'message' => 'The icon was not added. Give it a name of 1 to 40 characters and choose an SVG, PNG or WebP image.',
					'failed'  => true,
				),
			),
			$answer->get_data()
		);
		$this->assertNull( $this->store->load()?->find( 'star-icon' ) );
		$this->assertCount( 1, $this->stored_classes(), 'only the icon imported from the site is stored' );
	}

	public function test_an_icon_added_here_is_removed(): void {
		$this->controller()->add( new WP_REST_Request( array( 'name' => 'Star', 'attachment' => 11 ) ) );

		$answer = $this->controller()->remove( new WP_REST_Request( array( 'class' => 'star-icon' ) ) );

		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame( array( 'data' => array( 'message' => 'Icon removed.', 'failed' => false ) ), $answer->get_data() );
		$this->assertSame( array( 'medal-icon' ), $this->stored_classes() );
	}

	public function test_an_icon_from_the_sites_css_stays(): void {
		$answer = $this->controller()->remove( new WP_REST_Request( array( 'class' => 'medal-icon' ) ) );

		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame(
			array(
				'data' => array(
					'message' => "That icon comes from your site's CSS, so it stays.",
					'failed'  => true,
				),
			),
			$answer->get_data()
		);
		$this->assertSame( array( 'medal-icon' ), $this->stored_classes() );
	}

	public function test_an_unknown_class_answers_the_same_as_an_icon_from_the_css(): void {
		$answer = $this->controller()->remove( new WP_REST_Request( array( 'class' => 'nothing-icon' ) ) );

		$this->assertSame( 200, $answer->get_status() );
		$this->assertTrue( $answer->get_data()['data']['failed'] );
		$this->assertSame( "That icon comes from your site's CSS, so it stays.", $answer->get_data()['data']['message'] );
	}

	public function test_the_class_is_cleaned_as_a_key_before_it_is_looked_up(): void {
		$this->controller()->add( new WP_REST_Request( array( 'name' => 'Star', 'attachment' => 11 ) ) );

		$answer = $this->controller()->remove( new WP_REST_Request( array( 'class' => 'Star-Icon' ) ) );

		$this->assertFalse( $answer->get_data()['data']['failed'] );
		$this->assertSame( array( 'medal-icon' ), $this->stored_classes() );
	}
}
