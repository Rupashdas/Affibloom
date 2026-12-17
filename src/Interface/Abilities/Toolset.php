<?php
/**
 * Which set of MCP tools an ability belongs to.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

/**
 * Which set of MCP tools an ability belongs to (Phase A design, section 4). Main is the everyday work an Affibloom user
 * does; Admin is the site-wide settings and system work; Migration is the import tools helper plugins use, off unless
 * turned on, and served by the admin server.
 */
enum Toolset: string {

	case Main      = 'affibloom';
	case Admin     = 'affibloom-admin';
	case Migration = 'migration';

	/**
	 * The MCP server that lists this toolset's abilities.
	 */
	public function server(): string {
		return self::Migration === $this ? self::Admin->value : $this->value; // phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- an enum method; the sniff reads this enum as plain code (as in Permission).
	}
}
