<?php
/**
 * The AI texts in a WordPress option.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Infrastructure\WordPress;

use Affibloom\Domain\Display\AiTextRepository;

/**
 * The AI texts in the option `affibloom_ai_texts` (F30 D14): one array, key (AiText::key()) => HTML. Task 26 fills it
 * from another plugin's cached texts; nothing on a page view writes it.
 */
final class OptionAiTextRepository implements AiTextRepository {

	/**
	 * The option's name.
	 */
	public const OPTION = 'affibloom_ai_texts';

	/**
	 * The text stored under a key, or null.
	 *
	 * @param string $key The key.
	 */
	public function find( string $key ): ?string {
		$texts = get_option( self::OPTION, array() );
		$text  = is_array( $texts ) ? ( $texts[ $key ] ?? null ) : null;

		return is_string( $text ) ? $text : null;
	}

	/**
	 * Stores a text under a key; the option does not autoload (only a page with an AI text box reads it).
	 *
	 * @param string $key  The key.
	 * @param string $text The text.
	 */
	public function save( string $key, string $text ): void {
		$texts         = get_option( self::OPTION, array() );
		$texts         = is_array( $texts ) ? $texts : array();
		$texts[ $key ] = $text;
		update_option( self::OPTION, $texts, false );
	}

	/**
	 * Every text stored, by key; an entry that is not a string is left out.
	 *
	 * @return array<string, string>
	 */
	public function all(): array {
		$texts = get_option( self::OPTION, array() );

		return is_array( $texts ) ? array_filter( $texts, static fn ( $text ): bool => is_string( $text ) ) : array();
	}
}
