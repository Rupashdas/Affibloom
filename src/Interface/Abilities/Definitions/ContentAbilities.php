<?php
/**
 * The abilities that read where Affibloom stands in the site's content.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Interface\Preview\HostNotReadable;
use Affibloom\Interface\Preview\LocationPreviewBuilder;
use Closure;

/**
 * Reading Affibloom in the content (Phase A design 5.6; Task AG13): a link in its paragraph, or a display, as the
 * Locations tab previews it.
 */
final class ContentAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): LocationPreviewBuilder $preview Builds the preview when an ability runs.
	 */
	public function __construct( private Closure $preview ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		$text = array( 'type' => 'string' );

		return array(
			new Ability(
				'affibloom/preview-location',
				__( 'Preview a link or display in its post', 'affibloom' ),
				__( 'Shows one place Affibloom is used, as the Locations tab previews it. A link answers the paragraph it is in (links and inline marks only, the link marked, every link opening in a new tab), kind "link". A display answers its drawn html with the styles, script and root a frame needs, kind "display". The title is the post it is in. The id is a location row from list-product-locations. A post you may not read is refused (403), as on the screen. Read-only. An unknown or rebuilt row is a 404.', 'affibloom' ),
				Category::Content,
				Toolset::Main,
				Annotations::read(),
				array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'default'              => array(),
					'properties'           => array(
						'id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'The location row, from list-product-locations.', 'affibloom' ),
						),
					),
					'required'             => array( 'id' ),
				),
				array(
					'type'       => 'object',
					'properties' => array(
						'kind'   => array(
							'type' => 'string',
							'enum' => array( 'link', 'display' ),
						),
						'title'  => $text,
						'html'   => $text,
						'styles' => array(
							'type'  => 'array',
							'items' => $text,
						),
						'script' => $text,
						'root'   => $text,
					),
					'required'   => array( 'kind', 'title', 'html' ),
				),
				Permissions::products(),
				function ( array $input ): array {
					try {
						$found = ( $this->preview )()->preview( (int) ( $input['id'] ?? 0 ) );
					} catch ( HostNotReadable ) {
						throw new AbilityFailure( 'rest_forbidden', __( 'You cannot view the post this location is in.', 'affibloom' ), 403 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
					}
					if ( null === $found ) {
						throw Errors::not_found( 'affibloom_location_not_found', __( 'This location is no longer in the index.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
					}

					return $found;
				},
				array( 'rest:GET /locations/(?P<id>\d+)/preview' )
			),
		);
	}
}
