<?php
namespace Affibloom\Tests\Unit\Interface\Editor;

use Affibloom\Interface\Editor\ElementorDisplayWidget;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

require_once dirname( __DIR__, 3 ) . '/stubs/elementor.php';

/**
 * The widget "Affibloom" (F4 R65-R70, Task ED2): the shortcode is its setting and what the page renders; every display
 * type's overrides are its controls, shown for the shortcode's type.
 */
final class ElementorDisplayWidgetTest extends TestCase {

	/** @var array<string, array<string, bool>> */
	private array $allowed = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'wp_kses_allowed_html' )->justReturn( array( 'div' => array( 'class' => true ) ) );
		// wp_kses() is WordPress's; here it hands the markup on, and keeps the list it was given.
		Functions\when( 'wp_kses' )->alias(
			function ( string $html, array $allowed ): string {
				$this->allowed = $allowed;

				return $html;
			}
		);
	}

	public function test_it_is_affibloom_in_the_basic_category(): void {
		$widget = new ElementorDisplayWidget();

		self::assertSame( 'affibloom', $widget->get_name() );
		self::assertSame( 'Affibloom', $widget->get_title() );
		self::assertSame( array( 'basic' ), $widget->get_categories() );
		self::assertContains( 'shortcode', $widget->get_keywords() );
	}

	public function test_its_controls_are_the_shortcode_the_type_and_each_types_overrides(): void {
		$controls = ( new ElementorDisplayWidget() )->get_controls();

		self::assertSame( 'textarea', $controls[ ElementorDisplayWidget::SHORTCODE ]['type'] );
		self::assertSame( 'Enter your shortcode', $controls[ ElementorDisplayWidget::SHORTCODE ]['label'] );
		self::assertSame( 'hidden', $controls[ ElementorDisplayWidget::TYPE ]['type'] );

		// A text field, shown for its type only.
		self::assertSame( 'text', $controls['title_single']['type'] );
		self::assertSame( array( ElementorDisplayWidget::TYPE => 'single' ), $controls['title_single']['condition'] );
		self::assertSame( array( ElementorDisplayWidget::TYPE => 'grid' ), $controls['title_grid']['condition'] );
		self::assertSame( 'Product title', $controls['title_single']['label'] );
		// Toggles are switchers at their defaults: price on unless hidden, a grid's disclosure off unless enabled.
		self::assertSame( 'switcher', $controls['price_single']['type'] );
		self::assertSame( 'yes', $controls['price_single']['default'] );
		self::assertSame( '', $controls['disclosure_grid']['default'] );
		// The description is a text area, as the block's.
		self::assertSame( 'textarea', $controls['description_single']['type'] );
	}

	/** Task 24G: each badge or button text has an icon dropdown of the library, before it; a grid's badge has none. */
	public function test_badge_and_button_texts_have_an_icon_dropdown(): void {
		ElementorDisplayWidget::use_icons(
			static fn(): array => array(
				array(
					'class'   => 'medal-icon',
					'name'    => 'Medal',
					'src'     => '',
					'missing' => false,
				),
			)
		);
		$controls = ( new ElementorDisplayWidget() )->get_controls();
		$names    = array_keys( $controls );

		self::assertSame( 'select', $controls['badge_icon_single']['type'] );
		self::assertSame( 'Icon for Badge', $controls['badge_icon_single']['label'] );
		self::assertSame(
			array(
				''           => 'No icon',
				'medal-icon' => 'Medal',
			),
			$controls['badge_icon_single']['options']
		);
		self::assertSame( array( ElementorDisplayWidget::TYPE => 'single' ), $controls['badge_icon_single']['condition'] );
		self::assertSame( array_search( 'badge_single', $names, true ) - 1, array_search( 'badge_icon_single', $names, true ) );
		self::assertArrayHasKey( 'primary_text_icon_button', $controls );
		self::assertArrayHasKey( 'secondary_text_icon_single', $controls );
		self::assertArrayNotHasKey( 'badge_icon_grid', $controls );
	}

	/**
	 * Task 37A, finding S2: the field is the editor's text, printed on the page; an Author without unfiltered_html
	 * must not get a script onto it, as WordPress keeps one out of their post content.
	 */
	public function test_the_field_is_kept_to_post_html_before_its_shortcodes_run(): void {
		Functions\expect( 'wp_kses_post' )->once()->with( '[affibloom id="7"]<script>alert(1)</script>' )->andReturn( '[affibloom id="7"]alert(1)' );
		Functions\when( 'shortcode_unautop' )->returnArg();
		Functions\expect( 'do_shortcode' )->once()->with( '[affibloom id="7"]alert(1)' )->andReturn( '<div class="affibloom-box">box</div>alert(1)' );
		$widget = new ElementorDisplayWidget( array( 'settings' => array( ElementorDisplayWidget::SHORTCODE => '[affibloom id="7"]<script>alert(1)</script>' ) ) );

		self::assertSame( '<div class="affibloom-box">box</div>alert(1)', $widget->stub_render() );
	}

	public function test_the_page_renders_the_shortcode_and_plain_content_prints_it(): void {
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\expect( 'shortcode_unautop' )->once()->with( '[affibloom id="7"]' )->andReturn( '[affibloom id="7"]' );
		Functions\expect( 'do_shortcode' )->once()->with( '[affibloom id="7"]' )->andReturn( '<div class="affibloom-box">box</div>' );
		$widget = new ElementorDisplayWidget( array( 'settings' => array( ElementorDisplayWidget::SHORTCODE => '[affibloom id="7"]' ) ) );

		self::assertSame( '<div class="affibloom-box">box</div>', $widget->stub_render() );

		ob_start();
		$widget->render_plain_content();
		self::assertSame( '[affibloom id="7"]', ob_get_clean() );
	}

	/** The output is filtered with a list that keeps the box's markup: the copy button, its icon and the data attributes. */
	public function test_the_rendered_display_is_filtered_keeping_the_boxs_markup(): void {
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'shortcode_unautop' )->returnArg();
		Functions\when( 'do_shortcode' )->justReturn( '<div></div>' );

		( new ElementorDisplayWidget() )->stub_render();

		self::assertArrayHasKey( 'viewbox', $this->allowed['svg'] );
		self::assertArrayHasKey( 'd', $this->allowed['path'] );
		self::assertArrayHasKey( 'data-*', $this->allowed['button'] );
		self::assertArrayHasKey( 'data-*', $this->allowed['a'] );
		self::assertArrayHasKey( 'class', $this->allowed['div'] );
		self::assertArrayNotHasKey( 'script', $this->allowed );
		// Frames, forms and responsive pictures other shortcodes print, without `srcdoc` or event handlers.
		self::assertArrayHasKey( 'src', $this->allowed['iframe'] );
		self::assertArrayNotHasKey( 'srcdoc', $this->allowed['iframe'] );
		self::assertArrayHasKey( 'action', $this->allowed['form'] );
		self::assertArrayHasKey( 'value', $this->allowed['input'] );
		self::assertArrayNotHasKey( 'onclick', $this->allowed['button'] );
		self::assertArrayHasKey( 'srcset', $this->allowed['img'] );
		self::assertArrayHasKey( 'fetchpriority', $this->allowed['img'] );
	}

	/** The colour filter is on only while the display is filtered. */
	public function test_the_colour_filter_lasts_only_for_the_filtering(): void {
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'shortcode_unautop' )->returnArg();
		Functions\when( 'do_shortcode' )->justReturn( '<div></div>' );
		$during = false;
		Functions\when( 'wp_kses' )->alias(
			static function ( string $html ) use ( &$during ): string {
				$during = false !== has_filter( 'safecss_filter_attr_allow_css', array( ElementorDisplayWidget::class, 'allow_colour' ) );

				return $html;
			}
		);

		( new ElementorDisplayWidget() )->stub_render();

		self::assertTrue( $during );
		self::assertFalse( has_filter( 'safecss_filter_attr_allow_css', array( ElementorDisplayWidget::class, 'allow_colour' ) ) );
	}

	public function test_only_the_boxs_own_colour_properties_are_added_to_what_wordpress_allows(): void {
		foreach ( array( '--affibloom-primary: rgb(1, 2, 3)', '--affibloom-b:rgba(1,2,3,.5)', '--affibloom-c: hsl(120deg 50% 50% / 0.5)', '--affibloom-d: hsla(1,2%,3%,0.4)' ) as $css ) {
			self::assertTrue( ElementorDisplayWidget::allow_colour( false, $css ), $css );
		}
		foreach ( array( '--other: rgb(1,2,3)', 'color: rgb(1,2,3)', '--affibloom-a: url(x)', '--affibloom-a: rgb(expression(1))', '--affibloom-a: rgb(1,2,3) url(x)' ) as $css ) {
			self::assertFalse( ElementorDisplayWidget::allow_colour( false, $css ), $css );
		}
		self::assertTrue( ElementorDisplayWidget::allow_colour( true, 'color: red' ) );
	}

	public function test_the_canvas_draws_the_blocks_panel(): void {
		$template = ( new ElementorDisplayWidget() )->stub_template();

		self::assertStringContainsString( 'Choose a Link to display.', $template );
		self::assertStringContainsString( 'data-affibloom-preview', $template );
		self::assertStringContainsString( 'Update Display', $template );
		self::assertStringContainsString( 'Edit Display', $template );
		self::assertStringContainsString( 'Select a New Display', $template );
		self::assertStringContainsString( 'Add a Display', $template );
	}
}
