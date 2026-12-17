<?php
/**
 * A location's preview on the Locations tab.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Rest;

use Affibloom\Interface\Admin\Capabilities;
use Affibloom\Interface\Preview\HostNotReadable;
use Affibloom\Interface\Preview\LocationPreviewBuilder;
use Affibloom\Module;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `GET /affibloom/v1/locations/{id}/preview` (F12 L10, D24; Task 36C). A link answers `{ kind: "link", html, host }`; a
 * display answers `{ kind: "display", html, styles, script, root, host }`, for the shared preview frame
 * (affibloomBoxFrame). LocationPreviewBuilder draws both; nothing is written.
 */
final class LocationPreviewController implements Module {

	/**
	 * Builds the controller.
	 *
	 * @param LocationPreviewBuilder $builder Draws the location (and refuses a post the user may not read).
	 */
	public function __construct( private LocationPreviewBuilder $builder ) {}

	/**
	 * Hooks into WordPress.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Registers the route.
	 */
	public function routes(): void {
		register_rest_route(
			ProductsController::NAMESPACE,
			'/locations/(?P<id>\d+)/preview',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => static fn(): bool => current_user_can( Capabilities::PRODUCTS ),
				'args'                => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);
	}

	/**
	 * The preview; 404 when the row is gone (the index was rebuilt meanwhile), 403 when the user may not read the post it is in.
	 *
	 * @param WP_REST_Request $request Request with "id".
	 * @phpstan-param WP_REST_Request<array{id: int}> $request
	 */
	public function preview( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$found = $this->builder->preview( (int) $request['id'] );
		} catch ( HostNotReadable ) {
			return new WP_Error( 'rest_forbidden', __( 'You cannot view the post this location is in.', 'affibloom' ), array( 'status' => 403 ) );
		}
		if ( null === $found ) {
			return new WP_Error( 'affibloom_location_not_found', __( 'This location is no longer in the index. Reload the page.', 'affibloom' ), array( 'status' => 404 ) );
		}
		// The route's keys, in order: kind, host, html, then a display's styles, script and root.
		$answer = array(
			'kind' => $found['kind'],
			'host' => $found['title'],
		);
		unset( $found['kind'], $found['title'] );

		return new WP_REST_Response( $answer + $found );
	}
}
