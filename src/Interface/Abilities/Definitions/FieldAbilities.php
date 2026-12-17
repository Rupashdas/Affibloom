<?php
/**
 * The field abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Fields\FieldsService;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Schemas;
use Affibloom\Interface\Abilities\Toolset;
use Closure;

/**
 * Reading custom fields (Phase A design 5.3; Task AG6): the library the product page's "Add Field" dialog and the Fields
 * screen list, and one field with the products that have it.
 */
final class FieldAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): FieldsService $fields Builds the service when an ability runs.
	 */
	public function __construct( private Closure $fields ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		$int   = array( 'type' => 'integer' );
		$text  = array( 'type' => 'string' );
		$field = array(
			'type'       => 'object',
			'properties' => array(
				'id'          => $int,
				'name'        => $text,
				'type'        => $text,
				'type_label'  => $text,
				'description' => $text,
				'built_in'    => array( 'type' => 'boolean' ),
				'usage'       => $int,
			),
			'required'   => array( 'id', 'name', 'type', 'type_label', 'description', 'built_in', 'usage' ),
		);

		return array(
			new Ability(
				'affibloom/list-fields',
				__( 'List fields', 'affibloom' ),
				__( 'Lists the custom fields a product can carry, one page at a time, optionally searched by name. Each has its id, name, type, whether it is one of the built-in fields, and how many products have it. By default it lists the fields a product can take; for "table" it lists every field, including the ones comparison tables fill, and omit leaves out the ids a table already holds. Read-only; use get-field for the products that have one field.', 'affibloom' ),
				Category::Fields,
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
							'description' => __( 'Part of a field name; spaces match anything.', 'affibloom' ),
						),
						'for'    => array(
							'type'    => 'string',
							'enum'    => array( 'product', 'table' ),
							'default' => 'product',
						),
						'omit'   => array(
							'type'        => 'array',
							'maxItems'    => 100,
							'items'       => $int,
							'default'     => array(),
							'description' => __( 'Field ids to leave out.', 'affibloom' ),
						),
					) + Schemas::paging( FieldsService::PER_PAGE, 50 ),
				),
				Schemas::page_of( $field ),
				Permissions::products(),
				fn( array $input ): array => ( $this->fields )()->catalog(
					sanitize_text_field( is_string( $input['search'] ?? null ) ? $input['search'] : '' ),
					max( 1, (int) ( $input['page'] ?? 1 ) ),
					min( 50, max( 1, (int) ( $input['per_page'] ?? FieldsService::PER_PAGE ) ) ),
					'table' === ( $input['for'] ?? 'product' ),
					array_map( 'intval', is_array( $input['omit'] ?? null ) ? $input['omit'] : array() )
				),
				array( 'rest:GET /fields/list', 'rest:GET /fields', 'ext:Api::field_definitions' )
			),
			new Ability(
				'affibloom/get-field',
				__( 'Get a field', 'affibloom' ),
				__( 'Reads one field: its name, type, description, whether it is built in, and how many products have it, with the published products that have it, ten a page, each with its id, name and link. Read-only. An unknown id is a 404.', 'affibloom' ),
				Category::Fields,
				Toolset::Main,
				Annotations::read(),
				array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'default'              => array(),
					'properties'           => array(
						'id'   => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( "The field's id, from list-fields.", 'affibloom' ),
						),
						'page' => Schemas::page(),
					),
					'required'             => array( 'id' ),
				),
				Schemas::page_of(
					array(
						'type'       => 'object',
						'properties' => array(
							'id'   => $int,
							'name' => $text,
							'url'  => $text,
						),
						'required'   => array( 'id', 'name', 'url' ),
					),
					'products',
					array( 'field' => $field )
				),
				Permissions::products(),
				function ( array $input ): array {
					$detail = ( $this->fields )()->detail( (int) ( $input['id'] ?? 0 ), max( 1, (int) ( $input['page'] ?? 1 ) ) );
					if ( null === $detail ) {
						throw Errors::not_found( 'affibloom_not_found', __( 'That field does not exist.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
					}

					return $detail;
				},
				array()
			),
		);
	}
}
