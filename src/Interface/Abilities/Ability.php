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
	 * What it does and returns, for the agent. A confirm ability's description starts with its `Reversibility` sentence.
	 *
	 * @var string
	 */
	public readonly string $description;

	/**
	 * Builds the ability.
	 *
	 * @param string                                                         $name          `affibloom/<verb>-<noun>`.
	 * @param string                                                         $label         Short, translated.
	 * @param string                                                         $description   What it does and returns, for the agent; the `$reversibility` sentence is put in front of it.
	 * @param Category                                                       $category      Its area.
	 * @param Annotations                                                    $annotations   What it does to the site.
	 * @param array<string, mixed>                                           $input_schema  JSON Schema of its input.
	 * @param array<string, mixed>                                           $output_schema JSON Schema of its output.
	 * @param Closure(array<string, mixed>): bool                            $permission    Whether the current user may call it.
	 * @param Closure(array<string, mixed>): array<string, mixed>            $execute       Does the work; throws on failure.
	 * @param list<string>                                                   $covers        Ledger keys, e.g. 'rest:GET /db-status'.
	 * @param array<string, mixed>                                           $meta          Ability meta merged over the defaults (`show_in_rest`, `mcp.public`); its annotations always come from `$annotations`.
	 * @param Confirm                                                        $confirm       When the call needs `confirm: true`.
	 * @param Closure(array<string, mixed>): list<array<string, mixed>>|null $confirm_check For `Confirm::When`: the items this call would remove or change; it only reads.
	 * @param string                                                         $confirm_key   Where a refusal lists them: `would_remove` or `would_change`.
	 * @param Closure(array<string, mixed>): array<string, mixed>|null       $preview  What a `dry_run: true` call answers; it only reads and never calls the write method. Its answer (plus `dry_run: true`) must satisfy the output schema, so `required` may list only keys both the preview and `execute` return, and the schema must declare a `dry_run` boolean.
	 * @param bool                                                           $spends_quota  Whether it spends Amazon's request quota.
	 * @param bool                                                           $background    Whether it is background work (a job or a batch): it is refused at the quota reserve and when the job slots are full. Needs `spends_quota`. Interactive spenders are refused at the reserve too (ability calls never use it).
	 * @param Closure(array<string, mixed>): bool|null                       $spends_quota_when Whether this call, judged from its input alone, may spend quota; null means always. A call it clears is not refused at the reserve (an `update-product` that changes no link). Needs `spends_quota`.
	 * @param Closure(array<string, mixed>): bool|null                       $confirm_reads Whether this call, judged from its input alone, only reads, so its confirm refusal says so instead of "changes or deletes data"; null means never.
	 * @param Reversibility|null                                             $reversibility Whether a confirmed change can be undone (a clear request is then enough) or not (the user must answer first); every ability with a confirm policy declares it, and the description and the refusal say so.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $label,
		string $description,
		public readonly Category $category,
		public readonly Annotations $annotations,
		public readonly array $input_schema,
		public readonly array $output_schema,
		public readonly Closure $permission,
		public readonly Closure $execute,
		public readonly array $covers = array(),
		public readonly array $meta = array(),
		public readonly Confirm $confirm = Confirm::Never,
		public readonly ?Closure $confirm_check = null,
		public readonly string $confirm_key = 'would_remove',
		public readonly ?Closure $preview = null,
		public readonly bool $spends_quota = false,
		public readonly bool $background = false,
		public readonly ?Closure $spends_quota_when = null,
		public readonly ?Closure $confirm_reads = null,
		public readonly ?Reversibility $reversibility = null,
	) {
		$this->description = null === $reversibility ? $description : $reversibility->sentence( $confirm, null !== $confirm_reads ) . ' ' . $description;
	}
}
