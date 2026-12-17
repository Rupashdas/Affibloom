<?php
/**
 * A class that defines some of Affibloom's abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

/**
 * A class that defines some of Affibloom's abilities, one an area of the plugin, under `Definitions/`. Its constructor
 * takes only closures that build its services, so listing the abilities builds no service.
 */
interface AbilityDefinitions {

	/**
	 * The abilities this class defines.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array;
}
