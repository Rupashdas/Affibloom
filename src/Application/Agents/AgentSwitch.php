<?php
/**
 * Whether AI agents may use Affibloom's abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Agents;

/**
 * Whether AI agents may use Affibloom's abilities (Phase A design 4.1). Off by default; while it is off, no ability runs
 * any service, whoever calls it.
 */
interface AgentSwitch {

	/**
	 * Whether agent access is on.
	 */
	public function on(): bool;
}
