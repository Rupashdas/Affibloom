<?php
/**
 * No group is left to add the products to.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Groups;

use RuntimeException;

/**
 * No group is left to add the products to: no group ID was sent, and every name was blank or refused by WordPress.
 */
final class NoGroupToAddTo extends RuntimeException {}
