<?php
namespace Affibloom\Tests\Unit\Interface\Preview;

use Affibloom\Application\Box\BoxBuilder;
use Affibloom\Application\Box\RepointResolver;
use Affibloom\Application\Display\AiTextService;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Shortcode\ShortcodeCodec;
use Affibloom\Application\Shortcode\ShortcodeRenderer;
use Affibloom\Domain\Box\LayoutFamily;
use Affibloom\Domain\Display\AiTextRepository;
use Affibloom\Infrastructure\WordPress\BoxDetector;
use Affibloom\Interface\Front\AffibloomShortcode;
use Affibloom\Interface\Front\BoxAssets;
use Affibloom\Interface\Front\BoxHtml;
use Affibloom\Interface\Front\DisplayHtml;
use Affibloom\Interface\Preview\DisplayRenderer;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryDisplaySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\Fakes\TableKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use RuntimeException;

/**
 * Phase A, Task AG15: any display drawn from a block's attributes or from shortcode text (the editor's preview and
 * render-display call it). Real shortcode and block draws over in-memory parts; templates that print the anchor.
 */
final class DisplayRendererTest extends TestCase {

	private TableKit $kit;
	private GroupService $groups;
	private BoxAssets $assets;
	private DisplaySettingsService $display;
	private InMemorySettingsRepository $settings;
	private ShortcodeRenderer $shortcode_renderer;
	private BoxHtml $box_html;
	private DisplayHtml $display_html;
	private string $dir;
	/** @var list<int> The post ID `get_the_ID()` saw at each draw. */
	private array $seen = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_get_custom_css' )->justReturn( '' );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'shortcode_parse_atts' )->alias(
			static function ( string $text ): array {
				preg_match_all( '/(\w+)="([^"]*)"/', $text, $pairs, PREG_SET_ORDER );
				return array_column( $pairs, 2, 1 );
			}
		);
		Functions\when( 'get_the_ID' )->alias(
			function () {
				$post         = $GLOBALS['post'] ?? null;
				$this->seen[] = is_object( $post ) ? $post->ID : 0;
				return is_object( $post ) ? $post->ID : false;
			}
		);
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		// Both of WordPress's forms: a key and a value (the assets' version) and an array (the admin pages).
		Functions\when( 'add_query_arg' )->alias( static fn( mixed ...$args ): string => is_array( $args[0] ) ? $args[1] . '?' . http_build_query( $args[0] ) : $args[2] . '?' . $args[0] . '=' . $args[1] );
		Functions\when( 'get_post' )->alias( static fn( int $id ): object => (object) array( 'ID' => $id ) );
		unset( $GLOBALS['post'] );

		$this->dir = sys_get_temp_dir() . '/affibloom-display-renderer-test/';
		if ( ! is_dir( $this->dir . 'assets/front' ) ) {
			mkdir( $this->dir . 'assets/front', 0777, true );
		}
		foreach ( LayoutFamily::cases() as $family ) {
			file_put_contents( $this->dir . $family->value . '.php', '<?php echo strtoupper( $view->family->value ) . " " . $view->anchor . " " . $view->title;' );
		}
		foreach ( array( 'box.css', 'box-layout.css', 'box-layout.js', 'table.css' ) as $file ) {
			touch( $this->dir . 'assets/front/' . $file, 1000 );
		}
		$this->kit                = new TableKit();
		$this->settings           = new InMemorySettingsRepository();
		$this->display            = new DisplaySettingsService( new InMemoryDisplaySettingsRepository(), $this->settings );
		$this->assets             = new BoxAssets( $this->dir, 'https://site.test/', '0.1.0', $this->display, $this->settings, new BoxDetector() );
		$this->groups             = new GroupService( new InMemoryGroupRepository(), $this->kit->products );
		$this->box_html           = new BoxHtml( $this->dir, $this->assets );
		$this->display_html       = new DisplayHtml( $this->dir, $this->box_html, $this->assets );
		$this->shortcode_renderer = new ShortcodeRenderer( $this->kit->products, new RepointResolver( $this->kit->products ), new InMemoryFieldRepository(), new InMemoryAmazonProducts(), $this->display, $this->settings, new BoxBuilder( 'https://site.test/no.webp' ), $this->groups, $this->kit->service() );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['post'] );
		parent::tearDown();
	}

	private function fresh_shortcode(): AffibloomShortcode {
		$texts = new class() implements AiTextRepository {
			public function find( string $key ): ?string {
				return null;
			}
			public function save( string $key, string $text ): void {}
			public function all(): array {
				return array();
			}
		};

		return new AffibloomShortcode( $this->shortcode_renderer, $this->box_html, $this->display_html, new AiTextService( $texts ), $this->createStub( \Affibloom\Application\Logs\Logger::class ) );
	}

	/**
	 * A renderer the way the plugin builds the ability's: a block and a shortcode that are new for every draw.
	 */
	private function renderer( ?AffibloomShortcode $shared = null ): DisplayRenderer {
		$shortcode = fn(): AffibloomShortcode => $shared ?? $this->fresh_shortcode();

		return new DisplayRenderer(
			new ShortcodeCodec( $this->groups ),
			// A one-product block: the single box through the shortcode's own view, for these tests' purpose.
			static fn( array $attributes ): string => $shortcode()->render(
				array(
					'id'   => (string) ( 'table' === ( $attributes['type'] ?? '' ) ? $attributes['tableId'] : $attributes['productId'] ?? 0 ),
					'type' => (string) ( $attributes['type'] ?? '' ),
				)
			),
			static fn( array|string $attributes ): string => $shortcode()->render( $attributes ),
			fn( bool $table ): array => array(
				'styles' => array_merge( $this->assets->stylesheets( false ), $table ? array( $this->assets->table_stylesheet() ) : array() ),
				'script' => $this->assets->phone_script(),
				'root'   => $this->assets->head_css(),
			)
		);
	}

	public function test_no_global_post_is_needed(): void {
		$product = $this->kit->product( 'Boots' );

		$answer = $this->renderer()->render( array( 'productId' => $product ), 0, true );

		$this->assertIsArray( $answer );
		$this->assertSame( array( 'html', 'styles', 'script', 'root', 'shortcode', 'edit_url' ), array_keys( $answer ) );
		$this->assertSame( "BOX-6 affibloom-anchor-id-{$product}-1 Boots", $answer['html'] );
		$this->assertSame( "[affibloom id=\"{$product}\"]", $answer['shortcode'] );
		$this->assertMatchesRegularExpression( '#^https://site.test/assets/front/box.css\?ver=\d+$#', $answer['styles'][0] );
		$this->assertCount( 1, $answer['styles'] );
		$this->assertMatchesRegularExpression( '#^https://site.test/assets/front/box-layout.js\?ver=\d+$#', $answer['script'] );
		$this->assertSame( $this->assets->head_css(), $answer['root'] );
		$this->assertArrayNotHasKey( 'post', $GLOBALS );
		$this->assertSame( array( 0 ), array_unique( $this->seen ) );
	}

	public function test_a_table_adds_its_stylesheet_to_the_frame(): void {
		$answer = $this->renderer()->render_text( '[affibloom type="table" id="9"]', 0, false );

		// The table is gone: the shortcode draws nothing, the frame still comes.
		$this->assertSame( '', $answer['html'] );
		$this->assertCount( 2, $answer['styles'] );
		$this->assertMatchesRegularExpression( '#/table.css\?ver=\d+$#', $answer['styles'][1] );
	}

	public function test_a_link_kind_renders_from_shortcode_text(): void {
		$product = $this->kit->product( 'Boots' );

		$answer = $this->renderer()->render_text( "  [affibloom type=\"link\" id=\"{$product}\" label=\"Buy\"]  ", 0, true );

		$this->assertIsArray( $answer );
		$this->assertSame( "LINK affibloom-anchor-id-{$product}-1 Boots", $answer['html'] );
		$this->assertSame( "[affibloom type=\"link\" id=\"{$product}\" label=\"Buy\"]", $answer['shortcode'] );
		$this->assertSame( '', $answer['edit_url'] );
		$this->assertCount( 1, $answer['styles'] );
	}

	public function test_text_the_block_holds_whole_goes_through_the_block_and_text_it_would_lose_through_the_shortcode(): void {
		$product = $this->kit->product( 'Boots' );
		$calls   = array();
		$codec   = new ShortcodeCodec( $this->groups );
		$render  = new DisplayRenderer(
			$codec,
			static function ( array $attributes ) use ( &$calls ): string {
				$calls[] = 'block';
				return 'B';
			},
			static function ( array|string $attributes ) use ( &$calls ): string {
				$calls[] = 'shortcode';
				return 'S';
			}
		);
		Functions\when( 'get_the_ID' )->justReturn( 0 );

		$whole = $render->render_text( "[affibloom id=\"{$product}\" badge=\"Best\"]", 0, false );
		$lost  = $render->render_text( "[affibloom id=\"{$product}\" rating=\"4.5\"]", 0, false );
		$gone  = $render->render_text( '[affibloom type="grid" group="no-such-group"]', 0, false );

		$this->assertSame( array( 'B', 'S', 'S' ), array( $whole['html'], $lost['html'], $gone['html'] ) );
		$this->assertSame( array( 'block', 'shortcode', 'shortcode' ), $calls );
		$this->assertSame( array( '', '', '' ), array( $whole['root'], $whole['script'], $lost['script'] ) );
	}

	public function test_text_that_is_not_one_shortcode_and_attributes_that_name_nothing_are_null(): void {
		$renderer = $this->renderer();

		foreach ( array( '', 'hello', '[other id="1"]', '[affibloom id="1"] and more' ) as $text ) {
			$this->assertNull( $renderer->render_text( $text, 0, true ), $text );
		}
		foreach ( array(
			array(),
			array( 'type' => 'grid' ),
			array(
				'type'      => 'link',
				'productId' => 4,
			),
			array( 'productId' => 0 ),
		) as $attributes ) {
			$this->assertNull( $renderer->render( $attributes, 0, true ), json_encode( $attributes ) );
		}
	}

	public function test_a_post_id_draws_inside_that_post_and_puts_the_global_back(): void {
		$product         = $this->kit->product( 'Boots' );
		$before          = (object) array( 'ID' => 55 );
		$GLOBALS['post'] = $before;

		$this->renderer()->render( array( 'productId' => $product ), 7, true );
		$this->assertSame( $before, $GLOBALS['post'] );
		$this->assertSame( array( 7 ), array_unique( $this->seen ) );

		unset( $GLOBALS['post'] );
		$this->renderer()->render_text( "[affibloom type=\"link\" id=\"{$product}\"]", 9, true );
		$this->assertArrayNotHasKey( 'post', $GLOBALS );
		$this->assertContains( 9, $this->seen );
	}

	public function test_the_global_post_is_put_back_when_the_draw_throws(): void {
		$before          = (object) array( 'ID' => 55 );
		$GLOBALS['post'] = $before;
		$renderer        = new DisplayRenderer(
			new ShortcodeCodec( $this->groups ),
			static function ( array $attributes ): string {
				throw new RuntimeException( 'boom' );
			}
		);

		try {
			$renderer->render( array( 'productId' => 4 ), 7, true );
			$this->fail( 'The draw should have thrown.' );
		} catch ( RuntimeException $thrown ) {
			$this->assertSame( 'boom', $thrown->getMessage() );
		}

		$this->assertSame( $before, $GLOBALS['post'] );
	}

	public function test_two_renders_in_a_row_print_the_same(): void {
		$product  = $this->kit->product( 'Boots' );
		$renderer = $this->renderer();

		$first  = $renderer->render_text( "[affibloom id=\"{$product}\"]", 0, true );
		$second = $renderer->render_text( "[affibloom id=\"{$product}\"]", 0, true );
		$block  = $renderer->render( array( 'productId' => $product ), 0, true );

		$this->assertSame( $first, $second );
		$this->assertSame( "BOX-6 affibloom-anchor-id-{$product}-1 Boots", $first['html'] );
		$this->assertSame( $first['html'], $block['html'] );
	}

	public function test_the_pages_own_count_would_move_a_shared_shortcode_and_the_isolated_one_leaves_it_alone(): void {
		$product = $this->kit->product( 'Boots' );
		$page    = $this->fresh_shortcode();
		$page->render( array( 'id' => (string) $product ) );

		// Drawing through the page's own shortcode would number the agent's box 2 and move the page's next one to 3.
		$shared = $this->renderer( $page )->render_text( "[affibloom id=\"{$product}\"]", 0, true );
		$this->assertSame( "BOX-6 affibloom-anchor-id-{$product}-2 Boots", $shared['html'] );

		// The ability's renderer draws through its own: always the first, and the page's next box is the second.
		$page_two = $this->fresh_shortcode();
		$page_two->render( array( 'id' => (string) $product ) );
		$isolated = $this->renderer()->render_text( "[affibloom id=\"{$product}\"]", 0, true );
		$this->assertSame( "BOX-6 affibloom-anchor-id-{$product}-1 Boots", $isolated['html'] );
		$this->assertSame( "BOX-6 affibloom-anchor-id-{$product}-2 Boots", $page_two->render( array( 'id' => (string) $product ) ) );
	}

	public function test_edit_url_follows_the_kind_and_the_permission(): void {
		$product  = $this->kit->product( 'Boots' );
		$renderer = $this->renderer();

		$this->assertSame( "https://site.test/wp-admin/admin.php?page=affibloom-product&id={$product}", $renderer->render( array( 'productId' => $product ), 0, true )['edit_url'] );
		$this->assertSame( '', $renderer->render( array( 'productId' => $product ), 0, false )['edit_url'] );
		$this->assertSame( "https://site.test/wp-admin/admin.php?page=affibloom-product&id={$product}", $renderer->render_text( "[affibloom id=\"{$product}\"]", 0, true )['edit_url'] );
		$this->assertSame( '', $renderer->render_text( "[affibloom type=\"button\" id=\"{$product}\"]", 0, false )['edit_url'] );
	}

	public function test_a_display_the_block_would_lose_an_attribute_of_still_has_its_edit_url(): void {
		$product  = $this->kit->product( 'Boots' );
		$renderer = $this->renderer();
		$url      = "https://site.test/wp-admin/admin.php?page=affibloom-product&id={$product}";

		$this->assertSame( $url, $renderer->render_text( "[affibloom id=\"{$product}\" tracking_id=\"me-20\"]", 0, true )['edit_url'] );
		$this->assertSame( '', $renderer->render_text( "[affibloom id=\"{$product}\" tracking_id=\"me-20\"]", 0, false )['edit_url'] );
		$this->assertSame( '', $renderer->render_text( "[affibloom type=\"link\" id=\"{$product}\" tracking_id=\"me-20\"]", 0, true )['edit_url'] );
	}
}
