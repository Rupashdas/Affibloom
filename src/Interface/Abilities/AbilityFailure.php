<?php
/**
 * The one exception an ability throws on purpose.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

use RuntimeException;

/**
 * A failure the agent should hear about in full: the Runner turns it into a WP_Error with this code, message and HTTP
 * status, and logs it as a refusal. Any other exception stays the generic `affibloom_failed`, so internals never leak.
 */
final class AbilityFailure extends RuntimeException {

	/**
	 * Builds the failure.
	 *
	 * @param string               $error_code The error's code, as the REST route answers it (e.g. `affibloom_not_found`).
	 * @param string               $message    What the agent reads; no internals.
	 * @param int                  $status     The HTTP status.
	 * @param array<string, mixed> $data       More for the agent, beside the status.
	 */
	public function __construct(
		public readonly string $error_code,
		string $message,
		public readonly int $status,
		public readonly array $data = array(),
	) {
		parent::__construct( $message );
	}
}
