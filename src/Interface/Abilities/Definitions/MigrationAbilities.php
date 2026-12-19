<?php
/**
 * The abilities that move data in from another plugin, skipping the checks the screens make.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Domain\Opportunity\BaseDomain;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Extension\ProductAccess;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Schemas;
use Affibloom\Interface\Rest\ProductsController;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The migration abilities (Phase A design 4.2, 5.9; Tasks AG53 to AG55): each wraps the Extension adapter, the one code
 * path that helper plugins such as the Lasso Migrator use, so an agent and a helper plugin get the same rules. They skip
 * the checks the screens make on purpose, so each needs `manage_options` (not Affibloom's own rights, which Settings →
 * Permissions may hand to editors) and `confirm: true`. An adapter refusal (`InvalidArgumentException`, "field: reason")
 * is a 422 through `Errors::extension_refusal`.
 */
final class MigrationAbilities implements AbilityDefinitions {

	/** "Y-m-d H:i:s", the site's time, as the Extension API takes a date. */
	private const DATE_PATTERN = '^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$';

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): ProductAccess     $access   Builds the Extension adapter for products when an ability runs.
	 * @param Closure(): ProductRepository $products Builds the product library when an ability runs.
	 */
	public function __construct( private Closure $access, private Closure $products ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->import_product(), $this->migrate_product_meta() );
	}

	/**
	 * The import-product ability.
	 */
	private function import_product(): Ability {
		$fields = array_diff_key( ProductsController::field_args(), array_flip( array( 'groups', 'url', 'name' ) ) );
		foreach ( self::field_help() as $field => $help ) {
			if ( isset( $fields[ $field ] ) ) {
				$fields[ $field ]['description'] = $help;
			}
		}
		$fields['buttons']['items']['additionalProperties'] = false;

		return new Ability(
			'affibloom/import-product',
			__( 'Import a product', 'affibloom' ),
			__( 'Migration: skips the checks the screens make. Makes a new published product from the field values you send, as a helper plugin\'s import does through Affibloom\'s Extension API, for moving products in from another plugin. It checks no duplicate (a link another product already has makes a second product, whatever "allow duplicates" says), applies no tracking-tag rule, makes no request and fetches nothing from Amazon; an Amazon link makes an Amazon product with the link\'s ASIN and store, and a bare ASIN becomes the default store\'s link with the Default Tracking ID. Use create-products for the screen\'s own add flow. Send name and url, and any of the other fields of update-product (permalink is the slug; groups are not taken). dates is { created, modified }, both "Y-m-d H:i:s" in the site\'s time, sent together; left out, WordPress stamps now. domain is the base domain Link Opportunities matches the product by ("usa.mizuno.com"). It only adds a product: it overwrites and deletes nothing that exists, and each call adds one more. A field the page\'s Save Changes refuses (an empty name, a url that is not a link, a date that is no date, a domain that is no domain) is a 422 affibloom_invalid_input naming it, and nothing is made. It needs manage_options (administrator), whatever Settings, Permissions allows, and without confirm: true it is refused with 400 affibloom_confirm_required and nothing is made: the refusal carries no preview, so say to the user what will be imported and send confirm: true only after they agreed. There is no dry run. Answers the new product\'s id.', 'affibloom' ),
			Category::Products,
			new Annotations( false, true, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'name'    => array(
						'type'        => 'string',
						'description' => __( 'The name; not empty.', 'affibloom' ),
					),
					'url'     => array(
						'type'        => 'string',
						'description' => __( "The product's primary link, kept as given, or a bare Amazon ASIN.", 'affibloom' ),
					),
					'dates'   => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'description'          => __( 'The created and changed dates to give the product, both "Y-m-d H:i:s" in the site\'s time. Leave it out to let WordPress stamp now.', 'affibloom' ),
						'properties'           => array(
							'created'  => array(
								'type'    => 'string',
								'pattern' => self::DATE_PATTERN,
							),
							'modified' => array(
								'type'    => 'string',
								'pattern' => self::DATE_PATTERN,
							),
						),
						'required'             => array( 'created', 'modified' ),
					),
					'domain'  => array(
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 255,
						'description' => __( 'The base domain Link Opportunities matches the product by, such as usa.mizuno.com (where a redirect link ends).', 'affibloom' ),
					),
					'confirm' => Schemas::confirm(),
				) + $fields,
				'required'             => array( 'name', 'url' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'id' => array(
						'type'        => 'integer',
						'description' => __( 'The new product\'s id.', 'affibloom' ),
					),
				),
				'required'   => array( 'id' ),
			),
			Permissions::admin(),
			function ( array $input ): array {
				$dates  = $input['dates'] ?? null;
				$dates  = is_array( $dates ) ? $dates : array();
				$when   = array(
					self::date( $dates['created'] ?? '', 'dates.created' ),
					self::date( $dates['modified'] ?? '', 'dates.modified' ),
				);
				$domain = self::domain( $input['domain'] ?? '' );
				$fields = array_diff_key( array_intersect_key( $input, ProductsController::field_args() ), array( 'groups' => true ) );
				$access = ( $this->access )();
				try {
					$id = $access->import( $fields, $when[0], $when[1] );
					if ( '' !== $domain ) {
						$access->set_domain( $id, $domain );
					}
				} catch ( InvalidArgumentException $refused ) {
					throw Errors::extension_refusal( $refused ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return array( 'id' => $id );
			},
			array( 'ext:Api::import_product' ),
			array(),
			Confirm::Always
		);
	}

	/**
	 * The migrate-product-meta ability.
	 */
	private function migrate_product_meta(): Ability {
		return new Ability(
			'affibloom/migrate-product-meta',
			__( 'Migrate a product\'s address, dates, domain and retirement', 'affibloom' ),
			__( 'Migration: skips the checks the screens make. Sets the parts of a product that a migration from another plugin carries over, as a helper plugin does through Affibloom\'s Extension API. Send id and only what to change; a key you leave out keeps what it has. slug, old_slugs and cloak are the cloaked address: the slug, the old slugs that keep answering and the cloaking switch (a product another one answers at is refused, so no address changes hands; the product keeps its dates; a retired product stays retired). domain is the base domain Link Opportunities matches the product by, and needs a published product. created and modified are the date created and date changed, both "Y-m-d H:i:s" in the site\'s time, sent together; they are written last, so a status change in the same call does not stamp now over them, and they work on a trashed or retired product too. retire_to retires the product, as a merge does: a product id it points at (any status), or 0 to retire it with no pointer; its boxes then draw the product it points at, and its address keeps working. It is the plain retire a migration needs, so it does not check ownership of the link or move the product\'s places: use repoint-product for the screen\'s repoint. It may overwrite the product\'s slug, old slugs, cloak, domain, both dates and its published status (a retired product is no longer shown); it deletes no product and no post, and a retire is not undone by this ability. The call is checked as a whole first: when any key is refused (an id that is no product, a retire_to that is the product itself or no product, a slug another product answers at, a date that is no date or one sent without the other, a domain that is no domain or for a product that is not published) it is a 422 affibloom_invalid_input naming the key, and nothing is written. Answers id and changed, the keys written, in the order slug, old_slugs, cloak, domain, retire_to, created, modified. It needs manage_options (administrator), whatever Settings, Permissions allows, and without confirm: true it is refused with 400 affibloom_confirm_required and nothing changes: the refusal carries no preview, so say to the user what will change and send confirm: true only after they agreed. There is no dry run.', 'affibloom' ),
			Category::Products,
			new Annotations( false, true, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'        => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The product, in any status but auto-draft.', 'affibloom' ),
					),
					'slug'      => array(
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 200,
						'description' => __( 'The slug of the cloaked address, in WordPress\'s form. Refused when another product answers at it.', 'affibloom' ),
					),
					'old_slugs' => array(
						'type'        => 'array',
						'items'       => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 200,
						),
						'maxItems'    => 50,
						'description' => __( 'The old slugs that keep answering; replaces the whole list.', 'affibloom' ),
					),
					'cloak'     => array(
						'type'        => 'boolean',
						'description' => __( 'The cloaking switch.', 'affibloom' ),
					),
					'created'   => array(
						'type'        => 'string',
						'pattern'     => self::DATE_PATTERN,
						'description' => __( 'The date created, "Y-m-d H:i:s" in the site\'s time. Send it with modified.', 'affibloom' ),
					),
					'modified'  => array(
						'type'        => 'string',
						'pattern'     => self::DATE_PATTERN,
						'description' => __( 'The date changed, "Y-m-d H:i:s" in the site\'s time. Send it with created.', 'affibloom' ),
					),
					'domain'    => array(
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 255,
						'description' => __( 'The base domain Link Opportunities matches the product by, such as usa.mizuno.com. Needs a published product.', 'affibloom' ),
					),
					'retire_to' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => __( 'Retire the product, pointing at this product (any status, not itself); 0 retires it with no pointer.', 'affibloom' ),
					),
					'confirm'   => Schemas::confirm(),
				),
				'required'             => array( 'id' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'id'      => array(
						'type'        => 'integer',
						'description' => __( 'The product.', 'affibloom' ),
					),
					'changed' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => __( 'The keys written: slug, old_slugs, cloak, domain, retire_to, created, modified.', 'affibloom' ),
					),
				),
				'required'   => array( 'id', 'changed' ),
			),
			Permissions::admin(),
			function ( array $input ): array {
				$id      = (int) ( $input['id'] ?? 0 );
				$changed = array();
				$access  = ( $this->access )();
				if ( ! ( $this->products )()->is_product( $id ) ) {
					throw self::refusal( "No product $id." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				// Everything is checked before anything is written.
				$address = $access->address( $id );
				if ( null === $address && array() !== array_intersect_key( $input, array_flip( array( 'slug', 'old_slugs', 'cloak' ) ) ) ) {
					throw self::refusal( "No product $id." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				$created  = self::date( $input['created'] ?? '', 'created' );
				$modified = self::date( $input['modified'] ?? '', 'modified' );
				if ( ( '' === $created ) !== ( '' === $modified ) ) {
					throw self::refusal( ( '' === $created ? 'modified' : 'created' ) . ': needs ' . ( '' === $created ? 'created' : 'modified' ) );
				}
				$domain = self::domain( $input['domain'] ?? '' );
				if ( '' !== $domain && ( null === $address || $address['retired'] ) ) {
					throw self::refusal( 'domain: product_not_published' );
				}
				$retire = isset( $input['retire_to'] ) && is_int( $input['retire_to'] ) ? $input['retire_to'] : null;
				try {
					if ( null !== $retire ) {
						$access->check_retire( $id, $retire );
					}

					// The address, then the domain (a published product's), then the retire, then the dates, which a status change would stamp over.
					if ( null !== $address && array() !== array_intersect_key( $input, array_flip( array( 'slug', 'old_slugs', 'cloak' ) ) ) ) {
						$old = $input['old_slugs'] ?? $address['old_slugs'];
						$access->set_address( $id, is_string( $input['slug'] ?? null ) ? $input['slug'] : $address['slug'], is_array( $old ) ? array_values( $old ) : array(), is_bool( $input['cloak'] ?? null ) ? $input['cloak'] : $address['cloak'] );
						foreach ( array( 'slug', 'old_slugs', 'cloak' ) as $key ) {
							if ( array_key_exists( $key, $input ) ) {
								$changed[] = $key;
							}
						}
					}
					if ( '' !== $domain ) {
						$access->set_domain( $id, $domain );
						$changed[] = 'domain';
					}
					if ( null !== $retire ) {
						$access->retire( $id, $retire );
						$changed[] = 'retire_to';
					}
					if ( '' !== $created ) {
						$access->date( $id, $created, $modified );
						array_push( $changed, 'created', 'modified' );
					}
				} catch ( InvalidArgumentException $refused ) {
					throw Errors::extension_refusal( $refused ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return array(
					'id'      => $id,
					'changed' => $changed,
				);
			},
			array( 'ext:Api::set_product_domain', 'ext:Api::set_product_address', 'ext:Api::date_product', 'ext:Api::retire_product' ),
			array(),
			Confirm::Always
		);
	}

	/**
	 * A date as the adapter takes it, '' when none was sent.
	 *
	 * @param mixed  $value The value sent.
	 * @param string $key   Its key, for the refusal.
	 * @throws AbilityFailure When it is not a real "Y-m-d H:i:s" date.
	 */
	private static function date( mixed $value, string $key ): string {
		if ( ! is_string( $value ) || '' === $value ) {
			return '';
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value );
		if ( false === $date || $date->format( 'Y-m-d H:i:s' ) !== $value ) {
			throw self::refusal( "$key: invalid_date" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}

		return $value;
	}

	/**
	 * A base domain as the adapter takes it, '' when none was sent.
	 *
	 * @param mixed $value The value sent.
	 * @throws AbilityFailure When it holds no domain.
	 */
	private static function domain( mixed $value ): string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return '';
		}
		if ( '' === BaseDomain::of( 'https://' . trim( $value ) ) ) {
			throw self::refusal( 'domain: invalid' );
		}

		return $value;
	}

	/**
	 * A 422, as an adapter refusal answers: `affibloom_invalid_input` with the "field: reason" message.
	 *
	 * @param string $message The message.
	 */
	private static function refusal( string $message ): AbilityFailure {
		return Errors::extension_refusal( new InvalidArgumentException( $message ) );
	}

	/**
	 * What each product field means, for the agent (the fields update-product takes).
	 *
	 * @return array<string, string>
	 */
	private static function field_help(): array {
		return array(
			'button_text'      => __( 'The text of the main button.', 'affibloom' ),
			'theme'            => __( 'The box theme\'s name; "" for the default.', 'affibloom' ),
			'image_url'        => __( 'The image\'s address; ignored when image_id names a media item.', 'affibloom' ),
			'badge'            => __( 'The badge text.', 'affibloom' ),
			'price'            => __( 'The price as shown.', 'affibloom' ),
			'description'      => __( 'The description (basic HTML).', 'affibloom' ),
			'disclosure'       => __( 'The disclosure text.', 'affibloom' ),
			'permalink'        => __( 'The slug of the cloaked link.', 'affibloom' ),
			'new_tab'          => __( 'Whether the link opens in a new tab.', 'affibloom' ),
			'nofollow'         => __( 'Whether the link carries rel="nofollow".', 'affibloom' ),
			'sponsored'        => __( 'Whether the link carries rel="sponsored".', 'affibloom' ),
			'show_disclosure'  => __( 'Whether the disclosure is shown.', 'affibloom' ),
			'prime'            => __( 'Whether the Prime badge is shown.', 'affibloom' ),
			'show_price'       => __( 'Whether the price is shown.', 'affibloom' ),
			'show_features'    => __( 'Whether the features list is shown.', 'affibloom' ),
			'link_cloaking'    => __( 'Whether the public link is the cloaked address.', 'affibloom' ),
			'is_opportunity'   => __( 'Whether posts are scanned for link opportunities for this product.', 'affibloom' ),
			'image_id'         => __( 'A media library item; 0 for none. It wins over image_url.', 'affibloom' ),
			'primary_position' => __( 'Where the main button sits among buttons, from 0; counts only when buttons is sent.', 'affibloom' ),
			'features'         => __( 'The feature bullets, in order.', 'affibloom' ),
			'buttons'          => __( 'The buttons after the main one, in order.', 'affibloom' ),
		);
	}
}
