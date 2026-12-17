<?php
/**
 * Any Affibloom display, drawn as the page would draw it.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Preview;

use Affibloom\Application\Shortcode\ShortcodeCodec;
use Affibloom\Domain\Shortcode\DisplayRequest;
use Affibloom\Interface\Admin\ProductScreen;
use Affibloom\Interface\Admin\TablesScreen;
use Affibloom\Interface\Block\ProductBoxBlock;
use Closure;
use WP_Block_Type_Registry;

/**
 * One display drawn from a Product box block's attributes or from `[affibloom …]` text (Phase A design 4.2, Task AG15). The
 * editor's preview (`POST /editor/preview`) and the `render-display` ability both call it. A display the block can hold is
 * drawn by the block's own render callback; a kind it cannot express (link, field, ai-text, image-link) is drawn by the
 * shortcode. Nothing is written. `draw()` answers what the editor shows; `render()` adds what a frame needs apart from the
 * page (the stylesheets, the `:root` block and the phone script), the recipe of the table and product previews.
 *
 * Drawing inside a post: the one thing a display reads from the page is the post's ID (a button that links to its own post
 * is left out). With a post ID the global post is set to it for the draw and put back exactly as it was, even when the
 * draw throws; `setup_postdata()` is not used, so no other global (`$id`, `$authordata`, the page counters) is touched.
 */
final class DisplayRenderer {

	/**
	 * Builds the renderer.
	 *
	 * @param ShortcodeCodec                                                                $codec     Reads shortcode text, writes it from a block.
	 * @param Closure(array<string, mixed>): ?string                                        $block     Draws a block's attributes; null when the block is not registered.
	 * @param Closure(array<int|string, mixed>|string): string|null                         $shortcode Draws shortcode attributes as WordPress parsed them; null when the caller never needs it.
	 * @param Closure(bool): array{styles: list<string>, script: string, root: string}|null $frame     The frame's stylesheets, script and `:root` block (true: a table's stylesheet too); null when the caller never needs it.
	 */
	public function __construct(
		private readonly ShortcodeCodec $codec,
		private readonly Closure $block,
		private readonly ?Closure $shortcode = null,
		private readonly ?Closure $frame = null,
	) {}

	/**
	 * A renderer over the registered Product box block, for the editor's preview: no shortcode path and no frame.
	 *
	 * @param ShortcodeCodec $codec The codec.
	 */
	public static function for_editor( ShortcodeCodec $codec ): self {
		return new self(
			$codec,
			static function ( array $attributes ): ?string {
				$block = WP_Block_Type_Registry::get_instance()->get_registered( ProductBoxBlock::NAME );

				return null === $block ? null : $block->render( $block->prepare_attributes_for_render( $attributes ) );
			}
		);
	}

	/**
	 * The display a block's attributes name, with the frame it needs; null when they name no display.
	 *
	 * @param array<string, mixed> $block_attributes The block's attributes.
	 * @param int                  $post_id          The post the display is drawn in; 0 for none.
	 * @param bool                 $can_edit_products Whether the user may open a product's or a table's page (for `edit_url`).
	 * @return array{html: string, styles: list<string>, script: string, root: string, shortcode: string, edit_url: string}|null
	 */
	public function render( array $block_attributes, int $post_id, bool $can_edit_products ): ?array {
		$drawn = $this->draw( $block_attributes, $post_id, $can_edit_products );

		return null === $drawn ? null : $this->framed( $drawn, self::is_table( $block_attributes['type'] ?? '' ) );
	}

	/**
	 * The same for typed `[affibloom …]` text. A display the block holds whole goes through the block; anything else (a kind
	 * the block cannot express, a display it would lose an attribute of, a group that is gone) through the shortcode, as the
	 * page would draw it. Null for text that is not exactly one `[affibloom]`, or a display no renderer could draw.
	 *
	 * @param string $text              The shortcode.
	 * @param int    $post_id           The post the display is drawn in; 0 for none.
	 * @param bool   $can_edit_products Whether the user may open a product's or a table's page.
	 * @return array{html: string, styles: list<string>, script: string, root: string, shortcode: string, edit_url: string}|null
	 */
	public function render_text( string $text, int $post_id, bool $can_edit_products ): ?array {
		$text    = trim( $text );
		$display = $this->codec->read( $text );
		if ( null !== $display && array() === $display['lost'] ) {
			$attributes = $this->codec->block_attributes( $display );
			$drawn      = $this->draw( $attributes, $post_id, $can_edit_products );

			return null === $drawn ? null : $this->framed( array_merge( $drawn, array( 'shortcode' => $text ) ), 'table' === $display['type'] );
		}
		$attributes = $this->codec->attributes( $text );
		if ( null === $this->shortcode || null === $attributes || 1 !== preg_match( '/^\[affibloom(\s[^\]]*)?\]$/', $text, $inner ) ) {
			return null;
		}
		$shortcode = $this->shortcode;
		$drawn     = array(
			'html'      => $this->in_post( $post_id, static fn(): string => $shortcode( shortcode_parse_atts( $inner[1] ?? '' ) ) ),
			'shortcode' => $text,
			// A display the block would lose an attribute of still names its product or table: its page opens as for the block.
			'edit_url'  => null === $display ? '' : $this->edit_url( $this->codec->block_attributes( $display ), $can_edit_products ),
		);

		return $this->framed( $drawn, self::is_table( $attributes['type'] ?? '' ) );
	}

	/**
	 * The editor's answer: what the display draws, as shortcode text, and the page that edits it.
	 *
	 * @param array<string, mixed> $attributes        The block's attributes.
	 * @param int                  $post_id           The post the display is drawn in; 0 for none.
	 * @param bool                 $can_edit_products Whether the user may open a product's or a table's page.
	 * @return array{html: string, shortcode: string, edit_url: string}|null Null when the attributes name no display or the block is not registered.
	 */
	public function draw( array $attributes, int $post_id, bool $can_edit_products ): ?array {
		if ( ! DisplayRequest::names_display( $attributes ) ) {
			return null;
		}
		$block = $this->block;
		$html  = $this->in_post( $post_id, static fn(): ?string => $block( $attributes ) );
		if ( null === $html ) {
			return null;
		}

		return array(
			'html'      => $html,
			// The block's shortcode box shows the same display as text (Task 24C, R7).
			'shortcode' => $this->codec->text( $attributes ),
			// Edit Display (Task 24D, R51): a Single, Button or Image display's product page, for those who may open it;
			// '' otherwise (a group display has none; a table's comes with F25).
			'edit_url'  => $this->edit_url( $attributes, $can_edit_products ),
		);
	}

	/**
	 * Whether a block type is the comparison table.
	 *
	 * @param mixed $type The block's type.
	 */
	private static function is_table( mixed $type ): bool {
		return 'table' === $type;
	}

	/**
	 * A drawn display with its frame.
	 *
	 * @param array{html: string, shortcode: string, edit_url: string} $drawn What was drawn.
	 * @param bool                                                     $table Whether it is a comparison table.
	 * @return array{html: string, styles: list<string>, script: string, root: string, shortcode: string, edit_url: string}
	 */
	private function framed( array $drawn, bool $table ): array {
		$frame = null === $this->frame ? array(
			'styles' => array(),
			'script' => '',
			'root'   => '',
		) : ( $this->frame )( $table );

		return array(
			'html'      => $drawn['html'],
			'styles'    => $frame['styles'],
			'script'    => $frame['script'],
			'root'      => $frame['root'],
			'shortcode' => $drawn['shortcode'],
			'edit_url'  => $drawn['edit_url'],
		);
	}

	/**
	 * Runs a draw with the global post set to a post, then puts the global back as it was.
	 *
	 * @template T
	 * @param int          $post_id The post; 0 or an unknown one leaves the global alone.
	 * @param Closure(): T $draw  The draw.
	 * @return T
	 */
	private function in_post( int $post_id, Closure $draw ): mixed {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! is_object( $post ) ) {
			return $draw();
		}
		$had             = array_key_exists( 'post', $GLOBALS );
		$previous        = $GLOBALS['post'] ?? null;
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- set for the draw and put back below: get_the_ID() reads the global.
		try {
			return $draw();
		} finally {
			if ( $had ) {
				$GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back as it was.
			} else {
				unset( $GLOBALS['post'] );
			}
		}
	}

	/**
	 * The page Edit Display opens: the product's, for a product display, or the table's builder (Task 24D's table half,
	 * built with 23F), for someone who manages products.
	 *
	 * @param array<string, mixed> $attributes The block's attributes.
	 * @param bool                 $can_edit   Whether the user manages products.
	 */
	private function edit_url( array $attributes, bool $can_edit ): string {
		$type  = is_string( $attributes['type'] ?? null ) ? $attributes['type'] : '';
		$table = is_numeric( $attributes['tableId'] ?? null ) ? (int) $attributes['tableId'] : 0;
		if ( 'table' === $type ) {
			return $table > 0 && $can_edit ? TablesScreen::table_url( $table ) : '';
		}
		$product = is_numeric( $attributes['productId'] ?? null ) ? (int) $attributes['productId'] : 0;
		if ( $product <= 0 || ! in_array( $type, array( '', 'single', 'button', 'image' ), true ) || ! $can_edit ) {
			return '';
		}

		return ProductScreen::url( $product );
	}
}
