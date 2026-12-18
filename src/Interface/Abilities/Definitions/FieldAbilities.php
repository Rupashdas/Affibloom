<?php
/**
 * The field abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Fields\FieldBuiltIn;
use Affibloom\Application\Fields\FieldInUse;
use Affibloom\Application\Fields\FieldNotFound;
use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\Tables\TableData;
use Affibloom\Domain\Fields\Field;
use Affibloom\Domain\Fields\FieldType;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Schemas;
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
	 * @param Closure(): TableData     $tables Builds the table reader when delete-field runs.
	 */
	public function __construct( private Closure $fields, private Closure $tables ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array_merge( $this->reads(), $this->writes() );
	}

	/**
	 * The schema of a field's row, as list-fields and the write abilities answer it.
	 *
	 * @return array<string, mixed>
	 */
	private static function field_schema(): array {
		$int  = array( 'type' => 'integer' );
		$text = array( 'type' => 'string' );

		return array(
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
	}

	/**
	 * The two read abilities.
	 *
	 * @return list<Ability>
	 */
	private function reads(): array {
		$int   = array( 'type' => 'integer' );
		$text  = array( 'type' => 'string' );
		$field = self::field_schema();

		return array(
			new Ability(
				'affibloom/list-fields',
				__( 'List fields', 'affibloom' ),
				__( 'Lists the custom fields a product can carry, one page at a time, optionally searched by name. Each has its id, name, type, whether it is one of the built-in fields, and how many products have it. By default it lists the fields a product can take; for "table" it lists every field, including the ones comparison tables fill, and omit leaves out the ids a table already holds. Read-only; use get-field for the products that have one field.', 'affibloom' ),
				Category::Fields,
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

	/**
	 * The three write abilities (Task AG35), through the same FieldsService as the Fields screens' REST routes.
	 *
	 * @return list<Ability>
	 */
	private function writes(): array {
		return array( $this->create_field(), $this->update_field(), $this->delete_field() );
	}

	/**
	 * The properties the field writes take, the same lengths storage keeps.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function details(): array {
		return array(
			'name'        => array(
				'type'        => 'string',
				'maxLength'   => Field::NAME_MAX,
				'description' => __( 'The field\'s name, 1 to 80 characters.', 'affibloom' ),
			),
			'type'        => array(
				'type'        => 'string',
				'enum'        => array_map( static fn( FieldType $type ): string => $type->value, FieldType::choosable() ),
				'description' => __( 'What the field holds.', 'affibloom' ),
			),
			'description' => array(
				'type'        => 'string',
				'maxLength'   => Field::DESCRIPTION_MAX,
				'description' => __( 'What the field is for, at most 1,000 characters.', 'affibloom' ),
			),
		);
	}

	/**
	 * What a call sent, cleaned as the Fields screens' REST routes clean it; a key not sent is not in the answer.
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 * @return array{name?: string, type?: string, description?: string}
	 */
	private static function sent( array $input ): array {
		$sent = array();
		if ( is_string( $input['name'] ?? null ) ) {
			$sent['name'] = sanitize_text_field( $input['name'] );
		}
		if ( is_string( $input['type'] ?? null ) ) {
			$sent['type'] = $input['type'];
		}
		if ( is_string( $input['description'] ?? null ) ) {
			$sent['description'] = sanitize_textarea_field( $input['description'] );
		}

		return $sent;
	}

	/**
	 * The create-field ability.
	 */
	private function create_field(): Ability {
		return new Ability(
			'affibloom/create-field',
			__( 'Create a field', 'affibloom' ),
			__( 'Makes a new custom field in the library, as the Fields screen\'s Create Field does. Send name and type (required) and, if you like, description. The name is trimmed and may be at most 80 characters; the description may be at most 1,000. A name that is blank once cleaned is refused with 422 (code affibloom_invalid_field, the message under name) and nothing is made. The input schema checks the length limits first: a longer name or description is a 400 (code ability_invalid_input) that names the input. The field is not added to any product: do that with set-product-fields. Answers the new field as list-fields shows it.', 'affibloom' ),
			Category::Fields,
			new Annotations( false, false, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => self::details(),
				'required'             => array( 'name', 'type' ),
			),
			self::field_schema(),
			Permissions::products(),
			function ( array $input ): array {
				$sent    = self::sent( $input );
				$service = ( $this->fields )();

				return $service->entry( $service->create( $sent['name'] ?? '', $sent['type'] ?? '', $sent['description'] ?? '' ), 0 );
			},
			array( 'rest:POST /fields', 'ext:Api::create_field' )
		);
	}

	/**
	 * The update-field ability.
	 */
	private function update_field(): Ability {
		return new Ability(
			'affibloom/update-field',
			__( 'Change a field', 'affibloom' ),
			__( 'Changes a field\'s name, type, description, or any of them. A key you leave out keeps what the field has; a description sent as an empty string clears it. Changing the type does not rewrite any stored value; after a change to the rating kind, values that are not numbers become 1.0 the next time that product\'s fields are saved. A built-in field takes only a new name: sending its type or description is refused with 422 (code affibloom_invalid_field) and nothing is changed. A name that is blank once cleaned is refused the same way (422 under name); a name over 80 characters or a description over 1,000 is a 400 (code ability_invalid_input) from the input schema. An unknown field is a 404. Answers the field as list-fields shows it.', 'affibloom' ),
			Category::Fields,
			new Annotations( false, false, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array( 'id' => self::id() ) + self::details(),
				'required'             => array( 'id' ),
			),
			self::field_schema(),
			Permissions::products(),
			function ( array $input ): array {
				$service = ( $this->fields )();
				$id      = (int) ( $input['id'] ?? 0 );
				$field   = $service->change( $id, self::sent( $input ) );

				return $service->entry( $field, $service->usage_of( $id ) );
			},
			array( 'rest:POST /fields/(?P<id>\d+)', 'rest:PUT /fields/(?P<id>\d+)', 'rest:PATCH /fields/(?P<id>\d+)', 'ext:Api::rename_field' )
		);
	}

	/**
	 * The delete-field ability.
	 */
	private function delete_field(): Ability {
		return new Ability(
			'affibloom/delete-field',
			__( 'Delete a field', 'affibloom' ),
			__( 'Deletes a field from the library for good, as the Fields screen does. A built-in field cannot be deleted: the call is refused with 409 (code affibloom_field_built_in). A field any product has is refused with 409 (code affibloom_field_in_use), trashed products included, so take it off those products first. A field used by comparison tables is refused with 409 (code affibloom_field_in_table) and data.tables lists those tables, each with its id and title: remove the field from those comparison tables first, because deleting it would drop that column. This check runs after confirm, so a call without confirm: true hears about the confirmation first. Nothing is changed when it is refused. Without confirm: true the call is refused with a 400 and deletes nothing; send confirm: true only after the user agreed. An unknown field is a 404. Answers the id it deleted.', 'affibloom' ),
			Category::Fields,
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
				$id      = (int) ( $input['id'] ?? 0 );
				$service = ( $this->fields )();
				$tables  = ( $this->tables )()->using_field( $id );
				if ( array() !== $tables ) {
					// A missing, built-in or in-use field is refused first, with the service's own exceptions. Nothing is written on this path.
					$field = $service->get( $id );
					if ( null === $field ) {
						throw new FieldNotFound( 'No such field.' );
					}
					if ( $field->built_in ) {
						throw new FieldBuiltIn( 'A built-in field cannot be deleted.' );
					}
					if ( $service->usage_of( $id ) > 0 ) {
						throw new FieldInUse( 'A product has this field.' );
					}

					throw Errors::field_in_table( $tables ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an answer for an agent, never a page.
				}
				$service->delete( $id );

				return array( 'id' => $id );
			},
			array( 'rest:DELETE /fields/(?P<id>\d+)' ),
			array(),
			Confirm::Always
		);
	}

	/**
	 * The `id` input of a field.
	 *
	 * @return array<string, mixed>
	 */
	private static function id(): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( "The field's id, from list-fields.", 'affibloom' ),
		);
	}
}
