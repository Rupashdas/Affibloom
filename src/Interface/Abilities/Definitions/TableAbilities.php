<?php
/**
 * The comparison table abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Tables\TableData;
use Affibloom\Application\Tables\TableService;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Domain\Table\Table;
use Affibloom\Domain\Table\TablePage;
use Affibloom\Domain\Table\TableStyle;
use Affibloom\Domain\Table\TableTheme;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Schemas;
use Affibloom\Interface\Abilities\TableRevision;
use Affibloom\Interface\Preview\TablePreview;
use Closure;

/**
 * The comparison table abilities (Phase A design 5.4). Reading (Tasks AG12, AG13): the list the Tables screen and the
 * editor's "Choose a Table" show, one table as the builder holds it, the posts a table is shown in, and the table as readers
 * see it. Writing (Task AG37): create, change the settings of, copy and delete a table; the builder's own writes follow in
 * AG38 to AG40, all through `TableRevision`.
 */
final class TableAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): TableData    $data    Builds the reader when an ability runs.
	 * @param Closure(): TablePreview $preview Builds the preview when an ability runs.
	 * @param Closure(): TableService $tables  Builds the service the writes use when an ability runs.
	 */
	public function __construct( private Closure $data, private Closure $preview, private Closure $tables ) {}

	/**
	 * The most characters a table's title may have in a call. Neither the Tables screen nor REST limits it; the post's title
	 * column holds 65,535 bytes, and a title is stored at most five bytes a character (an & becomes &amp;), so 10,000 fits.
	 */
	private const TITLE_MAX = 10000;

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
			$this->create_table(),
			$this->update_table(),
			$this->clone_table(),
			$this->delete_table(),
		);
	}

	/**
	 * The table's id, as every ability that names one takes it.
	 *
	 * @return array<string, mixed>
	 */
	private static function id(): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( "The table's id, from list-tables.", 'affibloom' ),
		);
	}

	/**
	 * The title, as create-table and update-table take it.
	 *
	 * @return array<string, mixed>
	 */
	private static function title(): array {
		return array(
			'type'        => 'string',
			'maxLength'   => self::TITLE_MAX,
			'description' => __( 'The table\'s title, at most 10,000 characters. Tags are stripped; it may not be blank.', 'affibloom' ),
		);
	}

	/**
	 * The create-table ability.
	 */
	private function create_table(): Ability {
		return new Ability(
			'affibloom/create-table',
			__( 'Create a comparison table', 'affibloom' ),
			__( 'Makes a new, empty comparison table, as the Tables screen\'s Create Table does. Send title (required) and, if you like, style: column (the default) or row. The title is cleaned as the screen cleans it (tags stripped, spaces trimmed); a title that is blank once cleaned is refused with 422 (code affibloom_invalid_field, the message under title) and nothing is made. A title may be at most 10,000 characters, and a longer one is refused with 400 (code ability_invalid_input). Answers the new table\'s id and its revision. Add products with add-table-products.', 'affibloom' ),
			Category::Tables,
			new Annotations( false, false, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'title' => self::title(),
					'style' => self::style(),
				),
				'required'             => array( 'title' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'id'       => array( 'type' => 'integer' ),
					'revision' => array( 'type' => 'integer' ),
				),
				'required'   => array( 'id', 'revision' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$table = ( $this->tables )()->create(
					sanitize_text_field( is_string( $input['title'] ?? null ) ? $input['title'] : '' ),
					TableStyle::from( is_string( $input['style'] ?? null ) ? $input['style'] : TableStyle::Column->value )
				);

				return array(
					'id'       => (int) $table->id,
					'revision' => $table->revision,
				);
			},
			array( 'rest:POST /tables' )
		);
	}

	/**
	 * The table's layout, as create-table and update-table take it.
	 *
	 * @return array<string, mixed>
	 */
	private static function style(): array {
		return array(
			'type'        => 'string',
			'enum'        => array( TableStyle::Column->value, TableStyle::Row->value ),
			'description' => __( 'column (products side by side) or row (products one under another); a table made without one is column.', 'affibloom' ),
		);
	}

	/**
	 * The update-table ability.
	 */
	private function update_table(): Ability {
		$bool = array( 'type' => 'boolean' );

		return new Ability(
			'affibloom/update-table',
			__( 'Change a table\'s settings', 'affibloom' ),
			__( 'Changes a comparison table\'s settings: any of title, style, theme, show_headers and show_field_name. A key you leave out keeps what the table has; send at least one, or the call is refused with 400 and nothing is written. Send the revision from get-table: a table that was changed since is refused with 409 (code affibloom_table_changed), data.revision holds the current revision, and nothing is written; read the table again and repeat the call. A blank title is refused with 422 (code affibloom_invalid_field, the message under title), an unknown table with 404. A value outside style or theme, or a title over 10,000 characters, is refused with 400 (code ability_invalid_input). Answers the table\'s settings (id, title, style, theme, show_headers, show_field_name) and its new revision.', 'affibloom' ),
			Category::Tables,
			new Annotations( false, false, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'              => self::id(),
					'revision'        => TableRevision::input(),
					'title'           => self::title(),
					'style'           => self::style(),
					'theme'           => array(
						'type'        => 'string',
						'enum'        => TableTheme::ALL,
						'description' => __( 'The look of the table.', 'affibloom' ),
					),
					'show_headers'    => $bool + array( 'description' => __( 'Whether the table shows its column or row headers.', 'affibloom' ) ),
					'show_field_name' => $bool + array( 'description' => __( 'Whether the table shows the field names.', 'affibloom' ) ),
				),
				'required'             => array( 'id', 'revision' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'id'              => array( 'type' => 'integer' ),
					'title'           => array( 'type' => 'string' ),
					'style'           => array( 'type' => 'string' ),
					'theme'           => array( 'type' => 'string' ),
					'show_headers'    => $bool,
					'show_field_name' => $bool,
					'revision'        => array( 'type' => 'integer' ),
				),
				'required'   => array( 'id', 'title', 'style', 'theme', 'show_headers', 'show_field_name', 'revision' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$changes = array_intersect_key( $input, array_flip( array( 'title', 'style', 'theme', 'show_headers', 'show_field_name' ) ) );
				if ( array() === $changes ) {
					throw Errors::invalid_input( __( 'Send at least one of title, style, theme, show_headers and show_field_name: there is nothing to change.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				if ( isset( $changes['title'] ) ) {
					$changes['title'] = sanitize_text_field( is_string( $changes['title'] ) ? $changes['title'] : '' );
				}
				$service = ( $this->tables )();
				$id      = (int) ( $input['id'] ?? 0 );
				$table   = TableRevision::write( $service, $id, static fn(): ?Table => $service->update( $id, (int) ( $input['revision'] ?? 0 ), $changes ) );

				return array(
					'id'              => (int) $table->id,
					'title'           => wp_specialchars_decode( $table->name, ENT_QUOTES ),
					'style'           => $table->style->value,
					'theme'           => $table->theme,
					'show_headers'    => $table->show_headers,
					'show_field_name' => $table->show_field_name,
					'revision'        => $table->revision,
				);
			},
			array( 'rest:PATCH /tables/(?P<id>\d+)' )
		);
	}

	/**
	 * The clone-table ability.
	 */
	private function clone_table(): Ability {
		return new Ability(
			'affibloom/clone-table',
			__( 'Copy a comparison table', 'affibloom' ),
			__( 'Makes a copy of a comparison table with everything in it (products, badges, fields, values and settings), titled with " - Copy" added to the original\'s title. The original is not changed, and the copy is not placed in any content. An unknown table is a 404. Answers the id of the copy.', 'affibloom' ),
			Category::Tables,
			new Annotations( false, false, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id' => self::id(),
				),
				'required'             => array( 'id' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'id' => array( 'type' => 'integer' ),
				),
				'required'   => array( 'id' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$copy = ( $this->tables )()->clone( (int) ( $input['id'] ?? 0 ) );
				if ( null === $copy ) {
					throw TableRevision::gone();
				}

				return array( 'id' => (int) $copy['table']->id );
			},
			array( 'rest:POST /tables/(?P<id>\d+)/clone' )
		);
	}

	/**
	 * The delete-table ability.
	 */
	private function delete_table(): Ability {
		return new Ability(
			'affibloom/delete-table',
			__( 'Delete a comparison table', 'affibloom' ),
			__( 'Deletes a comparison table for good, with its products, fields and values; this cannot be undone. Without confirm: true the call is refused with a 400 and deletes nothing; send confirm: true only after the user agreed. A table that is placed in content (shown in any post) is refused with 409 (code affibloom_table_in_use) and nothing is deleted: take it out of that content first (list-table-locations shows where). An unknown table is a 404. Answers the id it deleted.', 'affibloom' ),
			Category::Tables,
			new Annotations( false, true, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'      => self::id(),
					'confirm' => Schemas::confirm(),
				),
				'required'             => array( 'id' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'id' => array( 'type' => 'integer' ),
				),
				'required'   => array( 'id' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$id = (int) ( $input['id'] ?? 0 );
				if ( ! ( $this->tables )()->delete( $id ) ) {
					throw TableRevision::gone();
				}

				return array( 'id' => $id );
			},
			array( 'rest:DELETE /tables/(?P<id>\d+)' ),
			array(),
			Confirm::Always
		);
	}
}
