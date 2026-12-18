<?php
/**
 * The abilities that ask Amazon: a product search and a lookup of one item.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Amazon\AmazonLookup;
use Affibloom\Application\Amazon\AmazonResults;
use Affibloom\Application\Amazon\AmazonSearchService;
use Affibloom\Application\Amazon\CatalogError;
use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Amazon\LookupRefused;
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
use Affibloom\Interface\Admin\Capabilities;
use Closure;

/**
 * Asking Amazon (Phase A design 5.8; Task AG43): `search-amazon` is the Amazon tab of Add A New Link, and
 * `lookup-amazon-item` is `wp affibloom amazon get` (and, with `cached_only`, the Extension API's `amazon_product`).
 * Both go through the services the screens, REST and the command use, so the Amazon rate guard, the quota ledger and the
 * one-hour results the add reads stay one set. Neither answers the Credential ID or the Secret.
 */
final class AmazonWriteAbilities implements AbilityDefinitions {

	/**
	 * Builds the definitions.
	 *
	 * @param Closure(): AmazonSearchService $search Builds the search when an ability runs.
	 * @param Closure(): AmazonLookup        $lookup Builds the lookup when an ability runs.
	 * @param Closure(): GuardedCatalog      $quota  Builds the Amazon quota guard when an ability runs.
	 */
	public function __construct( private Closure $search, private Closure $lookup, private Closure $quota ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->search_amazon(), $this->lookup_amazon_item() );
	}

	/**
	 * The search-amazon ability.
	 */
	private function search_amazon(): Ability {
		$text = array( 'type' => 'string' );

		return new Ability(
			'affibloom/search-amazon',
			__( 'Search Amazon for products', 'affibloom' ),
			__( 'Searches Amazon\'s catalogue for products as the Amazon tab of Add A New Link does, in the store of the Default Tracking ID, ten items a page. Send keywords (1 to 200 characters; tags and outer spaces are removed as the tab does) and optionally page (1 to 10, default 1). Answers items (asin, title, image, price, url: image and url are Amazon\'s https links, the url falls back to the item\'s page in the searched store and the title to the ASIN), page, has_more (whether the next page can be asked for) and quota_left_today. The results are kept for an hour, for this user, together with those of that user\'s other recent searches (the latest 100 items), so create-products can add one by sending its ASIN in search_selections: it takes what Amazon gave here, not what you send back; the Products screen reads the same results. Keywords that are empty once cleaned ask Amazon nothing, spend no quota and answer no items. It asks Amazon, so every call counts towards the 30 outside calls a minute a user may make (more is refused with 429 affibloom_rate_limited and retry_after, in seconds), and a search that asks Amazon spends one of the day\'s requests: it is refused with 429 affibloom_quota_low once the day\'s quota is down to the reserve kept for people on the screens. Without credentials, or while Amazon has refused them, it is a 409 affibloom_search_not_configured; when Amazon is unavailable or throttling, a 503 affibloom_search_unavailable; when Amazon answers with an error, a 502 affibloom_search_failed. Nothing is saved on the site but those results. A missing keywords, an unknown key, a page outside 1 to 10 or a value of the wrong type is core\'s 400 ability_invalid_input. It needs the products right.', 'affibloom' ),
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
			__( 'Looks up one Amazon item by its ASIN, as `wp affibloom amazon get` does, and answers it as source "amazon" with item (asin, country, title, image, price, currency, savings, savings_percent, basis, in_stock, availability, features, url). country is one of the stores (default: the store of the Default Tracking ID). Nothing is saved on the site. With cached_only true it asks Amazon nothing: it answers what the site already stores for that ASIN and store, as the Extension API\'s amazon_product does, as source "cache" with the same item keys plus last_updated (UTC) and stored_source ("creators" or "imported"), and item null when the site has nothing stored (that is an answer, not an error); it needs no credentials. With raw true it answers Amazon\'s reply exactly as received as raw (status, body) and item null, for recording test fixtures: an error status such as 404 is still an answer, with its body. Raw also reads Amazon\'s whole reply, so it needs the settings right (Administrator by default) on top of the products right; without it the call is refused as a missing permission. For raw, resources (a list of Amazon resource paths such as itemInfo.title) asks for just those, and all_resources true, or sending neither, asks for every resource Amazon lists; send at most one of resources and all_resources, and neither without raw. cached_only cannot be combined with raw, resources or all_resources. Each of these combinations is a 400 affibloom_invalid_input. Without cached_only it asks Amazon, so every call counts towards the 30 outside calls a minute a user may make (more is 429 affibloom_rate_limited with retry_after, in seconds) and spends one of the day\'s requests: it is refused with 429 affibloom_quota_low once the day\'s quota is down to the reserve kept for people on the screens (quota_left_today says what is left). A cached_only call asks Amazon nothing and spends no quota, so it still works at the reserve, but it still counts towards the 30 calls a minute. Not set up is a 409 affibloom_amazon_not_configured, credentials that Amazon refused a 409 affibloom_amazon_refused; an ASIN or store that is not one is a 400 affibloom_invalid_input; an item Amazon does not know or will not give is a 404 affibloom_amazon_item_not_found; Amazon unavailable or throttling a 503 affibloom_amazon_unavailable (with retry_after in seconds when Amazon said how long); any other error answer a 502 affibloom_amazon_failed. The Credential ID and the Secret are never answered. A missing asin, an unknown key or a value of the wrong type is core\'s 400 ability_invalid_input. It needs the products right.', 'affibloom' ),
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
			$this->refuse( Errors::lookup_refused( $refused ) );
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
	 * Throws a failure the agent should hear about.
	 *
	 * @param AbilityFailure $failure What to answer.
	 * @throws AbilityFailure Always.
	 */
	private function refuse( AbilityFailure $failure ): never {
		throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
	}
}
