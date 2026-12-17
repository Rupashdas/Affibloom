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
	 * @param AgentLog    $log    Where each outcome is recorded.
	 */
	public function __construct( private AgentSwitch $agents, private AgentLog $log ) {}

	/**
	 * The permission callback for an ability.
	 *
	 * @param Ability $ability The ability.
	 * @return Closure(mixed): bool
	 */
	public function permit( Ability $ability ): Closure {
		return function ( $input = null ) use ( $ability ): bool {
			$allowed = ( $ability->permission )( is_array( $input ) ? $input : array() );
			if ( ! $allowed && $this->log->signed_in() ) {
				$this->log->record( $ability->name, 'refused', 'permission' );
			}

			return $allowed;
		};
	}

	/**
	 * The execute callback for an ability: refused while agents are off or a destructive call is not confirmed, an error for anything it throws.
	 *
	 * @param Ability $ability The ability.
	 * @return Closure(mixed): (array<string, mixed>|WP_Error)
	 */
	public function execute( Ability $ability ): Closure {
		return function ( $input = null ) use ( $ability ) {
			if ( ! $this->agents->on() ) {
				$refusal = Errors::agents_off();
				$this->log->record( $ability->name, 'refused', $refusal->get_error_code() );

				return $refusal;
			}

			if ( $ability->annotations->destructive && true !== ( is_array( $input ) ? ( $input['confirm'] ?? null ) : null ) ) {
				$refusal = Errors::confirm_required();
				$this->log->record( $ability->name, 'refused', $refusal->get_error_code() );

				return $refusal;
			}

			try {
				$answer = ( $ability->execute )( is_array( $input ) ? $input : array() );
			} catch ( AbilityFailure $e ) {
				// A failure the ability chose to tell the agent about: its own code, sentence and status.
				$this->log->record( $ability->name, 'refused', $e->error_code );

				return new WP_Error( $e->error_code, $e->getMessage(), array_merge( $e->data, array( 'status' => $e->status ) ) );
			} catch ( Throwable $e ) {
				$this->log->record( $ability->name, 'error', $e::class . ': ' . $e->getMessage() );

				return Errors::failed();
			}
			$this->log->record( $ability->name, 'ok' );

			return $answer;
		};
	}
}
