<?php
/**
 * The group abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Groups\GroupNotFound;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Groups\NoGroupToAddTo;
use Affibloom\Domain\Product\SearchTerm;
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
use Closure;

/**
 * Reading groups (Phase A design 5.2; Task AG5): the list the Groups screen and the editor's "Choose a Group" show, and
 * one group with its products in display order; and writing them (Task AG34), through the same GroupService as the
 * Groups screens' REST routes.
 */
final class GroupAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): GroupService $groups Builds the service when an ability runs.
	 */
	public function __construct( private Closure $groups ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array_merge( $this->reads(), $this->writes() );
	}

	/**
	 * The two read abilities.
	 *
	 * @return list<Ability>
	 */
	private function reads(): array {
		$int   = array( 'type' => 'integer' );
		$text  = array( 'type' => 'string' );
		$id    = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$group = array(
			'type'       => 'object',
			'properties' => array(
				'id'          => $int,
				'name'        => $text,
				'slug'        => $text,
				'description' => $text,
				'count'       => $int,
			),
			'required'   => array( 'id', 'name', 'slug', 'description', 'count' ),
		);

		return array(
			new Ability(
				'affibloom/list-groups',
				__( 'List groups', 'affibloom' ),
				__( 'Lists the groups of products, newest first, one page at a time, optionally searched by name. Each group has its id, name, slug, description and the number of published products in it. Read-only; use get-group for the products of one group.', 'affibloom' ),
				Category::Groups,
				Annotations::read(),
				array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'default'              => array(),
					'properties'           => array(
						'search' => array(
							'type'        => 'string',
							'maxLength'   => 200,
							'description' => __( 'Part of a group name; spaces match anything.', 'affibloom' ),
						),
					) + Schemas::paging( GroupService::PER_PAGE, 50 ),
				),
				Schemas::page_of( $group ),
				Permissions::insert_boxes(),
				fn( array $input ): array => ( $this->groups )()->listing(
					SearchTerm::from_input( sanitize_text_field( is_string( $input['search'] ?? null ) ? $input['search'] : '' ) ),
					max( 1, (int) ( $input['page'] ?? 1 ) ),
					min( 50, max( 1, (int) ( $input['per_page'] ?? GroupService::PER_PAGE ) ) )
				),
				array( 'rest:GET /groups', 'ext:Api::groups' )
			),
			new Ability(
				'affibloom/get-group',
				__( 'Get a group', 'affibloom' ),
				__( "Reads one group: its name, slug and description, and its published products in the group's display order, ten a page, each with its id, name, link, image and position. Read-only. An unknown id is a 404.", 'affibloom' ),
				Category::Groups,
				Annotations::read(),
				array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'default'              => array(),
					'properties'           => array(
						'id'   => $id + array( 'description' => __( "The group's id, from list-groups.", 'affibloom' ) ),
						'page' => Schemas::page(),
					),
					'required'             => array( 'id' ),
				),
				Schemas::page_of(
					array(
						'type'       => 'object',
						'properties' => array(
							'id'        => $int,
							'name'      => $text,
							'url'       => $text,
							'image_url' => $text,
							'position'  => $int,
						),
						'required'   => array( 'id', 'name', 'url', 'image_url', 'position' ),
					),
					'products',
					array( 'group' => $group )
				),
				Permissions::products(),
				function ( array $input ): array {
					$detail = ( $this->groups )()->detail( (int) ( $input['id'] ?? 0 ), max( 1, (int) ( $input['page'] ?? 1 ) ) );
					if ( null === $detail ) {
						throw Errors::not_found( 'affibloom_not_found', __( 'This group does not exist.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
					}

					return $detail;
				},
				array( 'ext:Api::group_members' )
			),
		);
	}

	/**
	 * The seven write abilities (Task AG34).
	 *
	 * @return list<Ability>
	 */
	private function writes(): array {
		return array(
			$this->create_group(),
			$this->update_group(),
			$this->delete_group(),
			$this->add_group_products(),
			$this->remove_group_products(),
			$this->set_group_products(),
			$this->add_products_to_groups(),
		);
	}

	/**
	 * The group id every write takes.
	 *
	 * @return array<string, mixed>
	 */
	private static function id(): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( "The group's id, from list-groups.", 'affibloom' ),
		);
	}

	/**
	 * The name and description a group is given. The name's 200 is the column's length; the description's 2,000 is this
	 * ability's own cap (the column holds more).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function text(): array {
		return array(
			'name'        => array(
				'type'        => 'string',
				'maxLength'   => 200,
				'description' => __( 'The name, at most 200 characters. It may not be blank or another group\'s name.', 'affibloom' ),
			),
			'description' => array(
				'type'        => 'string',
				'maxLength'   => 2000,
				'description' => __( 'The description, at most 2,000 characters; may be empty.', 'affibloom' ),
			),
		);
	}

	/**
	 * The product ids a call sent, as the schema describes them and each check and write reads them: whole numbers from 1,
	 * each once, in the order sent.
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 * @param string               $key   The key holding the list.
	 * @return list<int>
	 */
	private static function ids( array $input, string $key ): array {
		$ids = array();
		foreach ( is_array( $input[ $key ] ?? null ) ? $input[ $key ] : array() as $value ) {
			if ( is_int( $value ) && $value > 0 && ! in_array( $value, $ids, true ) ) {
				$ids[] = $value;
			}
		}

		return $ids;
	}

	/**
	 * The name and description a call sent, cleaned as the screens' REST routes clean them; a key not sent is not in the answer.
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 * @return array{name?: string, description?: string}
	 */
	private static function sent( array $input ): array {
		$sent = array();
		if ( is_string( $input['name'] ?? null ) ) {
			$sent['name'] = sanitize_text_field( $input['name'] );
		}
		if ( is_string( $input['description'] ?? null ) ) {
			$sent['description'] = sanitize_textarea_field( $input['description'] );
		}

		return $sent;
	}

	/**
	 * The 400 for a call with no group to add the products to.
	 */
	private static function no_group(): AbilityFailure {
		return Errors::invalid_input( __( 'Send group_ids, new_group_names, or both: there is no group to add the products to.', 'affibloom' ) );
	}

	/**
	 * The create-group ability.
	 */
	private function create_group(): Ability {
		return new Ability(
			'affibloom/create-group',
			__( 'Create a group', 'affibloom' ),
			__( 'Makes a new group of products, as the Groups screen\'s Add New does. Send name (required) and, if you like, description. The name is trimmed; a blank name, or one another group already has, is refused with 422 (code affibloom_invalid_field, the message under name) and nothing is made. A name may be at most 200 characters (an & or < counts as several, and a longer one is refused with 422 under name) and a description 2,000. Answers the new group\'s id. Put products in it with add-group-products or set-group-products.', 'affibloom' ),
			Category::Groups,
			new Annotations( false, false, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => self::text(),
				'required'             => array( 'name' ),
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
				$sent = self::sent( $input );

				return array( 'id' => ( $this->groups )()->create( $sent['name'] ?? '', $sent['description'] ?? '' )->id );
			},
			array( 'rest:POST /groups', 'ext:Api::create_group' )
		);
	}

	/**
	 * The update-group ability.
	 */
	private function update_group(): Ability {
		$int = array( 'type' => 'integer' );
		$str = array( 'type' => 'string' );

		return new Ability(
			'affibloom/update-group',
			__( 'Change a group\'s name or description', 'affibloom' ),
			__( 'Changes a group\'s name, its description, or both. A key you leave out keeps what the group has; a description sent as an empty string clears it. The slug is kept. A name that is blank, or that another group already has, is refused with 422 (code affibloom_invalid_field, the message under name) and nothing is changed. A name may be at most 200 characters (an & or < counts as several) and a description 2,000. An unknown group is a 404. Answers the group as get-group shows it (id, name, slug, description and the number of published products).', 'affibloom' ),
			Category::Groups,
			new Annotations( false, false, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array( 'id' => self::id() ) + self::text(),
				'required'             => array( 'id' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'id'          => $int,
					'name'        => $str,
					'slug'        => $str,
					'description' => $str,
					'count'       => $int,
				),
				'required'   => array( 'id', 'name', 'slug', 'description', 'count' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$service = ( $this->groups )();
				$id      = (int) ( $input['id'] ?? 0 );
				$service->change( $id, self::sent( $input ) );
				$group = $service->get( $id );
				if ( null === $group ) {
					throw new GroupNotFound( 'No such group.' );
				}

				return GroupService::row( $group );
			},
			array( 'rest:POST /groups/(?P<id>\d+)', 'rest:PUT /groups/(?P<id>\d+)', 'rest:PATCH /groups/(?P<id>\d+)', 'ext:Api::update_group' )
		);
	}

	/**
	 * The delete-group ability.
	 */
	private function delete_group(): Ability {
		return new Ability(
			'affibloom/delete-group',
			__( 'Delete a group', 'affibloom' ),
			__( 'Deletes a group for good, as the Groups screen does; the products in it stay. A group that has published products cannot be deleted: the call is refused with 409 (code affibloom_group_in_use) and nothing is changed, so take its products out first with remove-group-products or set-group-products. Only published products block it: products in it that are drafts or in the trash do not, and simply stop being in the group. Without confirm: true the call is refused with a 400 and deletes nothing. An unknown group is a 404. Answers the id it deleted.', 'affibloom' ),
			Category::Groups,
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
				( $this->groups )()->delete( $id );

				return array( 'id' => $id );
			},
			array( 'rest:DELETE /groups/(?P<id>\d+)' ),
			array(),
			Confirm::Always,
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The add-group-products ability.
	 */
	private function add_group_products(): Ability {
		$list = array(
			'type'  => 'array',
			'items' => array( 'type' => 'integer' ),
		);

		return new Ability(
			'affibloom/add-group-products',
			__( 'Add products to a group', 'affibloom' ),
			__( 'Puts published products in a group, each last, in the order you send them. A product already in the group is not an error: it is left where it is and listed under already. Send 1 to 50 product ids. An unknown group, or a product that does not exist or is not published, is a 404 (code affibloom_not_found) and nothing is added. Answers added (the ids put in the group) and already (the ids that were in it).', 'affibloom' ),
			Category::Groups,
			new Annotations( false, false, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'       => self::id(),
					'products' => Schemas::ids( 50 ) + array( 'description' => __( 'The ids of the products to add, 1 to 50, from list-products.', 'affibloom' ) ),
				),
				'required'             => array( 'id', 'products' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'added'   => $list,
					'already' => $list,
				),
				'required'   => array( 'added', 'already' ),
			),
			Permissions::products(),
			fn( array $input ): array => ( $this->groups )()->add_all( (int) ( $input['id'] ?? 0 ), self::ids( $input, 'products' ) ),
			array( 'rest:POST /groups/(?P<id>\d+)/products' )
		);
	}

	/**
	 * The remove-group-products ability.
	 */
	private function remove_group_products(): Ability {
		return new Ability(
			'affibloom/remove-group-products',
			__( 'Take products out of a group', 'affibloom' ),
			__( 'Takes products out of a group; the products themselves stay. Send 1 to 50 product ids. An id that is not in the group is ignored and not listed. An unknown group is a 404. Answers removed, the ids that were in the group and have been taken out.', 'affibloom' ),
			Category::Groups,
			new Annotations( false, false, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'       => self::id(),
					'products' => Schemas::ids( 50 ) + array( 'description' => __( 'The ids of the products to take out, 1 to 50.', 'affibloom' ) ),
				),
				'required'             => array( 'id', 'products' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'removed' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'integer' ),
					),
				),
				'required'   => array( 'removed' ),
			),
			Permissions::products(),
			fn( array $input ): array => array( 'removed' => ( $this->groups )()->remove_members( (int) ( $input['id'] ?? 0 ), self::ids( $input, 'products' ) ) ),
			array( 'rest:DELETE /groups/(?P<id>\d+)/products' )
		);
	}

	/**
	 * The set-group-products ability.
	 */
	private function set_group_products(): Ability {
		return new Ability(
			'affibloom/set-group-products',
			__( 'Set a group\'s products and their order', 'affibloom' ),
			__( 'Replaces the whole list of a group\'s published products and their order, as the group page\'s Move buttons and drag and drop do, and as the Extension API\'s set_group_members does: send every product you want the group to have, in the order to show them; a published product it has now that you leave out is taken out (the product itself stays), and one you add comes in. Send 0 to 500 product ids, each once; an empty list empties the group. An unknown group, or a product that does not exist or is not published, is a 404 (code affibloom_not_found) and nothing is changed. When the new list drops a product the group has now, the call is refused with a 400 that lists the dropped ones (id and name) in would_remove, and nothing is changed; repeat it with confirm: true as the first sentence says. A list that only adds products or reorders needs no confirmation. Products in the group that are drafts or in the trash are left alone. Answers members, the product ids now in the group, in order.', 'affibloom' ),
			Category::Groups,
			new Annotations( false, true, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'       => self::id(),
					'products' => array(
						'type'        => 'array',
						'items'       => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'maxItems'    => 500,
						'uniqueItems' => true,
						'description' => __( 'The whole list the group should have, in order; leave out a product to take it out.', 'affibloom' ),
					),
					'confirm'  => Schemas::confirm(),
				),
				'required'             => array( 'id', 'products' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'members' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'integer' ),
					),
				),
				'required'   => array( 'members' ),
			),
			Permissions::products(),
			fn( array $input ): array => array( 'members' => ( $this->groups )()->set_members( (int) ( $input['id'] ?? 0 ), self::ids( $input, 'products' ) ) ),
			array( 'rest:POST /groups/(?P<id>\d+)/order', 'rest:PUT /groups/(?P<id>\d+)/order', 'rest:PATCH /groups/(?P<id>\d+)/order', 'ext:Api::set_group_members' ),
			array(),
			Confirm::When,
			function ( array $input ): array {
				$keep    = array_flip( self::ids( $input, 'products' ) );
				$dropped = array();
				foreach ( ( $this->groups )()->members( (int) ( $input['id'] ?? 0 ) ) as $product ) {
					if ( ! isset( $keep[ (int) $product->id ] ) ) {
						$dropped[] = array(
							'id'   => (int) $product->id,
							'name' => $product->name,
						);
					}
				}

				return $dropped;
			},
			'would_remove',
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The add-products-to-groups ability.
	 */
	private function add_products_to_groups(): Ability {
		return new Ability(
			'affibloom/add-products-to-groups',
			__( 'Add products to several groups at once', 'affibloom' ),
			__( 'Adds published products to groups, as the Dashboard\'s bulk Add to Group does, and keeps the groups they already have. Name the groups apart: group_ids are the ids of groups that exist, and new_group_names are names, each the group of that name or a new group made for it; a name made of digits is a name, never an id. Send at least one of the two. Send 1 to 50 product ids, up to 20 group ids and up to 20 names. An unknown group id, or a product that does not exist or is not published, is a 404 (code affibloom_not_found) and nothing is added or made. A product already in a group stays where it is in it; one that joins goes last. A name that is blank once cleaned is left out; a new name longer than 200 characters once stored (an & or < counts as several) refuses the whole call with 422 (code affibloom_invalid_field, under name) and nothing is added or made. If no group is left to add to (no group_ids and every name blank or refused by WordPress) the call is refused with a 400 and nothing is written. Answers groups (the ids of the groups the products joined, new ones included) and updated (how many products were given).', 'affibloom' ),
			Category::Groups,
			new Annotations( false, false, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'products'        => Schemas::ids( 50 ) + array( 'description' => __( 'The ids of the products, 1 to 50, from list-products.', 'affibloom' ) ),
					'group_ids'       => array(
						'type'        => 'array',
						'items'       => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'maxItems'    => 20,
						'uniqueItems' => true,
						'description' => __( 'The ids of groups that exist, from list-groups.', 'affibloom' ),
					),
					'new_group_names' => array(
						'type'        => 'array',
						'items'       => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 200,
						),
						'maxItems'    => 20,
						'description' => __( 'Group names: the group of that name, or a new one. Digits are a name, not an id.', 'affibloom' ),
					),
				),
				'required'             => array( 'products' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'groups'  => array(
						'type'  => 'array',
						'items' => array( 'type' => 'integer' ),
					),
					'updated' => array( 'type' => 'integer' ),
				),
				'required'   => array( 'groups', 'updated' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$names = array();
				foreach ( is_array( $input['new_group_names'] ?? null ) ? $input['new_group_names'] : array() as $name ) {
					$name = is_string( $name ) ? trim( sanitize_text_field( $name ) ) : '';
					if ( '' !== $name ) {
						$names[] = $name;
					}
				}
				$group_ids = self::ids( $input, 'group_ids' );
				if ( array() === $group_ids && array() === $names ) {
					throw self::no_group(); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				try {
					return ( $this->groups )()->add_to_groups( self::ids( $input, 'products' ), $group_ids, $names );
				} catch ( NoGroupToAddTo ) {
					throw self::no_group(); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
			},
			array( 'rest:POST /products/groups' )
		);
	}
}
