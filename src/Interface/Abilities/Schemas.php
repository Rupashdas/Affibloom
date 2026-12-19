<?php
/**
 * Schema fragments the list abilities share.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

/**
 * The paging every list ability takes and answers the same way (Phase A plan, part 2: `{items, total, page, per_page,
 * pages}`), so no definition spells it out again.
 */
final class Schemas {

	/**
	 * The `page` input: an integer from 1, defaulting to the first page.
	 *
	 * @return array{type: string, minimum: int, default: int}
	 */
	public static function page(): array {
		return array(
			'type'    => 'integer',
			'minimum' => 1,
			'default' => 1,
		);
	}

	/**
	 * The `page` and `per_page` inputs of a list whose page size an agent may choose.
	 *
	 * @param int $fallback The page size when none is given.
	 * @param int $max     The largest page size.
	 * @return array{page: array<string, mixed>, per_page: array<string, mixed>}
	 */
	public static function paging( int $fallback, int $max ): array {
		return array(
			'page'     => self::page(),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => $max,
				'default' => $fallback,
			),
		);
	}

	/**
	 * The output of a paged answer: the list under `$key`, then the paging. Keys of `$before` (a group, a field) come first.
	 *
	 * @param array<string, mixed>                $item   The schema of one list item.
	 * @param string                              $key    What the list is called.
	 * @param array<string, array<string, mixed>> $before Other properties the answer carries, all required.
	 * @return array<string, mixed>
	 */
	public static function page_of( array $item, string $key = 'items', array $before = array() ): array {
		$int = array( 'type' => 'integer' );

		return array(
			'type'       => 'object',
			'properties' => $before + array(
				$key       => array(
					'type'  => 'array',
					'items' => $item,
				),
				'total'    => $int,
				'page'     => $int,
				'per_page' => $int,
				'pages'    => $int,
			),
			'required'   => array_merge( array_keys( $before ), array( $key, 'total', 'page', 'per_page', 'pages' ) ),
		);
	}

	/**
	 * A map the output schema calls an object. An empty PHP array encodes as `[]`, which fails `type: object` in an SDK
	 * client (an MCP connector hands `json_decode( wp_json_encode( $answer ) )` on as `structuredContent`), so an empty
	 * map answers an empty object, which encodes as `{}`.
	 *
	 * @param array<array-key, mixed> $map The map, keyed by id or name.
	 * @return array<array-key, mixed>|\stdClass
	 */
	public static function map( array $map ): array|\stdClass {
		return array() === $map ? new \stdClass() : $map;
	}

	/**
	 * The optional `confirm` input of a write that may need the user's agreement (never in `required`).
	 *
	 * @return array{type: string, description: string}
	 */
	public static function confirm(): array {
		return array(
			'type'        => 'boolean',
			'description' => __( 'You send this, so it is not proof that the user agreed. For a change that cannot be undone, the user\'s request is not agreement: name what will change (with its ID where it has one), say it cannot be undone, and wait for the user\'s answer before you send true. For a change that can be undone, a clear request from the user for exactly that change is enough. Without it nothing is written, and the refusal says what the call would change when that can be known in advance.', 'affibloom' ),
		);
	}

	/**
	 * The optional `dry_run` input of a write with a preview (never in `required`).
	 *
	 * @return array{type: string, description: string}
	 */
	public static function dry_run(): array {
		return array(
			'type'        => 'boolean',
			'description' => __( 'Set to true to see what would change; nothing is written.', 'affibloom' ),
		);
	}

	/**
	 * A list of positive integers (IDs), each once.
	 *
	 * @param int $max The most IDs one call takes.
	 * @return array{type: string, items: array{type: string, minimum: int}, minItems: int, maxItems: int, uniqueItems: bool}
	 */
	public static function ids( int $max ): array {
		return array(
			'type'        => 'array',
			'items'       => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'minItems'    => 1,
			'maxItems'    => $max,
			'uniqueItems' => true,
		);
	}

	/**
	 * A table's revision, as the last read answered it.
	 *
	 * @return array{type: string, minimum: int}
	 */
	public static function revision(): array {
		return array(
			'type'    => 'integer',
			'minimum' => 0,
		);
	}
}
