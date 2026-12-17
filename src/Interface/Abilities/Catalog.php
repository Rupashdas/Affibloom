<?php
/**
 * Every ability Affibloom defines.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

/**
 * Every ability Affibloom defines, in the order of its definition classes, and the categories they use.
 */
final class Catalog {

	/**
	 * The abilities, once listed.
	 *
	 * @var list<Ability>|null
	 */
	private ?array $abilities = null;

	/**
	 * Builds the catalog.
	 *
	 * @param list<AbilityDefinitions> $definitions Each area's definitions.
	 */
	public function __construct( private readonly array $definitions ) {}

	/**
	 * Every ability.
	 *
	 * @return list<Ability>
	 */
	public function all(): array {
		if ( null === $this->abilities ) {
			$this->abilities = array();
			foreach ( $this->definitions as $definitions ) {
				array_push( $this->abilities, ...$definitions->abilities() );
			}
		}

		return $this->abilities;
	}

	/**
	 * Each category the abilities use, once, in the order of first use.
	 *
	 * @return list<Category>
	 */
	public function categories(): array {
		$categories = array();
		foreach ( $this->all() as $ability ) {
			$categories[ $ability->category->value ] = $ability->category;
		}

		return array_values( $categories );
	}
}
