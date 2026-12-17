<?php
/**
 * The product page preview's route.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Rest;

use Affibloom\Application\Products\ProductNotFound;
use Affibloom\Interface\Admin\Capabilities;
use Affibloom\Interface\Preview\ProductPreviewBuilder;
use Affibloom\Module;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `POST /affibloom/v1/products/{id}/preview` (F5 R100-R102, D11; F1 B2-B4): the product's real box drawn with the page's
 * unsaved form values (the payload Save sends), nothing saved; a theme change redraws it without saving (F1 D2). The
 * answer is what a preview frame needs: the HTML, the stylesheets, the `:root` block and the phone script.
 */
final class ProductPreviewController implements Module {

	/**
	 * Builds the controller.
	 *
	 * @param ProductPreviewBuilder $builder Draws the box.
	 */
	public function __construct( private readonly ProductPreviewBuilder $builder ) {}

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
			'/products/(?P<id>\d+)/preview',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => static fn(): bool => current_user_can( Capabilities::PRODUCTS ),
			)
		);
	}

	/**
	 * The preview.
	 *
	 * @param WP_REST_Request $request The request: the product's ID and Save's payload.
	 */
	public function preview( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$answer = $this->builder->preview( (int) $request['id'], array_intersect_key( $request->get_params(), ProductsController::field_args() ) );
		} catch ( ProductNotFound ) {
			return new WP_Error( 'affibloom_not_found', __( 'This product does not exist.', 'affibloom' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response( $answer );
	}
}
