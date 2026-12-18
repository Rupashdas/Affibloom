<?php
namespace Affibloom\Tests\Unit\Interface\Front;

use Affibloom\Application\Box\BoxButton;
use Affibloom\Application\Box\BoxField;
use Affibloom\Application\Box\BoxStars;
use Affibloom\Application\Box\BoxView;
use Affibloom\Application\Box\GridView;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Box\ListView;
use Affibloom\Application\Shortcode\TableCell;
use Affibloom\Application\Shortcode\TableReaderView;
use Affibloom\Domain\Box\LayoutFamily;
use Affibloom\Domain\Fields\Field;
use Affibloom\Domain\Fields\FieldType;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Table\StartingLayout;
use Affibloom\Infrastructure\WordPress\BoxDetector;
use Affibloom\Interface\Front\BoxAssets;
use Affibloom\Interface\Front\BoxHtml;
use Affibloom\Interface\Front\DisplayHtml;
use Affibloom\Tests\Unit\Fakes\InMemoryDisplaySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use ErrorException;

/**
 * Every front template and partial rendered through the real printers (BoxHtml, DisplayHtml) over fixtures that reach
 * each branch, with every PHP warning, notice and error turned into a failure.
 *
 * Templates share their scope with the partials they require, so a partial that reads a variable its caller names
 * otherwise (`$attributes` against `$affibloom_attributes`, `$buttons`, `$cell`, `$view` in a loop) only shows up when
 * the template runs: the read is a warning and the output quietly loses the links, buttons or cells.
 */
final class FrontTemplatesRenderTest extends TestCase {

	private string $templates;

	protected function setUp(): void {
		parent::setUp();
		$this->templates = dirname( __DIR__, 4 ) . '/templates/front/';
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'esc_html' )->alias( static fn( $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES ) );
		Functions\when( 'esc_attr' )->alias( static fn( $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES ) );
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'esc_attr_e' )->alias(
			static function ( string $text ): void {
				echo htmlspecialchars( $text, ENT_QUOTES );
			}
		);
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'tag_escape' )->returnArg();
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'sanitize_title' )->alias( static fn( string $text ): string => strtolower( trim( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', $text ), '-' ) ) );
		Functions\when( 'safecss_filter_attr' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_multisite' )->justReturn( false );
	}

	/**
	 * Every template under templates/front, so a new one cannot be left out of this test unnoticed.
	 */
	public function test_every_front_template_is_exercised(): void {
		$covered = array(
			'ai-text',
			'box-2',
			'box-3',
			'box-6',
			'box-sitestripe',
			'button',
			'field',
			'grid',
			'image',
			'link',
			'list-card',
			'list',
			'table-horizontal',
			'table-mobile',
			'table-vertical',
			'table',
		);
		$found   = array();
		foreach ( glob( $this->templates . '*.php' ) as $file ) {
			$found[] = basename( $file, '.php' );
		}
		sort( $found );
		sort( $covered );
		$this->assertSame( $covered, $found );
	}

	public function test_every_box_family_renders_its_links_and_buttons(): void {
		foreach ( array( LayoutFamily::TwoBox, LayoutFamily::ThreeBox, LayoutFamily::SixBox, LayoutFamily::SiteStripe ) as $family ) {
			$html = $this->strictly( fn(): string => $this->boxes()->render( $this->view( $family ) ) );

			$this->assertStringContainsString( 'href="https://example.test/go/one"', $html, $family->value );
			$this->assertStringContainsString( 'class="affibloom-button-1"', $html, $family->value );
			$this->assertStringContainsString( 'Buy Now', $html, $family->value );
		}
	}

	public function test_the_single_inline_displays_render(): void {
		$parts = array(
			array(
				'part'         => 'thumb',
				'image_size'   => 'small',
				'image_align'  => 'left',
				'image_class'  => '',
				'image_width'  => '10',
				'image_height' => '10',
			),
			array( 'part' => 'button' ),
			array(
				'part'    => 'star_rating',
				'reviews' => 'https://example.test/reviews',
			),
			array(
				'part' => 'link',
				'name' => 'One',
			),
			array(
				'part'  => 'description',
				'value' => 'D',
			),
			array(
				'part'  => 'price',
				'value' => '$1',
			),
			array(
				'part'  => 'other',
				'value' => 'V',
			),
		);
		foreach ( $parts as $inline ) {
			$html = $this->strictly( fn(): string => $this->capture( 'field.php', array( 'view' => $this->view( LayoutFamily::TwoBox )->with_inline( $inline ) ) ) );
			$this->assertStringContainsString( 'aawp-fields', $html, $inline['part'] );
		}

		$link = $this->strictly( fn(): string => $this->capture( 'link.php', array( 'view' => $this->view( LayoutFamily::TwoBox )->with_inline( array( 'text' => 'Go' ) ) ) ) );
		$this->assertStringContainsString( 'href="https://example.test/go/one"', $link );
		$this->assertStringContainsString( '>Go</a>', $link );

		$button = $this->strictly( fn(): string => $this->capture( 'button.php', array( 'view' => $this->view( LayoutFamily::TwoBox ) ) ) );
		$this->assertStringContainsString( 'Buy Now', $button );

		$image = $this->strictly( fn(): string => $this->capture( 'image.php', array( 'view' => $this->view( LayoutFamily::TwoBox ) ) ) );
		$this->assertStringContainsString( 'href="https://example.test/go/one"', $image );
	}

	public function test_a_grid_renders_every_card(): void {
		$grid = new GridView( 'g', 'affibloom-grid-box', array( 'data-x' => '1' ), array( $this->view( LayoutFamily::TwoBox ), $this->view( LayoutFamily::ThreeBox ) ), 'Disclosure', 2 );

		$html = $this->strictly( fn(): string => $this->displays()->grid( $grid ) );

		$this->assertSame( 2, substr_count( $html, 'class="affibloom-button-1"' ) );
		$this->assertStringContainsString( 'data-x="1"', $html );
	}

	public function test_a_list_renders_every_card_with_its_parts(): void {
		$list = new ListView( 'l', 'ol', 'affibloom-list-wrap', array( 'data-x' => '1' ), array( $this->view( LayoutFamily::TwoBox ), $this->view( LayoutFamily::TwoBox, 'two' ) ) );

		$html = $this->strictly( fn(): string => $this->displays()->list( $list ) );

		$this->assertSame( 2, substr_count( $html, 'affibloom-box affibloom-list ' ) );
		$this->assertStringContainsString( 'affibloom-url-one', $html );
		$this->assertStringContainsString( 'affibloom-url-two', $html );
		$this->assertStringContainsString( 'class="affibloom-button-1"', $html );
		$this->assertStringContainsString( 'href="https://example.test/go/one"', $html );
		$this->assertStringContainsString( 'affibloom-stars', $html );
	}

	public function test_an_empty_list_renders(): void {
		$html = $this->strictly( fn(): string => $this->displays()->list( new ListView( 'l', 'ul', 'c', array(), array() ) ) );

		$this->assertStringContainsString( '<ul', $html );
	}

	public function test_both_tables_render_every_kind_of_field(): void {
		foreach ( array( true, false ) as $horizontal ) {
			$table = new TableReaderView( 't', 'affibloom-table-wrap', array( 'data-x' => '1' ), true, $horizontal, true, array( 'A', 'B' ), $this->rows(), null, 'Disclosure' );

			$html = $this->strictly( fn(): string => $this->displays()->table( $table ) );

			$this->assertStringContainsString( 'data-x="1"', $html );
			// The product name, image and primary button cells each link with the box's attributes.
			$this->assertStringContainsString( 'class="product-name affibloom-title" href="https://example.test/go/one"', $html );
			$this->assertStringContainsString( 'class="btn affibloom-button-1" href="https://example.test/go/one"', $html );
			$this->assertStringContainsString( 'class="btn affibloom-button-2" href="https://example.test/second"', $html );
			$this->assertStringContainsString( 'Green yes', strip_tags( str_replace( 'Yes', 'Green yes', $html ) ) );
			$this->assertStringContainsString( '<li><span class="affibloom-check">', $html );
			$this->assertStringContainsString( 'copy-clipboard-value">Copy me', $html );
		}
	}

	public function test_the_ai_text_renders(): void {
		$html = $this->strictly( fn(): string => $this->displays()->ai_text( '<p>Text</p>' ) );

		$this->assertStringContainsString( 'Text', $html );
	}

	/**
	 * Runs a render with every PHP warning, notice and deprecation raised as an exception.
	 *
	 * @param callable(): string $render The render.
	 */
	private function strictly( callable $render ): string {
		set_error_handler(
			static function ( int $level, string $message, string $file, int $line ): bool {
				throw new ErrorException( esc_html( $message ), 0, $level, $file, $line ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a test.
			}
		);
		try {
			return $render();
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * A template included on its own, with the named variables in scope, as a printer's include does.
	 *
	 * @param string               $file Template file below templates/front.
	 * @param array<string, mixed> $vars Variables in the template's scope.
	 */
	private function capture( string $file, array $vars ): string {
		extract( $vars ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- a test scope.
		ob_start();
		try {
			include $this->templates . $file;
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	private function boxes(): BoxHtml {
		return new BoxHtml( $this->templates, $this->assets() );
	}

	private function displays(): DisplayHtml {
		return new DisplayHtml( $this->templates, $this->boxes(), $this->assets() );
	}

	private function assets(): BoxAssets {
		$settings = new InMemorySettingsRepository();

		// In the admin the box's assets enqueue nothing, so only the templates run.
		return new BoxAssets( sys_get_temp_dir(), 'https://site.test/', '0.1.0', new DisplaySettingsService( new InMemoryDisplaySettingsRepository(), $settings ), $settings, new BoxDetector() );
	}

	/**
	 * A box with every part the templates print.
	 *
	 * @param LayoutFamily $family The layout.
	 * @param string       $slug   The product's slug.
	 */
	private function view( LayoutFamily $family, string $slug = 'one' ): BoxView {
		$link = array(
			'href'              => 'https://example.test/go/' . $slug,
			'data-affibloom-id' => '7',
		);

		return new BoxView(
			family: $family,
			anchor: 'a-' . $slug,
			theme: 'cherry',
			classes: 'affibloom-box-wrap',
			wrapper: array( 'data-hide-price' => '1' ),
			badge: 'Best',
			badge_override: true,
			link: $link,
			image_src: 'https://example.test/i.jpg',
			image_alt: 'Alt',
			image_hidden: false,
			title: 'Title ' . $slug,
			title_linked: true,
			title_tag: 'H3',
			stars: new BoxStars( '4.5', '4.5', 'Rating' ),
			price: '$10',
			discount: '$20',
			price_block: true,
			prime: true,
			description: 'Description',
			fields: array(
				new BoxField( BoxField::PROS_CONS, 2, 'Pros', "One\nTwo" ),
				new BoxField( BoxField::PROS_CONS, 3, 'Cons', 'One' ),
				new BoxField( BoxField::RATING, 4, 'Rate', '4' ),
				new BoxField( BoxField::BULLETED, 5, 'Bullets', "A\nB" ),
				new BoxField( BoxField::NUMBERED, 6, 'Numbers', "A\nB" ),
				new BoxField( BoxField::COPY, 7, 'Copy', 'Me' ),
				new BoxField( BoxField::TEXT, 8, 'Text', 'Plain' ),
			),
			buttons: array(
				new BoxButton( 'affibloom-button-1', $link, 'Buy Now' ),
				new BoxButton( 'affibloom-button-2', array( 'href' => 'https://example.test/second' ), 'Second' ),
			),
			disclosure: 'Disclosure',
			date: 'Today',
			name: 'Name ' . $slug,
			slug: $slug,
			features: array( 'Fast', 'Light' ),
		);
	}

	/**
	 * Two table rows holding one cell of every kind the table-field partial prints.
	 *
	 * @return list<array{badge: string, cells: list<list<TableCell>>}>
	 */
	private function rows(): array {
		$box     = $this->view( LayoutFamily::TwoBox )->with_buttons(
			array(
				new BoxButton( 'affibloom-button-1', array( 'href' => 'https://example.test/go/one' ), 'Buy Now' ),
				new BoxButton( 'affibloom-button-2', array( 'href' => 'https://example.test/two' ), 'Second' ),
			)
		);
		$product = new Product( 1, 'One', AffiliateUrl::from_string( 'https://www.amazon.com/dp/B0D2JFK15W' ), ProductType::Amazon, true, true, false, true, 'B0D2JFK15W', 'us', price: '$10' );
		$cell    = static fn( int $id, FieldType $type, string $value, bool $label = true, bool $prime = false ): TableCell => new TableCell( new Field( $id, 'Field ' . $id, $type, '' ), $value, $product, $box, $label, $prime );
		$cells   = array(
			$cell( 10, FieldType::ProductName, 'One', false, true ),
			$cell( 11, FieldType::Image, '' ),
			$cell( 12, FieldType::Image, 'https://example.test/own.jpg' ),
			$cell( StartingLayout::PRIMARY_BUTTON, FieldType::Button, '{"button_text":"Go"}', false ),
			$cell( 13, FieldType::Button, '{"button_text":"More","url":"https://example.test/second"}', false ),
			$cell( 14, FieldType::Rating, '4' ),
			$cell( 15, FieldType::Rating, '' ),
			$cell( 2, FieldType::Textarea, "Good\nBetter" ),
			$cell( 3, FieldType::Textarea, "Bad\nWorse" ),
			$cell( 16, FieldType::Editor, '<p>Editor</p>' ),
			$cell( 17, FieldType::BulletedList, "A\nB" ),
			$cell( 18, FieldType::NumberedList, "A\nB" ),
			$cell( 19, FieldType::CopyClipboard, 'Copy me' ),
			$cell( TableCell::PRICE, FieldType::Label, '' ),
			$cell( 20, FieldType::Text, 'Yes' ),
			$cell( 21, FieldType::Text, 'No' ),
			$cell( 22, FieldType::Text, 'Other' ),
		);

		return array(
			array(
				'badge' => 'Best',
				'cells' => array( array_slice( $cells, 0, 9 ), array_slice( $cells, 9 ) ),
			),
			array(
				'badge' => '',
				'cells' => array( array_slice( $cells, 0, 9 ), array_slice( $cells, 9 ) ),
			),
		);
	}
}
