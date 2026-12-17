<?php
/**
 * What the extension API may do with Affibloom's block.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Extension;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Shortcode\ShortcodeCodec;

/**
 * What the extension API may do with the Product box block (`affibloom/product-box`): turn `[affibloom …]`'s
 * attributes into the block's, as its shortcode box does (Task 24C), and name what the block would lose, so a helper
 * converting other content keeps a box exactly (the migrator's conversion, F10 D16; Task LM2).
 */
final class BlockAccess {

	/**
	 * What reads `[affibloom …]`.
	 *
	 * @var ShortcodeCodec
	 */
	private ShortcodeCodec $codec;

	/**
	 * Builds the access.
	 *
	 * @param GroupService        $groups The groups, for a group display's ID.
	 * @param ShortcodeCodec|null $codec  The codec; one over the groups when none is given.
	 */
	public function __construct( GroupService $groups, ?ShortcodeCodec $codec = null ) {
		$this->codec = $codec ?? new ShortcodeCodec( $groups );
	}

	/**
	 * The block's attributes for a display named by `[affibloom …]`'s attributes, and the names it would lose; null for
	 * attributes that name no product, group or table, or a group that does not exist.
	 *
	 * @param array<int|string, mixed> $attributes The shortcode's attributes, as WordPress parses them.
	 * @return array{attributes: array<string, mixed>, lost: list<string>}|null
	 */
	public function from_shortcode( array $attributes ): ?array {
		$display = $this->codec->read_attributes( $attributes );

		return null === $display ? null : array(
			'attributes' => $this->codec->block_attributes( $display ),
			'lost'       => $display['lost'],
		);
	}
}
