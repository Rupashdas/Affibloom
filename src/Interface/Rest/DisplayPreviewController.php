<?php
/**
 * The Display preview's route.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Rest;

use Affibloom\Domain\Display\DisplayType;
use Affibloom\Interface\Admin\Capabilities;
use Affibloom\Interface\Preview\DisplayPreviewBuilder;
use Affibloom\Module;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `POST /affibloom/v1/display-preview` (F5 R94-R97, D11; F16 AC2): the sample box drawn with the screen's unsaved Display
 * values, as HTML with the stylesheets and the `:root` block its frame needs. The route reads the request (the form's
 * `display[<type>]` and `settings[…]`, where a switch left out is off); DisplayPreviewBuilder draws it, as it does for the
 * `preview-display` ability. Nothing is saved.
 */
final class DisplayPreviewController implements Module {

	/**
	 * Builds the controller.
	 *
	 * @param DisplayPreviewBuilder $preview The drawing.
	 */
	public function __construct( private readonly DisplayPreviewBuilder $preview ) {}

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
			'/display-preview',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => static fn(): bool => current_user_can( Capabilities::SETTINGS ),
				'args'                => array(
					'type' => array(
						'type'    => 'string',
						'enum'    => array( DisplayType::SINGLE, DisplayType::GRID, DisplayType::LIST ),
						'default' => DisplayType::SINGLE,
					),
				),
			)
		);
	}

	/**
	 * The preview.
	 *
	 * @param WP_REST_Request $request The request: `type`, the form's `display` values by type (`display[<type>]`) and its `settings`.
	 */
	public function preview( WP_REST_Request $request ): WP_REST_Response {
		$type     = DisplayType::from( (string) $request->get_param( 'type' ) );
		$input    = $request->get_param( 'display' );
		$input    = is_array( $input ) && isset( $input[ $type->key() ] ) && is_array( $input[ $type->key() ] ) ? $input[ $type->key() ] : array();
		$settings = $request->get_param( 'settings' );

		return new WP_REST_Response( $this->preview->build( $type, $input, is_array( $settings ) ? $settings : array(), true ) );
	}
}
