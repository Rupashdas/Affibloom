<?php
/**
 * The comparison table abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Tables\TableCellInput;
use Affibloom\Application\Tables\TableData;
use Affibloom\Application\Tables\TableService;
use Affibloom\Domain\Fields\FieldType;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Domain\Table\Table;
use Affibloom\Domain\Table\TableChanged;
use Affibloom\Domain\Table\TablePage;
use Affibloom\Domain\Table\TableRuleBroken;
use Affibloom\Domain\Table\TableStyle;
use Affibloom\Domain\Table\TableTheme;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Reversibility;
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
	 * What a row's id may be: any text without control characters. Ids are only looked up by exact match, never made from input,
	 * and printed escaped, so nothing narrower is needed; and a table moved in from Lasso (which copies its own ids) or put by
	 * the Extension (which does not check them) may hold ids with a dot or a space, which the agent must still be able to name.
	 * Ids this plugin makes are "g_" and twelve hex digits. The pattern has no "/" or "#", so core's delimiters need no escaping.
	 */
	private const ROW_PATTERN = '^[^\x00-\x1f\x7f]+$';

	/** The most characters a row's id may have in a call: the ability's own limit, far above any id seen. */
	private const ROW_MAX = 200;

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
			$this->add_table_products(),
			$this->remove_table_product(),
			$this->set_table_product_badge(),
			$this->add_table_row(),
			$this->remove_table_row(),
			$this->add_table_row_field(),
			$this->remove_table_row_field(),
			$this->move_table_field(),
			$this->reorder_table(),
			$this->set_table_cell(),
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
			__( 'Makes a new, empty comparison table, as the Tables screen\'s Create Table does. Send title (required) and, if you like, style: column (the default) or row. The title is cleaned as the screen cleans it (tags, line breaks and percent codes removed, spaces collapsed and trimmed); a title that is blank once cleaned is refused with 422 (code affibloom_invalid_field, the message under title) and nothing is made. A title may be at most 10,000 characters, and a longer one is refused with 400 (code ability_invalid_input). Answers the new table\'s id and its revision. Add products with add-table-products.', 'affibloom' ),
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
			__( 'Changes a comparison table\'s settings: any of title, style, theme, show_headers and show_field_name. A key you leave out keeps what the table has; send at least one, or the call is refused with 400 (code affibloom_invalid_input) and nothing is written. Send the revision from get-table: a table that was changed since is refused with 409 (code affibloom_table_changed), data.revision holds the current revision, and nothing is written; read the table again and repeat the call. A blank title is refused with 422 (code affibloom_invalid_field, the message under title), an unknown table with 404. A value outside style or theme, or a title over 10,000 characters, is refused with 400 (code ability_invalid_input). Answers the table\'s settings (id, title, style, theme, show_headers, show_field_name) and its new revision.', 'affibloom' ),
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
			__( 'Deletes a comparison table for good, with its products, fields and values; this cannot be undone. Without confirm: true the call is refused with a 400 and deletes nothing. A table that is placed in content (shown in any post) is refused with 409 (code affibloom_table_in_use) and nothing is deleted: take it out of that content first (list-table-locations shows where). An unknown table is a 404. Answers the id it deleted.', 'affibloom' ),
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
			Confirm::Always,
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The product's id, as the abilities that name a product in a table take it.
	 *
	 * @return array<string, mixed>
	 */
	private static function product(): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( "The product's id: one that is in the table, from get-table.", 'affibloom' ),
		);
	}

	/**
	 * The output of the abilities that add or take out products: the new revision and how many products the table has.
	 *
	 * @param array<string, mixed> $more What else the call answers.
	 * @return array<string, mixed>
	 */
	private static function counted( array $more = array() ): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'revision'      => array( 'type' => 'integer' ),
				'product_count' => array( 'type' => 'integer' ),
			) + $more,
			'required'   => array_merge( array( 'revision', 'product_count' ), array_keys( $more ) ),
		);
	}

	/**
	 * The add-table-products ability.
	 */
	private function add_table_products(): Ability {
		return new Ability(
			'affibloom/add-table-products',
			__( 'Add a product or a group to a table', 'affibloom' ),
			__( 'Adds one product to a comparison table, last, or every published product of one group in the group\'s order, as the builder\'s Add Product and Add Group do. Send id, revision (from get-table) and exactly one of product or group; both or neither is refused with 400 (code affibloom_invalid_input) and nothing is written. The first product brings the table\'s starting layout, and each product starts with its own badge and its own values. A group\'s products that are in the table already are not added twice: their ids are listed in skipped (a product sent alone answers an empty skipped), and a group call that adds nothing (a group with no published products, or one whose products are all in the table already) is not refused and still moves the revision. A product that is not a published product is refused with 422 (code affibloom_table_product_invalid), one that is in the table with 409 (code affibloom_table_product_exists), a group that does not exist with 422 (code affibloom_table_group_invalid) and an unknown table with 404 (code affibloom_table_not_found). A table that was changed since your revision is refused with 409 (code affibloom_table_changed), data.revision holds the current revision and nothing is written; read the table again and repeat. A wrong type, or a product or group below 1, is refused with 400 (code ability_invalid_input). Answers the new revision, product_count (the products now in the table) and skipped.', 'affibloom' ),
			Category::Tables,
			new Annotations( false, false, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'       => self::id(),
					'revision' => TableRevision::input(),
					'product'  => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'One product to add, by its id. Send this or group, not both.', 'affibloom' ),
					),
					'group'    => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'A group, by its id: all its published products are added. Send this or product, not both.', 'affibloom' ),
					),
				),
				'required'             => array( 'id', 'revision' ),
			),
			self::counted(
				array(
					'skipped' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'integer' ),
						'description' => __( "The group's products that were in the table already and so were not added.", 'affibloom' ),
					),
				)
			),
			Permissions::products(),
			function ( array $input ): array {
				$has_product = isset( $input['product'] );
				$has_group   = isset( $input['group'] );
				if ( $has_product === $has_group ) {
					throw Errors::invalid_input( __( 'Send exactly one of product or group, not both and not neither.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				$service  = ( $this->tables )();
				$id       = (int) ( $input['id'] ?? 0 );
				$revision = (int) ( $input['revision'] ?? 0 );
				$group    = (int) ( $input['group'] ?? 0 );
				$product  = (int) ( $input['product'] ?? 0 );
				$before   = $has_group ? $service->get( $id ) : null;
				$skipped  = null === $before ? array() : array_values( array_intersect( $service->group_product_ids( $group ), $before->product_ids() ) );
				$table    = TableRevision::write(
					$service,
					$id,
					static fn(): ?Table => $has_group ? $service->add_group( $id, $revision, $group ) : $service->add_product( $id, $revision, $product )
				);

				return array(
					'revision'      => $table->revision,
					'product_count' => count( $table->products ),
					'skipped'       => $skipped,
				);
			},
			array( 'rest:POST /tables/(?P<id>\d+)/products' )
		);
	}

	/**
	 * The remove-table-product ability.
	 */
	private function remove_table_product(): Ability {
		return new Ability(
			'affibloom/remove-table-product',
			__( 'Take a product out of a table', 'affibloom' ),
			__( 'Takes one product out of a comparison table, with its cells (every value and button it has there); this cannot be undone. When it is the last product, the table\'s whole layout (its rows and fields) goes too, and the next product brings the starting layout again. The product itself is not deleted and stays in other tables. Without confirm: true the call is refused with a 400 (code affibloom_confirm_required) and changes nothing. A product that is not in the table is refused with 404 (code affibloom_table_product_missing) and an unknown table with 404 (code affibloom_table_not_found). A table that was changed since your revision is refused with 409 (code affibloom_table_changed), data.revision holds the current revision and nothing is written; read the table again and repeat. A wrong type is refused with 400 (code ability_invalid_input). Answers the new revision and product_count.', 'affibloom' ),
			Category::Tables,
			new Annotations( false, true, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'       => self::id(),
					'revision' => TableRevision::input(),
					'product'  => self::product(),
					'confirm'  => Schemas::confirm(),
				),
				'required'             => array( 'id', 'revision', 'product' ),
			),
			self::counted(),
			Permissions::products(),
			function ( array $input ): array {
				$service  = ( $this->tables )();
				$id       = (int) ( $input['id'] ?? 0 );
				$revision = (int) ( $input['revision'] ?? 0 );
				$product  = (int) ( $input['product'] ?? 0 );
				$table    = TableRevision::write( $service, $id, static fn(): ?Table => $service->remove_product( $id, $revision, $product ) );

				return array(
					'revision'      => $table->revision,
					'product_count' => count( $table->products ),
				);
			},
			array( 'rest:DELETE /tables/(?P<id>\d+)/products/(?P<product>\d+)' ),
			array(),
			Confirm::Always,
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The set-table-product-badge ability.
	 */
	private function set_table_product_badge(): Ability {
		return new Ability(
			'affibloom/set-table-product-badge',
			__( 'Set a product\'s badge in a table', 'affibloom' ),
			__( 'Sets the badge of one product in one comparison table: the label on its header, such as "Best value". A badge is text or icon markup, cleaned as the builder cleans it: <script> and <style> blocks go with their content, of the HTML only <span> tags with a class (the site\'s icons) stay, and the text is trimmed. Send an empty badge to clear it. It may be at most 10,000 characters; a longer one is refused with 400 (code ability_invalid_input), which is a limit of this ability, as the builder sets none. Only this product\'s badge in this table changes, not the product\'s own badge or any other cell. A product that is not in the table is refused with 404 (code affibloom_table_product_missing) and an unknown table with 404 (code affibloom_table_not_found). A table that was changed since your revision is refused with 409 (code affibloom_table_changed), data.revision holds the current revision and nothing is written; read the table again and repeat. Answers the new revision and the badge as stored.', 'affibloom' ),
			Category::Tables,
			new Annotations( false, false, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'       => self::id(),
					'revision' => TableRevision::input(),
					'product'  => self::product(),
					'badge'    => array(
						'type'        => 'string',
						'maxLength'   => TableCellInput::BADGE_MAX,
						'description' => __( 'The badge: text or icon markup (span tags with a class); an empty string clears it.', 'affibloom' ),
					),
				),
				'required'             => array( 'id', 'revision', 'product', 'badge' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'revision' => array( 'type' => 'integer' ),
					'badge'    => array( 'type' => 'string' ),
				),
				'required'   => array( 'revision', 'badge' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$service  = ( $this->tables )();
				$id       = (int) ( $input['id'] ?? 0 );
				$revision = (int) ( $input['revision'] ?? 0 );
				$product  = (int) ( $input['product'] ?? 0 );
				$badge    = TableCellInput::badge( $input['badge'] ?? '' );
				$table    = TableRevision::write( $service, $id, static fn(): ?Table => $service->set_badge( $id, $revision, $product, $badge ) );
				$saved    = '';
				foreach ( $table->products as $entry ) {
					if ( $entry->id === $product ) {
						$saved = $entry->badge;
					}
				}

				return array(
					'revision' => $table->revision,
					'badge'    => $saved,
				);
			},
			array( 'rest:PATCH /tables/(?P<id>\d+)/products/(?P<product>\d+)' )
		);
	}

	/**
	 * A row's id, as the abilities that name a row take it.
	 *
	 * @param string $description What the row is for in this call.
	 * @return array<string, mixed>
	 */
	private static function row( string $description ): array {
		return array(
			'type'        => 'string',
			'pattern'     => self::ROW_PATTERN,
			'minLength'   => 1,
			'maxLength'   => self::ROW_MAX,
			'description' => $description,
		);
	}

	/**
	 * A field's id, as the abilities that name a field of a table take it.
	 *
	 * @return array<string, mixed>
	 */
	private static function field_id(): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( "The field's id, from list-fields (get-table shows the ids of the fields a table has).", 'affibloom' ),
		);
	}

	/**
	 * The output of the abilities that answer only the new revision.
	 *
	 * @return array<string, mixed>
	 */
	private static function revision_only(): array {
		return array(
			'type'       => 'object',
			'properties' => array( 'revision' => array( 'type' => 'integer' ) ),
			'required'   => array( 'revision' ),
		);
	}

	/**
	 * What every builder write's description ends with.
	 */
	private static function builder_refusals(): string {
		return __( 'A table that was changed since your revision is refused with 409 (code affibloom_table_changed), data.revision holds the current revision and nothing is written; read the table again and repeat. An unknown table is refused with 404 (code affibloom_table_not_found). A wrong type, a row id with other characters than letters, digits, _ and -, or a number below its minimum is refused with 400 (code ability_invalid_input).', 'affibloom' );
	}

	/**
	 * The 404 for a row that the table does not have. The code is the ability's own: REST answers affibloom_table_field_missing for it too.
	 *
	 * @param string $row  The row id sent.
	 * @param bool   $held Whether the table has the row (so it is the first row, which a call may not remove).
	 */
	private static function row_missing( string $row, bool $held ): AbilityFailure {
		if ( $held ) {
			/* translators: %s: a row id. */
			$message = sprintf( __( 'The row "%s" is the first row, which holds the product headers and cannot be removed.', 'affibloom' ), $row );
		} else {
			/* translators: %s: a row id. */
			$message = sprintf( __( 'The row "%s" is not in this table. Read the table with get-table for its rows.', 'affibloom' ), $row );
		}

		return Errors::not_found( 'affibloom_table_row_missing', $message );
	}

	/**
	 * One builder write on rows, with a missing row answered 404 `affibloom_table_row_missing`. The table's rule says
	 * `group_missing` or, for a field, `field_missing`, and REST answers `affibloom_table_field_missing` for both; a field
	 * that is not in an existing row keeps that code. The table is read again to tell which, so it counts only if it is still
	 * the table the write was refused on: one that moved on answers 409 and one that is gone answers 404, as every write does.
	 *
	 * @param TableService $service  The service.
	 * @param int          $id       The table.
	 * @param int          $revision The revision the call sent.
	 * @param list<string> $rows     The rows the write names, to tell a missing row from a missing field.
	 * @param Closure      $write    The write: `fn(): ?Table`.
	 * @throws AbilityFailure 404 `affibloom_table_row_missing` for a row the table does not have, or for the first row when it is to be removed; 404 `affibloom_table_not_found` or 409 `affibloom_table_changed` (with `data.revision`) when the table is gone or has moved on by the second read.
	 * @throws TableRuleBroken The write's other refusals, for `Errors::from`.
	 */
	private static function row_write( TableService $service, int $id, int $revision, array $rows, Closure $write ): Table {
		try {
			return TableRevision::write( $service, $id, $write );
		} catch ( TableRuleBroken $broken ) {
			throw self::row_refusal( $service, $id, $revision, $rows, $broken ) ?? $broken; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}
	}

	/**
	 * What a refused row write is answered with, or null to answer the table's own refusal.
	 *
	 * @param TableService    $service  The service.
	 * @param int             $id       The table.
	 * @param int             $revision The revision the call sent.
	 * @param list<string>    $rows     The rows the write names.
	 * @param TableRuleBroken $broken What the table refused with.
	 */
	private static function row_refusal( TableService $service, int $id, int $revision, array $rows, TableRuleBroken $broken ): ?AbilityFailure {
		if ( ! in_array( $broken->rule, array( 'group_missing', 'field_missing' ), true ) ) {
			return null;
		}
		$table = $service->get( $id );
		if ( null === $table ) {
			return TableRevision::gone();
		}
		if ( $table->revision !== $revision ) {
			$failure = Errors::from( new TableChanged( 'This table was changed in another window.' ) );

			return null === $failure ? null : new AbilityFailure( $failure->error_code, $failure->getMessage(), $failure->status, $failure->data + array( 'revision' => $table->revision ) );
		}
		$gone = array_values( array_diff( $rows, array_column( $table->groups, 'id' ) ) );
		$held = array() === $gone && 'group_missing' === $broken->rule && array() !== $rows;

		return array() === $gone && ! $held ? null : self::row_missing( $gone[0] ?? $rows[0], $held );
	}

	/**
	 * The add-table-row ability.
	 */
	private function add_table_row(): Ability {
		return new Ability(
			'affibloom/add-table-row',
			__( 'Add an empty row to a table', 'affibloom' ),
			__( 'Adds an empty row last to a comparison table, as the builder\'s Add Row does (a column in a table whose style is row; get-table calls both rows). It shows nothing until a field is added to it with add-table-row-field. Send id and revision (from get-table). A table with no product yet is refused with 409 (code affibloom_table_no_products), and so is one that already has an empty row waiting (code affibloom_table_empty_group): add a field to that one first. Answers row (the new row\'s id) and the new revision.', 'affibloom' ) . ' ' . self::builder_refusals(),
			Category::Tables,
			new Annotations( false, false, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'       => self::id(),
					'revision' => TableRevision::input(),
				),
				'required'             => array( 'id', 'revision' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'row'      => array(
						'type'    => 'string',
						'pattern' => self::ROW_PATTERN,
					),
					'revision' => array( 'type' => 'integer' ),
				),
				'required'   => array( 'row', 'revision' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$service = ( $this->tables )();
				$id      = (int) ( $input['id'] ?? 0 );
				$table   = TableRevision::write( $service, $id, static fn(): ?Table => $service->add_line( $id, (int) ( $input['revision'] ?? 0 ) ) );
				$rows    = array_column( $table->groups, 'id' );

				return array(
					'row'      => (string) end( $rows ),
					'revision' => $table->revision,
				);
			},
			array( 'rest:POST /tables/(?P<id>\d+)/groups' )
		);
	}

	/**
	 * The remove-table-row ability.
	 */
	private function remove_table_row(): Ability {
		return new Ability(
			'affibloom/remove-table-row',
			__( 'Remove a row from a table', 'affibloom' ),
			__( 'Takes one row out of a comparison table, with the fields it shows, for every product (a column in a table whose style is row). The row itself cannot be brought back: its place in the table and its ID are gone for good, and a row you add later is a new row with a new ID, put last. The values the products have for those fields are kept: add-table-row and then add-table-row-field put a field into the new row with its values again. The products and the other rows are not changed. The first row (the one that holds the product headers) cannot be removed and is refused as a row that is not there. Without confirm: true the call is refused with a 400 (code affibloom_confirm_required) and changes nothing. A row the table does not have is refused with 404 (code affibloom_table_row_missing). Answers the new revision.', 'affibloom' ) . ' ' . self::builder_refusals(),
			Category::Tables,
			new Annotations( false, true, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'       => self::id(),
					'revision' => TableRevision::input(),
					'row'      => self::row( __( "The row's id, from get-table. The first row cannot be removed.", 'affibloom' ) ),
					'confirm'  => Schemas::confirm(),
				),
				'required'             => array( 'id', 'revision', 'row' ),
			),
			self::revision_only(),
			Permissions::products(),
			function ( array $input ): array {
				$service = ( $this->tables )();
				$id      = (int) ( $input['id'] ?? 0 );
				$row     = (string) ( $input['row'] ?? '' );
				$table   = self::row_write( $service, $id, (int) ( $input['revision'] ?? 0 ), array( $row ), static fn(): ?Table => $service->remove_group( $id, (int) ( $input['revision'] ?? 0 ), $row ) );

				return array( 'revision' => $table->revision );
			},
			array( 'rest:DELETE /tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)' ),
			array(),
			Confirm::Always,
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The add-table-row-field ability.
	 */
	private function add_table_row_field(): Ability {
		return new Ability(
			'affibloom/add-table-row-field',
			__( 'Add a field to a table row', 'affibloom' ),
			__( 'Adds one field last to a row of a comparison table, for every product: each product\'s cell gets the value it had in this table before if any, else the value the product has for the field. A field may be in a table once. Send id, revision, row and field. A field that is in the table already (in any row) is refused with 409 (code affibloom_table_field_exists), a table with no product with 409 (code affibloom_table_no_products), a field that does not exist with 422 (code affibloom_table_field_invalid) and a row the table does not have with 404 (code affibloom_table_row_missing). Answers the new revision.', 'affibloom' ) . ' ' . self::builder_refusals(),
			Category::Tables,
			new Annotations( false, false, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'       => self::id(),
					'revision' => TableRevision::input(),
					'row'      => self::row( __( "The row's id, from get-table.", 'affibloom' ) ),
					'field'    => self::field_id(),
				),
				'required'             => array( 'id', 'revision', 'row', 'field' ),
			),
			self::revision_only(),
			Permissions::products(),
			function ( array $input ): array {
				$service = ( $this->tables )();
				$id      = (int) ( $input['id'] ?? 0 );
				$row     = (string) ( $input['row'] ?? '' );
				$table   = self::row_write( $service, $id, (int) ( $input['revision'] ?? 0 ), array( $row ), static fn(): ?Table => $service->add_field( $id, (int) ( $input['revision'] ?? 0 ), $row, (int) ( $input['field'] ?? 0 ) ) );

				return array( 'revision' => $table->revision );
			},
			array( 'rest:POST /tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)/fields' )
		);
	}

	/**
	 * The remove-table-row-field ability.
	 */
	private function remove_table_row_field(): Ability {
		return new Ability(
			'affibloom/remove-table-row-field',
			__( 'Remove a field from a table row', 'affibloom' ),
			__( 'Takes one field out of a row of a comparison table, for every product. The values the products have for it are kept, so adding the field back brings them back; the field itself and its values elsewhere are not changed. A row left empty by this goes too, except the first row. Send id, revision, row and field. A field the row does not hold is refused with 404 (code affibloom_table_field_missing), a row the table does not have with 404 (code affibloom_table_row_missing). Answers the new revision.', 'affibloom' ) . ' ' . self::builder_refusals(),
			Category::Tables,
			new Annotations( false, false, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'       => self::id(),
					'revision' => TableRevision::input(),
					'row'      => self::row( __( "The row's id, from get-table.", 'affibloom' ) ),
					'field'    => self::field_id(),
				),
				'required'             => array( 'id', 'revision', 'row', 'field' ),
			),
			self::revision_only(),
			Permissions::products(),
			function ( array $input ): array {
				$service = ( $this->tables )();
				$id      = (int) ( $input['id'] ?? 0 );
				$row     = (string) ( $input['row'] ?? '' );
				$table   = self::row_write( $service, $id, (int) ( $input['revision'] ?? 0 ), array( $row ), static fn(): ?Table => $service->remove_field( $id, (int) ( $input['revision'] ?? 0 ), $row, (int) ( $input['field'] ?? 0 ) ) );

				return array( 'revision' => $table->revision );
			},
			array( 'rest:DELETE /tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)/fields/(?P<field>\d+)' )
		);
	}

	/**
	 * The move-table-field ability.
	 */
	private function move_table_field(): Ability {
		return new Ability(
			'affibloom/move-table-field',
			__( 'Move a field to another table row', 'affibloom' ),
			__( 'Moves one field from a row of a comparison table to another row, for every product, with its values. position is its place in the new row from 0 (the default, first); a number past the end puts it last. A row left empty by this goes too, except the first row. Send id, revision, row (where the field is now), field, to_row and, if you like, position. A to_row that is the same as row is refused with 409 (code affibloom_table_field_exists), a field that row does not hold with 404 (code affibloom_table_field_missing) and a row the table does not have (row or to_row) with 404 (code affibloom_table_row_missing). To change a field\'s place inside its row use reorder-table with cell. Answers the new revision.', 'affibloom' ) . ' ' . self::builder_refusals(),
			Category::Tables,
			new Annotations( false, false, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'       => self::id(),
					'revision' => TableRevision::input(),
					'row'      => self::row( __( 'The id of the row the field is in now, from get-table.', 'affibloom' ) ),
					'field'    => self::field_id(),
					'to_row'   => self::row( __( 'The id of the row it goes to; not the row it is in.', 'affibloom' ) ),
					'position' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => __( 'Its place in the new row, from 0; left out it is 0 (first). A number past the end puts it last.', 'affibloom' ),
					),
				),
				'required'             => array( 'id', 'revision', 'row', 'field', 'to_row' ),
			),
			self::revision_only(),
			Permissions::products(),
			function ( array $input ): array {
				$service = ( $this->tables )();
				$id      = (int) ( $input['id'] ?? 0 );
				$row     = (string) ( $input['row'] ?? '' );
				$to      = (string) ( $input['to_row'] ?? '' );
				try {
					$table = self::row_write( $service, $id, (int) ( $input['revision'] ?? 0 ), array( $row, $to ), static fn(): ?Table => $service->move_field( $id, (int) ( $input['revision'] ?? 0 ), $row, (int) ( $input['field'] ?? 0 ), $to, (int) ( $input['position'] ?? 0 ) ) );
				} catch ( TableRuleBroken $broken ) {
					if ( 'field_exists' === $broken->rule ) {
						throw new AbilityFailure( 'affibloom_table_field_exists', __( 'to_row is the same as row: send a different row, or use reorder-table with cell to change a field\'s place in its row.', 'affibloom' ), 409 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
					}
					throw $broken;
				}

				return array( 'revision' => $table->revision );
			},
			array( 'rest:POST /tables/(?P<id>\d+)/groups/(?P<group>[A-Za-z0-9_-]+)/fields/(?P<field>\d+)/move' )
		);
	}

	/**
	 * The reorder-table ability.
	 */
	private function reorder_table(): Ability {
		return new Ability(
			'affibloom/reorder-table',
			__( 'Put a table\'s products, rows or a row\'s fields in a new order', 'affibloom' ),
			__( 'Changes the order inside a comparison table: send exactly one of products (every product id the table has, in the new order), rows (every row id, in the new order; the first row always stays first, so it may be listed or left out) or cell ({row, fields}: every field id that row holds, in the new order, for every product). Each list must hold exactly what the table has now, each once, and no more. Two of the three, or none, is refused with 400 (code affibloom_invalid_input) and nothing is written; a list that is not the table\'s own with 409 (code affibloom_table_invalid_order), and a cell of a row the table does not have with 404 (code affibloom_table_row_missing). Send id and revision. Answers the new revision.', 'affibloom' ) . ' ' . self::builder_refusals(),
			Category::Tables,
			new Annotations( false, false, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'       => self::id(),
					'revision' => TableRevision::input(),
					'products' => array(
						'type'        => 'array',
						'items'       => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'uniqueItems' => true,
						'description' => __( 'Every product id the table has, in the new order. Send this, rows or cell, only one.', 'affibloom' ),
					),
					'rows'     => array(
						'type'        => 'array',
						'items'       => self::row( __( "A row's id.", 'affibloom' ) ),
						'uniqueItems' => true,
						'description' => __( 'Every row id the table has, in the new order; the first row stays first. Send this, products or cell, only one.', 'affibloom' ),
					),
					'cell'     => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'row'    => self::row( __( 'The row whose fields are put in a new order.', 'affibloom' ) ),
							'fields' => array(
								'type'        => 'array',
								'items'       => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'uniqueItems' => true,
								'description' => __( 'Every field id that row holds, in the new order.', 'affibloom' ),
							),
						),
						'required'             => array( 'row', 'fields' ),
						'description'          => __( 'One row and its fields in a new order. Send this, products or rows, only one.', 'affibloom' ),
					),
				),
				'required'             => array( 'id', 'revision' ),
			),
			self::revision_only(),
			Permissions::products(),
			function ( array $input ): array {
				$ways = array_values( array_filter( array( 'products', 'rows', 'cell' ), static fn( string $way ): bool => isset( $input[ $way ] ) ) );
				if ( 1 !== count( $ways ) ) {
					throw Errors::invalid_input( __( 'Send exactly one of products, rows or cell, not two and not none.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				$cell  = (array) ( $input['cell'] ?? array() );
				$order = match ( $ways[0] ) {
					'products' => array( 'products' => (array) $input['products'] ),
					'rows'     => array( 'groups' => (array) $input['rows'] ),
					default    => array(
						'cell' => array(
							'group'  => (string) ( $cell['row'] ?? '' ),
							'fields' => (array) ( $cell['fields'] ?? array() ),
						),
					),
				};
				$service = ( $this->tables )();
				$id      = (int) ( $input['id'] ?? 0 );
				try {
					$table = self::row_write( $service, $id, (int) ( $input['revision'] ?? 0 ), 'cell' === $ways[0] ? array( (string) ( $cell['row'] ?? '' ) ) : array(), static fn(): ?Table => $service->order( $id, (int) ( $input['revision'] ?? 0 ), $order ) );
				} catch ( TableRuleBroken $broken ) {
					if ( 'invalid_order' === $broken->rule ) {
						throw new AbilityFailure( 'affibloom_table_invalid_order', __( 'The list is not what the table has now: it must hold every product, row or field of that row the table has, each once, and no other. Read the table again with get-table.', 'affibloom' ), 409 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
					}
					throw $broken;
				}

				return array( 'revision' => $table->revision );
			},
			array( 'rest:PUT /tables/(?P<id>\d+)/order' )
		);
	}

	/**
	 * The 404 for a cell the table does not have. The code is REST's; the sentence says what a cell needs.
	 */
	private static function cell_missing(): AbilityFailure {
		return Errors::not_found( 'affibloom_table_cell_missing', __( 'That cell is not in this table: the product must be in the table and the field must be in one of its rows. Read the table with get-table.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
	}

	/**
	 * The set-table-cell ability.
	 */
	private function set_table_cell(): Ability {
		return new Ability(
			'affibloom/set-table-cell',
			__( 'Set a cell of a table', 'affibloom' ),
			__( 'Sets one cell of a comparison table: what one product shows for one field. Send id, revision (from get-table), product (one in the table), field (one that is in a row of the table) and exactly one of value or button. Both or neither is refused with 400 (code affibloom_invalid_input), and so is value for a button field (a Primary Button or Secondary Button; get-table gives their kind as button) or button for any other kind; nothing is written. value is cleaned as the builder cleans it, by the field\'s kind, and trimmed: a rating becomes a number from 1 to 5 with one decimal (what is not a number becomes empty); a Number loses its tags and extra spaces; an image becomes an address; a Price keeps only the price tags (b, strong, i, em, u, s, strike, p, br and span, with style and class) with <script> and <style> blocks removed and rgb colours turned to hex; long text and lists lose their empty lines; any other kind keeps the HTML a post may hold. An empty value clears the cell. A value may be at most 10,000 characters, a limit of this ability, and a longer one is refused with 400 (code ability_invalid_input). button is {text, url}: text is required and keeps the HTML a post may hold; url is an address, required for a Secondary Button, for a Primary Button url is the address the cell keeps, and readers always go to the product\'s current link. A button with no text, or a Secondary Button with no address, is refused with 422 (code affibloom_invalid_field, the message under button_text or button_url), as the builder refuses it. The field, the shape of value or button, and a button\'s text and address are checked before the table is looked up: with an unknown table, or a table that has changed, a call whose field or shape is wrong is refused with that 400 or 422 rather than 404 (code affibloom_table_not_found) or 409. A cell the table does not have (the product is not in the table, or the field is in no row or does not exist) is refused with 404 (code affibloom_table_cell_missing). Only this cell changes. A table that was changed since your revision is refused with 409 (code affibloom_table_changed), data.revision holds the current revision and nothing is written; read the table again and repeat. An unknown table is refused with 404 (code affibloom_table_not_found), and a wrong type or a number below its minimum with 400 (code ability_invalid_input). Answers the new revision and the value as stored; for a button, value is its text and url its address.', 'affibloom' ),
			Category::Tables,
			new Annotations( false, false, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'       => self::id(),
					'revision' => TableRevision::input(),
					'product'  => self::product(),
					'field'    => self::field_id(),
					'value'    => array(
						'type'        => 'string',
						'maxLength'   => TableCellInput::VALUE_MAX,
						'description' => __( 'The value, cleaned for the field\'s kind; an empty string clears the cell. Send this or button, not both; not for a button field.', 'affibloom' ),
					),
					'button'   => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'text' => array(
								'type'        => 'string',
								'maxLength'   => TableCellInput::BUTTON_TEXT_MAX,
								'description' => __( 'The button\'s text; required, and not blank.', 'affibloom' ),
							),
							'url'  => array(
								'type'        => 'string',
								'maxLength'   => TableCellInput::BUTTON_URL_MAX,
								'description' => __( 'The address of a Secondary Button (required for it). For a Primary Button it is the address the cell keeps; readers always go to the product\'s current link.', 'affibloom' ),
							),
						),
						'required'             => array( 'text' ),
						'description'          => __( 'For a button field only: its text and address. Send this or value, not both.', 'affibloom' ),
					),
				),
				'required'             => array( 'id', 'revision', 'product', 'field' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'revision' => array( 'type' => 'integer' ),
					'value'    => array(
						'type'        => 'string',
						'description' => __( 'The value as stored; for a button, its text.', 'affibloom' ),
					),
					'url'      => array(
						'type'        => 'string',
						'description' => __( 'A button\'s address as stored; only a button cell answers it.', 'affibloom' ),
					),
				),
				'required'   => array( 'revision', 'value' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$has_value  = array_key_exists( 'value', $input );
				$has_button = array_key_exists( 'button', $input );
				if ( $has_value === $has_button ) {
					throw Errors::invalid_input( __( 'Send exactly one of value or button, not both and not neither.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				$service = ( $this->tables )();
				$field   = $service->field( (int) ( $input['field'] ?? 0 ) );
				if ( null === $field ) {
					throw self::cell_missing();
				}
				$is_button = FieldType::Button === $field->type;
				if ( $is_button && $has_value ) {
					throw Errors::invalid_input( __( 'This field is a button: send button {text, url}, not value.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				if ( ! $is_button && $has_button ) {
					throw Errors::invalid_input( __( 'This field is not a button: send value, not button.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				$id       = (int) ( $input['id'] ?? 0 );
				$revision = (int) ( $input['revision'] ?? 0 );
				$product  = (int) ( $input['product'] ?? 0 );
				if ( $is_button ) {
					$sent   = (array) $input['button'];
					$button = TableCellInput::button_of( $sent['text'] ?? null, $sent['url'] ?? null );
					$write  = static fn(): ?Table => $service->set_button( $id, $revision, $product, $field->id, $button['text'], $button['url'] );
				} else {
					$value = TableCellInput::value( $field, $input['value'] );
					$write = static fn(): ?Table => $service->set_value( $id, $revision, $product, $field->id, $value );
				}
				try {
					$table = TableRevision::write( $service, $id, $write );
				} catch ( TableRuleBroken $broken ) {
					if ( 'cell_missing' === $broken->rule ) {
						throw self::cell_missing();
					}
					throw $broken;
				}
				$stored = (string) ( $table->values[ $product ][ $field->id ] ?? '' );
				if ( ! $is_button ) {
					return array(
						'revision' => $table->revision,
						'value'    => $stored,
					);
				}
				$saved = json_decode( $stored, true );
				$saved = is_array( $saved ) ? $saved : array();

				return array(
					'revision' => $table->revision,
					'value'    => is_string( $saved['button_text'] ?? null ) ? $saved['button_text'] : '',
					'url'      => is_string( $saved['url'] ?? null ) ? $saved['url'] : '',
				);
			},
			array( 'rest:PUT /tables/(?P<id>\d+)/values/(?P<product>\d+)/(?P<field>\d+)' )
		);
	}
}
