<?php
/**
 * Runs an ability's closures for WordPress.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Closure;
use Throwable;
use WP_Error;

/**
 * Wraps an ability's permission and execute closures for `wp_register_ability` (Phase A design 4.1, 4.3). The agent
 * switch is checked here, not in the permission callback: core replaces a permission callback's WP_Error with a generic
 * one, so the agent would never learn that the switch is off.
 */
final class Runner {

	/**
	 * Builds the runner.
	 *
	 * @param AgentSwitch $agents Whether agents may use Affibloom.
	 */
	public function __construct( private AgentSwitch $agents ) {}

	/**
	 * The permission callback for an ability.
	 *
	 * @param Ability $ability The ability.
	 * @return Closure(mixed): bool
	 */
	public function permit( Ability $ability ): Closure {
		return static fn( $input = null ): bool => ( $ability->permission )( is_array( $input ) ? $input : array() );
	}

	/**
	 * The execute callback for an ability: refused while agents are off, an error for anything it throws.
	 *
	 * @param Ability $ability The ability.
	 * @return Closure(mixed): (array<string, mixed>|WP_Error)
	 */
	public function execute( Ability $ability ): Closure {
		return function ( $input = null ) use ( $ability ) {
			if ( ! $this->agents->on() ) {
				return Errors::agents_off();
			}

			try {
				return ( $ability->execute )( is_array( $input ) ? $input : array() );
			} catch ( Throwable ) {
				return Errors::failed();
			}
		};
	}
}
