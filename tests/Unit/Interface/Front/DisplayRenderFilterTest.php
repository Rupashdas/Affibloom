<?php
namespace Affibloom\Tests\Unit\Interface\Front;

use Affibloom\Application\LinkIndex\RenderedLinks;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Domain\LinkIndex\LocationKey;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Front\DisplayRenderFilter;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * F21 N2 (Task 35J), pinned in Task AG21: a SiteStripe embed the index ties to a product is drawn from that product at
 * render time, when "SiteStripe scan" is on.
 */
final class DisplayRenderFilterTest extends TestCase {

	private const IFRAME_SRC = 'https://ws-na.amazon-adsystem.com/widgets/q?ServiceVersion=20070822&asins=B0TEST1234';
	private const IMAGE_SRC  = 'https://ws-na.amazon-adsystem.com/widgets/q?_encoding=UTF8&asin=B0TEST1234';

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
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
	}

	/**
	 * @param array<string, mixed> $settings The settings to change.
	 * @return array{0: DisplayRenderFilter, 1: Product}
	 */
	private function filter( string $src, array $settings = array( 'scan_sitestripe_in_post_content' => true ) ): array {
		Functions\when( 'get_the_ID' )->justReturn( 5 );
		Functions\when( 'wp_has_noncharacters' )->justReturn( false );
		Functions\when( 'esc_attr' )->alias( 'htmlspecialchars' );
		Functions\when( 'wp_kses_uri_attributes' )->justReturn( array( 'href', 'src' ) );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'do_shortcode' )->alias( static fn( string $text ): string => '<drawn>' . $text . '</drawn>' );
		$products = new InMemoryProductRepository();
		$product  = $products->save( Product::draft( 'Shoe', AffiliateUrl::from_string( 'https://www.example.com/shoe' ), Settings::from_array( array() ) )->with( array( 'image_url' => 'https://img.test/shoe.jpg' ) ) );
		$rows     = new InMemoryLinkLocations();
		$rows->replace_host( 5, array( new LinkLocation( host_id: 5, host_url: '', source: 'content', occurrence: 1, product_id: (int) $product->id, link_type: 'product', display_type: 'Text', url: $src, url_md5: LocationKey::md5( $src ) ) ) );

		return array( new DisplayRenderFilter( new RenderedLinks( $rows, $products ), new InMemorySettingsRepository( $settings ) ), $product );
	}

	public function test_a_sitestripe_image_becomes_a_box(): void {
		[ $filter, $product ] = $this->filter( self::IMAGE_SRC );

		$html = $filter->content( '<p>Hi</p><img src="' . self::IMAGE_SRC . '" alt="x">' );

		self::assertStringContainsString( 'src="https://img.test/shoe.jpg"', $html );
		self::assertStringNotContainsString( 'amazon-adsystem.com', $html );
		self::assertNotNull( $product->id );
	}

	public function test_a_sitestripe_iframe_becomes_a_shortcode(): void {
		[ $filter, $product ] = $this->filter( self::IFRAME_SRC );

		$html = $filter->content( '<p>Hi</p><iframe src="' . self::IFRAME_SRC . '"></iframe>' );

		self::assertSame( '<p>Hi</p><drawn>[affibloom id="' . $product->id . '" sitestripe="true"]</drawn>', $html );
	}

	public function test_the_setting_turns_it_off(): void {
		[ $filter ] = $this->filter( self::IFRAME_SRC, array( 'scan_sitestripe_in_post_content' => false ) );
		$content    = '<iframe src="' . self::IFRAME_SRC . '"></iframe>';

		self::assertSame( $content, $filter->content( $content ) );
	}

	/**
	 * 1.1.1: a stored picture address that is not http or https never becomes an image's source.
	 */
	public function test_an_image_address_with_another_protocol_leaves_the_embed(): void {
		[ $filter ] = $this->filter( self::IMAGE_SRC );
		Functions\when( 'esc_url_raw' )->alias(
			static function ( string $url, array $protocols ): string {
				self::assertSame( array( 'http', 'https' ), $protocols );
				return '';
			}
		);
		$content = '<img src="' . self::IMAGE_SRC . '" alt="x">';

		self::assertSame( $content, $filter->content( $content ) );
	}
}
