<?php
/**
 * The Amazon import's batch figures, in an option.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

use Affibloom\Application\Monetize\AmazonImportState;

/**
 * The Amazon import's batch figures in a non-autoloaded option, and the Auto-Monetization switch read straight from the
 * settings option.
 */
final class OptionAmazonImportState implements AmazonImportState {

	/**
	 * Builds the state.
	 *
	 * @param string $option The option holding the figures.
	 */
	public function __construct( private string $option ) {}

	/**
	 * The stored figures.
	 *
	 * @return array<string, mixed>
	 */
	public function get(): array {
		return (array) get_option( $this->option, array() );
	}

	/**
	 * Stores the figures.
	 *
	 * @param array<string, mixed> $state The figures.
	 */
	public function save( array $state ): void {
		update_option( $this->option, $state, false );
	}

	/**
	 * Whether Auto-Monetization is still on, read from the database.
	 */
	public function still_on(): bool {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( OptionSettingsRepository::OPTION, 'options' );
		$saved = get_option( OptionSettingsRepository::OPTION, array() );

		return is_array( $saved ) && ! empty( $saved['auto_monetize_amazon'] );
	}
}
