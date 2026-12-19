<?php
/**
 * A prompt's stored AI text.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Display;

use Affibloom\Domain\Display\AiText;
use Affibloom\Domain\Display\AiTextRepository;

/**
 * The text `[affibloom prompt]` shows (F30 R39, R40, R43; D14; decision B5): the stored text for the prompt and format,
 * when it has words once its tags are gone, as Lasso uses its cached text; otherwise none. It never asks a service for
 * one (Lasso's page view could, R42).
 */
final class AiTextService {

	/**
	 * Builds the service.
	 *
	 * @param AiTextRepository $texts The stored texts.
	 */
	public function __construct( private readonly AiTextRepository $texts ) {}

	/**
	 * The stored text, or null.
	 *
	 * @param string $prompt The shortcode's `prompt`.
	 * @param string $format The shortcode's `format` ('' is `html`).
	 */
	public function find( string $prompt, string $format ): ?string {
		if ( '' === trim( $prompt ) ) {
			return null;
		}
		$text = $this->texts->find( AiText::key( $prompt, $format ) );

		return null === $text || '' === wp_strip_all_tags( $text ) ? null : $text;
	}

	/**
	 * Keeps a text for a prompt and format (Lasso's cached text, brought by the migrator; Task LM5); an empty prompt
	 * or text is not kept.
	 *
	 * @param string $prompt The shortcode's `prompt`.
	 * @param string $format The shortcode's `format` ('' is `html`).
	 * @param string $text   The text, as Lasso cached it.
	 */
	public function store( string $prompt, string $format, string $text ): void {
		if ( '' !== trim( $prompt ) && '' !== wp_strip_all_tags( $text ) ) {
			$this->texts->save( AiText::key( $prompt, $format ), $text );
		}
	}

	/**
	 * Every stored text with its key (AiText::key()), in the order stored (the manage-ai-text ability, Task AG55). One with no
	 * words once its tags are gone is left out, as find() leaves it out. The key is a format and a hash, so it does not give
	 * the prompt back.
	 *
	 * @return list<array{key: string, text: string}>
	 */
	public function all(): array {
		$items = array();
		foreach ( $this->texts->all() as $key => $text ) {
			if ( '' !== wp_strip_all_tags( $text ) ) {
				$items[] = array(
					'key'  => (string) $key,
					'text' => $text,
				);
			}
		}

		return $items;
	}
}
