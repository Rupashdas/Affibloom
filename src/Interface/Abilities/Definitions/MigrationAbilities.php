<?php
/**
 * The abilities that move data in from another plugin, skipping the checks the screens make.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Display\AiTextService;
use Affibloom\Application\Tables\TableCellInput;
use Affibloom\Application\Tables\TableValues;
use Affibloom\Domain\Display\AiText;
use Affibloom\Domain\Fields\FieldLibrary;
use Affibloom\Domain\Fields\FieldType;
use Affibloom\Domain\Opportunity\BaseDomain;
use Affibloom\Domain\Table\TableStyle;
use Affibloom\Domain\Table\TableTheme;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Domain\LinkHealth\IssueDefinitions;
use Affibloom\Extension\AmazonAccess;
use Affibloom\Extension\ClickAccess;
use Affibloom\Extension\IssueAccess;
use Affibloom\Extension\OpportunityAccess;
use Affibloom\Extension\ProductAccess;
use Affibloom\Extension\TableAccess;
use Affibloom\Infrastructure\WordPress\ProductPostType;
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
	 * @param Closure(): ProductRepository $products      Builds the product library when an ability runs.
	 * @param Closure(): AmazonAccess      $amazon        Builds the Extension adapter for the Amazon data when an ability runs.
	 * @param Closure(): IssueAccess       $issues        Builds the Extension adapter for link issues when an ability runs.
	 * @param Closure(): ClickAccess       $clicks        Builds the Extension adapter for imported clicks when an ability runs.
	 * @param Closure(): OpportunityAccess $opportunities Builds the Extension adapter for the link index's original links when an ability runs.
	 * @param Closure(): TableAccess       $tables        Builds the Extension adapter for comparison tables when an ability runs.
	 * @param Closure(): AiTextService     $ai_texts      Builds the stored AI texts when an ability runs.
	 */
	public function __construct( private Closure $access, private Closure $products, private Closure $amazon, private Closure $issues, private Closure $clicks, private Closure $opportunities, private Closure $tables, private Closure $ai_texts ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->import_product(), $this->migrate_product_meta(), $this->import_amazon_data(), $this->import_link_issue(), $this->import_clicks(), $this->set_original_link(), $this->manage_ai_text(), $this->put_table() );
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
		// The screen's save has no length or count limit (field_args() has none), so these are generous ceilings for an agent's call, as update-product's ten buttons is.
		foreach ( array(
			'button_text' => 2000,
			'theme'       => 200,
			'image_url'   => 2000,
			'badge'       => 2000,
			'price'       => 2000,
			'description' => 65535,
			'disclosure'  => 65535,
			'permalink'   => 200,
		) as $field => $max ) {
			$fields[ $field ]['maxLength'] = $max;
		}
		$fields['features']['maxItems']                                = 50;
		$fields['features']['items']['maxLength']                      = 2000;
		$fields['buttons']['maxItems']                                 = 10;
		$fields['buttons']['items']['properties']['url']['maxLength']  = 2000;
		$fields['buttons']['items']['properties']['text']['maxLength'] = 2000;

		return new Ability(
			'affibloom/import-product',
			__( 'Import a product', 'affibloom' ),
			__( 'Migration: skips the checks the screens make. Makes a new published product from the field values you send, as a helper plugin\'s import does through Affibloom\'s Extension API, for moving products in from another plugin. It checks no duplicate (a link another product already has makes a second product, whatever "allow duplicates" says), applies no tracking-tag rule, makes no request and fetches nothing from Amazon; an Amazon link makes an Amazon product with the link\'s ASIN and store, and a bare ASIN becomes the default store\'s link with the Default Tracking ID. Use create-products for the screen\'s own add flow. Send name and url, and any of the other fields of update-product (permalink is the slug; groups are not taken). dates is { created, modified }, both "Y-m-d H:i:s" in the site\'s time, sent together; left out, WordPress stamps now. domain is the base domain Link Opportunities matches the product by ("usa.mizuno.com"). It only adds a product: it overwrites and deletes nothing that exists, and each call adds one more. A field the page\'s Save Changes refuses (an empty name, a url that is not a link, a date that is no date, a domain that is no domain) is a 422 affibloom_invalid_input naming it, and nothing is made. It needs manage_options (administrator), whatever Settings, Permissions allows, and without confirm: true it is refused with 400 affibloom_confirm_required and nothing is made: the refusal carries no preview, so say to the user what will be imported and send confirm: true only when they asked for this import. A product made by mistake is undone by trash-products with the id this call answers, which has no id before the call. There is no dry run. Answers the new product\'s id.', 'affibloom' ),
			Category::Products,
			new Annotations( false, true, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'name'    => array(
						'type'        => 'string',
						'maxLength'   => 2000,
						'description' => __( 'The name; not empty.', 'affibloom' ),
					),
					'url'     => array(
						'type'        => 'string',
						'maxLength'   => 2000,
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
			Confirm::Always,
			reversibility: Reversibility::Reversible
		);
	}

	/**
	 * The migrate-product-meta ability.
	 */
	private function migrate_product_meta(): Ability {
		return new Ability(
			'affibloom/migrate-product-meta',
			__( 'Migrate a product\'s address, dates, domain and retirement', 'affibloom' ),
			__( 'Migration: skips the checks the screens make. Sets the parts of a product that a migration from another plugin carries over, as a helper plugin does through Affibloom\'s Extension API. Send id and only what to change; a key you leave out keeps what it has. slug, old_slugs and cloak are the cloaked address: the slug, the old slugs that keep answering and the cloaking switch (a product another one answers at is refused, so no address changes hands; the product keeps its dates; a retired product stays retired). Changing only slug drops the old address: the current slug keeps answering only if you list it in old_slugs, because that list is replaced, not added to. A slug WordPress would change on save (a reserved one such as feed, or one another post holds) is refused as "slug: taken (...)" before anything is written. domain is the base domain Link Opportunities matches the product by, and needs a published product. created and modified are the date created and date changed, both "Y-m-d H:i:s" in the site\'s time, sent together; they are written last, so a status change in the same call does not stamp now over them, and they work on a trashed or retired product too. retire_to needs a published product (a retired or trashed one is a 422 "retire_to: product_not_published") and retires it, as a merge does: a product id it points at (any status), or 0 to retire it with no pointer; its boxes then draw the product it points at, and its address keeps working. It is the plain retire a migration needs, so it does not check ownership of the link or move the product\'s places: use repoint-product for the screen\'s repoint. It may overwrite the product\'s slug, old slugs, cloak, domain, both dates and its published status (a retired product is no longer shown); it deletes no product and no post, and a retire is not undone by this ability. The call is checked as a whole first: when any key is refused (an id that is no product, a retire_to that is the product itself or no product, a slug another product answers at, a date that is no date or one sent without the other, a domain that is no domain or for a product that is not published) it is a 422 affibloom_invalid_input naming the key, and nothing is written. The keys are then written one after the other, so a rare save failure part-way (a 500, not a 422) may leave the earlier keys written; read the product with get-product before you repeat the call. Answers id and changed, the keys written, in the order slug, old_slugs, cloak, domain, retire_to, created, modified. It needs manage_options (administrator), whatever Settings, Permissions allows, and without confirm: true it is refused with 400 affibloom_confirm_required and nothing changes: the refusal carries no preview, so say to the user what will change and send confirm: true only after they agreed. There is no dry run.', 'affibloom' ),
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
						'description' => __( 'The old slugs that keep answering; replaces the whole list (the current slug keeps answering only if it is listed here).', 'affibloom' ),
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
						'description' => __( 'Retire the product (it must be published), pointing at this product (any status, not itself); 0 retires it with no pointer.', 'affibloom' ),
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
				if ( null !== $retire && null === ( $this->products )()->get( $id ) ) {
					throw self::refusal( 'retire_to: product_not_published' );
				}
				// A published product's save lets WordPress change a slug (a reserved one such as "feed", or one a draft or another post type holds); the adapter would only notice after it saved, so ask first. set_address saves the stored slug too when only old_slugs or cloak is sent.
				$address_keys = array() !== array_intersect_key( $input, array_flip( array( 'slug', 'old_slugs', 'cloak' ) ) );
				if ( $address_keys && null !== $address && ! $address['retired'] ) {
					$wanted = sanitize_title( is_string( $input['slug'] ?? null ) ? $input['slug'] : $address['slug'] );
					$unique = '' === $wanted ? $wanted : wp_unique_post_slug( $wanted, $id, 'publish', ProductPostType::NAME, 0 );
					if ( $unique !== $wanted ) {
						throw self::refusal( "slug: taken ($wanted, saved as $unique)" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
					}
				}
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
			Confirm::Always,
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The import-amazon-data ability.
	 */
	private function import_amazon_data(): Ability {
		return new Ability(
			'affibloom/import-amazon-data',
			__( 'Import cached Amazon data for an ASIN', 'affibloom' ),
			__( 'Migration: skips the checks the screens make. Stores the cached Amazon data of one ASIN in one store, as a helper plugin does through Affibloom\'s Extension API, marked source "imported", so the product boxes show it until Affibloom\'s own refresh replaces it. It stores the row as given, with no check that it is complete (no name or image is needed; a refresh fills what is missing), makes no request and spends no quota. Send asin (ten capital letters and digits) and country (two lower-case letters, such as "us"), and any of name, price, currency, base_url, monetized_url, image, out_of_stock, savings_amount, savings_percent, savings_basis, features, is_prime and last_updated ("Y-m-d H:i:s", UTC; left out it is stored empty). It REPLACES the whole stored row for that ASIN and store, including one a real Amazon refresh stored (source "creators"): every field you leave out is stored empty, false or 0 and the source becomes "imported", whatever the row held before, except that an empty price keeps the stored price (the price\'s number, price_amount, is replaced only when a price is sent, and the was-price\'s number, basis_amount, always goes, so the box shows no discount until Affibloom\'s refresh), an empty image keeps the stored image and is_prime keeps the stored value (no refresh sets it); a refresh later on replaces the row again. It deletes no row and touches no other ASIN or store. The answer says whether a row was replaced and its source, so say that to the user. An asin or country that is not one is a 422 affibloom_invalid_input ("Not an ASIN and store: ..."), and so is a last_updated that is no date; nothing is stored then. It needs manage_options (administrator), whatever Settings, Permissions allows, and without confirm: true it is refused with 400 affibloom_confirm_required and nothing is stored: the refusal carries no preview and does not say what is stored now, so look at it first with lookup-amazon-item with cached_only, say to the user what will be replaced, and send confirm: true only after they agreed. There is no dry run.', 'affibloom' ),
			Category::Amazon,
			new Annotations( false, true, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'asin'            => array(
						'type'        => 'string',
						'maxLength'   => 20,
						'description' => __( 'The ASIN: ten capital letters and digits. Anything else is a 422.', 'affibloom' ),
					),
					'country'         => array(
						'type'        => 'string',
						'maxLength'   => 2,
						'description' => __( 'The store as two lower-case letters, such as "us". Anything else is a 422.', 'affibloom' ),
					),
					'name'            => array(
						'type'        => 'string',
						'maxLength'   => 2000,
						'description' => __( 'Amazon\'s title.', 'affibloom' ),
					),
					'price'           => array(
						'type'        => 'string',
						'maxLength'   => 32,
						'description' => __( 'The display price, such as "$89.99". Empty keeps the stored price.', 'affibloom' ),
					),
					'currency'        => array(
						'type'        => 'string',
						'maxLength'   => 5,
						'description' => __( 'The price\'s ISO currency, such as "USD".', 'affibloom' ),
					),
					'base_url'        => array(
						'type'        => 'string',
						'maxLength'   => 2000,
						'description' => __( 'The product\'s page on the store, without a tag. Kept as given.', 'affibloom' ),
					),
					'monetized_url'   => array(
						'type'        => 'string',
						'maxLength'   => 2000,
						'description' => __( 'The link a product stores for it. Kept as given; no tracking-tag rule is applied.', 'affibloom' ),
					),
					'image'           => array(
						'type'        => 'string',
						'maxLength'   => 2000,
						'description' => __( 'The image link. Never downloaded. Empty keeps the stored image.', 'affibloom' ),
					),
					'out_of_stock'    => array(
						'type'        => 'boolean',
						'description' => __( 'Whether Amazon cannot sell it now.', 'affibloom' ),
					),
					'savings_amount'  => array(
						'type'        => 'string',
						'maxLength'   => 32,
						'description' => __( 'The display saving.', 'affibloom' ),
					),
					'savings_percent' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'maximum'     => 100,
						'description' => __( 'The saving in per cent.', 'affibloom' ),
					),
					'savings_basis'   => array(
						'type'        => 'string',
						'maxLength'   => 32,
						'description' => __( 'The display price the saving is from.', 'affibloom' ),
					),
					'features'        => array(
						'type'        => 'array',
						'items'       => array(
							'type'      => 'string',
							'maxLength' => 1000,
						),
						'maxItems'    => 50,
						'description' => __( 'The feature lines, in order.', 'affibloom' ),
					),
					'is_prime'        => array(
						'type'        => 'boolean',
						'description' => __( 'The Prime flag another plugin had, history only. A row stored over an older one keeps the older one\'s value.', 'affibloom' ),
					),
					'last_updated'    => array(
						'type'        => 'string',
						'pattern'     => self::DATE_PATTERN,
						'description' => __( 'When the data was fetched, "Y-m-d H:i:s" in UTC. Left out it is stored empty.', 'affibloom' ),
					),
					'confirm'         => Schemas::confirm(),
				),
				'required'             => array( 'asin', 'country' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'asin'            => array(
						'type'        => 'string',
						'description' => __( 'The ASIN stored.', 'affibloom' ),
					),
					'country'         => array(
						'type'        => 'string',
						'description' => __( 'The store.', 'affibloom' ),
					),
					'replaced'        => array(
						'type'        => 'boolean',
						'description' => __( 'Whether a row for this ASIN and store was stored before and is now replaced.', 'affibloom' ),
					),
					'replaced_source' => array(
						'type'        => 'string',
						'description' => __( 'The replaced row\'s source ("creators" or "imported"); empty when there was none.', 'affibloom' ),
					),
				),
				'required'   => array( 'asin', 'country', 'replaced', 'replaced_source' ),
			),
			Permissions::admin(),
			function ( array $input ): array {
				$asin    = is_string( $input['asin'] ?? null ) ? $input['asin'] : '';
				$country = is_string( $input['country'] ?? null ) ? $input['country'] : '';
				$data    = array_diff_key( $input, array_flip( array( 'asin', 'country', 'confirm' ) ) );
				self::date( $data['last_updated'] ?? '', 'last_updated' );
				$access = ( $this->amazon )();
				try {
					$before = $access->product( $asin, $country );
					$access->import( $asin, $country, $data );
				} catch ( InvalidArgumentException $refused ) {
					throw Errors::extension_refusal( $refused ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return array(
					'asin'            => $asin,
					'country'         => $country,
					'replaced'        => null !== $before,
					'replaced_source' => null === $before ? '' : (string) ( $before['source'] ?? '' ),
				);
			},
			array( 'ext:Api::import_amazon_product' ),
			array(),
			Confirm::Always,
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The import-link-issue ability.
	 */
	private function import_link_issue(): Ability {
		return new Ability(
			'affibloom/import-link-issue',
			__( 'Import a product\'s link-health row', 'affibloom' ),
			__( 'Migration: skips the checks the screens make. Stores a product\'s link-health row as another plugin had it, as a helper plugin does through Affibloom\'s Extension API, so the Alert column shows it before Affibloom\'s own first check. Send product (a published product), issue (the row\'s code: "200" for a link that never failed, "000" for Amazon out of stock, or an HTTP status such as "404"), checked (when the link was last checked) and, for any issue other than "200", since (when it began; without it the call is a 422 "since: required" and nothing is stored, because an open issue with no start date would be counted by the Broken tab but show no Alert); both times are "Y-m-d H:i:s" in UTC (not the site\'s time, unlike the product dates). A "200" row is stored as resolved; any other code is stored as an open issue. It checks nothing and makes no request. It REPLACES the product\'s whole stored row, including one Affibloom\'s own link check wrote: the code, the checked address (stored empty), both dates, the resolved flag, the resolved date (resolved_at, which becomes empty) and the failure waiting for confirmation (failures, which becomes 0) are all overwritten, and a failure that was waiting for its second check is forgotten. It writes no other table and does not touch the closed issue bars. It deletes no row. The answer says whether a row was replaced. A product that is not a published product (a trashed or retired product, a page, an id with nothing behind it) is a 422 affibloom_invalid_input ("No product N."), and so is a time that is no time; nothing is stored then. It needs manage_options (administrator), whatever Settings, Permissions allows, and without confirm: true it is refused with 400 affibloom_confirm_required and nothing is stored: the refusal carries no preview and does not show the stored row, so read it with get-product first, say to the user what will be replaced, and send confirm: true only after they agreed. There is no dry run.', 'affibloom' ),
			Category::Products,
			new Annotations( false, true, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'product' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The product; it must be published.', 'affibloom' ),
					),
					'issue'   => array(
						'type'        => 'string',
						'enum'        => self::issue_codes(),
						'description' => __( 'The row\'s code: "200" never failed (stored as resolved), "000" Amazon out of stock, or an HTTP status such as "404".', 'affibloom' ),
					),
					'since'   => array(
						'type'        => 'string',
						'pattern'     => self::DATE_PATTERN,
						'description' => __( 'When the issue began, "Y-m-d H:i:s" in UTC. Required for every code but "200" (a 422 "since: required" without it); leave it out for "200".', 'affibloom' ),
					),
					'checked' => array(
						'type'        => 'string',
						'pattern'     => self::DATE_PATTERN,
						'description' => __( 'When the link was last checked, "Y-m-d H:i:s" in UTC.', 'affibloom' ),
					),
					'confirm' => Schemas::confirm(),
				),
				'required'             => array( 'product', 'issue', 'checked' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'product'  => array(
						'type'        => 'integer',
						'description' => __( 'The product.', 'affibloom' ),
					),
					'replaced' => array(
						'type'        => 'boolean',
						'description' => __( 'Whether the product had a stored row, now replaced.', 'affibloom' ),
					),
				),
				'required'   => array( 'product', 'replaced' ),
			),
			Permissions::admin(),
			function ( array $input ): array {
				$product = (int) ( $input['product'] ?? 0 );
				$issue   = is_string( $input['issue'] ?? null ) ? $input['issue'] : '';
				$since   = self::date( $input['since'] ?? '', 'since' );
				$checked = self::date( $input['checked'] ?? '', 'checked' );
				if ( ! in_array( $issue, self::issue_codes(), true ) ) {
					throw self::refusal( 'issue: invalid' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				if ( '200' !== $issue && '' === $since ) {
					throw self::refusal( 'since: required' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				$access = ( $this->issues )();
				try {
					$before = $access->get( $product );
					$access->import(
						$product,
						array(
							'issue_type'      => $issue,
							'checked_url'     => '',
							'detection_date'  => $since,
							'resolved'        => '200' === $issue,
							'resolved_at'     => '',
							'last_checked_at' => $checked,
						)
					);
				} catch ( InvalidArgumentException $refused ) {
					throw Errors::extension_refusal( $refused ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return array(
					'product'  => $product,
					'replaced' => null !== $before,
				);
			},
			array( 'ext:Api::import_link_issue' ),
			array(),
			Confirm::Always,
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The import-clicks ability.
	 */
	private function import_clicks(): Ability {
		return new Ability(
			'affibloom/import-clicks',
			__( 'Import a product\'s click figure', 'affibloom' ),
			__( 'Migration: skips the checks the screens make. Gives a product another plugin\'s click total for its last 30 days, as a helper plugin does through Affibloom\'s Extension API: one row dated today, which the Dashboard\'s Clicks columns count for the next 30 days (it stays in the table until the click-retention clean-up removes old rows). Send product (any Affibloom product, in any status) and clicks (a whole number, 0 or more). It REPLACES today\'s imported figure for that product (the row marked "imported", whatever day it is dated), it does not add to it, and 0 removes it; a repeat with the same figure on the same day changes nothing more, but the row is dated again today, so a repeat on a later day restarts its 30 days. It never touches the clicks readers made (the other rows of that product) and no other product. The answer is the figure now stored and the one it replaced. An id that is not an Affibloom product (a page, an id with nothing behind it) is a 422 affibloom_invalid_input ("No product N."); nothing is stored then. It needs manage_options (administrator), whatever Settings, Permissions allows, and without confirm: true it is refused with 400 affibloom_confirm_required and nothing is stored: the refusal carries no preview and does not show the figure stored now, so say to the user which figure will replace which and send confirm: true only after they agreed. There is no dry run.', 'affibloom' ),
			Category::Reports,
			new Annotations( false, true, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'product' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The product, in any status.', 'affibloom' ),
					),
					'clicks'  => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'maximum'     => 1000000000,
						'description' => __( 'The other plugin\'s clicks of the last 30 days. 0 removes the imported figure.', 'affibloom' ),
					),
					'confirm' => Schemas::confirm(),
				),
				'required'             => array( 'product', 'clicks' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'clicks'   => array(
						'type'        => 'integer',
						'description' => __( 'The imported figure now stored; 0 when it was removed.', 'affibloom' ),
					),
					'previous' => array(
						'type'        => 'integer',
						'description' => __( 'The imported figure that was stored before; 0 when there was none.', 'affibloom' ),
					),
				),
				'required'   => array( 'clicks', 'previous' ),
			),
			Permissions::admin(),
			function ( array $input ): array {
				$product = (int) ( $input['product'] ?? 0 );
				$clicks  = (int) ( $input['clicks'] ?? 0 );
				$access  = ( $this->clicks )();
				try {
					$before = $access->imported( $product );
					$access->import( $product, $clicks );
				} catch ( InvalidArgumentException $refused ) {
					throw Errors::extension_refusal( $refused ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return array(
					'clicks'   => $access->imported( $product ),
					'previous' => $before,
				);
			},
			array( 'ext:Api::import_clicks' ),
			array(),
			Confirm::Always,
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The set-original-link ability.
	 */
	private function set_original_link(): Ability {
		return new Ability(
			'affibloom/set-original-link',
			__( 'Give a post\'s link its original URL', 'affibloom' ),
			__( 'Migration: skips the checks the screens make. Gives a link in a post the URL it had before another plugin rewrote it, as a helper plugin does through Affibloom\'s Extension API, so the link\'s Monetize switch in Opportunities can turn it back to that URL when the page is drawn. Send post (the post the link is in), url (the link as the post\'s content has it now) and original (the link before it was rewritten). It writes one column, the original URL, of the link index\'s rows for that post and that link, and only of a row that has none yet: a row that was given an original before keeps it (so a repeat changes nothing), and it does not switch any link back, change the post or its content, or touch another post. It never creates or deletes a row: a post or link the link index does not hold (not indexed yet, a post that does not exist) is not an error, it answers updated 0. original must be a web link (http or https) or a path starting with / (not //): anything else (javascript: or data:, a path with no leading /, a link with a space, tab, line break or other control character) is a 422 affibloom_invalid_input and nothing is written; an empty original answers updated 0. It checks no other right on the post: manage_options (administrator) already allows editing any post, and the index only holds rows of posts that exist. Answers updated, the number of rows given the original. It needs manage_options (administrator), whatever Settings, Permissions allows, and without confirm: true it is refused with 400 affibloom_confirm_required and nothing is written: the refusal carries no preview, so say to the user what will be set and send confirm: true only after they agreed. There is no dry run.', 'affibloom' ),
			Category::Content,
			new Annotations( false, true, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'post'     => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The post the link is in.', 'affibloom' ),
					),
					'url'      => array(
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 2000,
						'description' => __( 'The link as the post\'s content has it now; a trailing slash does not matter.', 'affibloom' ),
					),
					'original' => array(
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 2000,
						'description' => __( 'The link before it was rewritten: a web link (http or https) or a path starting with /.', 'affibloom' ),
					),
					'confirm'  => Schemas::confirm(),
				),
				'required'             => array( 'post', 'url', 'original' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'updated' => array(
						'type'        => 'integer',
						'description' => __( 'How many rows of the link index were given the original; 0 when the index has no such row or each already had one.', 'affibloom' ),
					),
				),
				'required'   => array( 'updated' ),
			),
			Permissions::admin(),
			function ( array $input ): array {
				$original = is_string( $input['original'] ?? null ) ? trim( $input['original'], ' ' ) : '';
				if ( '' !== $original && ! self::is_original_link( $original ) ) {
					throw self::refusal( 'original: invalid' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return array( 'updated' => ( $this->opportunities )()->set_original_url( (int) ( $input['post'] ?? 0 ), is_string( $input['url'] ?? null ) ? $input['url'] : '', $original ) );
			},
			array( 'ext:Api::set_original_link' ),
			array(),
			Confirm::Always,
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The manage-ai-text ability.
	 */
	private function manage_ai_text(): Ability {
		$format = array(
			'type'        => 'string',
			'enum'        => AiText::FORMATS,
			'description' => __( 'The format of the text, as the AI text display\'s format attribute: html (the default) or text. Not for list.', 'affibloom' ),
		);

		return new Ability(
			'affibloom/manage-ai-text',
			__( 'List, read or store AI display texts', 'affibloom' ),
			__( 'Migration: skips the checks the screens make. Lists, reads or stores the texts the AI text display ([affibloom prompt="..."]) shows, kept by prompt and format in one site option (affibloom_ai_texts), as a helper plugin does through Affibloom\'s Extension API; Affibloom never asks an AI service for one. action is list, get or store. list answers items, every text kept as { key, text } (the key is the format and a hash of the trimmed prompt, so it does not give the prompt back); send no other key. get answers the text kept for prompt (and format, html when left out), or 404 affibloom_not_found when none is kept; send prompt, no text. store keeps text for prompt and format; send prompt and text. list and get write nothing, and store changes only the one text for that prompt and format: it REPLACES the text already kept for the same trimmed prompt and format (the answer says replaced), adds one when there was none, and never touches another prompt or format or any other option. The text is cleaned as it is when drawn (what a post may hold, so a script or style block is removed) before it is kept, and the answer carries the cleaned text. A blank prompt, or a text with no words left once cleaned and stripped of tags, is refused with 400 affibloom_invalid_input and nothing is stored; so is a key that does not belong to the action. prompt may be 10,000 characters and text 65,535. There is one list for the whole site, so a very long list answers a very long list. It needs manage_options (administrator), whatever Settings, Permissions allows, and every action, list and get too, needs confirm: true: without it the call is refused with 400 affibloom_confirm_required and nothing is read or written. The refusal carries no preview, so for store say to the user which prompt and text you will keep (and that an earlier text for it is replaced) and send confirm: true only after they agreed. There is no dry run.', 'affibloom' ),
			Category::Displays,
			new Annotations( false, true, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'action'  => array(
						'type'        => 'string',
						'enum'        => array( 'list', 'get', 'store' ),
						'description' => __( 'list every kept text, get the text of one prompt, or store one.', 'affibloom' ),
					),
					'prompt'  => array(
						'type'        => 'string',
						'maxLength'   => 10000,
						'description' => __( 'The prompt, as the display\'s prompt attribute has it; spaces at both ends do not matter. For get and store.', 'affibloom' ),
					),
					'format'  => $format,
					'text'    => array(
						'type'        => 'string',
						'maxLength'   => 65535,
						'description' => __( 'The text to keep (basic HTML; a script or style block is removed). For store only.', 'affibloom' ),
					),
					'confirm' => Schemas::confirm(),
				),
				'required'             => array( 'action' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'action'   => array(
						'type'        => 'string',
						'description' => __( 'The action that was done.', 'affibloom' ),
					),
					'items'    => array(
						'type'        => 'array',
						'description' => __( 'For list: every kept text.', 'affibloom' ),
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'key'  => array(
									'type'        => 'string',
									'description' => __( 'The format and a hash of the prompt.', 'affibloom' ),
								),
								'text' => array(
									'type'        => 'string',
									'description' => __( 'The text as kept.', 'affibloom' ),
								),
							),
							'required'   => array( 'key', 'text' ),
						),
					),
					'key'      => array(
						'type'        => 'string',
						'description' => __( 'For get and store: the key of the text.', 'affibloom' ),
					),
					'text'     => array(
						'type'        => 'string',
						'description' => __( 'For get: the kept text. For store: the cleaned text now kept.', 'affibloom' ),
					),
					'replaced' => array(
						'type'        => 'boolean',
						'description' => __( 'For store: whether a text was kept for that prompt and format before, now replaced.', 'affibloom' ),
					),
				),
				'required'   => array( 'action' ),
			),
			Permissions::admin(),
			function ( array $input ): array {
				$action = is_string( $input['action'] ?? null ) ? $input['action'] : '';
				$prompt = is_string( $input['prompt'] ?? null ) ? $input['prompt'] : '';
				$format = is_string( $input['format'] ?? null ) ? $input['format'] : '';
				$text   = is_string( $input['text'] ?? null ) ? $input['text'] : '';
				// What each action takes: a key that is not its own is refused, so a call is never half-understood.
				$allowed = match ( $action ) {
					'get'   => array( 'prompt', 'format' ),
					'store' => array( 'prompt', 'format', 'text' ),
					default => array(),
				};
				foreach ( array( 'prompt', 'format', 'text' ) as $key ) {
					if ( array_key_exists( $key, $input ) && ! in_array( $key, $allowed, true ) ) {
						throw Errors::invalid_input( sprintf( /* translators: 1: a key, 2: an action */ __( '%1$s is not for the %2$s action.', 'affibloom' ), $key, $action ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
					}
				}
				if ( 'list' !== $action && '' === trim( $prompt ) ) {
					throw Errors::invalid_input( __( 'Send a prompt that is not blank.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				if ( 'store' === $action && ! array_key_exists( 'text', $input ) ) {
					throw Errors::invalid_input( __( 'Send the text to keep.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				$texts = ( $this->ai_texts )();
				if ( 'list' === $action ) {
					return array(
						'action' => 'list',
						'items'  => $texts->all(),
					);
				}
				$key = AiText::key( $prompt, $format );
				if ( 'get' === $action ) {
					$kept = $texts->find( $prompt, $format );
					if ( null === $kept ) {
						throw Errors::not_found( 'affibloom_not_found', __( 'No text is kept for that prompt and format. List the kept texts with action list.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
					}

					return array(
						'action' => 'get',
						'key'    => $key,
						'text'   => $kept,
					);
				}
				$clean = wp_kses_post( $text );
				if ( '' === wp_strip_all_tags( $clean ) ) {
					throw Errors::invalid_input( __( 'The text has no words left once it is cleaned, so nothing was kept.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				$replaced = null !== $texts->find( $prompt, $format );
				$texts->store( $prompt, $format, $clean );

				return array(
					'action'   => 'store',
					'key'      => $key,
					'text'     => $clean,
					'replaced' => $replaced,
				);
			},
			array( 'ext:Api::ai_text', 'ext:Api::store_ai_text' ),
			array(),
			Confirm::Always,
			confirm_reads: static fn( array $input ): bool => in_array( $input['action'] ?? '', array( 'list', 'get' ), true ),
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The put-table ability.
	 */
	private function put_table(): Ability {
		$cells = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'maxProperties'        => 2000,
			'patternProperties'    => array(
				'^[1-9][0-9]*$' => array(
					'type'        => 'string',
					'maxLength'   => TableCellInput::VALUE_MAX,
					'description' => __( 'The cell, as stored: a button cell is its JSON.', 'affibloom' ),
				),
			),
			'description'          => __( 'One product\'s cells: the field id → the value.', 'affibloom' ),
		);

		return new Ability(
			'affibloom/put-table',
			__( 'Replace a whole table, or make one', 'affibloom' ),
			__( 'Migration: skips the checks the screens make. Stores a whole comparison table in one call, as a helper plugin does through Affibloom\'s Extension API: a new table when id is 0, else in place of the table with that id, which keeps its id, its post and every shortcode or block that shows it. It replaces the whole table, whole list by whole list, with no revision check: the table is overwritten by what you send, whatever its revision is now. Everything the table has is replaced: its name, style, theme and both header switches, its products (a product you leave out is taken out, with its badge), its rows and the fields in them (a row or field you leave out is removed), and every cell (a product\'s value for a field you leave out is deleted, and so is the cell of a product that is no longer in the table). That is why every part is required, in this shape: { id, name, style, theme, show_headers, show_field_name, products: [{ id, badge }], groups: [{ id, fields }], values: { product: { field: value } }, buttons: { product: { field: { button_text, url } } } }. get-table\'s answer does not go back unchanged; change it like this: its title is name; its rows are groups, each with fields as the field ids only (not { id, name, kind }); drop revision (put-table has no revision check); in products keep id and badge only (drop name and amazon_price); send values as given, and buttons as given: a button cell is its text in values and its text and address in buttons, and put-table stores the two as the cell\'s JSON. A part sent empty empties the table. A table that someone has open in the builder at the same time is overwritten without warning, and their next save is refused as changed in another window (409 affibloom_table_changed) and loses what they did; a table you replaced after reading it loses whatever was changed in between. Each call raises the revision by one (a new table starts at 0, the builder starts at 1). Cells are kept as you send them, not cleaned as the builder cleans them (the page cleans them when it draws the table), with these exceptions: each product\'s badge is cleaned as the builder cleans it (icon spans only), and each button cell is cleaned (its text as the builder cleans it, its address as an http or https address, else empty) and stored as JSON. A cell of a button field (the Primary and Secondary Button fields) that is neither listed in buttons nor valid button JSON ({"button_text", "url"}) is refused as "values: button_cell (product, field)" (422) and nothing is written, so a button is never lost silently. It also checks what the Extension API checks: the name may not be blank (422 affibloom_invalid_input, "name: table_title_blank"), every product must exist, in any status ("products: product_invalid (N)"), every field in a row must exist ("groups: field_invalid (N)"), and the table to replace must exist ("No table N."); nothing is written then. It does not check that a product is in the table for its cells, that a row or product is listed once, or that a field is in one row only. Limits of this ability: 500 products, 100 rows, 500 fields a row, 10,000 characters for a name, badge or cell. Use create-table, update-table and the other table abilities for the screens\' own rules and revision check. It needs manage_options (administrator), whatever Settings, Permissions allows, and without confirm: true it is refused with 400 affibloom_confirm_required and nothing is written: the refusal carries no preview and does not show the table that would be replaced, so read it with get-table, say to the user which table will be replaced by what, and send confirm: true only after they agreed. There is no dry run. Answers id and the new revision.', 'affibloom' ),
			Category::Tables,
			new Annotations( false, true, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'              => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => __( 'The table to replace; 0 makes a new table.', 'affibloom' ),
					),
					'name'            => array(
						'type'        => 'string',
						'maxLength'   => 10000,
						'description' => __( 'The name; blank is refused.', 'affibloom' ),
					),
					'style'           => array(
						'type'        => 'string',
						'enum'        => array( TableStyle::Column->value, TableStyle::Row->value ),
						'description' => __( 'column (Vertical) or row (Horizontal).', 'affibloom' ),
					),
					'theme'           => array(
						'type'        => 'string',
						'enum'        => TableTheme::ALL,
						'description' => __( 'The theme.', 'affibloom' ),
					),
					'show_headers'    => array(
						'type'        => 'boolean',
						'description' => __( 'Show Headers (horizontal tables).', 'affibloom' ),
					),
					'show_field_name' => array(
						'type'        => 'boolean',
						'description' => __( 'Show the field names.', 'affibloom' ),
					),
					'products'        => array(
						'type'        => 'array',
						'maxItems'    => 500,
						'description' => __( 'The products, in order; the table has exactly these.', 'affibloom' ),
						'items'       => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'id'    => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'badge' => array(
									'type'      => 'string',
									'maxLength' => TableCellInput::BADGE_MAX,
								),
							),
							'required'             => array( 'id' ),
						),
					),
					'groups'          => array(
						'type'        => 'array',
						'maxItems'    => 100,
						'description' => __( 'The rows (field groups), in order, the heading row first; the table has exactly these.', 'affibloom' ),
						'items'       => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'id'     => array(
									'type'      => 'string',
									'pattern'   => '^[^\x00-\x1f\x7f]+$',
									'minLength' => 1,
									'maxLength' => 200,
								),
								'fields' => array(
									'type'     => 'array',
									'maxItems' => 500,
									'items'    => array(
										'type'    => 'integer',
										'minimum' => 1,
									),
								),
							),
							'required'             => array( 'id', 'fields' ),
						),
					),
					'values'          => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'maxProperties'        => 500,
						'patternProperties'    => array( '^[1-9][0-9]*$' => $cells ),
						'description'          => __( 'Every cell: the product id → the field id → the value. Send {} for none.', 'affibloom' ),
					),
					'buttons'         => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'maxProperties'        => 500,
						'patternProperties'    => array(
							'^[1-9][0-9]*$' => array(
								'type'                 => 'object',
								'additionalProperties' => false,
								'maxProperties'        => 2000,
								'patternProperties'    => array(
									'^[1-9][0-9]*$' => array(
										'type'       => 'object',
										'additionalProperties' => false,
										'properties' => array(
											'button_text' => array(
												'type' => 'string',
												'maxLength' => TableCellInput::BUTTON_TEXT_MAX,
											),
											'url'         => array(
												'type' => 'string',
												'maxLength' => TableCellInput::BUTTON_URL_MAX,
											),
										),
										'required'   => array( 'button_text', 'url' ),
									),
								),
							),
						),
						'description'          => __( 'Optional. The button cells, as get-table answers them: the product id → the field id → { button_text, url }. Each is stored as the cell\'s JSON in place of that cell\'s value.', 'affibloom' ),
					),
					'confirm'         => Schemas::confirm(),
				),
				'required'             => array( 'id', 'name', 'style', 'theme', 'show_headers', 'show_field_name', 'products', 'groups', 'values' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'id'       => array(
						'type'        => 'integer',
						'description' => __( 'The table\'s id.', 'affibloom' ),
					),
					'revision' => array(
						'type'        => 'integer',
						'description' => __( 'The table\'s revision now.', 'affibloom' ),
					),
				),
				'required'   => array( 'id', 'revision' ),
			),
			Permissions::admin(),
			function ( array $input ): array {
				$access = ( $this->tables )();
				$data   = self::table_data( array_diff_key( $input, array_flip( array( 'id', 'confirm', 'buttons' ) ) ), is_array( $input['buttons'] ?? null ) ? $input['buttons'] : array() );
				try {
					$id = $access->put( (int) ( $input['id'] ?? 0 ), $data );
				} catch ( InvalidArgumentException $refused ) {
					throw Errors::extension_refusal( $refused ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return array(
					'id'       => $id,
					'revision' => (int) $access->revision( $id ),
				);
			},
			array( 'ext:Api::put_table' ),
			array(),
			Confirm::Always,
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The table as the Extension adapter takes it: each badge and button cell cleaned as the screen's save cleans it, the listed
	 * buttons stored as their JSON.
	 *
	 * @param array<string, mixed> $data    The table, without buttons.
	 * @param array<mixed>         $buttons The button cells: product → field → { button_text, url }.
	 * @return array<string, mixed>
	 * @throws AbilityFailure `values: button_cell (product, field)` for a button field's cell that is neither listed nor button JSON.
	 */
	private static function table_data( array $data, array $buttons ): array {
		$products = array();
		foreach ( is_array( $data['products'] ?? null ) ? $data['products'] : array() as $row ) {
			if ( is_array( $row ) && array_key_exists( 'badge', $row ) ) {
				$row['badge'] = TableCellInput::badge( $row['badge'] );
			}
			$products[] = $row;
		}
		$data['products'] = $products;

		$values = array();
		foreach ( is_array( $data['values'] ?? null ) ? $data['values'] : array() as $product => $cells ) {
			foreach ( (array) $cells as $field => $value ) {
				$values[ (int) $product ][ (int) $field ] = $value;
			}
		}
		$listed = array();
		foreach ( $buttons as $product => $cells ) {
			foreach ( (array) $cells as $field => $button ) {
				$button                                   = (array) $button;
				$values[ (int) $product ][ (int) $field ] = self::button_json( $button['button_text'] ?? null, $button['url'] ?? null );
				$listed[ (int) $product ][ (int) $field ] = true;
			}
		}
		$button_fields = array();
		foreach ( FieldLibrary::built_in() as $field ) {
			if ( FieldType::Button === $field->type ) {
				$button_fields[] = $field->id;
			}
		}
		foreach ( $values as $product => $cells ) {
			foreach ( $cells as $field => $value ) {
				if ( isset( $listed[ $product ][ $field ] ) || ! in_array( $field, $button_fields, true ) ) {
					continue;
				}
				$stored = json_decode( is_string( $value ) ? $value : '', true );
				if ( ! is_array( $stored ) || ! is_string( $stored['button_text'] ?? null ) ) {
					throw self::refusal( "values: button_cell ($product, $field)" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				$values[ $product ][ $field ] = self::button_json( $stored['button_text'], $stored['url'] ?? null );
			}
		}
		$data['values'] = $values;

		return $data;
	}

	/**
	 * A button cell as the screen stores it: {"button_text", "url"} JSON, the text cleaned as a post is and the address an
	 * http(s) address (else empty).
	 *
	 * @param mixed $text    The text.
	 * @param mixed $address The address.
	 */
	private static function button_json( mixed $text, mixed $address ): string {
		$button = TableCellInput::button_of( $text, $address );

		return TableValues::button( trim( $button['text'] ), esc_url_raw( $button['url'], array( 'http', 'https' ) ) );
	}

	/**
	 * Whether a link is one an original URL may be: an absolute http(s) link that esc_url_raw leaves as it is, or a path with one leading slash.
	 *
	 * Only plain spaces were trimmed before; any control character or space left, even at an end, refuses it.
	 *
	 * @param string $original The link, spaces at both ends already removed.
	 */
	private static function is_original_link( string $original ): bool {
		if ( 1 === preg_match( '/[\x00-\x20\x7f"\'<>`]/', $original ) ) {
			return false;
		}
		if ( 1 === preg_match( '#^/(?![/\\\\])#', $original ) ) {
			return true;
		}

		return 1 === preg_match( '#^https?://.#i', $original ) && esc_url_raw( $original, array( 'http', 'https' ) ) === $original;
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
	 * The codes a link-health row may be given: "200" (never failed) and the codes Affibloom knows.
	 *
	 * @return list<string>
	 */
	private static function issue_codes(): array {
		return array_merge( array( '200' ), IssueDefinitions::codes() );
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
