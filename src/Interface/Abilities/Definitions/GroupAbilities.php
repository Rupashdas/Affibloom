<?php
/**
 * The group abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Toolset;
use Closure;

/**
 * Reading groups (Phase A design 5.2; Task AG5): the list the Groups screen and the editor's "Choose a Group" show, and
 * one group with its products in display order.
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
		$int    = array( 'type' => 'integer' );
		$text   = array( 'type' => 'string' );
		$page   = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$group  = array(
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
		$paging = array(
			'total'    => $int,
			'page'     => $int,
			'per_page' => $int,
			'pages'    => $int,
		);

		return array(
			new Ability(
				'affibloom/list-groups',
				__( 'List groups', 'affibloom' ),
				__( 'Lists the groups of products, newest first, one page at a time, optionally searched by name. Each group has its id, name, slug, description and the number of published products in it. Read-only; use get-group for the products of one group.', 'affibloom' ),
				Category::Groups,
				Toolset::Main,
				Annotations::read(),
				array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'default'              => array(),
					'properties'           => array(
						'search'   => array(
							'type'        => 'string',
							'description' => __( 'Part of a group name; spaces match anything.', 'affibloom' ),
						),
						'page'     => $page + array( 'default' => 1 ),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 50,
							'default' => GroupService::PER_PAGE,
						),
					),
				),
				array(
					'type'       => 'object',
					'properties' => array(
						'items' => array(
							'type'  => 'array',
							'items' => $group,
						),
					) + $paging,
					'required'   => array( 'items', 'total', 'page', 'per_page', 'pages' ),
				),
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
				Toolset::Main,
				Annotations::read(),
				array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'default'              => array(),
					'properties'           => array(
						'id'   => $page + array( 'description' => __( "The group's id, from list-groups.", 'affibloom' ) ),
						'page' => $page + array( 'default' => 1 ),
					),
					'required'             => array( 'id' ),
				),
				array(
					'type'       => 'object',
					'properties' => array(
						'group'    => $group,
						'products' => array(
							'type'  => 'array',
							'items' => array(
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
						),
					) + $paging,
					'required'   => array( 'group', 'products', 'total', 'page', 'per_page', 'pages' ),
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
}
