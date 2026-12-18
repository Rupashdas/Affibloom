<?php
/**
 * The shortcode abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Schema\EditorSchema;
use Affibloom\Application\Shortcode\ShortcodeCodec;
use Affibloom\Application\Shortcode\ShortcodeSpec;
use Affibloom\Domain\Shortcode\DisplayKind;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Schemas;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Interface\Admin\Capabilities;
use Affibloom\Interface\Preview\DisplayRenderer;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Reading and writing the `[affibloom]` shortcode (Phase A design 5.4; Task AG14): `parse-shortcode` turns text into what
 * it draws and how the block holds it, `build-shortcode` turns a kind, a target and attributes into the text and the block
 * markup, and `shortcode-reference` lists every attribute the shortcode reads, as an MCP resource. All three only compute:
 * none reads a product or writes a post. `render-display` (Task AG15) draws any display as the page would, with what a frame
 * needs to show it; it writes nothing and never asks the network. `get-schema-preview` (Task AG16) answers what a display's
 * review schema says, as the editor's schema panel and the page's head read it.
 */
final class DisplayAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): ShortcodeCodec    $codec    Builds the codec when an ability runs.
	 * @param Closure(): DisplayRenderer   $renderer Builds the renderer when an ability runs.
	 * @param Closure(): EditorSchema      $schema   Builds the schema service when an ability runs.
	 * @param Closure(): DateTimeImmutable $clock  The moment (UTC), for how old Amazon's stored price may be.
	 */
	public function __construct( private Closure $codec, private Closure $renderer, private Closure $schema, private Closure $clock ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->parse_shortcode(), $this->build_shortcode(), $this->shortcode_reference(), $this->render_display(), $this->get_schema_preview() );
	}

	/**
	 * A map of text to text, as an object (answered through Schemas::map, so an empty one encodes as `{}`).
	 *
	 * @return array<string, mixed>
	 */
	private static function text_map(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => array( 'type' => 'string' ),
		);
	}

	/**
	 * `parse-shortcode`.
	 */
	private function parse_shortcode(): Ability {
		$int  = array( 'type' => 'integer' );
		$text = array( 'type' => 'string' );

		return new Ability(
			'affibloom/parse-shortcode',
			__( 'Read an Affibloom shortcode', 'affibloom' ),
			__( 'Reads one [affibloom …] shortcode as typed text: the kind of display it draws, every attribute it carries (as typed), and, when the Product box block can hold it, the block\'s display: type, product, group and table ids (a group given by its slug is looked up), overrides, schema settings and the attribute names the block would lose. The block is null for a kind the block does not draw (link, field, ai-text) or a group that does not exist. Read-only: it draws nothing. Text that is not exactly one [affibloom …] shortcode is a 400.', 'affibloom' ),
			Category::Displays,
			Toolset::Main,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'text' => array(
						'type'        => 'string',
						'maxLength'   => 2000,
						'description' => __( 'The shortcode, e.g. [affibloom id="12" type="button"].', 'affibloom' ),
					),
				),
				'required'             => array( 'text' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'kind'       => $text,
					'attributes' => self::text_map(),
					'block'      => array(
						'type'       => array( 'object', 'null' ),
						'properties' => array(
							'type'       => $text,
							'product_id' => $int,
							'group_id'   => $int,
							'table_id'   => $int,
							'overrides'  => self::text_map(),
							'schema'     => array(
								'type'       => 'object',
								'properties' => array(
									'schemaReview'        => array( 'type' => 'boolean' ),
									'schemaProsCons'      => array( 'type' => 'boolean' ),
									'schemaPrice'         => $text,
									'schemaPriceCurrency' => $text,
								),
							),
							'lost'       => array(
								'type'  => 'array',
								'items' => $text,
							),
						),
						'required'   => array( 'type', 'product_id', 'group_id', 'table_id', 'overrides', 'schema', 'lost' ),
					),
				),
				'required'   => array( 'kind', 'attributes', 'block' ),
			),
			Permissions::insert_boxes(),
			function ( array $input ): array {
				$found = ( $this->codec )()->inspect( is_string( $input['text'] ?? null ) ? $input['text'] : '' );
				if ( null === $found ) {
					throw Errors::invalid_input( __( 'That is not exactly one [affibloom …] shortcode. Give the text from the opening [affibloom to the closing ].', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				$block = $found['block'];

				return array(
					'kind'       => $found['kind'],
					'attributes' => Schemas::map( $found['attributes'] ),
					'block'      => null === $block ? null : array(
						'type'       => $block['type'],
						'product_id' => $block['product'],
						'group_id'   => $block['group_id'],
						'table_id'   => $block['table'],
						'overrides'  => Schemas::map( $block['overrides'] ),
						'schema'     => Schemas::map( $block['schema'] ),
						'lost'       => $block['lost'],
					),
				);
			},
			array( 'rest:POST /editor/shortcode', 'ext:Api::block_for_shortcode' )
		);
	}

	/**
	 * `build-shortcode`.
	 */
	private function build_shortcode(): Ability {
		$text = array( 'type' => 'string' );

		return new Ability(
			'affibloom/build-shortcode',
			__( 'Write an Affibloom shortcode', 'affibloom' ),
			__( 'Writes the [affibloom …] shortcode for a display, and the block markup to put in a post. Give the kind (single, button, image, link, field, grid, list, gallery, table or ai-text), its target (product id for the product kinds, group slug for grid, list and gallery, table id for table; an ai-text display names its prompt as an attribute) and attributes by name (see shortcode-reference; the target names type, id, group, categories, category and table_id come from kind, product, group and table, never from attributes). Answers the shortcode text, block_markup, form ("block": the Product box block holds every attribute; "shortcode": a Shortcode block, because the block cannot draw this kind or would lose some attribute, with the reason) and dropped (names given that do not apply to this kind, left out). An unknown attribute name, a value outside what an attribute takes, or a value holding a double quote, a closing bracket or a backslash is a 400 naming it. Read-only: nothing is saved or inserted; put the markup in the post with WordPress\'s own tools.', 'affibloom' ),
			Category::Displays,
			Toolset::Main,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'kind'       => array(
						'type'        => 'string',
						'enum'        => array_map( static fn( DisplayKind $kind ): string => $kind->value, DisplayKind::cases() ),
						'description' => __( 'What to draw.', 'affibloom' ),
					),
					'product'    => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The product\'s id, for single, button, image, link and field. A product can be named by slug, amazon_url or geni_url in attributes instead, but the block then cannot hold it.', 'affibloom' ),
					),
					'group'      => array(
						'type'        => 'string',
						'maxLength'   => 200,
						'description' => __( 'The group\'s slug, for grid, list and gallery.', 'affibloom' ),
					),
					'table'      => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The table\'s id, for table.', 'affibloom' ),
					),
					'attributes' => array(
						'type'                 => 'object',
						'maxProperties'        => 60,
						'additionalProperties' => array(
							'type'      => array( 'string', 'integer' ),
							'maxLength' => 1000,
						),
						'description'          => __( 'Attribute name to value, e.g. {"badge": "Best value", "theme": "Lab"}. The names are the ones shortcode-reference lists.', 'affibloom' ),
					),
				),
				'required'             => array( 'kind' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'shortcode'    => $text,
					'block_markup' => $text,
					'form'         => $text,
					'reason'       => $text,
					'dropped'      => array(
						'type'  => 'array',
						'items' => $text,
					),
				),
				'required'   => array( 'shortcode', 'block_markup', 'form', 'reason', 'dropped' ),
			),
			Permissions::insert_boxes(),
			function ( array $input ): array {
				try {
					return ( $this->codec )()->build( $input );
				} catch ( InvalidArgumentException $refused ) {
					throw Errors::invalid_input( $refused->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
			}
		);
	}

	/**
	 * `shortcode-reference`, an MCP resource.
	 */
	private function shortcode_reference(): Ability {
		$text = array( 'type' => 'string' );
		$list = array(
			'type'  => 'array',
			'items' => $text,
		);

		return new Ability(
			'affibloom/shortcode-reference',
			__( 'Affibloom shortcode reference', 'affibloom' ),
			__( 'Every attribute the [affibloom …] shortcode reads, and every kind of display. For each attribute: its name, the kinds it applies to, its type (string, integer, url, enum, or toggle), the values it takes (all of them for an enum; the one that switches a toggle), and whether the Product box block can keep it (block, and the kinds it keeps it for). Rows with target true (type, id, group, categories, category, table_id) name the target of the display and are read by parse-shortcode for older shortcode text; build-shortcode takes them from kind, product, group and table, never from attributes; alias_of names the target a row stands for (categories and category: group). For each kind: what names its target (product, group, table or prompt) and whether the block draws it. Read-only; it never changes with the site, only with the plugin.', 'affibloom' ),
			Category::Displays,
			Toolset::Main,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'kinds'      => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'kind'   => $text,
								'target' => $text,
								'block'  => array( 'type' => 'boolean' ),
							),
							'required'   => array( 'kind', 'target', 'block' ),
						),
					),
					'attributes' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'name'        => $text,
								'kinds'       => $list,
								'type'        => $text,
								'values'      => $list,
								'block'       => array( 'type' => 'boolean' ),
								'block_kinds' => $list,
								'target'      => array( 'type' => 'boolean' ),
								'alias_of'    => $text,
							),
							'required'   => array( 'name', 'kinds', 'type', 'values', 'block', 'block_kinds', 'target', 'alias_of' ),
						),
					),
				),
				'required'   => array( 'kinds', 'attributes' ),
			),
			Permissions::insert_boxes(),
			static fn(): array => array(
				'kinds'      => ShortcodeSpec::kinds(),
				'attributes' => ShortcodeSpec::attributes(),
			),
			array(),
			array(
				'mcp' => array(
					'type'     => 'resource',
					'uri'      => 'affibloom://reference/shortcode',
					'mimeType' => 'application/json',
				),
			)
		);
	}

	/**
	 * `render-display`.
	 */
	private function render_display(): Ability {
		$text  = array( 'type' => 'string' );
		$value = array(
			'type'      => array( 'string', 'integer' ),
			'maxLength' => 1000,
		);

		return new Ability(
			'affibloom/render-display',
			__( 'Draw an Affibloom display', 'affibloom' ),
			__( 'Draws any Affibloom display as the page would draw it, and answers its html with what a frame needs to show it apart from the page: styles (stylesheet addresses), script (the phone-layout script address) and root (the :root and icon CSS). Give exactly one of shortcode (the [affibloom …] text, any kind, including link, field and ai-text) or block (a Product box block\'s attributes: type, productId, groupId, tableId, overrides). Answers the display as shortcode text too, and edit_url, the page that edits its product or table (empty unless you manage products, and for displays that have none). post_id draws it as if inside that post (a button that links to the post itself is left out) and needs permission to edit that post. A display that draws nothing (a product that is gone) answers an empty html. Read-only: nothing is saved and no address is looked up; a geni.us button shows the address as stored. Neither, both, or a display that names nothing is a 400.', 'affibloom' ),
			Category::Displays,
			Toolset::Main,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'shortcode' => array(
						'type'        => 'string',
						'maxLength'   => 2000,
						'description' => __( 'One [affibloom …] shortcode, e.g. [affibloom id="12" type="button"].', 'affibloom' ),
					),
					'block'     => array(
						'type'                 => 'object',
						'maxProperties'        => 40,
						// Open: the block keeps more attributes than a display reads. Core's validator bounds the shape and every value; what the attributes name is checked when the display is drawn (a 400 for one that names nothing).
						'additionalProperties' => array(
							'type'      => array( 'string', 'integer', 'number', 'boolean' ),
							'maxLength' => 1000,
						),
						'properties'           => array(
							'type'      => array(
								'type'        => 'string',
								'enum'        => array( '', 'single', 'button', 'image', 'grid', 'list', 'gallery', 'table' ),
								'description' => __( 'The kind of display; empty is a single box.', 'affibloom' ),
							),
							'productId' => array(
								'type'    => 'integer',
								'minimum' => 0,
							),
							'groupId'   => array(
								'type'    => 'integer',
								'minimum' => 0,
							),
							'tableId'   => array(
								'type'    => 'integer',
								'minimum' => 0,
							),
							'overrides' => array(
								'type'                 => 'object',
								'maxProperties'        => 60,
								'additionalProperties' => $value,
								'description'          => __( 'Attribute name to value, the names shortcode-reference lists.', 'affibloom' ),
							),
						),
						'description'          => __( 'A Product box block\'s attributes, as parse-shortcode answers them.', 'affibloom' ),
					),
					'post_id'   => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Draw the display as if inside this post; needs permission to edit it.', 'affibloom' ),
					),
				),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'html'      => $text,
					'styles'    => array(
						'type'  => 'array',
						'items' => $text,
					),
					'script'    => $text,
					'root'      => $text,
					'shortcode' => $text,
					'edit_url'  => $text,
				),
				'required'   => array( 'html', 'styles', 'script', 'root', 'shortcode', 'edit_url' ),
			),
			static fn( array $input ): bool => current_user_can( Capabilities::INSERT_BOXES )
				&& ( ! isset( $input['post_id'] ) || ! is_int( $input['post_id'] ) || current_user_can( 'edit_post', $input['post_id'] ) ),
			function ( array $input ): array {
				$has_text  = array_key_exists( 'shortcode', $input );
				$has_block = array_key_exists( 'block', $input );
				if ( $has_text === $has_block ) {
					throw Errors::invalid_input( __( 'Give exactly one of shortcode (the [affibloom …] text) or block (a Product box block\'s attributes).', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				$post      = is_int( $input['post_id'] ?? null ) ? $input['post_id'] : 0;
				$can_edit  = current_user_can( Capabilities::PRODUCTS );
				$renderer  = ( $this->renderer )();
				$block     = is_array( $input['block'] ?? null ) ? $input['block'] : array();
				$displayed = $has_text
					? $renderer->render_text( is_string( $input['shortcode'] ?? null ) ? $input['shortcode'] : '', $post, $can_edit )
					: $renderer->render( $block, $post, $can_edit );
				if ( null === $displayed ) {
					throw Errors::invalid_input( __( 'That names no display Affibloom can draw. A shortcode must be exactly one [affibloom …]; a block needs a product (single, button, image), a group (grid, list, gallery) or a table.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return $displayed;
			},
			array( 'rest:POST /editor/preview' )
		);
	}

	/**
	 * `get-schema-preview`.
	 */
	private function get_schema_preview(): Ability {
		$text  = array( 'type' => 'string' );
		$lines = array(
			'type'  => 'array',
			'items' => $text,
		);

		return new Ability(
			'affibloom/get-schema-preview',
			__( 'Preview a product\'s review schema', 'affibloom' ),
			__( 'Shows what the review schema of a product\'s box says, as the editor\'s Schema panel and the page\'s head read it: author (the post\'s author; empty without post), price (two decimals; empty when the product shows none), currency (Amazon\'s for an Amazon product with stored data, else USD), rating, pros and cons, and json_ld, the exact structured data a box with Review and Pro/Con schema on prints in the head (null when the box would print nothing). The JSON-LD names the post\'s author, so post needs permission to edit that post. A product that is not published is a 404. Read-only: nothing is saved and no address is looked up.', 'affibloom' ),
			Category::Displays,
			Toolset::Main,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'product' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The product\'s id.', 'affibloom' ),
					),
					'post'    => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The post the box sits in, for the review\'s author; needs permission to edit it.', 'affibloom' ),
					),
				),
				'required'             => array( 'product' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'author'   => $text,
					'price'    => $text,
					'currency' => $text,
					'rating'   => $text,
					'pros'     => $lines,
					'cons'     => $lines,
					'json_ld'  => array( 'type' => array( 'string', 'null' ) ),
				),
				'required'   => array( 'author', 'price', 'currency', 'rating', 'pros', 'cons', 'json_ld' ),
			),
			// The review names the post's author: its editors only, as the REST route asks (R47).
			static fn( array $input ): bool => current_user_can( Capabilities::INSERT_BOXES )
				&& ( ! isset( $input['post'] ) || ! is_int( $input['post'] ) || current_user_can( 'edit_post', $input['post'] ) ),
			function ( array $input ): array {
				$product = is_int( $input['product'] ?? null ) ? $input['product'] : 0;
				$post    = is_int( $input['post'] ?? null ) ? $input['post'] : 0;
				$schema  = ( $this->schema )();
				$now     = ( $this->clock )();
				$fields  = $schema->fields( $product, $post, $now );
				if ( null === $fields ) {
					throw Errors::not_found( 'affibloom_product_not_found', __( 'This product does not exist.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				$json_ld = $schema->jsonld(
					$product,
					$post,
					array(
						'review'    => true,
						'pros_cons' => true,
						'price'     => '',
						'currency'  => '',
					),
					$now
				);

				return $fields + array( 'json_ld' => $json_ld );
			},
			array( 'rest:GET /editor/schema' )
		);
	}
}
