<?php
/**
 * The Elementor widget "Affibloom".
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Editor;

use Elementor\Controls_Manager;
use Elementor\Widget_Base;

/**
 * The "Affibloom" widget (F4 R65-R70, Task ED2): its one setting is the display's shortcode,
 * which the page renders; the panel's other controls are each display type's overrides (Customize Display's fields,
 * OverrideTexts), shown for the type the shortcode names. The canvas draws the block's panel (content_template), which
 * assets/editor/elementor.js fills with the preview and wires to the display modal. Elementor loads this class only
 * when it registers its widgets (ElementorWidget).
 */
final class ElementorDisplayWidget extends Widget_Base {

	/** The widget's name in Elementor's data (`widgetType`). */
	public const NAME = 'affibloom';

	/** The shortcode's setting. */
	public const SHORTCODE = 'affibloom_shortcode';

	/** The display type the shortcode names, kept by elementor.js so only that type's controls show (R67). */
	public const TYPE = 'affibloom_type';

	/**
	 * The icon library for the badge and button texts' dropdowns (Task 24G), read when the controls are built.
	 *
	 * @var (\Closure(): list<array{class: string, name: string, src: string, missing: bool}>)|null
	 */
	private static ?\Closure $icons = null;

	/**
	 * Gives the controls the icon library. Elementor makes its own instances of the widget (from its class), so the
	 * library cannot come through the constructor.
	 *
	 * @param \Closure $icons The library as the pickers list it (EditorAssets::icons).
	 * @phpstan-param \Closure(): list<array{class: string, name: string, src: string, missing: bool}> $icons
	 */
	public static function use_icons( \Closure $icons ): void {
		self::$icons = $icons;
	}

	/**
	 * The widget's name.
	 */
	public function get_name(): string {
		return self::NAME;
	}

	/**
	 * Its title in the panel.
	 */
	public function get_title(): string {
		return __( 'Affibloom', 'affibloom' );
	}

	/**
	 * Its icon in the panel: the flower (elementor.css).
	 */
	public function get_icon(): string {
		return 'affibloom-eicon';
	}

	/**
	 * Its category.
	 *
	 * @return list<string>
	 */
	public function get_categories(): array {
		return array( 'basic' );
	}

	/**
	 * Words the panel's search finds it by, with Affibloom's name.
	 *
	 * @return list<string>
	 */
	public function get_keywords(): array {
		return array( 'affibloom', 'shortcode', 'code', 'display', 'product' );
	}

	/**
	 * The shortcode's text area, the type, and every type's overrides as `<field>_<type>` (R66): a switcher for a
	 * toggle, at its default; a line of text, or the description's text area, otherwise. A badge or button text has an
	 * icon dropdown before it, `<field>_icon_<type>` (Task 24G), which elementor.js puts in front of the words.
	 */
	protected function register_controls(): void {
		$icons = array( '' => __( 'No icon', 'affibloom' ) );
		foreach ( null === self::$icons ? array() : ( self::$icons )() as $icon ) {
			$icons[ $icon['class'] ] = $icon['name'];
		}

		$this->start_controls_section(
			'content_section',
			array(
				'label' => __( 'Affibloom Shortcode', 'affibloom' ),
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			self::SHORTCODE,
			array(
				'label'       => __( 'Enter your shortcode', 'affibloom' ),
				'type'        => Controls_Manager::TEXTAREA,
				'placeholder' => '[affibloom id="123"]',
				'default'     => '',
			)
		);

		$this->add_control(
			self::TYPE,
			array(
				'type'        => Controls_Manager::HIDDEN,
				'default'     => '',
				'render_type' => 'none',
			)
		);

		foreach ( OverrideTexts::catalog() as $type => $fields ) {
			foreach ( $fields as $field ) {
				$toggle = 'toggle' === $field['kind'];
				if ( $field['icon'] ) {
					$this->add_control(
						$field['name'] . '_icon_' . $type,
						array(
							/* translators: %s: the field's label, e.g. Badge. */
							'label'       => sprintf( __( 'Icon for %s', 'affibloom' ), $field['label'] ),
							'type'        => Controls_Manager::SELECT,
							'options'     => $icons,
							'default'     => '',
							'condition'   => array( self::TYPE => $type ),
							'render_type' => 'none',
						)
					);
				}
				$control = array(
					'label'       => $field['label'],
					'type'        => self::control_type( $field['kind'] ),
					'default'     => $toggle && $field['on'] ? 'yes' : '',
					'description' => $field['help'],
					'condition'   => array( self::TYPE => $type ),
					// The canvas shows the shortcode's display: elementor.js rewrites the shortcode, which redraws it.
					'render_type' => 'none',
				);
				// A closed list of values is a dropdown here too (2026-11-28, the user), with the same words.
				if ( 'select' === $field['kind'] ) {
					$options = array();
					foreach ( $field['choices'] as $choice ) {
						$options[ $choice['value'] ] = $choice['label'];
					}
					$control['options'] = $options;
				}
				$this->add_control( $field['name'] . '_' . $type, $control );
			}
		}

		$this->end_controls_section();
	}

	/**
	 * Elementor's control for one of the catalogue's kinds (OverrideCatalog::kind()): a switcher, a text area, a
	 * dropdown, a number, or a line of text. An address stays a line of text: Elementor's URL control stores a
	 * structure, and the shortcode wants the address itself.
	 *
	 * @param string $kind The field's kind.
	 */
	private static function control_type( string $kind ): string {
		return match ( $kind ) {
			'toggle'   => Controls_Manager::SWITCHER,
			'textarea' => Controls_Manager::TEXTAREA,
			'select'   => Controls_Manager::SELECT,
			'number'   => Controls_Manager::NUMBER,
			default    => Controls_Manager::TEXT,
		};
	}

	/**
	 * The tags a rendered display may hold: post HTML, what the box's markup adds to it (the copy button's icon, the
	 * button itself, the pictures' loading attributes and the `data-*` attributes), and the frames and form fields other
	 * shortcodes typed here print. No script, no `srcdoc`, no event handlers.
	 *
	 * @return array<string, array<string, bool>>
	 */
	private static function allowed_html(): array {
		$allowed = wp_kses_allowed_html( 'post' );
		$shared  = array(
			'class'       => true,
			'id'          => true,
			'style'       => true,
			'title'       => true,
			'data-*'      => true,
			'aria-hidden' => true,
			'aria-label'  => true,
		);
		$extra   = array(
			'svg'    => array(
				'xmlns'   => true,
				'viewbox' => true,
				'width'   => true,
				'height'  => true,
				'fill'    => true,
			),
			'path'   => array( 'd' => true ),
			'button' => array( 'type' => true ),
			'a'      => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'img'    => array(
				'src'           => true,
				'alt'           => true,
				'width'         => true,
				'height'        => true,
				'loading'       => true,
				'srcset'        => true,
				'sizes'         => true,
				'fetchpriority' => true,
				'decoding'      => true,
			),
		);
		// Embeds and forms other shortcodes print (the field's own markup is kept to post HTML before they run).
		$extra           += array(
			'iframe'   => array_fill_keys( array( 'src', 'name', 'width', 'height', 'frameborder', 'scrolling', 'allow', 'allowfullscreen', 'loading', 'referrerpolicy', 'sandbox' ), true ),
			'form'     => array_fill_keys( array( 'action', 'method', 'name', 'target', 'enctype', 'accept-charset', 'autocomplete', 'novalidate' ), true ),
			'input'    => array_fill_keys( array( 'type', 'name', 'value', 'placeholder', 'checked', 'disabled', 'readonly', 'required', 'multiple', 'min', 'max', 'step', 'minlength', 'maxlength', 'pattern', 'size', 'accept', 'autocomplete', 'inputmode', 'list' ), true ),
			'select'   => array_fill_keys( array( 'name', 'disabled', 'required', 'multiple', 'size', 'autocomplete' ), true ),
			'option'   => array_fill_keys( array( 'value', 'selected', 'disabled', 'label' ), true ),
			'textarea' => array_fill_keys( array( 'name', 'rows', 'cols', 'placeholder', 'disabled', 'readonly', 'required', 'minlength', 'maxlength', 'autocomplete' ), true ),
			'label'    => array( 'for' => true ),
		);
		$extra['button'] += array_fill_keys( array( 'name', 'value', 'disabled' ), true );
		foreach ( $extra as $tag => $attributes ) {
			$allowed[ $tag ] = array_merge( $allowed[ $tag ] ?? array(), $shared, $attributes );
		}
		foreach ( array( 'div', 'span', 'i' ) as $tag ) {
			$allowed[ $tag ] = array_merge( $allowed[ $tag ] ?? array(), $shared );
		}

		return $allowed;
	}

	/**
	 * The page: the shortcode, rendered (R70). The field is kept to post HTML first (Task 37A, finding S2): it is
	 * whatever the editor typed, and an Author without unfiltered_html must not get a script onto the page through it.
	 * What the shortcodes print is filtered too (allowed_html()), keeping the box's `rgb()` and `hsl()` colours.
	 */
	protected function render(): void {
		$shortcode = $this->get_settings_for_display( self::SHORTCODE );
		$html      = do_shortcode( shortcode_unautop( wp_kses_post( is_string( $shortcode ) ? $shortcode : '' ) ) );
		$colours   = array( self::class, 'allow_colour' );

		add_filter( 'safecss_filter_attr_allow_css', $colours, 10, 2 );
		try {
			echo wp_kses( $html, self::allowed_html() );
		} finally {
			remove_filter( 'safecss_filter_attr_allow_css', $colours, 10 );
		}
	}

	/**
	 * WordPress drops any style with a parenthesis it does not know; this also keeps one of the box's own custom
	 * properties set to an `rgb()`, `rgba()`, `hsl()` or `hsla()` colour of numbers only (`safecss_filter_attr_allow_css`).
	 *
	 * @param bool   $allow Whether WordPress allows the declaration.
	 * @param string $css   The declaration.
	 */
	public static function allow_colour( bool $allow, string $css ): bool {
		return $allow || 1 === preg_match( '~^\s*--affibloom-[a-z0-9-]+\s*:\s*(?:rgb|hsl)a?\((?:[0-9%.,/\s]|deg)+\)\s*$~i', $css );
	}

	/**
	 * Plain content (Elementor's text copy of the page): the shortcode itself, kept to post HTML.
	 */
	public function render_plain_content(): void {
		$shortcode = $this->get_settings_for_display( self::SHORTCODE );

		echo wp_kses_post( is_string( $shortcode ) ? $shortcode : '' );
	}

	/**
	 * The canvas: the block's panel (R68), a Backbone template. Without a display: the flower, "Choose a Link to
	 * display." and Add a Display; with one: the preview's place, Update Display, Edit Display (shown by elementor.js
	 * when the display has a page to edit) and Select a New Display.
	 */
	protected function content_template(): void {
		?>
		<# var affibloomShown = !! settings.<?php echo esc_js( self::SHORTCODE ); ?>;
			var affibloomLabel = affibloomShown ? '<?php echo esc_js( __( 'Select a New Display', 'affibloom' ) ); ?>' : '<?php echo esc_js( __( 'Add a Display', 'affibloom' ) ); ?>'; #>
		<div class="affibloom-elementor{{ affibloomShown ? ' has-display' : '' }}">
			<# if ( affibloomShown ) { #>
				<div class="affibloom-elementor__stage" data-affibloom-preview></div>
			<# } else { #>
				<span class="affibloom-elementor__mark" aria-hidden="true"></span>
				<p class="affibloom-elementor__prompt"><?php esc_html_e( 'Choose a Link to display.', 'affibloom' ); ?></p>
			<# } #>
			<div class="affibloom-elementor__actions">
				<# if ( affibloomShown ) { #>
					<button type="button" class="affibloom-elementor__button" data-affibloom-action="update"><?php esc_html_e( 'Update Display', 'affibloom' ); ?></button>
					<button type="button" class="affibloom-elementor__button" data-affibloom-action="edit" hidden><?php esc_html_e( 'Edit Display', 'affibloom' ); ?></button>
				<# } #>
				<button type="button" class="affibloom-elementor__button affibloom-elementor__add" data-affibloom-action="add" data-affibloom-label="{{ affibloomLabel }}">{{ affibloomLabel }}</button>
			</div>
		</div>
		<?php
	}
}
