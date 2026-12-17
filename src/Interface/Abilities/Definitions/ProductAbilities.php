<?php
/**
 * The product abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Products\ProductLookup;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Interface\Products\ProductView;
use Closure;

/**
 * Reading a product (Phase A design 5.2; Task AG7): everything the product page knows, found by id, link, slug or ASIN.
 */
final class ProductAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): ProductLookup $lookup Builds the lookup when an ability runs.
	 * @param Closure(): ProductView   $view   Builds the view when an ability runs.
	 * @param Closure(): int           $now    The time now, as a Unix time.
	 */
	public function __construct( private Closure $lookup, private Closure $view, private Closure $now ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array(
			new Ability(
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
							'description' => __( "The product's primary link; case, a trailing slash and \"&amp;\" do not matter.", 'affibloom' ),
						),
						'slug'    => array(
							'type'        => 'string',
							'description' => __( "The product's cloaked-link slug, or one it had before.", 'affibloom' ),
						),
						'asin'    => array(
							'type'        => 'string',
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
			),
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
