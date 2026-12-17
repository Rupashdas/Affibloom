<?php
/**
 * The errors an ability answers with.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

use WP_Error;

/**
 * The errors an ability answers with (Phase A design 4.3), as WordPress's REST API and the MCP Adapter pass them on.
 */
final class Errors {

	/**
	 * Agent access is off.
	 */
	public static function agents_off(): WP_Error {
		return new WP_Error( 'affibloom_agents_off', __( 'AI agents are switched off on this site. An administrator can switch them on in Affibloom → Settings → General → AI agents.', 'affibloom' ), array( 'status' => 403 ) );
	}

	/**
	 * A destructive ability was called without `confirm: true`.
	 */
	public static function confirm_required(): WP_Error {
		return new WP_Error( 'affibloom_confirm_required', __( 'This action changes or deletes data, so it needs the user\'s agreement. Ask the user, and when they agree repeat the call with "confirm": true.', 'affibloom' ), array( 'status' => 400 ) );
	}

	/**
	 * The ability failed; the reason is in the agent log, not in the answer.
	 */
	public static function failed(): WP_Error {
		return new WP_Error( 'affibloom_failed', __( 'Affibloom could not complete this action. See Settings → Logs for details.', 'affibloom' ), array( 'status' => 500 ) );
	}

	/**
	 * Something an ability was asked for is not there; the code and sentence are the ones the screen's REST neighbour answers.
	 *
	 * @param string $code    The REST route's error code.
	 * @param string $message What is missing, in a sentence.
	 */
	public static function not_found( string $code, string $message ): AbilityFailure {
		return new AbilityFailure( $code, $message, 404 );
	}

	/**
	 * The user may not see or do what was asked; the code and status are the ones the REST routes answer with.
	 *
	 * @param string $message What is refused, in a sentence.
	 */
	public static function forbidden( string $message ): AbilityFailure {
		return new AbilityFailure( 'rest_forbidden', $message, 403 );
	}

	/**
	 * The input is not one the ability can act on (a key is missing, or too many are given).
	 *
	 * @param string $message What to change, in a sentence.
	 */
	public static function invalid_input( string $message ): AbilityFailure {
		return new AbilityFailure( 'affibloom_invalid_input', $message, 400 );
	}
}
