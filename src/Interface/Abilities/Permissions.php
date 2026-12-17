<?php
/**
 * Who may call an ability.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

use Affibloom\Interface\Admin\Capabilities;
use Closure;

/**
 * Who may call an ability (Phase A design 4.3): Affibloom's own capabilities, so Settings → Permissions applies to
 * agents as to people.
 */
final class Permissions {

	/**
	 * Whoever may change Affibloom's settings.
	 *
	 * @return Closure(array<string, mixed>): bool
	 */
	public static function settings(): Closure {
		return static fn(): bool => current_user_can( Capabilities::SETTINGS );
	}

	/**
	 * Whoever manages products, links and groups.
	 *
	 * @return Closure(array<string, mixed>): bool
	 */
	public static function products(): Closure {
		return static fn(): bool => current_user_can( Capabilities::PRODUCTS );
	}

	/**
	 * Whoever may place displays in posts (authors included).
	 *
	 * @return Closure(array<string, mixed>): bool
	 */
	public static function insert_boxes(): Closure {
		return static fn(): bool => current_user_can( Capabilities::INSERT_BOXES );
	}
}
