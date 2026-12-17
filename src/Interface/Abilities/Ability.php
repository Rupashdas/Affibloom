<?php
/**
 * One Affibloom operation, as WordPress's Abilities API registers it.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

use Closure;

/**
 * One Affibloom operation, as WordPress's Abilities API registers it and an AI agent calls it (Phase A design, section
 * 4). It calls the same Application services as the screens and REST routes. `covers` names the entry points it makes
 * reachable, for the coverage check.
 */
final class Ability {

	/**
	 * Builds the ability.
	 *
	 * @param string                                              $name          `affibloom/<verb>-<noun>`.
	 * @param string                                              $label         Short, translated.
	 * @param string                                              $description   What it does and returns, for the agent.
	 * @param Category                                            $category      Its area.
	 * @param Toolset                                             $toolset       Which MCP tools list it.
	 * @param Annotations                                         $annotations   What it does to the site.
	 * @param array<string, mixed>                                $input_schema  JSON Schema of its input.
	 * @param array<string, mixed>                                $output_schema JSON Schema of its output.
	 * @param Closure(array<string, mixed>): bool                 $permission    Whether the current user may call it.
	 * @param Closure(array<string, mixed>): array<string, mixed> $execute       Does the work; throws on failure.
	 * @param list<string>                                        $covers        Ledger keys, e.g. 'rest:GET /db-status'.
	 * @param array<string, mixed>                                $meta          Ability meta merged over the defaults (annotations, `show_in_rest`, `mcp.public`); a resource sets `mcp.type` and `mcp.uri`.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $label,
		public readonly string $description,
		public readonly Category $category,
		public readonly Toolset $toolset,
		public readonly Annotations $annotations,
		public readonly array $input_schema,
		public readonly array $output_schema,
		public readonly Closure $permission,
		public readonly Closure $execute,
		public readonly array $covers = array(),
		public readonly array $meta = array(),
	) {}
}
