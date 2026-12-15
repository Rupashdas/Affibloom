<?php
namespace Affibloom\Tests\Unit\Infrastructure\Html;

use Affibloom\Domain\LinkIndex\DisplayCandidate;
use Affibloom\Domain\LinkIndex\LinkCandidate;
use Affibloom\Infrastructure\Html\WpLinkScanner;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

/**
 * The anchors the index keeps (F21 R24, R25; Task 35A), read with WordPress's own HTML API and block parser, loaded
 * from this site's wp-includes (they need no other part of WordPress).
 */
final class WpLinkScannerTest extends TestCase {

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$includes = affibloom_test_wp_includes();
		if ( null === $includes ) {
			self::markTestSkipped( 'WordPress\'s HTML and block parsers are read from the install the plugin sits in, or from WP_ROOT.' );
		}
		if ( ! class_exists( \WP_HTML_Tag_Processor::class, false ) ) {
			require_once $includes . 'class-wp-token-map.php';
			foreach ( array( 'html5-named-character-references', 'class-wp-html-attribute-token', 'class-wp-html-span', 'class-wp-html-text-replacement', 'class-wp-html-decoder', 'class-wp-html-tag-processor' ) as $file ) {
				require_once $includes . 'html-api/' . $file . '.php';
			}
		}
		if ( ! class_exists( \WP_Block_Parser::class, false ) ) {
			// WP_Block_Processor is newer than the parser and does the parsing where it is there, so take what the
			// install has rather than a fixed list, which would break on the version that does not carry one of them.
			foreach ( array( 'class-wp-block-parser-block', 'class-wp-block-parser-frame', 'class-wp-block-processor', 'class-wp-block-parser' ) as $file ) {
				if ( is_file( $includes . $file . '.php' ) ) {
					require_once $includes . $file . '.php';
				}
			}
		}
	}

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'parse_blocks' )->alias( static fn( string $html ): array => ( new \WP_Block_Parser() )->parse( $html ) );
		Functions\when( '_doing_it_wrong' )->justReturn( null );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		// WordPress's parser keeps quoted values; enough for these attributes.
		Functions\when( 'shortcode_parse_atts' )->alias(
			static function ( string $text ): array {
				preg_match_all( '/(\w+)="([^"]*)"/', $text, $pairs, PREG_SET_ORDER );
				return array_column( $pairs, 2, 1 );
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/** @return list<string> */
	private static function hrefs( string $html ): array {
		return array_map( static fn( LinkCandidate $link ): string => $link->href, ( new WpLinkScanner() )->scan( $html ) );
	}

	public function test_an_anchor_gives_its_attributes_text_and_image(): void {
		$links = ( new WpLinkScanner() )->scan( '<p><a href=" https://a.test/?x=1&amp;y=2 " rel="nofollow" target="_blank">Buy <b>now</b></a> <a href="https://b.test"><img src="i.jpg"></a></p>' );

		self::assertEquals(
			array(
				new LinkCandidate( 'https://a.test/?x=1&y=2', 'nofollow', '_blank', false, 'Buy now' ),
				new LinkCandidate( 'https://b.test', '', '', true, '' ),
			),
			$links
		);
	}

	public function test_hrefs_lasso_skips_are_skipped(): void {
		self::assertSame( array( 'https://kept.test' ), self::hrefs( '<a href="#x">a</a><a href="[c]">b</a><a href="MAILTO:a@b.c">c</a><a href="tel:1">d</a><a href="">e</a><a>f</a><a href="https://kept.test">g</a>' ) );
	}

	public function test_ignored_anchor_classes_and_ancestors_are_skipped(): void {
		$html = '<a class="x affibloom-scan-ignore" href="https://1.test">1</a>'
			. '<div class="schema-faq-section"><p><a href="https://2.test">2</a></p></div>'
			. '<a href="https://3.test">3</a>';

		self::assertSame( array( 'https://3.test' ), self::hrefs( $html ) );
	}

	public function test_ignored_blocks_are_left_out_whole_and_nested_blocks_kept(): void {
		$html = '<!-- wp:rank-math/faq-block --><div><a href="https://faq.test">F</a></div><!-- /wp:rank-math/faq-block -->'
			. '<!-- wp:group --><div><!-- wp:paragraph --><p><a href="https://inner.test">I</a></p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '<p><a href="https://free.test">F</a></p>';

		self::assertSame( array( 'https://inner.test', 'https://free.test' ), self::hrefs( $html ) );
	}

	public function test_content_without_an_anchor_is_not_parsed(): void {
		self::assertSame( array(), self::hrefs( '<!-- wp:paragraph --><p>No links.</p><!-- /wp:paragraph -->' ) );
	}

	public function test_displays_are_the_box_blocks_then_the_shortcodes_outside_ignored_blocks(): void {
		$html = '<!-- wp:affibloom/product-box {"type":"image","productId":5} /-->'
			. '<!-- wp:paragraph --><p>[affibloom id="5" type="button"] [affibloom group="shoes" type="list"] [affibloom slug="a-b"] [affibloomx]</p><!-- /wp:paragraph -->'
			. '<!-- wp:rank-math/faq-block --><div>[affibloom id="9"]</div><!-- /wp:rank-math/faq-block -->';

		$found = array_map( static fn( DisplayCandidate $d ): array => array( $d->display_type, $d->product_id, $d->product_slug, $d->group_slug ), ( new WpLinkScanner() )->displays( $html ) );

		self::assertSame(
			array(
				array( 'Image', 5, '', '' ),
				array( 'Button', 5, '', '' ),
				array( 'List', 0, '', 'shoes' ),
				array( 'Single', 0, 'a-b', '' ),
			),
			$found
		);
		self::assertSame( 'affibloom/product-box {"type":"image","productId":5,"groupId":0}', ( new WpLinkScanner() )->displays( $html )[0]->markup );
	}

	/**
	 * Staging audit 2026-11-30: a comparison table, as a block or a shortcode, is a Table display naming its table, never
	 * a product (its `id` is the table's), so its products can be counted (Lasso's map rows).
	 */
	public function test_a_table_block_or_shortcode_is_a_table_display_naming_its_table(): void {
		$html = '<!-- wp:affibloom/product-box {"type":"table","tableId":15415} /-->'
			. '<!-- wp:paragraph --><p>[affibloom type="table" id="15416"]</p><!-- /wp:paragraph -->';

		$found = array_map( static fn( DisplayCandidate $d ): array => array( $d->display_type, $d->product_id, $d->table_id ), ( new WpLinkScanner() )->displays( $html ) );

		self::assertSame( array( array( 'Table', 0, 15415 ), array( 'Table', 0, 15416 ) ), $found );
		self::assertSame( 'affibloom/product-box {"type":"table","productId":0,"groupId":0,"tableId":15415}', ( new WpLinkScanner() )->displays( $html )[0]->markup );
	}

	public function test_sitestripe_images_and_iframes_are_links_only_with_the_setting_on(): void {
		$html = '<p><img src="https://ws-na.amazon-adsystem.com/widgets/q?ASIN=B0F21TEST1&tag=t-20"></p><iframe src="https://ws-na.amazon-adsystem.com/widgets/q?asins=B0F21TEST1"></iframe><img src="https://example.com/x.jpg">';
		$on   = new WpLinkScanner( new InMemorySettingsRepository( array( 'scan_sitestripe_in_post_content' => true ) ) );

		self::assertSame( array( LinkCandidate::SITESTRIPE_IMAGE, LinkCandidate::SITESTRIPE_IFRAME ), array_map( static fn( LinkCandidate $link ): string => $link->kind, $on->scan( $html ) ) );
		self::assertSame( array(), ( new WpLinkScanner( new InMemorySettingsRepository() ) )->scan( $html ) );
	}

	/** F21 R30 (Task 35J): a dynamic Kadence button's link and a testimonial's content are links; a saved anchor is not counted twice. */
	public function test_kadence_buttons_and_testimonials_are_scanned_from_their_attributes(): void {
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		$html = '<!-- wp:kadence/singlebtn {"link":"https://www.example.com/shoe","target":"_blank","noFollow":true,"sponsored":true,"text":"Buy"} /-->'
			. '<!-- wp:kadence/singlebtn {"link":"https://www.example.com/saved"} --><a class="kb-button" href="https://www.example.com/saved">Saved</a><!-- /wp:kadence/singlebtn -->'
			. '<!-- wp:kadence/testimonial {"content":"Loved \u003ca href=\u0022https://www.example.com/review\u0022\u003eit\u003c/a\u003e"} /-->';

		$links = ( new WpLinkScanner() )->scan( $html );

		self::assertSame( array( 'https://www.example.com/saved', 'https://www.example.com/shoe', 'https://www.example.com/review' ), array_map( static fn( LinkCandidate $link ): string => $link->href, $links ) );
		self::assertSame( 'nofollow sponsored', $links[1]->rel );
		self::assertSame( '_blank', $links[1]->target );
	}
}
