<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Domain\LinkIndex\DisplayType;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Interface\Rest\LocationPreviewController;
use Affibloom\Tests\Unit\Fakes\LocationPreviewKit;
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
		LocationPreviewKit::stub();
	}

	/**
	 * @param array<string, string> $sources What the host post holds, by source (none: the content is gone).
	 */
	private function controller( callable $can_read, ?LinkLocation $row = null, array $sources = array() ): LocationPreviewController {
		return new LocationPreviewController( LocationPreviewKit::builder( $can_read, $row, $sources ) );
	}

	/** A text link in host 7's content. */
	private static function link( string $anchor = 'this' ): LinkLocation {
		return new LinkLocation( host_id: 7, host_url: 'https://site.test/?p=7', source: 'content', occurrence: 1, product_id: 5, link_type: 'product', display_type: DisplayType::TEXT, url: 'https://x.test/a', url_md5: md5( 'a' ), anchor_text: $anchor );
	}

	/** The link tests need WordPress's HTML parser; read from the install the plugin sits in, or from WP_ROOT. */
	private static function use_the_tag_processor(): void {
		$includes = affibloom_test_wp_includes();
		if ( null === $includes ) {
			self::markTestSkipped( 'WordPress\'s HTML parser is read from the install the plugin sits in, or from WP_ROOT.' );
		}
		if ( ! class_exists( \WP_HTML_Tag_Processor::class, false ) ) {
			require_once $includes . 'class-wp-token-map.php';
			foreach ( array( 'html5-named-character-references', 'class-wp-html-attribute-token', 'class-wp-html-span', 'class-wp-html-text-replacement', 'class-wp-html-decoder', 'class-wp-html-tag-processor' ) as $file ) {
				require_once $includes . 'html-api/' . $file . '.php';
			}
		}
		Functions\when( 'wp_has_noncharacters' )->justReturn( false );
		Functions\when( 'esc_attr' )->alias( 'htmlspecialchars' );
		Functions\when( 'wp_kses_uri_attributes' )->justReturn( array( 'href', 'src' ) );
	}

	public function test_a_link_shows_its_paragraph_with_links_opening_in_a_new_tab(): void {
		self::use_the_tag_processor();
		$answer = $this->controller( static fn( int $post ): bool => true, self::link(), array( 'content' => '<p>Read <a href="https://x.test/a">this</a> and <a href="https://x.test/b">that</a> today</p>' ) )->preview( new WP_REST_Request( array( 'id' => 1 ) ) );

		$this->assertSame( array( 'kind', 'host', 'html' ), array_keys( $answer->get_data() ) );
		$this->assertSame( 'link', $answer->get_data()['kind'] );
		$this->assertSame( 'Secret draft', $answer->get_data()['host'] );
		$this->assertSame(
			'Read <a rel="noopener noreferrer" target="_blank" href="https://x.test/a" class="affibloom-preview__hit">this</a> and <a rel="noopener noreferrer" target="_blank" href="https://x.test/b">that</a> today',
			$answer->get_data()['html']
		);
	}

	public function test_a_link_the_content_no_longer_holds_is_rebuilt_from_the_row(): void {
		self::use_the_tag_processor();
		$answer = $this->controller( static fn( int $post ): bool => true, self::link( 'this & that' ) )->preview( new WP_REST_Request( array( 'id' => 1 ) ) );

		$this->assertSame( '<a rel="noopener noreferrer" target="_blank" class="affibloom-preview__hit" href="https://x.test/a">this &amp; that</a>', $answer->get_data()['html'] );
	}

	public function test_disallowed_tags_are_stripped(): void {
		self::use_the_tag_processor();
		$kept = array();
		Functions\when( 'wp_kses' )->alias(
			static function ( string $html, array $allowed ) use ( &$kept ): string {
				$kept = array_map( static fn( $attributes ): array => array_keys( $attributes ), $allowed );
				return strip_tags( $html, '<' . implode( '><', array_keys( $allowed ) ) . '>' );
			}
		);
		$content = '<p>Read <script>alert(1)</script><img src="x"> <a href="https://x.test/a">this</a> <strong>now</strong></p>';

		$answer = $this->controller( static fn( int $post ): bool => true, self::link(), array( 'content' => $content ) )->preview( new WP_REST_Request( array( 'id' => 1 ) ) );

		$this->assertSame(
			array(
				'a'      => array( 'href', 'class', 'title' ),
				'strong' => array(),
				'b'      => array(),
				'em'     => array(),
				'i'      => array(),
				'code'   => array(),
				'br'     => array(),
			),
			$kept
		);
		$this->assertStringNotContainsString( '<script', $answer->get_data()['html'] );
		$this->assertStringNotContainsString( '<img', $answer->get_data()['html'] );
		$this->assertStringContainsString( '<strong>now</strong>', $answer->get_data()['html'] );
	}

	public function test_a_display_is_drawn_from_its_markup(): void {
		$drawn = array();
		Functions\when( 'do_shortcode' )->alias(
			static function ( string $markup ) use ( &$drawn ): string {
				$drawn[] = $markup;
				return 'SHORTCODE ' . $markup;
			}
		);
		Functions\when( 'do_blocks' )->alias(
			static function ( string $markup ) use ( &$drawn ): string {
				$drawn[] = $markup;
				return 'BLOCK';
			}
		);
		$display = static fn( string $markup ): LinkLocation => new LinkLocation( 7, 'https://site.test/?p=7', 'content', 0, 5, 'shortcode', 'Single', $markup, md5( $markup ) );
		$answer  = fn( string $markup ) => $this->controller( static fn( int $post ): bool => true, $display( $markup ) )->preview( new WP_REST_Request( array( 'id' => 1 ) ) )->get_data();

		$shortcode = $answer( ' [affibloom id="5"] ' );
		$this->assertSame( array( 'kind', 'host', 'html', 'styles', 'script', 'root' ), array_keys( $shortcode ) );
		$this->assertSame( 'display', $shortcode['kind'] );
		$this->assertSame( 'SHORTCODE [affibloom id="5"]', $shortcode['html'] );
		$this->assertSame( array( 'https://site.test/assets/front/box.css' ), array_map( static fn( string $url ): string => explode( '?', $url )[0], $shortcode['styles'] ) );
		$this->assertStringStartsWith( 'https://site.test/assets/front/box-layout.js?ver=', $shortcode['script'] );

		$this->assertSame( 'BLOCK', $answer( 'affibloom/product-box {"productId":5}' )['html'] );
		$this->assertSame( array( '[affibloom id="5"]', '<!-- wp:affibloom/product-box {"productId":5} /-->' ), $drawn );
		$this->assertSame( '<code>not a &lt;display&gt;</code>', $answer( 'not a <display>' )['html'] );
	}

	public function test_a_gone_row_is_404(): void {
		$answer = $this->controller( static fn( int $post ): bool => true )->preview( new WP_REST_Request( array( 'id' => 99 ) ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_location_not_found', $answer->get_error_code() );
		$this->assertSame( array( 'status' => 404 ), $answer->get_error_data() );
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
