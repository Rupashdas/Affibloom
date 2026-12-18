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
}
