<?php
/**
 * The record of failed detected links, as one option.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

use Affibloom\Application\Monetize\FailureStore;

/**
 * The record of failed detected links as one option (`affibloom_auto_detect_failures`), not autoloaded.
 */
final class OptionFailureStore implements FailureStore {

	/** The option's name. */
	public const OPTION = 'affibloom_auto_detect_failures';

	/**
	 * The record.
	 *
	 * @return array<int, mixed> By detected-link ID.
	 */
	public function read(): array {
		$value = get_option( self::OPTION, array() );

		return is_array( $value ) ? $value : array();
	}

	/**
	 * Replaces the record.
	 *
	 * @param array<int, array{failures: int, last_failed_at: int}> $entries By detected-link ID.
	 */
	public function write( array $entries ): void {
		if ( array() === $entries ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, $entries, false );
	}
}
