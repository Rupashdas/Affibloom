<?php
namespace Affibloom\Tests\Unit\Interface\Preview;

use Affibloom\Application\LinkIndex\RenderedLinks;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Domain\LinkIndex\LocationKey;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Infrastructure\WordPress\BoxDetector;
use Affibloom\Interface\Front\ClickScript;
use Affibloom\Interface\Front\DisplayRenderFilter;
use Affibloom\Interface\Front\LinkAttributesFilter;
use Affibloom\Interface\Preview\PostLinkInspector;
use Affibloom\Interface\PublicLinks;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG21: a post's links as readers get them, without drawing anything.
 */
final class PostLinkInspectorTest extends TestCase {

	private const SHOE      = 'https://www.example.com/shoe';
	private const CLOAKED   = 'https://site.test/go/shoe/';
	private const SITESTRIP = 'https://ws-na.amazon-adsystem.com/widgets/q?ServiceVersion=20070822&asins=B0TEST1234';

	private string $content = '';

	private InMemoryProductRepository $products;

	private InMemoryLinkLocations $rows;

	private Product $shoe;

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

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		Functions\when( 'wp_has_noncharacters' )->justReturn( false );
		Functions\when( 'esc_attr' )->alias( 'htmlspecialchars' );
		Functions\when( 'wp_kses_uri_attributes' )->justReturn( array( 'href', 'src' ) );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_post_field' )->alias( fn(): string => $this->content );
		$this->products = new InMemoryProductRepository();
		$this->rows     = new InMemoryLinkLocations();
		$this->shoe     = $this->products->save( Product::draft( 'Shoe', AffiliateUrl::from_string( self::SHOE ), Settings::from_array( array() ) )->with( array( 'image_url' => 'https://img.test/shoe.jpg' ) ) );
	}

	private function row( string $url, int $product, string $original = '' ): LinkLocation {
		return new LinkLocation( host_id: 5, host_url: '', source: 'content', occurrence: 1, product_id: $product, link_type: 'product', display_type: 'Text', url: $url, url_md5: LocationKey::md5( $url ), original_url: $original, use_original: '' !== $original );
	}

	/** @param array<string, mixed> $settings Settings to change. */
	private function inspector( array $settings = array() ): PostLinkInspector {
		$repository = new InMemorySettingsRepository( $settings );
		$rendered   = new RenderedLinks( $this->rows, $this->products );
		$public     = new PublicLinks( $repository );

		return new PostLinkInspector( new LinkAttributesFilter( $rendered, $public ), new DisplayRenderFilter( $rendered, $repository ), new ClickScript( 'https://site.test/p/', '1', $repository ), new BoxDetector(), $public, $repository );
	}

	public function test_each_link_answers_what_a_reader_gets(): void {
		$turned        = 'https://www.example.com/turned';
		$this->content = '<p><a href="' . self::SHOE . '">Shoe</a> <a href="https://other.test/x" target="_blank" rel="noreferrer">Other</a> <a href="' . self::CLOAKED . '">Back</a></p>';
		$this->rows->replace_host(
			5,
			array(
				$this->row( self::SHOE, (int) $this->shoe->id ),
				$this->row( self::CLOAKED, 0, $turned ),
			)
		);

		$answer = $this->inspector()->inspect( 5 );

		$this->assertCount( 3, $answer['links'] );
		[ $tied, $plain, $back ] = $answer['links'];
		$this->assertSame( 'https://site.test/shoe/', $tied['href'] );
		$this->assertSame( (int) $this->shoe->id, $tied['product'] );
		$this->assertSame( self::SHOE, $tied['original_url'] );
		$this->assertTrue( $tied['cloaked'] );
		$this->assertSame( '_blank', $tied['target'] );
		$this->assertStringContainsString( 'noopener', $tied['rel'] );
		$this->assertSame( array( 'https://other.test/x', 'noopener', '_blank', 0, '', false ), array( $plain['href'], $plain['rel'], $plain['target'], $plain['product'], $plain['original_url'], $plain['cloaked'] ) );
		$this->assertSame( array( $turned, 0, self::CLOAKED, false ), array( $back['href'], $back['product'], $back['original_url'], $back['cloaked'] ) );
		$this->assertFalse( $answer['truncated'] );
		$this->assertSame( 3, $answer['total_links'] );
	}

	public function test_a_sitestripe_embed_is_reported_and_not_drawn(): void {
		Functions\expect( 'do_shortcode' )->never();
		$this->content = '<iframe src="' . self::SITESTRIP . '"></iframe>';
		$this->rows->replace_host( 5, array( $this->row( self::SITESTRIP, (int) $this->shoe->id ) ) );

		$answer = $this->inspector( array( 'scan_sitestripe_in_post_content' => true ) )->inspect( 5 );

		$this->assertSame(
			array(
				array(
					'from' => self::SITESTRIP,
					'to'   => '[affibloom id="' . $this->shoe->id . '" sitestripe="true"]',
				),
			),
			$answer['sitestripe']
		);
	}

	public function test_a_sitestripe_image_reports_the_products_image(): void {
		$this->content = '<img src="' . self::SITESTRIP . '">';
		$this->rows->replace_host( 5, array( $this->row( self::SITESTRIP, (int) $this->shoe->id ) ) );

		$answer = $this->inspector( array( 'scan_sitestripe_in_post_content' => true ) )->inspect( 5 );

		$this->assertSame(
			array(
				array(
					'from' => self::SITESTRIP,
					'to'   => 'https://img.test/shoe.jpg',
				),
			),
			$answer['sitestripe']
		);
	}

	public function test_the_sitestripe_setting_off_reports_none(): void {
		$this->content = '<iframe src="' . self::SITESTRIP . '"></iframe>';
		$this->rows->replace_host( 5, array( $this->row( self::SITESTRIP, (int) $this->shoe->id ) ) );

		$this->assertSame( array(), $this->inspector( array( 'scan_sitestripe_in_post_content' => false ) )->inspect( 5 )['sitestripe'] );
	}

	public function test_the_box_css_and_the_click_script_follow_the_content(): void {
		$this->content = '<p>[affibloom id="1"]</p>';
		$box           = $this->inspector()->inspect( 5 );
		$this->assertTrue( $box['box_css'] );
		$this->assertTrue( $box['click_script'] );

		$this->content = '<p><a href="https://other.test/">x</a></p>';
		$plain         = $this->inspector()->inspect( 5 );
		$this->assertFalse( $plain['box_css'] );
		$this->assertFalse( $plain['click_script'] );

		$this->content = '<p><a href="' . self::SHOE . '">Shoe</a></p>';
		$this->rows->replace_host( 5, array( $this->row( self::SHOE, (int) $this->shoe->id ) ) );
		$tied = $this->inspector()->inspect( 5 );
		$this->assertFalse( $tied['box_css'] );
		$this->assertTrue( $tied['click_script'], 'A tied link is stamped with its product, which asks for the script.' );
	}

	public function test_a_tied_sitestripe_embed_is_a_box_for_readers_so_the_assets_load(): void {
		$this->content = '<p>Intro</p><iframe src="' . self::SITESTRIP . '"></iframe>';
		$this->rows->replace_host( 5, array( $this->row( self::SITESTRIP, (int) $this->shoe->id ) ) );

		$on  = $this->inspector( array( 'scan_sitestripe_in_post_content' => true ) )->inspect( 5 );
		$off = $this->inspector( array( 'scan_sitestripe_in_post_content' => false ) )->inspect( 5 );

		$this->assertTrue( $on['box_css'], 'The embed is drawn as a box, which asks for the stylesheet.' );
		$this->assertTrue( $on['click_script'], 'The box asks for the click script.' );
		$this->assertFalse( $off['box_css'], 'With the scan off the iframe stays an iframe.' );
		$this->assertFalse( $off['click_script'] );
	}

	public function test_the_box_css_loads_on_every_page_with_smart_css_loading_off(): void {
		$this->content = '<p><a href="https://other.test/">x</a></p>';

		$this->assertTrue( $this->inspector( array( 'smart_css' => false ) )->inspect( 5 )['box_css'] );
		$this->assertFalse( $this->inspector( array( 'smart_css' => true ) )->inspect( 5 )['box_css'] );
	}

	public function test_the_click_script_is_off_when_tracking_is_off(): void {
		$this->content = '<p>[affibloom id="1"]</p>';

		$this->assertFalse( $this->inspector( array( 'click_tracking' => false ) )->inspect( 5 )['click_script'] );
	}

	public function test_the_links_are_capped_and_the_answer_says_so(): void {
		$this->content = str_repeat( '<a href="https://other.test/x">x</a>', PostLinkInspector::MAX_LINKS + 1 );

		$answer = $this->inspector()->inspect( 5 );

		$this->assertCount( PostLinkInspector::MAX_LINKS, $answer['links'] );
		$this->assertTrue( $answer['truncated'] );
		$this->assertSame( PostLinkInspector::MAX_LINKS + 1, $answer['total_links'] );
	}

	/**
	 * Inspecting hooks nothing, draws nothing, enqueues nothing, writes nothing and asks nobody.
	 */
	public function test_nothing_is_hooked_enqueued_written_or_fetched(): void {
		foreach ( array( 'add_filter', 'remove_filter', 'add_action', 'do_shortcode', 'wp_enqueue_script', 'wp_enqueue_style', 'wp_add_inline_script', 'wp_add_inline_style', 'update_option', 'add_option', 'delete_option', 'update_post_meta', 'add_post_meta', 'delete_post_meta', 'set_transient', 'wp_insert_post', 'wp_update_post', 'wp_remote_get', 'wp_remote_post', 'wp_safe_remote_get', 'wp_remote_request', 'get_the_ID', 'apply_filters_ref_array' ) as $name ) {
			Functions\expect( $name )->never();
		}
		$this->content = '<p><a href="' . self::SHOE . '">Shoe</a>[affibloom id="1"]</p><iframe src="' . self::SITESTRIP . '"></iframe>';
		$this->rows->replace_host( 5, array( $this->row( self::SHOE, (int) $this->shoe->id ), $this->row( self::SITESTRIP, (int) $this->shoe->id ) ) );
		$had = array_key_exists( 'post', $GLOBALS );

		$this->inspector( array( 'scan_sitestripe_in_post_content' => true ) )->inspect( 5 );

		$this->assertSame( $had, array_key_exists( 'post', $GLOBALS ), 'The global post is not touched.' );
	}

	public function test_a_post_with_no_content_answers_empty_lists(): void {
		$this->content = '';

		$this->assertSame(
			array(
				'links'        => array(),
				'sitestripe'   => array(),
				'box_css'      => false,
				'click_script' => false,
				'total_links'  => 0,
				'truncated'    => false,
			),
			$this->inspector()->inspect( 5 )
		);
	}

	public function test_the_ceiling_is_five_hundred_for_links_and_for_conversions(): void {
		$this->assertSame( 500, PostLinkInspector::MAX_LINKS );

		$this->content = str_repeat( '<a href="https://other.test/x">x</a>', 500 );
		$exact         = $this->inspector()->inspect( 5 );
		$this->assertCount( 500, $exact['links'] );
		$this->assertFalse( $exact['truncated'], 'Exactly five hundred is not cut.' );

		$this->content = '';
		$rows          = array();
		for ( $i = 0; $i < 501; $i++ ) {
			$url            = self::SITESTRIP . $i;
			$this->content .= '<iframe src="' . $url . '"></iframe>';
			$rows[]         = $this->row( $url, (int) $this->shoe->id );
		}
		$this->rows->replace_host( 5, $rows );

		$answer = $this->inspector( array( 'scan_sitestripe_in_post_content' => true ) )->inspect( 5 );

		$this->assertCount( 500, $answer['sitestripe'] );
		$this->assertTrue( $answer['truncated'], 'Cut conversions are said to be cut.' );
	}

	public function test_without_a_prefix_only_a_tied_link_is_cloaked(): void {
		$this->content = '<p><a href="https://site.test/about/">About</a></p>';

		$answer = $this->inspector( array( 'link_prefix' => '' ) )->inspect( 5 );

		$this->assertFalse( $answer['links'][0]['cloaked'], 'A page on this site is not a cloaked address.' );
	}
}
