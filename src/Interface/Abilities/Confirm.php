<?php
/**
 * When an ability needs the user's agreement.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

/**
 * When an ability needs `confirm: true` (Phase A plan, part 3, "Confirm and dry run"): always, only when the call would
 * remove or change something (its `confirm_check` lists it), or never. The Runner enforces it.
 */
enum Confirm {

	case Always;
	case When;
	case Never;
}
