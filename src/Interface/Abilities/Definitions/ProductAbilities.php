<?php
/**
 * The product abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Locations\LocationService;
use Affibloom\Application\Products\BulkAddService;
use Affibloom\Application\Products\ProductLookup;
use Affibloom\Application\Products\ProductNotFound;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Schemas;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Interface\Preview\ProductPreviewBuilder;
use Affibloom\Interface\Products\ProductView;
use Affibloom\Interface\Rest\ProductsController;
use Closure;

/**
 * Reading a product (Phase A design 5.2; Tasks AG7 to AG9): everything the product page knows, found by id, link, slug or ASIN; where it is used; how a bulk add is going; how its box looks with changes not yet saved.
 */
final class ProductAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): ProductLookup         $lookup Builds the lookup when an ability runs.
	 * @param Closure(): ProductView           $view   Builds the view when an ability runs.
	 * @param Closure(): int                   $now    The time now, as a Unix time.
	 * @param Closure(): LocationService       $locations Builds the locations service when an ability runs.
	 * @param Closure(): BulkAddService        $bulk      Builds the bulk-add service when an ability runs.
	 * @param Closure(): ProductPreviewBuilder $preview Builds the preview builder when an ability runs.
	 */
	public function __construct( private Closure $lookup, private Closure $view, private Closure $now, private Closure $locations, private Closure $bulk, private Closure $preview ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->get_product(), $this->list_product_locations(), $this->get_bulk_add_status(), $this->preview_product() );
	}

	/**
	 * The get-product ability.
	 */
	private function get_product(): Ability {
		return new Ability(
			'affibloom/get-product',
			__( 'Get a product', 'affibloom' ),
			__( 'Reads one published product in full: its link, button, display and disclosure settings, public link, groups, custom-field rows, variants with their addresses, link-health state (broken or out of stock, and until when each bar is closed), stored Amazon data, clicks in the last 30 days, how many places use it, the tracking-ID offer and its shortcode. Name the product with exactly one of id, url (its link), slug (or an old slug) or asin (with an optional two-letter country, the site\'s default store otherwise). Read-only; it asks Amazon for nothing. Reading a product named "Amazon" renames it to the name stored from Amazon, as opening it in the admin does. An unknown or unpublished product is a 404.', 'affibloom' ),
			Category::Products,
			Toolset::Main,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'      => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( "The product's id.", 'affibloom' ),
					),
					'url'     => array(
						'type'        => 'string',
						'maxLength'   => 2000,
						'description' => __( "The product's primary link; case, a trailing slash and \"&amp;\" do not matter.", 'affibloom' ),
					),
					'slug'    => array(
						'type'        => 'string',
						'maxLength'   => 200,
						'description' => __( "The product's cloaked-link slug, or one it had before.", 'affibloom' ),
					),
					'asin'    => array(
						'type'        => 'string',
						'maxLength'   => 10,
						'description' => __( "An Amazon product's ASIN.", 'affibloom' ),
					),
					'country' => array(
						'type'        => 'string',
						'minLength'   => 2,
						'maxLength'   => 2,
						'description' => __( "The Amazon store's country code, with asin; the site's default store when left out.", 'affibloom' ),
					),
				),
			),
			self::output_schema(),
			Permissions::products(),
			function ( array $input ): array {
				$key = self::key( $input );
				if ( null === $key ) {
					throw Errors::invalid_input( __( 'Give exactly one of id, url, slug or asin (country only with asin).', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				$product = ( $this->lookup )()->find( $key );
				if ( null === $product ) {
					throw Errors::not_found( 'affibloom_product_not_found', __( 'This product does not exist.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return ( $this->view )()->of( $product, ( $this->now )() );
			},
			array(
				'ext:Api::product_fields',
				'ext:Api::product_field_rows',
				'ext:Api::product_domain',
				'ext:Api::product_address',
				'ext:Api::product_at_slug',
				'ext:Api::product_with_link',
				'ext:Api::product_variants',
				'ext:Api::link_issue',
				'ext:Api::issue_dismissed_until',
			)
		);
	}

	/**
	 * The list-product-locations ability.
	 */
	private function list_product_locations(): Ability {
		$int  = array( 'type' => 'integer' );
		$text = array( 'type' => 'string' );

		return new Ability(
			'affibloom/list-product-locations',
			__( 'List where a product is used', 'affibloom' ),
			__( 'Lists the places on the site that use one product, ten posts a page, one row to a place: its id, the post it is in (post_id, title, address), how it appears (text, image, single, grid, list, gallery or table) and its clicks in the last 30 days. total and pages count posts, not places: items has one row for each place, so a post that uses the product twice has two rows. Sorted by post title, Z to A by default; order "asc" sorts A to Z. search matches post titles, link anchor text and link URLs. A post you may not read has an empty title and address. Reading a product named "Amazon" renames it to the name stored from Amazon, as opening it in the admin does. Read-only. An unknown product is a 404.', 'affibloom' ),
			Category::Products,
			Toolset::Main,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'     => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( "The product's id.", 'affibloom' ),
					),
					'search' => array(
						'type'        => 'string',
						'maxLength'   => 200,
						'description' => __( 'Part of a post title.', 'affibloom' ),
					),
					'order'  => array(
						'type'        => 'string',
						'enum'        => array( '', 'asc', 'desc' ),
						'default'     => '',
						'description' => __( 'Post title order: "asc" for A to Z, otherwise Z to A.', 'affibloom' ),
					),
					'page'   => Schemas::page(),
				),
				'required'             => array( 'id' ),
			),
			Schemas::page_of(
				array(
					'type'       => 'object',
					'properties' => array(
						'id'         => $int,
						'post_id'    => $int,
						'title'      => $text,
						'url'        => $text,
						'type'       => $text,
						'clicks_30d' => $int,
					),
					'required'   => array( 'id', 'post_id', 'title', 'url', 'type', 'clicks_30d' ),
				)
			),
			Permissions::products(),
			function ( array $input ): array {
				$product = ( $this->lookup )()->find( array( 'id' => (int) ( $input['id'] ?? 0 ) ) );
				if ( null === $product ) {
					throw Errors::not_found( 'affibloom_product_not_found', __( 'This product does not exist.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return ( $this->locations )()->listing(
					(int) $product->id,
					trim( sanitize_text_field( is_string( $input['search'] ?? null ) ? $input['search'] : '' ) ),
					is_string( $input['order'] ?? null ) ? $input['order'] : '',
					max( 1, (int) ( $input['page'] ?? 1 ) ),
					( $this->now )(),
					static fn( int $post ): bool => current_user_can( 'read_post', $post )
				);
			},
			array( 'rest:GET /products/(?P<id>\d+)/locations' )
		);
	}

	/**
	 * The get-bulk-add-status ability.
	 */
	private function get_bulk_add_status(): Ability {
		$int = array( 'type' => 'integer' );

		return new Ability(
			'affibloom/get-bulk-add-status',
			__( 'Get the bulk add status', 'affibloom' ),
			__( 'Says how the latest bulk add of links is going: whether it is still running, the percent done, and how many of its links are done and in total. A run that has finished, or none, is not running at 100 percent. Read-only; unlike the Dashboard, asking never nudges the background job along.', 'affibloom' ),
			Category::Products,
			Toolset::Main,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'running' => array( 'type' => 'boolean' ),
					'percent' => $int,
					'done'    => $int,
					'total'   => $int,
				),
				'required'   => array( 'running', 'percent', 'done', 'total' ),
			),
			Permissions::products(),
			fn(): array => ( $this->bulk )()->status(),
			array( 'rest:GET /products/bulk' )
		);
	}

	/**
	 * The preview-product ability.
	 */
	private function preview_product(): Ability {
		$changes = array_diff_key(
			ProductsController::field_args(),
			array(
				'url'    => true,
				'groups' => true,
			)
		);
		$text    = array( 'type' => 'string' );

		return new Ability(
			'affibloom/preview-product',
			__( 'Preview a product box', 'affibloom' ),
			__( 'Draws a product\'s real box as the site shows it, with changes that are not saved: send the id and any of the fields the product page saves (name, button_text, price, description, features, buttons and so on; the link and groups are not drawn). Answers html (the box), styles (stylesheet addresses), script (the phone-layout script) and root (the CSS block the box needs). Nothing is saved, and an Amazon product is drawn with its stored Amazon data, nothing asked of Amazon. Changes that would not save (an empty name) draw the stored product. A link in buttons is kept as typed, never followed. Reading a product named "Amazon" renames it to the name stored from Amazon, as opening it in the admin does. Read-only. An unknown product is a 404.', 'affibloom' ),
			Category::Products,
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
						'description' => __( "The product's id.", 'affibloom' ),
					),
				) + $changes,
				'required'             => array( 'id' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'html'   => $text,
					'styles' => array(
						'type'  => 'array',
						'items' => $text,
					),
					'script' => $text,
					'root'   => $text,
				),
				'required'   => array( 'html', 'styles', 'script', 'root' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				try {
					return ( $this->preview )()->preview( (int) ( $input['id'] ?? 0 ), array_diff_key( $input, array( 'id' => true ) ) );
				} catch ( ProductNotFound ) {
					throw Errors::not_found( 'affibloom_product_not_found', __( 'This product does not exist.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
			},
			array( 'rest:POST /products/(?P<id>\d+)/preview' )
		);
	}

	/**
	 * How the product is named, when the input names it exactly one way.
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 * @return array{id?: int, url?: string, slug?: string, asin?: string, country?: string}|null
	 */
	private static function key( array $input ): ?array {
		$given = array();
		foreach ( array( 'id', 'url', 'slug', 'asin' ) as $name ) {
			if ( isset( $input[ $name ] ) && '' !== $input[ $name ] ) {
				$given[] = $name;
			}
		}
		$country = isset( $input['country'] ) && is_string( $input['country'] ) ? $input['country'] : '';
		if ( 1 !== count( $given ) || ( '' !== $country && 'asin' !== $given[0] ) ) {
			return null;
		}

		return match ( $given[0] ) {
			'id'    => array( 'id' => (int) $input['id'] ),
			'url'   => array( 'url' => (string) $input['url'] ),
			'slug'  => array( 'slug' => (string) $input['slug'] ),
			default => array(
				'asin'    => (string) $input['asin'],
				'country' => $country,
			),
		};
	}

	/**
	 * The answer's schema.
	 *
	 * @return array<string, mixed>
	 */
	private static function output_schema(): array {
		$int    = array( 'type' => 'integer' );
		$text   = array( 'type' => 'string' );
		$bool   = array( 'type' => 'boolean' );
		$list   = static fn( array $item ): array => array(
			'type'  => 'array',
			'items' => $item,
		);
		$object = static fn( array $properties ): array => array(
			'type'       => 'object',
			'properties' => $properties,
			'required'   => array_keys( $properties ),
		);

		$properties = array(
			'id'                   => $int,
			'name'                 => $text,
			'url'                  => $text,
			'type'                 => $text,
			'asin'                 => $text,
			'button_text'          => $text,
			'new_tab'              => $bool,
			'nofollow'             => $bool,
			'buttons'              => $list(
				$object(
					array(
						'url'      => $text,
						'text'     => $text,
						'new_tab'  => $bool,
						'nofollow' => $bool,
					)
				)
			),
			'primary_position'     => $int,
			'theme'                => $text,
			'image_url'            => $text,
			'image_id'             => $int,
			'badge'                => $text,
			'price'                => $text,
			'show_price'           => array( 'type' => array( 'boolean', 'null' ) ),
			'show_features'        => $bool,
			'description'          => $text,
			'disclosure'           => $text,
			'sponsored'            => $bool,
			'show_disclosure'      => $bool,
			'prime'                => $bool,
			'slug'                 => $text,
			'cloak'                => $bool,
			'detect_opportunities' => $bool,
			'public_link'          => $text,
			'groups'               => $list(
				$object(
					array(
						'id'   => $int,
						'name' => $text,
					)
				)
			),
			'domain'               => $text,
			'old_slugs'            => $list( $text ),
			'field_rows'           => $list(
				$object(
					array(
						'field'     => $int,
						'value'     => $text,
						'visible'   => $bool,
						'show_name' => $bool,
					)
				)
			),
			'variants'             => $list(
				$object(
					array(
						'id'   => $int,
						'name' => $text,
						'key'  => $text,
						'url'  => $text,
					)
				)
			),
			'issue'                => $object(
				array(
					'broken'           => $bool,
					'out_of_stock'     => $bool,
					'amazon_unchecked' => $bool,
					'record'           => array_merge(
						$object(
							array(
								'issue_type'      => $text,
								'checked_url'     => $text,
								'detection_date'  => $text,
								'resolved'        => $bool,
								'resolved_at'     => $text,
								'last_checked_at' => $text,
							)
						),
						array( 'type' => array( 'object', 'null' ) )
					),
					'dismissed_until'  => $object(
						array(
							'broken'       => $int,
							'out_of_stock' => $int,
						)
					),
				)
			),
			'amazon'               => array_merge(
				$object(
					array(
						'asin'            => $text,
						'country'         => $text,
						'name'            => $text,
						'price'           => $text,
						'currency'        => $text,
						'image'           => $text,
						'out_of_stock'    => $bool,
						'savings_amount'  => $text,
						'savings_percent' => $int,
						'features'        => $list( $text ),
						'is_prime'        => $bool,
						'source'          => $text,
						'last_updated'    => $text,
					)
				),
				array( 'type' => array( 'object', 'null' ) )
			),
			'clicks_30d'           => $int,
			'locations_count'      => $int,
			'tracking_offer'       => array_merge(
				$object(
					array(
						'tag'          => $text,
						'settings_tab' => $text,
					)
				),
				array( 'type' => array( 'object', 'null' ) )
			),
			'shortcodes'           => $object(
				array(
					'shortcode' => $text,
					'block'     => $text,
				)
			),
		);

		return $object( $properties );
	}
}
