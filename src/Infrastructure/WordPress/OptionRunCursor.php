<?php
/**
 * The Auto-Detect run's place, as one option.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

use Affibloom\Application\Monetize\RunCursor;

/**
 * The Auto-Detect run's place as one option (`affibloom_auto_detect_cursor`), not autoloaded.
 */
final class OptionRunCursor implements RunCursor {

	/** The option's name. */
	public const OPTION = 'affibloom_auto_detect_cursor';

	/**
	 * The last ID reached; 0 when none.
	 */
	public function get(): int {
		return max( 0, (int) get_option( self::OPTION, 0 ) );
	}

	/**
	 * Remembers the last ID reached.
	 *
	 * @param int $id The detected link's ID.
	 */
	public function save( int $id ): void {
		update_option( self::OPTION, max( 0, $id ), false );
	}
}
