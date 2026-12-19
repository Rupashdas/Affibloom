<?php
/**
 * The abilities that add and remove button icons.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Icons\IconService;
use Affibloom\Application\Icons\IconUpload;
use Affibloom\Domain\InvalidField;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Reversibility;
use Affibloom\Interface\Abilities\Schemas;
use Affibloom\Interface\Admin\Capabilities;
use Affibloom\Interface\Admin\Notice;
use Closure;
use WP_Error;

/**
 * The "Button icons" card of Settings → Display (Phase A design 5.8; Task AG48): `add-icon` makes an icon from a media
 * library image and `remove-icon` deletes one added that way. Both go through `IconService`, and `add-icon` through the
 * `IconUpload` checks the REST route uses (the image must be readable by the acting user, an image, an SVG, PNG or WebP),
 * so an agent can add nothing the screen would refuse.
 */
final class IconAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): IconService $icons Builds the icon set's service when an ability runs.
	 */
	public function __construct( private Closure $icons ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->add_icon(), $this->remove_icon() );
	}

	/**
	 * The add-icon ability.
	 */
	private function add_icon(): Ability {
		return new Ability(
			'affibloom/add-icon',
			__( 'Add a button icon', 'affibloom' ),
			__( 'Adds a button icon made from an image in the media library, as Add icon of Settings → Display, Button icons does. attachment_id is the media library item: it must be an SVG, PNG or WebP image that the acting user may read (an item that is not there, or that the user may not read, is refused with 403 and nothing is read or added). name is what editors see, 1 to 40 characters, cleaned of tags as the screen cleans it; leave it out, or send one that is empty once cleaned, and the media item\'s title is used (cut to 40 characters). The icon\'s class is the name as lower-case words joined by dashes plus "-icon" ("Gold Medal" is gold-medal-icon; a name already taken is numbered, gold-medal-2-icon; a name with no letter a–z or digit is custom-icon). The icon goes last in the set, and the call answers its class: use it in a button or badge text as <span class="class"></span>, and read the set with list-icons. Only the image\'s link is stored, cleaned as the screen cleans it: Affibloom never reads the file, and the icon is drawn as a picture by CSS, so an SVG is shown as a picture and never run as a page; whether WordPress lets an SVG be uploaded at all is the site\'s own rule. An item that is not an image, is a type other than SVG, PNG or WebP (a GIF, a PDF), or whose link cannot be kept, is refused with 422 affibloom_icon_refused, and so is a name that is empty once cleaned when the item has no title either, or over 40 characters once cleaned (a lone < is cleaned to &lt;), and nothing is added (the Display screen answers 200 with a failure flag for the same). Each call adds one more icon, so a repeat adds a second one, numbered; it is not idempotent. A missing attachment_id, one that is not an integer from 1, a name over 40 characters as sent (core\'s check comes first, so it is never cleaned or cut) or a key of the call that is not attachment_id or name is core\'s 400 ability_invalid_input. It needs the settings right.', 'affibloom' ),
			Category::Settings,
			new Annotations( false, false, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'attachment_id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The media library item to make the icon from: an SVG, PNG or WebP image the acting user may read.', 'affibloom' ),
					),
					'name'          => array(
						'type'        => 'string',
						'maxLength'   => 40,
						'description' => __( 'What editors see, 1 to 40 characters. Left out, the media item\'s title is used.', 'affibloom' ),
					),
				),
				'required'             => array( 'attachment_id' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'class' => array(
						'type'        => 'string',
						'description' => __( 'The new icon\'s class, such as gold-medal-icon: what a button text names in <span class="…"></span>.', 'affibloom' ),
					),
				),
				'required'   => array( 'class' ),
			),
			// The settings right, and the right to read the media item, as the REST route needs: decided before any service is built.
			static function ( array $input ): bool {
				$attachment = self::attachment( $input );

				return current_user_can( Capabilities::SETTINGS ) && $attachment > 0 && IconUpload::readable( $attachment );
			},
			function ( array $input ): array {
				$attachment = self::attachment( $input );
				$upload     = new IconUpload();
				$url        = $upload->url( $attachment );
				if ( '' === $url ) {
					throw self::refused();
				}
				$name = sanitize_text_field( is_string( $input['name'] ?? null ) ? $input['name'] : '' );
				$name = '' === $name ? $upload->title( $attachment ) : $name;
				try {
					$icon = ( $this->icons )()->add( $name, $url, $attachment );
				} catch ( InvalidField ) {
					throw self::refused();
				}

				return array( 'class' => $icon->css_class );
			},
			array( 'rest:POST /icons' )
		);
	}

	/**
	 * The remove-icon ability.
	 */
	private function remove_icon(): Ability {
		return new Ability(
			'affibloom/remove-icon',
			__( 'Remove a button icon', 'affibloom' ),
			__( 'Removes a button icon that was added in Affibloom (with add-icon, or Add icon on the screen), as Remove of Settings → Display, Button icons does. class is the icon\'s class as list-icons answers it; the icons that list-icons marks imported: true are drawn by the site\'s CSS and stay: they are refused with 422 affibloom_icon_kept, and so is a class that is not in the set (the message says which). Nothing else changes: buttons, badges and table cells that name the removed icon keep their text with its <span class="…"></span>, which then shows no picture, because Affibloom prints no CSS for the class any more, until an icon with that class is added again (adding one under the same name gives the same class when no other icon holds it); the media library item is not deleted. Because the icon is gone for good, without confirm: true the call is refused with 400 affibloom_confirm_required and nothing is removed. There is no dry run. A repeat of the same call is refused with 422 affibloom_icon_kept (the icon is no longer in the set) and changes nothing more. A missing class, a class with anything but lower-case letters, digits, dashes and underscores, or a key of the call that is not class or confirm is core\'s 400 ability_invalid_input. It needs the settings right.', 'affibloom' ),
			Category::Settings,
			new Annotations( false, true, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'class'   => array(
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 100,
						'pattern'     => '^[a-z0-9_-]+$',
						'description' => __( 'The icon\'s class, such as gold-medal-icon (from list-icons).', 'affibloom' ),
					),
					'confirm' => Schemas::confirm(),
				),
				'required'             => array( 'class' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'class' => array(
						'type'        => 'string',
						'description' => __( 'The class of the icon that was removed.', 'affibloom' ),
					),
				),
				'required'   => array( 'class' ),
			),
			static fn(): bool => current_user_can( Capabilities::SETTINGS ),
			function ( array $input ): array {
				// Cleaned as a key, as the route cleans it.
				$class = sanitize_key( is_string( $input['class'] ?? null ) ? $input['class'] : '' );
				try {
					( $this->icons )()->remove( $class );
				} catch ( InvalidField $e ) {
					throw self::kept( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return array( 'class' => $class );
			},
			array( 'rest:DELETE /icons/(?P<class>[a-z0-9_-]+)' ),
			array(),
			Confirm::Always,
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The media library item an input names, as an integer (core's integer check lets a numeric string through), or 0.
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	private static function attachment( array $input ): int {
		$id = $input['attachment_id'] ?? null;
		if ( is_string( $id ) && ctype_digit( $id ) ) {
			$id = (int) $id;
		}

		return is_int( $id ) && $id > 0 ? $id : 0;
	}

	/**
	 * The refusal for an icon that cannot be made, in the words of the screen's toast: 422 `affibloom_icon_refused`.
	 */
	private static function refused(): AbilityFailure {
		// The code and words, written as a `new WP_Error(` line (which keeps the code out of the stored names).
		$error = new WP_Error( 'affibloom_icon_refused', Notice::text( 'icon-refused' ), array( 'status' => 422 ) );

		return new AbilityFailure( $error->get_error_code(), $error->get_error_message(), 422 );
	}

	/**
	 * The refusal for an icon that stays: 422 `affibloom_icon_kept`. The screen's words for one the site's CSS draws, and
	 * its own for a class that is not in the set (the screen says the same for both).
	 *
	 * @param InvalidField $e What the set refused.
	 */
	private static function kept( InvalidField $e ): AbilityFailure {
		$message = 'not_found' === $e->reason ? __( 'There is no icon with this class. list-icons lists them.', 'affibloom' ) : Notice::text( 'icon-kept' );
		// The code and words, written as a `new WP_Error(` line (which keeps the code out of the stored names).
		$error = new WP_Error( 'affibloom_icon_kept', $message, array( 'status' => 422 ) );

		return new AbilityFailure( $error->get_error_code(), $error->get_error_message(), 422 );
	}
}
