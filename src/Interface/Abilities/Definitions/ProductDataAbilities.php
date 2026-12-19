<?php
/**
 * The abilities that write a product's variants, field rows and closed issue bars.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\LinkHealth\AlertDismissal;
use Affibloom\Application\LinkHealth\AlertDismissals;
use Affibloom\Application\Products\ProductFieldRowsInput;
use Affibloom\Application\Products\ProductNotFound;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Variants\VariantInput;
use Affibloom\Application\Variants\VariantService;
use Affibloom\Application\Variants\VariantUrls;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Variant\VariantKind;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Reversibility;
use Affibloom\Interface\Abilities\Schemas;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use RuntimeException;

/**
 * What a product holds besides its own fields, written as the product page writes it (Phase A design 5.2; Task AG33): its
 * URL variants, its custom field rows, and the issue bars it has closed.
 */
final class ProductDataAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): ProductService $products Builds the product service when an ability runs.
	 * @param Closure(): VariantService $variants Builds the variants service when an ability runs.
	 * @param Closure(): FieldsService  $fields   Builds the custom fields service when an ability runs.
	 * @param Closure(): AlertDismissal $alerts   Builds the issue-bar dismissal when an ability runs.
	 */
	public function __construct( private Closure $products, private Closure $variants, private Closure $fields, private Closure $alerts ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->set_product_variants(), $this->set_product_fields(), $this->dismiss_product_alert() );
	}

	/**
	 * The set-product-variants ability.
	 */
	private function set_product_variants(): Ability {
		$text = array( 'type' => 'string' );
		$int  = array( 'type' => 'integer' );

		return new Ability(
			'affibloom/set-product-variants',
			__( 'Set a product\'s URL variants', 'affibloom' ),
			__( 'Replaces the whole list of a product\'s URL variants, as the product page\'s Variants tab does: send every variant you want it to have, in order, and any it has now that you leave out is deleted. A variant is a name and a key: the key is the cloaked address ending of a normal product (made a slug) or the tracking ID of an Amazon product (kept as text). A key that is empty, repeated, the product\'s own address, or one another product, variant, post or page, or WordPress itself (its reserved words such as feed, admin or login, its files such as robots.txt, and its own addresses), already answers at is refused with 422, with the message under variants.<row>.key, and nothing is changed. When the new list drops a variant the product has now, the call is refused with a 400 that lists the dropped ones (key and name) in would_remove, and nothing is changed; repeat it with confirm: true as the first sentence says. A list that only adds, renames or reorders needs no confirmation. Answers variants (id, name, key and the address each gives out) and count. Send every key of every row (name and key; get-product shows the current rows): a key you leave out is stored empty, not kept. Send only name and key: get-product\'s id and url are not accepted. A name may be at most 200 characters and a key at most 191. An unknown product is a 404.', 'affibloom' ),
			Category::Products,
			new Annotations( false, true, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'       => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( "The product's id.", 'affibloom' ),
					),
					'variants' => array(
						'type'        => 'array',
						'maxItems'    => 200,
						'description' => __( 'The whole list the product should have, in order; leave out a variant to delete it.', 'affibloom' ),
						'items'       => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'name' => $text + array(
									'maxLength'   => 200,
									'description' => __( 'A label for the variant, at most 200 characters.', 'affibloom' ),
								),
								'key'  => $text + array(
									'maxLength'   => 191,
									'description' => __( 'The address ending (a normal product) or the tracking ID (an Amazon product), at most 191 characters.', 'affibloom' ),
								),
							),
							'required'             => array( 'name', 'key' ),
						),
					),
					'confirm'  => Schemas::confirm(),
				),
				'required'             => array( 'id', 'variants' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'variants' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'id'   => $int,
								'name' => $text,
								'key'  => $text,
								'url'  => $text,
							),
							'required'   => array( 'id', 'name', 'key', 'url' ),
						),
					),
					'count'    => $int,
				),
				'required'   => array( 'variants', 'count' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$product = $this->product( $input );
				$rows    = VariantInput::clean( self::rows( $input, 'variants' ), VariantKind::of( $product ) );
				try {
					$stored = ( $this->variants )()->replace( $product, $rows );
				} catch ( RuntimeException ) {
					// As VariantsController answers a list the storage refused.
					$failure = Errors::variants_not_saved();
					throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				$view = VariantUrls::rows( $product, $stored, home_url() );

				return array(
					'variants' => $view,
					'count'    => count( $view ),
				);
			},
			array( 'rest:POST /products/(?P<id>\d+)/variants', 'rest:PUT /products/(?P<id>\d+)/variants', 'rest:PATCH /products/(?P<id>\d+)/variants', 'ext:Api::set_product_variants' ),
			array(),
			Confirm::When,
			function ( array $input ): array {
				$product = $this->product( $input );
				$kept    = array_flip( array_column( VariantInput::clean( self::rows( $input, 'variants' ), VariantKind::of( $product ) ), 'key' ) );
				$dropped = array();
				foreach ( ( $this->variants )()->list( $product ) as $variant ) {
					if ( ! isset( $kept[ $variant->key ] ) ) {
						$dropped[] = array(
							'key'  => $variant->key,
							'name' => $variant->name,
						);
					}
				}

				return $dropped;
			},
			'would_remove',
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The set-product-fields ability.
	 */
	private function set_product_fields(): Ability {
		$text = array( 'type' => 'string' );
		$int  = array( 'type' => 'integer' );
		$bool = array( 'type' => 'boolean' );

		return new Ability(
			'affibloom/set-product-fields',
			__( 'Set a product\'s custom field rows', 'affibloom' ),
			__( 'Replaces the whole list of a product\'s custom fields, as the product page\'s Fields do (adding a field, saving the order, values and toggles, and removing a field): send every row you want it to have, in order, and a field it has now that you leave out is removed with its value. A field it does not have yet is added. A row is field (the id from list-fields), value, visible and show_name (only Primary Rating shows its name), and you must send every key of every row (get-product shows the current rows): a key you leave out is not kept, it is stored as empty, shown and name hidden. A value is cleaned as its kind needs (one line for most fields, several for long text and lists) and may be at most 1,000 characters; Primary Rating is kept as a number from 1 to 5 and always comes first. To give a product a Primary Rating of 3.5, as the editor\'s rating panel does, add the row field 1, value 3.5, visible true, show_name true. A field that does not exist (422 on field) or a value that is too long (422 on rows.<field>) refuses the whole call and nothing is changed. When the new list drops a field the product has now, the call is refused with a 400 that lists the dropped ones (field and name) in would_remove, and nothing is changed; repeat it with confirm: true as the first sentence says. A list that only adds, edits or reorders needs no confirmation. Answers rows, as stored. An unknown product is a 404.', 'affibloom' ),
			Category::Products,
			new Annotations( false, true, true, false ),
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
					'rows'    => array(
						'type'        => 'array',
						'maxItems'    => 100,
						'description' => __( 'The whole list of rows the product should have, in order; leave out a field to remove it.', 'affibloom' ),
						'items'       => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'field'     => array(
									'type'        => 'integer',
									'minimum'     => 1,
									'description' => __( 'The field\'s id, from list-fields.', 'affibloom' ),
								),
								'value'     => $text + array(
									'maxLength'   => 1000,
									'description' => __( 'The value, at most 1,000 characters; several lines for long text and lists.', 'affibloom' ),
								),
								'visible'   => $bool + array( 'description' => __( 'Whether the box shows the field.', 'affibloom' ) ),
								'show_name' => $bool + array( 'description' => __( 'Whether the box shows the field\'s name (Primary Rating only).', 'affibloom' ) ),
							),
							'required'             => array( 'field', 'value', 'visible', 'show_name' ),
						),
					),
					'confirm' => Schemas::confirm(),
				),
				'required'             => array( 'id', 'rows' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'rows' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'field'     => $int,
								'value'     => $text,
								'visible'   => $bool,
								'show_name' => $bool,
							),
							'required'   => array( 'field', 'value', 'visible', 'show_name' ),
						),
					),
				),
				'required'   => array( 'rows' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$fields = ( $this->fields )();
				$rows   = ProductFieldRowsInput::clean( self::rows( $input, 'rows' ), ProductFieldRowsInput::by_id( $fields->all()->all() ) );
				$stored = $fields->replace( (int) ( $input['id'] ?? 0 ), $rows );
				if ( null === $stored ) {
					throw new ProductNotFound( 'No published product.' );
				}

				return array( 'rows' => $stored->to_array() );
			},
			array( 'rest:POST /products/(?P<id>\d+)/fields', 'rest:PUT /products/(?P<id>\d+)/fields', 'rest:PATCH /products/(?P<id>\d+)/fields', 'rest:DELETE /products/(?P<id>\d+)/fields/(?P<field>\d+)', 'rest:POST /editor/schema/rating', 'ext:Api::set_product_field_rows' ),
			array(),
			Confirm::When,
			function ( array $input ): array {
				$service = ( $this->fields )();
				$current = $service->fields( (int) ( $input['id'] ?? 0 ) );
				if ( null === $current ) {
					throw new ProductNotFound( 'No published product.' );
				}
				$library = $service->all();
				$kept    = array();
				foreach ( self::rows( $input, 'rows' ) as $row ) {
					$kept[ (int) ( $row['field'] ?? 0 ) ] = true;
				}
				$dropped = array();
				foreach ( $current->all() as $row ) {
					if ( ! isset( $kept[ $row->field_id ] ) ) {
						$dropped[] = array(
							'field' => $row->field_id,
							'name'  => $library->find( $row->field_id )->name ?? '',
						);
					}
				}

				return $dropped;
			},
			'would_remove',
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The dismiss-product-alert ability.
	 */
	private function dismiss_product_alert(): Ability {
		return new Ability(
			'affibloom/dismiss-product-alert',
			__( 'Close a product page\'s issue bar', 'affibloom' ),
			__( 'Closes the broken-link or out-of-stock bar on a product, as the Close button on the product page does: the bar stays closed for 7 days. Send the product id and type (broken or out_of_stock). Only a person who may edit the product can do it. until (a date such as 2027-01-31, or a date and time in UTC) sets another end instead of 7 days, and only an administrator may send it: anyone else gets a 403. Repeating the call closes the bar again from now. Answers dismiss_until, the Unix time the bar stays closed until. An ID that is not an Affibloom product is a 404; an ID that names no post is refused.', 'affibloom' ),
			Category::Products,
			new Annotations( false, false, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'    => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( "The product's id.", 'affibloom' ),
					),
					'type'  => array(
						'type'        => 'string',
						'enum'        => array( 'broken', 'out_of_stock' ),
						'description' => __( 'Which bar to close.', 'affibloom' ),
					),
					'until' => array(
						'type'        => 'string',
						'pattern'     => '^\d{4}-\d{2}-\d{2}([T ][0-9:.]+(Z|[+-]\d{2}:\d{2})?)?$',
						'description' => __( 'Administrators only: when the bar opens again, as a date (2027-01-31) or a date and time in UTC. Leave it out for 7 days from now.', 'affibloom' ),
					),
				),
				'required'             => array( 'id', 'type' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'dismiss_until' => array(
						'type'        => 'integer',
						'description' => __( 'The Unix time the bar stays closed until.', 'affibloom' ),
					),
				),
				'required'   => array( 'dismiss_until' ),
			),
			Permissions::products_and_edit_post( 'id' ),
			function ( array $input ): array {
				$until = null;
				if ( null !== ( $input['until'] ?? null ) ) {
					if ( ! current_user_can( 'manage_options' ) ) {
						$failure = Errors::forbidden( __( 'Only an administrator may choose when the bar opens again. Leave out until to close it for 7 days.', 'affibloom' ) );
						throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
					}
					$until = self::time( (string) $input['until'] );
				}
				$type = 'out_of_stock' === ( $input['type'] ?? '' ) ? AlertDismissals::OUT_OF_STOCK : AlertDismissals::BROKEN;

				return array( 'dismiss_until' => ( $this->alerts )()->dismiss( (int) ( $input['id'] ?? 0 ), $type, $until ) );
			},
			array( 'rest:POST /products/(?P<id>\d+)/alerts/dismiss', 'ext:Api::dismiss_issue' )
		);
	}

	/**
	 * The product the call names.
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 * @return Product
	 * @throws ProductNotFound When there is no published product with that ID.
	 */
	private function product( array $input ): Product {
		$product = ( $this->products )()->get( (int) ( $input['id'] ?? 0 ) );
		if ( null === $product ) {
			throw new ProductNotFound( 'No published product.' );
		}

		return $product;
	}

	/**
	 * A list of rows an agent sent, each a map.
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 * @param string               $key   The key holding the list.
	 * @return list<array<string, mixed>>
	 */
	private static function rows( array $input, string $key ): array {
		return array_values( array_filter( is_array( $input[ $key ] ?? null ) ? $input[ $key ] : array(), 'is_array' ) );
	}

	/**
	 * A Unix time from a date or a date and time in UTC.
	 *
	 * @param string $text What was sent.
	 * @throws AbilityFailure With 400 when it is not a date.
	 */
	private static function time( string $text ): int {
		try {
			// An empty text is "now" to DateTimeImmutable, which would silently reopen the bar: it is refused instead.
			$time = '' === trim( $text ) ? null : ( new DateTimeImmutable( $text, new DateTimeZone( 'UTC' ) ) )->getTimestamp();
		} catch ( Exception ) {
			$time = null;
		}
		if ( null === $time ) {
			$failure = Errors::invalid_input( __( 'until is not a date. Send one such as 2027-01-31.', 'affibloom' ) );
			throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}

		return $time;
	}
}
