<?php
/**
 * The shortcode abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Shortcode\ShortcodeCodec;
use Affibloom\Application\Shortcode\ShortcodeSpec;
use Affibloom\Domain\Shortcode\DisplayKind;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Toolset;
use Closure;
use InvalidArgumentException;

/**
 * Reading and writing the `[affibloom]` shortcode (Phase A design 5.4; Task AG14): `parse-shortcode` turns text into what
 * it draws and how the block holds it, `build-shortcode` turns a kind, a target and attributes into the text and the block
 * markup, and `shortcode-reference` lists every attribute the shortcode reads, as an MCP resource. All three only compute:
 * none reads a product or writes a post.
 */
final class DisplayAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): ShortcodeCodec $codec Builds the codec when an ability runs.
	 */
	public function __construct( private Closure $codec ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->parse_shortcode(), $this->build_shortcode(), $this->shortcode_reference() );
	}

	/**
	 * A map of text to text, as an object (empty maps encode as `[]`, which core's validator accepts as an object).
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
					'attributes' => $found['attributes'],
					'block'      => null === $block ? null : array(
						'type'       => $block['type'],
						'product_id' => $block['product'],
						'group_id'   => $block['group_id'],
						'table_id'   => $block['table'],
						'overrides'  => $block['overrides'],
						'schema'     => $block['schema'],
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
			__( 'Writes the [affibloom …] shortcode for a display, and the block markup to put in a post. Give the kind (single, button, image, link, field, grid, list, gallery, table or ai-text), its target (product id for the product kinds, group slug for grid, list and gallery, table id for table; an ai-text display names its prompt as an attribute) and attributes by name (see shortcode-reference). Answers the shortcode text, block_markup, form ("block": the Product box block holds every attribute; "shortcode": a Shortcode block, because the block cannot draw this kind or would lose some attribute, with the reason) and dropped (names given that do not apply to this kind, left out). An unknown attribute name, a value outside what an attribute takes, or a value holding a double quote or a closing bracket is a 400 naming it. Read-only: nothing is saved or inserted; put the markup in the post with WordPress\'s own tools.', 'affibloom' ),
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
			__( 'Every attribute the [affibloom …] shortcode reads, and every kind of display. For each attribute: its name, the kinds it applies to, its type (string, integer, url, enum, or toggle), the values it takes (all of them for an enum; the one that switches a toggle), and whether the Product box block can keep it (block, and the kinds it keeps it for). For each kind: what names its target (product, group, table or prompt) and whether the block draws it. Read-only; it never changes with the site, only with the plugin.', 'affibloom' ),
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
							),
							'required'   => array( 'name', 'kinds', 'type', 'values', 'block', 'block_kinds' ),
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
}
