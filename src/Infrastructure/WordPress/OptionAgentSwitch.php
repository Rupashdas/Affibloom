<?php
/**
 * The agent switch in an option.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

use Affibloom\Application\Agents\AgentSwitch;

/**
 * Agent access in `affibloom_agent_access` (Phase A design 4.1, Task AG2): `1` is on, anything else, or no option, is
 * off. Its own option rather than a General setting, so no settings save can switch agents on.
 */
final class OptionAgentSwitch implements AgentSwitch {

	/** The option. */
	public const OPTION = 'affibloom_agent_access';

	/**
	 * Whether agent access is on.
	 */
	public function on(): bool {
		return '1' === (string) get_option( self::OPTION, '' );
	}
}
