<?php
/**
 * The two states a product can leave the library in.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Domain\Product;

/**
 * Where a product that is no longer in the library is: in the trash (the Dashboard's Delete; it can be restored) or
 * retired (the repoint: it points at the product that took its place). The list-products ability's `status`.
 */
enum RemovedStatus: string {
	case Trash   = 'trash';
	case Retired = 'retired';
}
