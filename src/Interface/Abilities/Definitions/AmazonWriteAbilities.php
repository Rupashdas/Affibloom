<?php
/**
 * The abilities that ask Amazon: a product search, a lookup of one item, a refresh of one product and a bulk sync.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\AmazonLookup;
use Affibloom\Application\Amazon\AmazonResults;
use Affibloom\Application\Amazon\AmazonSearchService;
use Affibloom\Application\Amazon\AmazonStatus;
use Affibloom\Application\Amazon\BulkSyncService;
use Affibloom\Application\Amazon\CatalogError;
use Affibloom\Application\Amazon\CredentialsNotValidated;
use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Amazon\LookupRefused;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Settings\SettingsService;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\Marketplace;
use Affibloom\Domain\Amazon\SearchPage;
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
use Affibloom\Interface\Admin\Capabilities;
use Affibloom\Interface\Admin\Notice;
use Affibloom\Interface\Messages;
use Closure;
use RuntimeException;
use Throwable;
use WP_Error;

/**
 * Asking Amazon (Phase A design 5.8; Task AG43): `search-amazon` is the Amazon tab of Add A New Link, and
 * `lookup-amazon-item` is `wp affibloom amazon get` (and, with `cached_only`, the Extension API's `amazon_product`).
 * Both go through the services the screens, REST and the command use, so the Amazon rate guard, the quota ledger and the
 * one-hour results the add reads stay one set. Neither answers the Credential ID or the Secret.
 *
 * Task AG44 adds `refresh-product-amazon` (the product page's Refresh, `POST /products/{id}/amazon/refresh`) and
 * `start-amazon-bulk-sync` (the bulk sync banner's Start, `POST /amazon/bulk-sync`, whose run the cron processes). Both
 * answer with the words of their REST routes (`AmazonResults`).
 *
 * Task AG45 adds `validate-amazon-credentials` (the Product Data API card's Validate, `POST /amazon/validate`) and
 * `set-default-tracking-id` (the product page's offer to save a link's tag as the site's, `POST /settings/tracking-id`).
 * The Secret and the Credential ID are write-only: no answer, error, description or log line holds them.
 */
final class AmazonWriteAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): AmazonSearchService $search      Builds the search when an ability runs.
	 * @param Closure(): AmazonLookup        $lookup      Builds the lookup when an ability runs.
	 * @param Closure(): GuardedCatalog      $quota       Builds the Amazon quota guard when an ability runs.
	 * @param Closure(): AmazonDataService   $data        Builds Amazon's data on products (Refresh) when an ability runs.
	 * @param Closure(): BulkSyncService     $sync        Builds the bulk Amazon sync when an ability runs.
	 * @param Closure(): ProductService      $products    Builds the product service (to tell whether a refresh may ask Amazon) when an ability runs.
	 * @param Closure(): CredentialsService  $credentials Builds the Product Data API card's service (Validate) when an ability runs.
	 * @param Closure(): SettingsService     $settings    Builds the settings service (the Default Tracking ID) when an ability runs.
	 */
	public function __construct( private Closure $search, private Closure $lookup, private Closure $quota, private Closure $data, private Closure $sync, private Closure $products, private Closure $credentials, private Closure $settings ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->search_amazon(), $this->lookup_amazon_item(), $this->refresh_product_amazon(), $this->start_amazon_bulk_sync(), $this->validate_amazon_credentials(), $this->set_default_tracking_id() );
	}

	/**
	 * The search-amazon ability.
	 */
	private function search_amazon(): Ability {
		$text = array( 'type' => 'string' );

		return new Ability(
			'affibloom/search-amazon',
			__( 'Search Amazon for products', 'affibloom' ),
			__( 'Searches Amazon\'s catalogue for products as the Amazon tab of Add A New Link does, in the store of the Default Tracking ID, ten items a page. Send keywords (1 to 200 characters; tags and outer spaces are removed as the tab does) and optionally page (1 to 10, default 1). Answers items (asin, title, image, price, url: image and url are Amazon\'s https links, the url falls back to the item\'s page in the searched store and the title to the ASIN), page, has_more (whether the next page can be asked for) and quota_left_today. The results are kept for an hour, for this user, together with those of that user\'s other recent searches (the latest 100 items), so create-products can add one by sending its ASIN in search_selections: it takes what Amazon gave here, not what you send back; the Products screen reads the same results. Keywords that are empty once cleaned ask Amazon nothing and spend no quota, and answer no items when the credentials are set up; without credentials they are still a 409 affibloom_search_not_configured, as REST. It asks Amazon, so every call counts towards the 30 outside calls a minute a user may make (more is refused with 429 affibloom_rate_limited and retry_after, in seconds), and a search that asks Amazon spends one of the day\'s requests: it is refused with 429 affibloom_quota_low once the day\'s quota is down to the reserve kept for people on the screens. Without credentials, or while Amazon has refused them, it is a 409 affibloom_search_not_configured; when Amazon is unavailable or throttling, or refuses the credentials on its token call, a 503 affibloom_search_unavailable (with retry_after in seconds when Amazon said how long; as REST does otherwise; refused credentials show in get-amazon-status); when Amazon answers with an error, a 502 affibloom_search_failed. Nothing is saved on the site but those results. A missing keywords, an unknown key, a page outside 1 to 10 or a value of the wrong type is core\'s 400 ability_invalid_input. It needs the products right.', 'affibloom' ),
			Category::Amazon,
			new Annotations( false, false, false, true ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'keywords' => array(
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 200,
						'description' => __( 'What to search for, 1 to 200 characters.', 'affibloom' ),
					),
					'page'     => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => SearchPage::LAST,
						'description' => __( 'The page of results, 1 to 10. Default 1.', 'affibloom' ),
					),
				),
				'required'             => array( 'keywords' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'items'            => array(
						'type'        => 'array',
						'description' => __( 'The page\'s results, in Amazon\'s order.', 'affibloom' ),
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'asin'  => $text,
								'title' => $text,
								'image' => $text,
								'price' => $text,
								'url'   => $text,
							),
							'required'   => array( 'asin', 'title', 'image', 'price', 'url' ),
						),
					),
					'page'             => array( 'type' => 'integer' ),
					'has_more'         => array(
						'type'        => 'boolean',
						'description' => __( 'Whether the next page can be asked for.', 'affibloom' ),
					),
					'quota_left_today' => array( 'type' => 'integer' ),
				),
				'required'   => array( 'items', 'page', 'has_more', 'quota_left_today' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$service  = ( $this->search )();
				$keywords = self::keywords( $input );
				$page     = is_int( $input['page'] ?? null ) ? $input['page'] : 1;
				// A SearchRefused is mapped by the Runner as the REST route answers it.
				$found = $service->search( get_current_user_id(), $keywords, $page );

				return array_merge( AmazonResults::page( $found, $service->country() ), array( 'quota_left_today' => ( $this->quota )()->left_today() ) );
			},
			array( 'rest:GET /amazon/search' ),
			array(),
			Confirm::Never,
			null,
			'would_remove',
			null,
			true,
			false,
			// Keywords that are empty once cleaned ask Amazon nothing, as the REST route.
			fn( array $input ): bool => '' !== trim( self::keywords( $input ) )
		);
	}

	/**
	 * The lookup-amazon-item ability.
	 */
	private function lookup_amazon_item(): Ability {
		$text    = array( 'type' => 'string' );
		$integer = array( 'type' => 'integer' );

		return new Ability(
			'affibloom/lookup-amazon-item',
			__( 'Look up one Amazon item by ASIN', 'affibloom' ),
			__( 'Looks up one Amazon item by its ASIN, as `wp affibloom amazon get` does, and answers it as source "amazon" with item (asin, country, title, image, price, currency, savings, savings_percent, basis, in_stock, availability, features, url). country is one of the stores (default: the store of the Default Tracking ID). Nothing is saved on the site. price, savings and basis are display strings such as "$69.95", not numbers. A stored item\'s currency defaults to USD when Amazon gave none (a live item answers "" then) and its availability is always empty. With cached_only true it asks Amazon nothing: it answers what the site already stores for that ASIN and store, as the Extension API\'s amazon_product does, as source "cache" with the same item keys plus last_updated (UTC) and stored_source ("creators" or "imported") and, as the Extension API gives them, monetized_url (the link the site stores, with the tag rule applied) and is_prime (history only; no fetch sets it), which a live item cannot give and so does not have, and item null when the site has nothing stored (that is an answer, not an error); it needs no credentials. With raw true it answers Amazon\'s reply exactly as received as raw (status, body) and item null, for recording test fixtures: an error status such as 404 is still an answer, with its body. Raw also reads Amazon\'s whole reply, so it needs the settings right (Administrator by default) on top of the products right; without it the call is refused as a missing permission. For raw, resources (a list of Amazon resource paths such as itemInfo.title) asks for just those, and all_resources true, or sending neither, asks for every resource Amazon lists; send at most one of resources and all_resources, and neither without raw. cached_only cannot be combined with raw, resources or all_resources. Each of these combinations is a 400 affibloom_invalid_input. Without cached_only it asks Amazon, so every call counts towards the 30 outside calls a minute a user may make (more is 429 affibloom_rate_limited with retry_after, in seconds) and spends one of the day\'s requests: it is refused with 429 affibloom_quota_low once the day\'s quota is down to the reserve kept for people on the screens (quota_left_today says what is left). A cached_only call asks Amazon nothing and spends no quota, so it still works at the reserve, but it still counts towards the 30 calls a minute. Not set up is a 409 affibloom_amazon_not_configured, credentials that Amazon refused a 409 affibloom_amazon_refused (data: reason, Amazon\'s answer with anything that looks like a secret taken out, and at, the time in UTC); an ASIN or store that is not one is a 400 affibloom_invalid_input; an item Amazon does not know or will not give is a 404 affibloom_amazon_item_not_found; Amazon unavailable or throttling a 503 affibloom_amazon_unavailable (with retry_after in seconds when Amazon said how long); any other error answer a 502 affibloom_amazon_failed. The Credential ID and the Secret are never answered. A missing asin, an unknown key or a value of the wrong type is core\'s 400 ability_invalid_input. It needs the products right.', 'affibloom' ),
			Category::Amazon,
			new Annotations( false, false, false, true ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'asin'          => array(
						'type'        => 'string',
						'pattern'     => '^[A-Za-z0-9]{1,20}$',
						'description' => __( 'The item\'s ASIN: letters and digits, up to 20.', 'affibloom' ),
					),
					'country'       => array(
						'type'        => 'string',
						'enum'        => array_keys( Marketplace::names() ),
						'description' => __( 'The store\'s two-letter code. Default: the store of the Default Tracking ID.', 'affibloom' ),
					),
					'cached_only'   => array(
						'type'        => 'boolean',
						'description' => __( 'Answer only what the site already stores for this ASIN and store; ask Amazon nothing. Cannot be combined with raw, resources or all_resources.', 'affibloom' ),
					),
					'raw'           => array(
						'type'        => 'boolean',
						'description' => __( 'Answer Amazon\'s reply exactly as received (status and body). Needs the settings right as well.', 'affibloom' ),
					),
					'resources'     => array(
						'type'        => 'array',
						'minItems'    => 1,
						'maxItems'    => 60,
						'uniqueItems' => true,
						'items'       => array(
							'type'    => 'string',
							'pattern' => '^[A-Za-z0-9._]{1,100}$',
						),
						'description' => __( 'With raw: ask for just these Amazon resource paths. Send at most one of resources and all_resources.', 'affibloom' ),
					),
					'all_resources' => array(
						'type'        => 'boolean',
						'description' => __( 'With raw: ask for every resource Amazon lists (also what raw does with neither). Send at most one of resources and all_resources.', 'affibloom' ),
					),
				),
				'required'             => array( 'asin' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'source'           => array(
						'type'        => 'string',
						'enum'        => array( 'amazon', 'cache' ),
						'description' => __( 'Where the answer came from: Amazon, or what the site stores (cached_only).', 'affibloom' ),
					),
					'item'             => array(
						'type'        => array( 'object', 'null' ),
						'description' => __( 'The item; null for raw, and for cached_only when the site stores nothing for it.', 'affibloom' ),
						'properties'  => array(
							'asin'            => $text,
							'country'         => $text,
							'title'           => $text,
							'image'           => $text,
							'price'           => $text,
							'currency'        => $text,
							'savings'         => $text,
							'savings_percent' => $integer,
							'basis'           => $text,
							'in_stock'        => array( 'type' => 'boolean' ),
							'availability'    => $text,
							'features'        => array(
								'type'  => 'array',
								'items' => $text,
							),
							'url'             => $text,
							'last_updated'    => $text,
							'stored_source'   => $text,
							'monetized_url'   => array(
								'type'        => 'string',
								'description' => __( 'cached_only only: the link the site stores for the item, the tag rule applied.', 'affibloom' ),
							),
							'is_prime'        => array(
								'type'        => 'boolean',
								'description' => __( 'cached_only only: the Prime flag, history only (no fetch sets it).', 'affibloom' ),
							),
						),
						'required'    => array( 'asin', 'country', 'title', 'image', 'price', 'currency', 'savings', 'savings_percent', 'basis', 'in_stock', 'availability', 'features', 'url' ),
					),
					'raw'              => array(
						'type'        => array( 'object', 'null' ),
						'description' => __( 'With raw: Amazon\'s reply as received; otherwise null.', 'affibloom' ),
						'properties'  => array(
							'status' => $integer,
							'body'   => $text,
						),
						'required'    => array( 'status', 'body' ),
					),
					'quota_left_today' => $integer,
				),
				'required'   => array( 'source', 'item', 'raw', 'quota_left_today' ),
			),
			// The products right; `raw` also needs the settings right, decided from the input before any service is built.
			static function ( array $input ): bool {
				if ( ! current_user_can( Capabilities::PRODUCTS ) ) {
					return false;
				}

				return empty( $input['raw'] ) || current_user_can( Capabilities::SETTINGS );
			},
			function ( array $input ): array {
				return $this->look_up( $input );
			},
			array( 'cli:wp affibloom amazon get', 'ext:Api::amazon_product' ),
			array(),
			Confirm::Never,
			null,
			'would_remove',
			null,
			true,
			false,
			// A `cached_only` call asks Amazon nothing, so the reserve does not stop it.
			static fn( array $input ): bool => true !== ( $input['cached_only'] ?? false )
		);
	}

	/**
	 * The refresh-product-amazon ability.
	 */
	private function refresh_product_amazon(): Ability {
		$text = array( 'type' => 'string' );

		return new Ability(
			'affibloom/refresh-product-amazon',
			__( 'Refresh an Amazon product from Amazon', 'affibloom' ),
			__( 'Refreshes one Amazon product from Amazon now, as the Refresh button on the product page does. Send the product id. It always asks Amazon for the item, even when the site already stores data for it, and stores Amazon\'s answer; it then sets the product\'s image link, replaces its Features with Amazon\'s bullet points when Amazon gives some (the description is not touched) and, only when its name is a placeholder such as "Amazon", takes Amazon\'s title as its name (renamed says so; a name someone wrote is kept). It answers name, renamed, image_url, features, price, out_of_stock, last_updated (UTC; when the Amazon data in this answer was fetched; it is stored only when the item has a title and an image) and quota_left_today. Amazon\'s answer is also filed with link health for every published product with that ASIN in that store, as the link check files it: an item Amazon gives clears an open issue (an out-of-stock one files out of stock) and one it does not know files a broken link. The stored Amazon data (price, stock, name, image) is kept only when Amazon\'s item is complete, that is has a title and an image link. When Amazon gives no https image link the answer is a 502 affibloom_amazon_no_image ("Could not fetch Amazon product image."): with no image link at all nothing is stored, and with an http or data: image link the Amazon data is stored but the product\'s image, features and name are left as they were. Other refusals, with REST\'s words: an id that is not a published product is a 404 affibloom_not_found; a product that is not an Amazon product with an ASIN is a 422 affibloom_not_amazon; credentials that are not set up, or that Amazon has refused, are a 409 affibloom_amazon_not_configured; an error from Amazon is a 502 affibloom_amazon_failed whose message names the error\'s kind, such as "Amazon fetch failed (Throttled).". It asks Amazon, so every call counts towards the 30 outside calls a minute a user may make (more is refused with 429 affibloom_rate_limited and retry_after, in seconds). It spends one of the day\'s requests only when it asks Amazon, that is for an Amazon product with an ASIN while the Amazon API is set up: that call is refused with 429 affibloom_quota_low once the day\'s quota is down to the reserve kept for people on the screens (quota_left_today says what is left). A call that cannot ask Amazon (an unknown product, one that is not an Amazon product, or the API not set up) spends nothing, so it is answered by its own refusal above even at the reserve. A missing id, an unknown key or a value of the wrong type is core\'s 400 ability_invalid_input. It needs the products right.', 'affibloom' ),
			Category::Amazon,
			new Annotations( false, false, false, true ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The id of a published Amazon product that has an ASIN.', 'affibloom' ),
					),
				),
				'required'             => array( 'id' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'name'             => array(
						'type'        => 'string',
						'description' => __( 'The product\'s name after the refresh.', 'affibloom' ),
					),
					'renamed'          => array(
						'type'        => 'boolean',
						'description' => __( 'Whether Amazon\'s title replaced a placeholder name.', 'affibloom' ),
					),
					'image_url'        => array(
						'type'        => 'string',
						'description' => __( 'The product\'s image link, now Amazon\'s.', 'affibloom' ),
					),
					'features'         => array(
						'type'        => 'array',
						'items'       => $text,
						'description' => __( 'The product\'s Features after the refresh.', 'affibloom' ),
					),
					'price'            => array(
						'type'        => 'string',
						'description' => __( 'The stored price as Amazon shows it, or empty.', 'affibloom' ),
					),
					'out_of_stock'     => array( 'type' => 'boolean' ),
					'last_updated'     => array(
						'type'        => 'string',
						'description' => __( 'When the Amazon data in this answer was fetched (UTC, Y-m-d H:i:s); it is stored only when the item has a title and an image.', 'affibloom' ),
					),
					'quota_left_today' => array( 'type' => 'integer' ),
				),
				'required'   => array( 'name', 'renamed', 'image_url', 'features', 'price', 'out_of_stock', 'last_updated', 'quota_left_today' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$data = ( $this->data )();
				// A RefreshFailed is mapped by the Runner as the REST route answers it.
				[ 'product' => $product, 'data' => $stored, 'renamed' => $renamed ] = $data->refresh( (int) ( $input['id'] ?? 0 ) );

				return array_merge( AmazonResults::refresh( $product, $stored, $renamed ), array( 'quota_left_today' => ( $this->quota )()->left_today() ) );
			},
			array( 'rest:POST /products/(?P<id>\d+)/amazon/refresh' ),
			array(),
			Confirm::Never,
			null,
			'would_remove',
			null,
			true,
			false,
			// Only an Amazon product with an ASIN, while the Amazon API is set up, asks Amazon (the refusals before that ask nothing), as check-product-link.
			fn( array $input ): bool => ( $this->products )()->may_check_amazon( (int) ( $input['id'] ?? 0 ) )
		);
	}

	/**
	 * The start-amazon-bulk-sync ability.
	 */
	private function start_amazon_bulk_sync(): Ability {
		$int = array( 'type' => 'integer' );

		return new Ability(
			'affibloom/start-amazon-bulk-sync',
			__( 'Start a bulk Amazon sync', 'affibloom' ),
			__( 'Starts the background sync of Amazon data for the Amazon products that have none, as the Start button of the bulk Amazon sync banner does, and answers at once with the new run\'s status while the products are synced afterwards, one a second, by WP-Cron. A run takes the products that still need syncing, lowest id first, at most 500 (the rest wait for the next run); an Amazon link with no ASIN is followed first. It answers running, percent, total (the run\'s size), counts (succeeded, skipped, failed), failures (id and message), completed, pending (how many products still need syncing), dry_run false and quota_left_today; follow the run with get-amazon-status. Send dry_run: true, or nothing. With dry_run: true nothing is started, saved or asked of Amazon, and it is not counted towards the rate limit, nor refused at the quota reserve or for full job slots; it answers pending (the products that need syncing), would_sync (the run\'s size, at most 500), quota_needed (about one Amazon request per product at most while Amazon answers normally; the run asks for up to ten products at a time, so usually far fewer; failed or throttled requests cost more), running (whether a run is going: a start would be a 409), configured (whether the Amazon API is set up: without it a start would be a 409) and quota_left_today. Nothing pending is a pending of 0, not an error. Refusals when starting, each before anything starts: 429 affibloom_rate_limited with retry_after (seconds) past 30 outside calls a minute; 429 affibloom_quota_low once the day\'s quota is down to the reserve kept for people on the screens (quota_left_today says what is left), and also when the reserve would not still hold after the run\'s upper bound (the refusal\'s data holds quota_needed and quota_left_today, the figures the dry run shows): a start is refused unless the reserve still holds after the run\'s upper bound, and a run can still spend more than that when Amazon fails requests; 429 affibloom_busy when both of Affibloom\'s background slots are taken by other jobs; 409 affibloom_bulk_sync_running while a run is going; 409 affibloom_bulk_sync_not_configured when the Amazon API is not set up or Amazon has refused the credentials; 400 affibloom_bulk_sync_nothing when no product needs syncing. An unknown key or a value of the wrong type is core\'s 400 ability_invalid_input. It needs the products right.', 'affibloom' ),
			Category::Amazon,
			new Annotations( false, false, false, true ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'dry_run' => Schemas::dry_run(),
				),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'dry_run'          => array( 'type' => 'boolean' ),
					'running'          => array(
						'type'        => 'boolean',
						'description' => __( 'Whether a run is going (after a start, the run just begun).', 'affibloom' ),
					),
					'percent'          => $int,
					'total'            => array(
						'type'        => 'integer',
						'description' => __( 'How many products the run has.', 'affibloom' ),
					),
					'counts'           => array(
						'type'       => 'object',
						'properties' => array(
							'succeeded' => $int,
							'skipped'   => $int,
							'failed'    => $int,
						),
					),
					'failures'         => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'id'      => $int,
								'message' => array( 'type' => 'string' ),
							),
						),
					),
					'completed'        => array( 'type' => 'boolean' ),
					'pending'          => array(
						'type'        => 'integer',
						'description' => __( 'How many products still need syncing.', 'affibloom' ),
					),
					'would_sync'       => array(
						'type'        => 'integer',
						'description' => __( 'A dry run only: the size a run would have, at most 500.', 'affibloom' ),
					),
					'quota_needed'     => array(
						'type'        => 'integer',
						'description' => __( 'A dry run only: about one Amazon request per product at most while Amazon answers normally (the run asks for up to ten at a time, so usually far fewer); failed or throttled requests cost more.', 'affibloom' ),
					),
					'configured'       => array(
						'type'        => 'boolean',
						'description' => __( 'A dry run only: whether the Amazon API is set up and not refused by Amazon.', 'affibloom' ),
					),
					'quota_left_today' => $int,
				),
				'required'   => array( 'dry_run', 'pending', 'quota_left_today' ),
			),
			Permissions::products(),
			function (): array {
				$sync = ( $this->sync )();
				$this->keep_the_reserve( $sync );
				// A BulkSyncRefused is mapped by the Runner as the REST route answers it.
				$status = $sync->start();

				return array_merge(
					AmazonStatus::sync_answer( $status ),
					array(
						'dry_run'          => false,
						'quota_left_today' => ( $this->quota )()->left_today(),
					)
				);
			},
			array( 'rest:POST /amazon/bulk-sync', 'cron:affibloom_amazon_bulk_sync' ),
			array(),
			Confirm::Never,
			null,
			'would_remove',
			// Only reads: the pending products, whether a run goes and whether Amazon may be asked.
			fn(): array => array_merge( ( $this->sync )()->preview(), array( 'quota_left_today' => ( $this->quota )()->left_today() ) ),
			true,
			true
		);
	}

	/**
	 * The validate-amazon-credentials ability.
	 */
	private function validate_amazon_credentials(): Ability {
		$text = static fn( int $max, string $description ): array => array(
			'type'        => 'string',
			'maxLength'   => $max,
			'description' => $description,
		);

		return new Ability(
			'affibloom/validate-amazon-credentials',
			__( 'Validate and save Amazon API credentials', 'affibloom' ),
			__( 'Checks Amazon Creators API credentials by asking Amazon for an access token, exactly as the Validate button of the Product Data API card (Settings, Amazon) does, and saves them: valid credentials are saved and replace the stored ones (the Credential ID, Secret, Partner tag and Version), and the store sent as country is saved as the store of the Default Tracking ID. Send partner_tag (the Associates tracking ID the credentials were made for), version (the credentials\' version, such as 3.1) and, to change the store, country (the store\'s two-letter code; leave it out to keep the saved store). credential_id and secret may be blank or left out: the stored ones are then kept, and checked with the rest. It answers state "validated" and message ("Amazon Creators API credentials verified successfully."). When credentials are already stored (any of the Credential ID, Secret, Version or Partner tag), a call that would replace any of them with a different value, or change the store, needs confirm: true, because a wrong value sent over working credentials stops the site\'s Amazon features: ask the user first. Without it the call is refused with 400 affibloom_confirm_required before anything is asked of Amazon, saved or counted towards the rate limit, and the refusal\'s data holds would_change, a list of { key } naming the fields that would change (credential_id, secret, version, partner_tag or country), never a value, stored or sent. The first setup (nothing stored yet) and a re-check of the stored values (every value sent equals the stored one, or is blank or left out for the Credential ID and Secret, or a country that is the saved store) need no confirm. The Credential ID and the Secret are write-only: they are never answered, never put in an error and never written to the agent log or the Amazon log, and no stored one is ever answered either. It asks Amazon for a token, which is not a catalogue request, so it spends none of the day\'s quota, but it counts towards the 30 outside calls a minute a user may make (more is refused with 429 affibloom_rate_limited and retry_after, in seconds). Refusals, as REST answers them, each with data.state, the card\'s state afterwards (not-set-up, saved, validated or refused): a field still empty once the stored values are used is a 422 affibloom_amazon_missing ("Missing required fields: Secret, Partner tag", in the card\'s order: Credential ID, Secret, Version, Partner tag); nothing is asked of Amazon and nothing is changed. Credentials that Amazon refuses are a 401 affibloom_amazon_rejected ("Invalid Amazon Creators API credentials."), and they are not thrown away: as the screen does, the values sent replace the stored ones, marked refused with Amazon\'s reason and the time (get-amazon-status shows them), no longer count as validated, and the store is not saved, so a wrong value sent over working credentials stops the site\'s Amazon features until they are validated again. Amazon unavailable or throttling is a 503 affibloom_amazon_unavailable ("Service temporarily unavailable.") and nothing is changed. A value too long for its key, an unknown key, a country that is not a store or a value of the wrong type is core\'s 400 ability_invalid_input. It needs the settings right.', 'affibloom' ),
			Category::Amazon,
			new Annotations( false, true, false, true ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'credential_id' => $text( 255, __( 'The Credential ID (write-only). Blank or left out keeps the stored one.', 'affibloom' ) ),
					'secret'        => $text( 255, __( 'The Secret (write-only). Blank or left out keeps the stored one.', 'affibloom' ) ),
					'partner_tag'   => $text( 100, __( 'The Partner tag, an Associates tracking ID such as mytag-20. Needed.', 'affibloom' ) ),
					'version'       => $text( 10, __( 'The credentials\' version, such as 3.1. Needed.', 'affibloom' ) ),
					'country'       => array(
						'type'        => 'string',
						'enum'        => array_keys( Marketplace::names() ),
						'description' => __( 'The store\'s lowercase two-letter store code, such as us, saved as the store of the Default Tracking ID when the credentials are valid. Default: the saved store.', 'affibloom' ),
					),
					'confirm'       => Schemas::confirm(),
				),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'state'   => array(
						'type'        => 'string',
						'enum'        => array( 'validated' ),
						'description' => __( 'The card\'s state after the save: validated.', 'affibloom' ),
					),
					'message' => array( 'type' => 'string' ),
				),
				'required'   => array( 'state', 'message' ),
			),
			Permissions::settings(),
			function ( array $input ): array {
				$service = ( $this->credentials )();
				$typed   = AmazonResults::credentials_input( $input );
				try {
					$state = $service->validate( $typed['input'], $typed['country'] );
				} catch ( CredentialsNotValidated $refused ) {
					// As REST answers it, with the card's state as it is now (a rejection is stored, marked refused).
					$failure = Errors::from( $refused );
					$this->refuse( null === $failure ? self::unexplained() : new AbilityFailure( $failure->error_code, $failure->getMessage(), $failure->status, array( 'state' => $service->state()->value ) ) );
				} catch ( Throwable $unknown ) {
					// The Runner logs the message of an error it does not know and answers the generic 500; a storage error may repeat what was being stored, so the message is only the class name.
					throw new RuntimeException( $unknown::class ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- goes to the agent log, never into a page.
				}

				return array(
					'state'   => $state->value,
					'message' => Messages::for_reason( 'amazon_validated' ),
				);
			},
			array( 'rest:POST /amazon/validate' ),
			array(),
			Confirm::When,
			fn( array $input ): array => $this->credential_changes( $input ),
			'would_change',
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The stored credential fields this call would replace with another value, as the refusal's `would_change` lists them:
	 * `{ key }` only, in the card's order (credential_id, secret, version, partner_tag), then country. Nothing is listed
	 * when no credential field is stored yet (the first setup), and a sent value counts only when it differs, after the
	 * cleaning the save uses, from a stored one: a blank Credential ID or Secret keeps the stored one, a field that is
	 * not stored yet is filled in rather than replaced, and a country that is not a store keeps the saved one. It only
	 * reads, and never holds a value.
	 *
	 * @param array<string, mixed> $input The input of the call.
	 * @return list<array{key: string}>
	 */
	private function credential_changes( array $input ): array {
		$service = ( $this->credentials )();
		$stored  = $service->stored();
		$held    = false;
		foreach ( Credentials::FIELDS as $field ) {
			$held = $held || '' !== $stored->{$field};
		}
		if ( ! $held ) {
			return array();
		}
		$typed   = AmazonResults::credentials_input( $input );
		$sent    = Credentials::from_array( $typed['input'] );
		$changes = array();
		foreach ( Credentials::FIELDS as $field ) {
			if ( '' !== $stored->{$field} && '' !== $sent->{$field} && ! hash_equals( $stored->{$field}, $sent->{$field} ) ) {
				$changes[] = array( 'key' => $field );
			}
		}
		if ( Marketplace::is_country( $typed['country'] ) && $typed['country'] !== $service->default_country() ) {
			$changes[] = array( 'key' => 'country' );
		}

		return $changes;
	}

	/**
	 * The set-default-tracking-id ability.
	 */
	private function set_default_tracking_id(): Ability {
		return new Ability(
			'affibloom/set-default-tracking-id',
			__( 'Set the Default Tracking ID', 'affibloom' ),
			__( 'Sets the site\'s Default Tracking ID, the Associates tracking ID Affibloom tags its Amazon links with, as the product page\'s offer to save a link\'s tracking ID as the site\'s does, and changes nothing else (not the whitelist of tracking IDs, the Amazon credentials or the store). Send tracking_id (1 to 100 characters). It is cleaned as the screen cleans it (WordPress\'s text-field cleaning: tags, line breaks, extra spaces and percent-encoded characters are removed) and must then be ASCII letters, digits, dots, hyphens or underscores, followed by a hyphen and two or three digits, such as mytag-20 (case does not matter). Anything else, including a value that is empty once cleaned, is a 422 affibloom_invalid_tracking_id ("That was not a valid Tracking ID, so it was not saved."; the screen answers it with a 200 that says tracking-refused) and nothing is saved. It answers tracking_id as saved, and a repeat of the same call changes nothing. A missing or empty tracking_id, one that is too long, an unknown key or a value of the wrong type is core\'s 400 ability_invalid_input. It needs the settings right.', 'affibloom' ),
			Category::Amazon,
			new Annotations( false, false, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'tracking_id' => array(
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 100,
						'description' => __( 'The Associates tracking ID, such as mytag-20: letters, digits, dots, hyphens or underscores, then a hyphen and two or three digits.', 'affibloom' ),
					),
				),
				'required'             => array( 'tracking_id' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'tracking_id' => array(
						'type'        => 'string',
						'description' => __( 'The Default Tracking ID as saved.', 'affibloom' ),
					),
				),
				'required'   => array( 'tracking_id' ),
			),
			Permissions::settings(),
			function ( array $input ): array {
				$settings = ( $this->settings )();
				$id       = sanitize_text_field( is_string( $input['tracking_id'] ?? null ) ? $input['tracking_id'] : '' );
				if ( ! $settings->set_tracking_id( $id ) ) {
					// The words of the screen's "tracking-refused" toast; REST answers it with a 200 (a `new WP_Error(` line keeps the code out of the stored names).
					$error = new WP_Error( 'affibloom_invalid_tracking_id', Notice::text( 'tracking-refused' ), array( 'status' => 422 ) );
					$this->refuse( new AbilityFailure( $error->get_error_code(), $error->get_error_message(), 422 ) );
				}

				return array( 'tracking_id' => $settings->current()->string( 'tracking_id' ) );
			},
			array( 'rest:POST /settings/tracking-id' ),
			array(),
			Confirm::Never
		);
	}

	/**
	 * Refuses a start whose upper bound would spend into the reserve people keep for the screens (the guard checked the
	 * reserve once, before the run). A run that start() would refuse anyway (one going, or the API not set up) is left to
	 * start()'s own answer, and the screens' start is not touched. A run can still spend more than its bound when Amazon
	 * fails requests; that is accepted.
	 *
	 * @param BulkSyncService $sync The bulk sync.
	 * @throws AbilityFailure When quota_needed is more than what is left above the reserve.
	 */
	private function keep_the_reserve( BulkSyncService $sync ): void {
		$preview = $sync->preview();
		if ( $preview['running'] || ! $preview['configured'] ) {
			return;
		}
		$left = ( $this->quota )()->left_today();
		if ( $preview['quota_needed'] > $left - GuardedCatalog::RESERVE ) {
			// The code and words of RateGuard's background refusal at the reserve (a `new WP_Error(` line keeps the code out of the stored names).
			$error = new WP_Error(
				'affibloom_quota_low',
				__( 'Amazon\'s request quota for today is nearly used up, and what is left is kept for people adding and refreshing products. Try again tomorrow (UTC), or use the Affibloom screens.', 'affibloom' ),
				array(
					'status'           => 429,
					'quota_needed'     => $preview['quota_needed'],
					'quota_left_today' => $left,
				)
			);
			$data  = (array) $error->get_error_data();
			unset( $data['status'] );
			$this->refuse( new AbilityFailure( $error->get_error_code(), $error->get_error_message(), 429, $data ) );
		}
	}

	/**
	 * The lookup: the stored copy, Amazon's reply as received, or the item.
	 *
	 * @param array<string, mixed> $input The input.
	 * @return array<string, mixed>
	 * @throws AbilityFailure When the combination of keys is wrong, or as the lookup refuses or Amazon fails.
	 */
	private function look_up( array $input ): array {
		$cached = true === ( $input['cached_only'] ?? false );
		$raw    = true === ( $input['raw'] ?? false );
		$all    = true === ( $input['all_resources'] ?? false );
		$paths  = is_array( $input['resources'] ?? null ) ? array_values( array_filter( $input['resources'], 'is_string' ) ) : null;

		if ( $cached && ( $raw || $all || null !== $paths ) ) {
			$this->refuse( Errors::invalid_input( __( 'cached_only asks Amazon nothing, so it cannot be combined with raw, resources or all_resources.', 'affibloom' ) ) );
		}
		if ( ! $raw && ( $all || null !== $paths ) ) {
			$this->refuse( Errors::invalid_input( __( 'resources and all_resources need raw.', 'affibloom' ) ) );
		}
		if ( $all && null !== $paths ) {
			$this->refuse( Errors::invalid_input( __( 'Send at most one of resources and all_resources.', 'affibloom' ) ) );
		}

		$lookup  = ( $this->lookup )();
		$country = is_string( $input['country'] ?? null ) ? $input['country'] : null;
		try {
			$asin = $lookup->asin( is_string( $input['asin'] ?? null ) ? $input['asin'] : '' );
			if ( $cached ) {
				$stored = $lookup->cached( $asin, $country );

				return $this->answer( 'cache', null === $stored ? null : AmazonResults::stored( $stored ), null );
			}
			if ( $raw ) {
				return $this->answer( 'amazon', null, $lookup->raw( $asin, $country, $paths ) );
			}

			return $this->answer( 'amazon', AmazonResults::live( $lookup->item( $asin, $country ), $lookup->country( $country ) ), null );
		} catch ( LookupRefused $refused ) {
			$this->refuse( Errors::lookup_refused( $refused, $lookup->cleaned_refusal() ) );
		} catch ( CatalogError $error ) {
			$this->refuse( Errors::amazon_item( $error ) );
		}
	}

	/**
	 * What the lookup answers.
	 *
	 * @param string                                $source `amazon` or `cache`.
	 * @param array<string, mixed>|null             $item   The item.
	 * @param array{status: int, body: string}|null $raw    Amazon's reply as received.
	 * @return array{source: string, item: array<string, mixed>|null, raw: array{status: int, body: string}|null, quota_left_today: int}
	 */
	private function answer( string $source, ?array $item, ?array $raw ): array {
		return array(
			'source'           => $source,
			'item'             => $item,
			'raw'              => $raw,
			'quota_left_today' => ( $this->quota )()->left_today(),
		);
	}

	/**
	 * The keywords as the REST route cleans them.
	 *
	 * @param array<string, mixed> $input The input.
	 */
	private static function keywords( array $input ): string {
		return sanitize_text_field( is_string( $input['keywords'] ?? null ) ? $input['keywords'] : '' );
	}

	/**
	 * The generic failure, with no reason (the reason would go to the agent log, and here it could hold a secret).
	 */
	private static function unexplained(): AbilityFailure {
		$failed = Errors::failed();

		return new AbilityFailure( $failed->get_error_code(), $failed->get_error_message(), 500 );
	}

	/**
	 * Throws a failure the agent should hear about.
	 *
	 * @param AbilityFailure $failure What to answer.
	 * @throws AbilityFailure Always.
	 */
	private function refuse( AbilityFailure $failure ): never {
		throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
	}
}
