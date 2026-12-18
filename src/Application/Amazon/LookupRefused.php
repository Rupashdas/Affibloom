<?php
/**
 * Why a lookup of one Amazon item was refused before Amazon was asked.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Amazon;

use RuntimeException;

/**
 * Why a lookup of one Amazon item was refused before Amazon was asked (Phase A, Task AG43). The message is the
 * command's wording, which `wp affibloom amazon get` prints as it always did; an ability words it again in its own.
 */
final class LookupRefused extends RuntimeException {

	public const INVALID_ASIN      = 'invalid_asin';
	public const UNKNOWN_STORE     = 'unknown_store';
	public const NOT_SET_UP        = 'not_set_up';
	public const REFUSED_BY_AMAZON = 'refused';

	/**
	 * Builds the refusal.
	 *
	 * @param string $reason  One of the constants.
	 * @param string $message The command's sentence.
	 */
	public function __construct( public readonly string $reason, string $message ) {
		parent::__construct( $message );
	}
}
