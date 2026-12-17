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
	 * The ability failed; the reason is in the agent log, not in the answer.
	 */
	public static function failed(): WP_Error {
		return new WP_Error( 'affibloom_failed', __( 'Affibloom could not complete this action. See Settings → Logs for details.', 'affibloom' ), array( 'status' => 500 ) );
	}
}
