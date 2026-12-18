<?php
/**
 * What an ability does to the site, for the agent deciding whether to call it.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

/**
 * What an ability does to the site, for the agent deciding whether to call it: core's `readonly`, `destructive` and
 * `idempotent`, and `open_world` (it reaches outside the site, such as Amazon), which an MCP connector passes on as
 * MCP's `openWorldHint`.
 */
final class Annotations {

	/**
	 * Builds the annotations.
	 *
	 * @param bool $readonly    Changes nothing.
	 * @param bool $destructive May delete or overwrite data.
	 * @param bool $idempotent  Calling it again with the same input changes nothing more.
	 * @param bool $open_world  Reaches a service outside the site.
	 */
	public function __construct(
		public readonly bool $readonly, // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.readonlyFound -- core's annotation key; callers use the property, never a named argument.
		public readonly bool $destructive,
		public readonly bool $idempotent,
		public readonly bool $open_world,
	) {}

	/**
	 * An ability that only reads the site.
	 */
	public static function read(): self {
		return new self( true, false, true, false );
	}

	/**
	 * The annotations as WordPress's `meta.annotations` takes them.
	 *
	 * @return array{readonly: bool, destructive: bool, idempotent: bool, open_world: bool}
	 */
	public function to_array(): array {
		return array(
			'readonly'    => $this->readonly,
			'destructive' => $this->destructive,
			'idempotent'  => $this->idempotent,
			'open_world'  => $this->open_world,
		);
	}
}
