<?php
/**
 * The comparison table abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Tables\TableData;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Domain\Table\TablePage;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Schemas;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Interface\Preview\TablePreview;
use Closure;

/**
 * Reading comparison tables (Phase A design 5.4; Tasks AG12, AG13): the list the Tables screen and the editor's "Choose a
 * Table" show, one table as the builder holds it, the posts a table is shown in, and the table as readers see it.
 */
final class TableAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): TableData    $data    Builds the reader when an ability runs.
	 * @param Closure(): TablePreview $preview Builds the preview when an ability runs.
	 */
	public function __construct( private Closure $data, private Closure $preview ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		$int  = array( 'type' => 'integer' );
		$text = array( 'type' => 'string' );
		$id   = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$bool = array( 'type' => 'boolean' );
		$may  = static fn( array $input ): bool => Permissions::products()( $input ) || Permissions::insert_boxes()( $input );

		return array(
			new Ability(
				'affibloom/list-tables',
				__( 'List comparison tables', 'affibloom' ),
				__( 'Lists the comparison tables, oldest first, one page at a time, optionally searched by name. Each has its id, title, layout (column or row), theme, how many products it holds, and in how many posts it is shown. Read-only; use get-table for one table in full.', 'affibloom' ),
				Category::Tables,
				Toolset::Main,
				Annotations::read(),
				array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'default'              => array(),
					'properties'           => array(
						'search' => array(
							'type'        => 'string',
							'maxLength'   => 200,
							'description' => __( 'Part of a table title; spaces match anything.', 'affibloom' ),
						),
					) + Schemas::paging( TablePage::PER_PAGE, 50 ),
				),
				Schemas::page_of(
					array(
						'type'       => 'object',
						'properties' => array(
							'id'            => $int,
							'title'         => $text,
							'style'         => $text,
							'theme'         => $text,
							'product_count' => $int,
							'locations'     => $int,
						),
						'required'   => array( 'id', 'title', 'style', 'theme', 'product_count', 'locations' ),
					)
				),
				$may,
				fn( array $input ): array => ( $this->data )()->list(
					SearchTerm::from_input( sanitize_text_field( is_string( $input['search'] ?? null ) ? $input['search'] : '' ) ),
					max( 1, (int) ( $input['page'] ?? 1 ) ),
					min( 50, max( 1, (int) ( $input['per_page'] ?? TablePage::PER_PAGE ) ) )
				),
				array( 'rest:GET /tables' )
			),
			new Ability(
				'affibloom/get-table',
				__( 'Get a comparison table', 'affibloom' ),
				__( 'Reads one comparison table as the builder holds it: title, layout, theme, whether it shows headers and field names, its revision, its products (name, badge, and the live price of an Amazon product), its rows with the fields each shows (the first row is the product header), and every cell by product id then field id. A button cell answers its text in values and its text and address in buttons. Read-only. An unknown id is a 404.', 'affibloom' ),
				Category::Tables,
				Toolset::Main,
				Annotations::read(),
				array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'default'              => array(),
					'properties'           => array(
						'id' => $id + array( 'description' => __( "The table's id, from list-tables.", 'affibloom' ) ),
					),
					'required'             => array( 'id' ),
				),
				array(
					'type'       => 'object',
					'properties' => array(
						'id'              => $int,
						'title'           => $text,
						'style'           => $text,
						'theme'           => $text,
						'show_headers'    => $bool,
						'show_field_name' => $bool,
						'revision'        => $int,
						'products'        => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'id'           => $int,
									'name'         => $text,
									'badge'        => $text,
									'amazon_price' => $text,
								),
								'required'   => array( 'id', 'name', 'badge', 'amazon_price' ),
							),
						),
						'rows'            => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'id'     => $text,
									'fields' => array(
										'type'  => 'array',
										'items' => array(
											'type'       => 'object',
											'properties' => array(
												'id'   => $int,
												'name' => $text,
												'kind' => $text,
											),
											'required'   => array( 'id', 'name', 'kind' ),
										),
									),
								),
								'required'   => array( 'id', 'fields' ),
							),
						),
						'values'          => array(
							'type'                 => 'object',
							'additionalProperties' => array(
								'type'                 => 'object',
								'additionalProperties' => $text,
							),
						),
						'buttons'         => array(
							'type'                 => 'object',
							'additionalProperties' => array(
								'type'                 => 'object',
								'additionalProperties' => array(
									'type'       => 'object',
									'properties' => array(
										'button_text' => $text,
										'url'         => $text,
									),
									'required'   => array( 'button_text', 'url' ),
								),
							),
						),
					),
					'required'   => array( 'id', 'title', 'style', 'theme', 'show_headers', 'show_field_name', 'revision', 'products', 'rows', 'values', 'buttons' ),
				),
				Permissions::products(),
				function ( array $input ): array {
					$table = ( $this->data )()->of( (int) ( $input['id'] ?? 0 ) );
					if ( null === $table ) {
						throw Errors::not_found( 'affibloom_table_not_found', __( 'That table does not exist.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
					}

					// Only the ability's answer: a table with no cells has empty maps, which must encode as {} (TableData stays as REST uses it).
					$table['values']  = Schemas::map( $table['values'] );
					$table['buttons'] = Schemas::map( $table['buttons'] );

					return $table;
				},
				array( 'ext:Api::table' )
			),
			new Ability(
				'affibloom/list-table-locations',
				__( 'List where a table is shown', 'affibloom' ),
				__( 'Lists the posts a comparison table is shown in, six a page, each with its post id, title, edit address and public address. A post you may not read keeps its row, with no title or addresses; the edit address is only given for a post you may edit. A page past the end answers the last page. Read-only. An unknown table id is a 404.', 'affibloom' ),
				Category::Tables,
				Toolset::Main,
				Annotations::read(),
				array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'default'              => array(),
					'properties'           => array(
						'id'   => $id + array( 'description' => __( "The table's id, from list-tables.", 'affibloom' ) ),
						'page' => Schemas::page(),
					),
					'required'             => array( 'id' ),
				),
				Schemas::page_of(
					array(
						'type'       => 'object',
						'properties' => array(
							'post_id'  => $int,
							'title'    => $text,
							'edit_url' => $text,
							'url'      => $text,
						),
						'required'   => array( 'post_id', 'title', 'edit_url', 'url' ),
					)
				),
				Permissions::products(),
				function ( array $input ): array {
					$places = ( $this->data )()->places( (int) ( $input['id'] ?? 0 ), max( 1, (int) ( $input['page'] ?? 1 ) ) );
					if ( null === $places ) {
						throw Errors::not_found( 'affibloom_table_not_found', __( 'That table does not exist.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
					}

					return $places;
				},
				array( 'rest:GET /tables/(?P<id>\d+)/locations' )
			),
			new Ability(
				'affibloom/preview-table',
				__( 'Preview a comparison table', 'affibloom' ),
				__( 'Draws a comparison table as readers see it, the same drawing the builder\'s Preview Table shows. Answers its html, the stylesheet addresses (styles), the :root and icon CSS (root) and the phone script address (script) a frame needs to show it. Read-only. An unknown id is a 404.', 'affibloom' ),
				Category::Tables,
				Toolset::Main,
				Annotations::read(),
				array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'default'              => array(),
					'properties'           => array(
						'id' => $id + array( 'description' => __( "The table's id, from list-tables.", 'affibloom' ) ),
					),
					'required'             => array( 'id' ),
				),
				array(
					'type'       => 'object',
					'properties' => array(
						'html'   => $text,
						'styles' => array(
							'type'  => 'array',
							'items' => $text,
						),
						'root'   => $text,
						'script' => $text,
					),
					'required'   => array( 'html', 'styles', 'root', 'script' ),
				),
				Permissions::products(),
				function ( array $input ): array {
					$frame = ( $this->preview )()->of( (int) ( $input['id'] ?? 0 ) );
					if ( null === $frame ) {
						throw Errors::not_found( 'affibloom_table_not_found', __( 'That table does not exist.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
					}

					return $frame;
				},
				array( 'rest:GET /tables/(?P<id>\d+)/preview' )
			),
		);
	}
}
