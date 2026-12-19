<?php
/**
 * The Product box block on the front end: `<!-- wp:affibloom/product-box {"productId":N} /-->` prints the product's box.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Block;

use Affibloom\Application\Box\BoxBuilder;
use Affibloom\Application\Box\BoxFields;
use Affibloom\Application\Box\RepointResolver;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Domain\Amazon\AmazonProductRepository;
use Affibloom\Domain\Box\BoxOverrides;
use Affibloom\Domain\Fields\FieldRepository;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\SettingsRepository;
use Affibloom\Domain\Shortcode\DisplayKind;
use Affibloom\Domain\Shortcode\DisplayRequest;
use Affibloom\Interface\Front\AffibloomShortcode;
use Affibloom\Interface\Front\BoxHtml;
use Affibloom\Module;

/**
 * Registers `affibloom/product-box` from the built `build/product-box/block.json` (its editor script and style, Task
 * 23A; the source is `blocks/product-box`) and renders it on the server (F5 R1, AC3).
 * A block placed from Phase 4 on (it has a `type`: Tasks 23C-24A, F4 D3) draws as the shortcode draws it, with the
 * overrides it keeps under Lasso's names and a group found by the ID it keeps. A block saved before (no `type`, F5)
 * keeps its own path with its camelCase overrides. The editor's preview (EditorController) renders through this same
 * callback.
 */
final class ProductBoxBlock implements Module {

	/** The block's name. */
	public const NAME = 'affibloom/product-box';

	/** The shortcode that holds a drawn box's place past wptexturize (Task 29A). */
	public const RAW = 'affibloom_box_html';

	/**
	 * The boxes drawn in this request that wait for their place in the content, by number. The shortcode answers only
	 * with one of these, which Affibloom's own templates escaped as they printed it; it never returns text from a post.
	 *
	 * @var array<int, string>
	 */
	private static array $drawn = array();

	/**
	 * Builds the block.
	 *
	 * @param string                  $block_dir The folder that holds block.json.
	 * @param RepointResolver         $products  Which product a box draws.
	 * @param DisplaySettingsService  $display   The Display settings.
	 * @param SettingsRepository      $settings  The site's settings.
	 * @param BoxBuilder              $builder   The box engine.
	 * @param BoxHtml                 $html      The box's printer.
	 * @param ProductRepository       $catalog   The products, for their custom fields.
	 * @param FieldRepository         $fields    The field library.
	 * @param AmazonProductRepository $amazon   The stored Amazon data (C1), for the timestamp.
	 * @param AffibloomShortcode      $shortcode The shortcode, which draws every display but the single box.
	 * @param GroupService            $groups    The groups, for a group display's slug.
	 */
	public function __construct(
		private readonly string $block_dir,
		private readonly RepointResolver $products,
		private readonly DisplaySettingsService $display,
		private readonly SettingsRepository $settings,
		private readonly BoxBuilder $builder,
		private readonly BoxHtml $html,
		private readonly ProductRepository $catalog,
		private readonly FieldRepository $fields,
		private readonly AmazonProductRepository $amazon,
		private readonly AffibloomShortcode $shortcode,
		private readonly GroupService $groups,
	) {}

	/**
	 * Hooks into WordPress.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_block' ) );
	}

	/**
	 * The drawn box whose place this is, as it was drawn (Task 29A); '' for a number no box of this request has, so the
	 * shortcode typed into a post prints nothing.
	 *
	 * @param mixed $attributes The shortcode's attributes: `box`, the box's number.
	 */
	public static function raw( mixed $attributes ): string {
		$box = is_array( $attributes ) && is_numeric( $attributes['box'] ?? null ) ? (int) $attributes['box'] : 0;

		return self::$drawn[ $box ] ?? '';
	}

	/**
	 * The placeholder is left alone by wptexturize.
	 *
	 * @param mixed $shortcodes The shortcodes wptexturize skips.
	 * @return list<string>|mixed
	 */
	public static function untextured( mixed $shortcodes ): mixed {
		return is_array( $shortcodes ) ? array_merge( $shortcodes, array( self::RAW ) ) : $shortcodes;
	}

	/**
	 * Registers the block type with its server-side render.
	 */
	public function register_block(): void {
		register_block_type( $this->block_dir, array( 'render_callback' => array( $this, 'render' ) ) );
		// What holds a drawn box's place past wptexturize (Task 29A).
		add_shortcode( self::RAW, array( self::class, 'raw' ) );
		add_filter( 'no_texturize_shortcodes', array( self::class, 'untextured' ) );
	}

	/**
	 * The box's HTML; '' for a product that is missing, a draft or retired without a published target (R1).
	 *
	 * @param array<string, mixed> $attributes The block's attributes.
	 */
	public function render( array $attributes ): string {
		return self::past_texturize( $this->draw( $attributes ) );
	}

	/**
	 * A drawn box as the content should carry it. Lasso's block drew its box through its shortcode, after WordPress's
	 * wptexturize (the_content 10), so its quotes and dashes stayed as typed; a block draws at do_blocks (9), before it.
	 * Inside the_content, with do_shortcode (11) still to come, the box is kept here and a numbered shortcode holds its
	 * place until do_shortcode puts it back (Task 29A); anywhere else (the editor's preview, REST) it is returned as drawn.
	 *
	 * @param string $html The drawn box.
	 */
	public static function past_texturize( string $html ): string {
		if ( '' === $html || ! doing_filter( 'the_content' ) || 11 > (int) has_filter( 'the_content', 'do_shortcode' ) ) {
			return $html;
		}

		$box                 = count( self::$drawn ) + 1;
		self::$drawn[ $box ] = $html;

		return '[' . self::RAW . ' box="' . $box . '"]';
	}

	/**
	 * The box's HTML as drawn.
	 *
	 * @param array<string, mixed> $attributes The block's attributes.
	 */
	private function draw( array $attributes ): string {
		$group   = is_numeric( $attributes['groupId'] ?? null ) ? $this->groups->get( (int) $attributes['groupId'] ) : null;
		$request = DisplayRequest::from_block( $attributes, null === $group ? '' : $group->slug );
		if ( null !== $request && ( DisplayKind::Single !== $request->kind || '' !== ( $attributes['type'] ?? '' ) ) ) {
			return $this->shortcode->render( $request->attributes );
		}

		$overrides = BoxOverrides::from_block( $attributes );
		$product   = $this->products->product( $overrides->product_id );
		if ( null === $product ) {
			return '';
		}

		$values = $this->catalog->fields( (int) $product->id );
		$fields = null === $values ? null : new BoxFields( $values, $this->fields->load() );

		$amazon = ProductType::Amazon === $product->type && '' !== $product->asin ? $this->amazon->find( $product->asin, $product->amazon_country ) : null;

		return $this->html->render( $this->builder->build( $product, $this->display->current(), $this->settings->get(), $overrides, (int) get_the_ID(), $fields, $amazon ) );
	}
}
