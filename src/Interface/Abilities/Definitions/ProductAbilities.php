<?php
/**
 * The product abilities.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities\Definitions;

use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Dashboard\DashboardQuery;
use Affibloom\Application\Locations\LocationService;
use Affibloom\Application\Products\BulkAddService;
use Affibloom\Application\Products\DuplicateLink;
use Affibloom\Application\Products\ProductAdd;
use Affibloom\Application\Products\ProductInUse;
use Affibloom\Application\Products\ProductLookup;
use Affibloom\Application\Products\ProductNotFound;
use Affibloom\Application\Products\ProductRestore;
use Affibloom\Application\Products\ProductSave;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Products\RepointRefused;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\Annotations;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Errors;
use Affibloom\Interface\Abilities\HiddenHosts;
use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Abilities\Reversibility;
use Affibloom\Interface\Abilities\Schemas;
use Affibloom\Domain\LinkHealth\AlertListing;
use Affibloom\Domain\LinkHealth\AlertState;
use Affibloom\Domain\Product\BulkRun;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Domain\Product\ListOrder;
use Affibloom\Domain\Product\Placement;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\RemovedStatus;
use Affibloom\Domain\Product\TableFilter;
use Affibloom\Interface\Messages;
use Affibloom\Interface\Preview\ProductPreviewBuilder;
use Affibloom\Interface\Products\ProductView;
use Affibloom\Interface\Rest\ProductsController;
use Closure;
use RuntimeException;

/**
 * Reading a product (Phase A design 5.2; Tasks AG7 to AG9): everything the product page knows, found by id, link, slug or ASIN; where it is used; how a bulk add is going; how its box looks with changes not yet saved. And editing one (Task AG30).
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
	 * @param Closure(): DashboardQuery        $dashboard Builds the Dashboard's query when an ability runs.
	 * @param Closure(): HiddenHosts           $hidden    Builds the set of posts the acting user may not read when an ability runs.
	 * @param Closure(): ProductSave           $save      Builds the product save when an ability runs.
	 * @param Closure(): GuardedCatalog        $quota     Builds the Amazon quota guard when an ability runs.
	 * @param Closure(): ProductAdd            $add       Builds Add A New Link when an ability runs.
	 * @param Closure(): ProductService        $products  Builds the product service when an ability runs.
	 * @param Closure(): ProductRestore        $restore   Builds the restore from the trash when an ability runs.
	 */
	public function __construct( private Closure $lookup, private Closure $view, private Closure $now, private Closure $locations, private Closure $bulk, private Closure $preview, private Closure $dashboard, private Closure $hidden, private Closure $save, private Closure $quota, private Closure $add, private Closure $products, private Closure $restore ) {}

	/**
	 * The abilities.
	 *
	 * @return list<Ability>
	 */
	public function abilities(): array {
		return array( $this->list_products(), $this->get_product(), $this->list_product_locations(), $this->get_bulk_add_status(), $this->preview_product(), $this->update_product(), $this->create_products(), $this->start_bulk_add(), $this->trash_products(), $this->restore_products(), $this->delete_product(), $this->repoint_product() );
	}

	/**
	 * The filters the Dashboard list takes (list-products, and save-view for the same filters in a saved view): search, link_type,
	 * group, placements, comparison_table, orderby, order and filter, in that order.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function filter_properties(): array {
		$values = static fn( array $cases ): array => array_map( static fn( $option ): string => $option->value, $cases );

		return array(
			'search'           => array(
				'type'        => 'string',
				'maxLength'   => 200,
				'description' => __( 'Part of a name or link; spaces match anything.', 'affibloom' ),
			),
			'link_type'        => array(
				'type'        => 'string',
				'enum'        => $values( LinkKind::cases() ),
				'default'     => '',
				'description' => __( 'Only Amazon products ("amazon"), only other merchants ("non_amazon"), or all ("").', 'affibloom' ),
			),
			'group'            => array(
				'type'        => 'integer',
				'minimum'     => -1,
				'default'     => 0,
				'description' => __( '0 for all products, -1 for products in no group, otherwise a group id.', 'affibloom' ),
			),
			'placements'       => array(
				'type'        => 'string',
				'enum'        => $values( Placement::cases() ),
				'default'     => '',
				'description' => __( 'Products used in posts, or not used anywhere; "" for all.', 'affibloom' ),
			),
			'comparison_table' => array(
				'type'        => 'string',
				'enum'        => $values( TableFilter::cases() ),
				'default'     => '',
				'description' => __( 'Products in a comparison table, or in none; "" for all.', 'affibloom' ),
			),
			'orderby'          => array(
				'type'        => 'string',
				'enum'        => array( '', ListOrder::ALERT, ListOrder::LOCATIONS, ListOrder::CLICKS, ListOrder::OPPORTUNITY_COUNT ),
				'default'     => '',
				'description' => __( 'The column to sort by; "" for most recently changed first. Needs order.', 'affibloom' ),
			),
			'order'            => array(
				'type'        => 'string',
				'enum'        => array( '', ListOrder::ASC, ListOrder::DESC ),
				'default'     => '',
				'description' => __( 'asc or desc, with orderby.', 'affibloom' ),
			),
			'filter'           => array(
				'type'        => 'string',
				'enum'        => array_merge( array( '' ), AlertListing::TABS ),
				'default'     => '',
				'description' => __( 'The alert tab: only products with broken links, out of stock, or with link opportunities; "" for all.', 'affibloom' ),
			),
		);
	}

	/**
	 * The list-products ability.
	 */
	private function list_products(): Ability {
		$int     = array( 'type' => 'integer' );
		$filters = self::filter_properties();

		return new Ability(
			'affibloom/list-products',
			__( 'List products', 'affibloom' ),
			__( 'Lists the products in the library as the Dashboard does, one page at a time, most recently changed first unless orderby says otherwise. Each row has the product\'s fields (id, name, url, type, asin, button, display and disclosure settings, slug, public_link, groups) plus alerts (kind: broken, out-of-stock, checked, pending or none; since; days), locations (how many places use it; 0 may only mean the link index has not finished yet, see locations_known), clicks_30d and opportunity_count (link opportunities; posts on the opportunities filter, rows elsewhere). Also answers total (products matching), library (all products), counts (products with broken links, out of stock and with opportunities among the matches) and the page, per_page and pages. Filters: search (name, link or button link; spaces match anything), link_type, group (0 all, -1 in no group, otherwise a group id; an unknown group means all), placements, comparison_table, post_id (one product), filter (the alert tab) and orderby with order (opportunity_count sorts the opportunities filter only; elsewhere the default order is kept). The answer says the sort and tab it used (orderby, order, filter) and sort_downgraded, true when the opportunities sort was asked outside its filter and the default order was used instead. Read-only: it never changes the page size the Dashboard remembers, and asks Amazon for nothing. status lists products that are no longer in the library: "trash" (restore-products brings them back) or "retired" (repointed to another product), most recently changed first, with page and per_page only (any other filter or sort is refused with a 400); their alerts, locations, clicks_30d and opportunity_count are 0 and counts are 0, not worked out. Use get-product for one product in full.', 'affibloom' ),
			Category::Products,
			Annotations::read(),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'status' => array(
						'type'        => 'string',
						'enum'        => array( 'published', RemovedStatus::Trash->value, RemovedStatus::Retired->value ),
						'default'     => 'published',
						'description' => __( 'published (the default) lists the library as the Dashboard does; trash or retired list those products only, with page and per_page.', 'affibloom' ),
					),
				) + array_slice( $filters, 0, 5, true ) + array(
					'post_id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Only this product (its id).', 'affibloom' ),
					),
				) + array_slice( $filters, 5, null, true ) + Schemas::paging( ProductService::PER_PAGE_DEFAULT, 50 ),
			),
			Schemas::page_of(
				array(
					'type'       => 'object',
					'properties' => self::row_properties(),
					'required'   => array_keys( self::row_properties() ),
				),
				'items',
				array(
					'library'         => $int,
					'counts'          => ReportAbilities::counts_schema(),
					'locations_known' => array( 'type' => 'boolean' ),
					'orderby'         => array(
						'type'        => 'string',
						'description' => __( 'The column the list is sorted by as applied; "" for most recently changed first.', 'affibloom' ),
					),
					'order'           => array(
						'type'        => 'string',
						'description' => __( 'asc or desc as applied; "" with the default order.', 'affibloom' ),
					),
					'filter'          => array(
						'type'        => 'string',
						'description' => __( 'The alert tab as applied; "" for all products (an unknown tab is all products).', 'affibloom' ),
					),
					'sort_downgraded' => array(
						'type'        => 'boolean',
						'description' => __( 'True when orderby was opportunity_count outside the opportunities filter, so the default order was used instead.', 'affibloom' ),
					),
				)
			),
			Permissions::products(),
			function ( array $input ): array {
				$status = RemovedStatus::tryFrom( is_string( $input['status'] ?? null ) ? $input['status'] : '' );
				if ( null !== $status ) {
					return $this->removed_page( $status, $input );
				}
				$text_of = static fn( string $key ): string => is_string( $input[ $key ] ?? null ) ? $input[ $key ] : '';
				$query   = ( $this->dashboard )();
				$filters = $query->filters(
					array(
						's'                => trim( sanitize_text_field( $text_of( 'search' ) ) ),
						'link_type'        => $text_of( 'link_type' ),
						'group'            => (int) ( $input['group'] ?? 0 ),
						'post_id'          => (int) ( $input['post_id'] ?? 0 ),
						'filter'           => $text_of( 'filter' ),
						'orderby'          => $text_of( 'orderby' ),
						'order'            => $text_of( 'order' ),
						'placements'       => $text_of( 'placements' ),
						'comparison_table' => $text_of( 'comparison_table' ),
						'paged'            => max( 1, (int) ( $input['page'] ?? 1 ) ),
						'per_page'         => min( 50, max( 1, (int) ( $input['per_page'] ?? ProductService::PER_PAGE_DEFAULT ) ) ),
					)
				);
				$rows    = $query->rows( $filters, ( $this->now )() );
				$items   = array();
				foreach ( $rows->page->items as $product ) {
					$id     = (int) $product->id;
					$fields = ProductView::fields( $product, $rows->groups_of[ $id ] ?? array(), null );
					$alert  = $rows->alerts_of[ $id ] ?? null;
					// The row's public link is the one the list worked out (the cloaked address), not the destination.
					$fields['public_link'] = $rows->links_of[ $id ] ?? $fields['public_link'];
					$items[]               = $fields + array(
						'alerts'            => array(
							'kind'  => null === $alert ? AlertState::NONE : $alert->kind,
							'since' => null === $alert ? '' : $alert->since(),
							'days'  => null === $alert ? 0 : $alert->days,
						),
						'locations'         => $rows->locations[ $id ] ?? 0,
						'clicks_30d'        => $rows->clicks[ $id ] ?? 0,
						'opportunity_count' => $rows->opportunities[ $id ] ?? 0,
					);
				}

				return array(
					'items'           => $items,
					'total'           => $rows->page->total,
					'page'            => $rows->page->current(),
					'per_page'        => $filters->per_page,
					'pages'           => $rows->page->pages(),
					'library'         => $rows->library,
					'counts'          => $rows->counts,
					'locations_known' => $rows->known,
					'orderby'         => $filters->order->column,
					'order'           => $filters->order->direction,
					'filter'          => $rows->listing->tab,
					'sort_downgraded' => $rows->sort_downgraded,
				);
			},
			array( 'rest:GET /dashboard/products', 'rest:GET /products' )
		);
	}

	/**
	 * The list-products answer for trashed or retired products: the same shape as the Dashboard's, with the columns that
	 * are about live products (alerts, places, clicks, opportunities, the tabs' counts) not worked out.
	 *
	 * @param RemovedStatus        $status Trashed or retired.
	 * @param array<string, mixed> $input  What the agent sent.
	 * @return array<string, mixed>
	 * @throws AbilityFailure With 400 when a filter or sort is sent: they only apply to the Dashboard's list.
	 */
	private function removed_page( RemovedStatus $status, array $input ): array {
		foreach ( array( 'search', 'link_type', 'group', 'placements', 'comparison_table', 'post_id', 'orderby', 'order', 'filter' ) as $key ) {
			if ( array_key_exists( $key, $input ) && ! in_array( $input[ $key ], array( '', 0, null ), true ) ) {
				$failure = Errors::invalid_input( __( 'Only page and per_page apply to the trash and retired lists; leave the filters and the sort out.', 'affibloom' ) );
				throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
			}
		}
		$per_page = min( 50, max( 1, (int) ( $input['per_page'] ?? ProductService::PER_PAGE_DEFAULT ) ) );
		$service  = ( $this->products )();
		$page     = $service->list_removed( $status, max( 1, (int) ( $input['page'] ?? 1 ) ), $per_page );
		$items    = array();
		foreach ( $page->items as $product ) {
			$items[] = ProductView::fields( $product, array(), null ) + array(
				'alerts'            => array(
					'kind'  => AlertState::NONE,
					'since' => '',
					'days'  => 0,
				),
				'locations'         => 0,
				'clicks_30d'        => 0,
				'opportunity_count' => 0,
			);
		}

		return array(
			'items'           => $items,
			'total'           => $page->total,
			'page'            => $page->current(),
			'per_page'        => $per_page,
			'pages'           => $page->pages(),
			'library'         => $service->count(),
			'counts'          => array(
				'broken'        => 0,
				'out_of_stock'  => 0,
				'opportunities' => 0,
				'warm_up'       => false,
				'amazon_api'    => false,
			),
			'locations_known' => true,
			'orderby'         => '',
			'order'           => '',
			'filter'          => '',
			'sort_downgraded' => false,
		);
	}

	/**
	 * A list row's schema: the product's fields and the Dashboard's columns.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function row_properties(): array {
		$int  = array( 'type' => 'integer' );
		$text = array( 'type' => 'string' );

		return array_merge(
			array_diff_key( self::output_schema()['properties'], array_flip( array( 'domain', 'old_slugs', 'field_rows', 'variants', 'issue', 'amazon', 'clicks_30d', 'locations_count', 'tracking_offer', 'shortcodes' ) ) ),
			array(
				'alerts'            => array(
					'type'       => 'object',
					'properties' => array(
						'kind'  => $text,
						'since' => $text,
						'days'  => $int,
					),
					'required'   => array( 'kind', 'since', 'days' ),
				),
				'locations'         => $int,
				'clicks_30d'        => $int,
				'opportunity_count' => $int,
			)
		);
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
						'description' => __( 'Part of a post title, of a link\'s text, or of a link\'s address.', 'affibloom' ),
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
					( $this->hidden )()->ids()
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
	 * The update-product ability.
	 */
	private function update_product(): Ability {
		$changes = array_diff_key( ProductsController::field_args(), array( 'groups' => true ) );
		foreach ( self::field_help() as $field => $help ) {
			$changes[ $field ]['description'] = $help;
		}
		// A button is { url, text, new_tab, nofollow } and nothing else.
		$changes['buttons']['items']['additionalProperties'] = false;
		$int = array( 'type' => 'integer' );
		// The screen has no cap; an agent sends at most ten.
		$changes['buttons']['maxItems'] = 10;

		return new Ability(
			'affibloom/update-product',
			__( 'Update a product', 'affibloom' ),
			__( 'Changes a product as the product page\'s Save Changes does, with the same rules. Send the id and only the fields to change: a field you leave out keeps what it has. Lists replace the whole list: features and buttons (with primary_position, which only counts when buttons is sent) are the full list you want, and groups (ids of groups, and names, which become new groups when none has that name) are all the groups the product ends up in, so send groups with empty lists to take it out of all of them. Everything is checked first and nothing is saved when a field is refused (422 with a message for each field). A new link that another product already has is refused with 409 and nothing is saved: the answer names both products as from and to, and repoint-product retires this one in favour of the other. A product named exactly "Amazon" is renamed to the name stored from Amazon first, as opening it in the admin does. A new Amazon link may ask Amazon for the item, and saving an Amazon product (with an ASIN, while the Amazon API is set up) schedules a link check that asks Amazon about it; both spend the day\'s request quota (quota_left_today says what is left). A call with such a link, or any call that changes an Amazon product, is refused with 429 affibloom_quota_low once the day\'s quota is down to the reserve kept for the screens (a product that is not an Amazon product, or any product while the Amazon API is not set up, is not), and every call is refused with 429 affibloom_rate_limited (retry_after seconds) past 30 outside calls a minute; changing the link also schedules a link check. Answers the saved product (as get-product), warnings (for example that a post or page already uses the product\'s permalink, which then opens that post) and quota_left_today. With dry_run: true nothing is saved and nothing is asked of Amazon: it answers valid and, for each refused field, fields (the message), follows no link (a geni.us button is kept as typed), and checks only the fields (not the groups, nor whether the link belongs to another product). An unknown product is a 404.', 'affibloom' ),
			Category::Products,
			new Annotations( false, false, true, true ),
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
					'groups'  => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'description'          => __( 'All the groups the product should be in, replacing its groups now; leave it out to keep them.', 'affibloom' ),
						'properties'           => array(
							'ids'   => array(
								'type'        => 'array',
								'items'       => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'maxItems'    => 50,
								'uniqueItems' => true,
								'description' => __( 'Ids of existing groups.', 'affibloom' ),
							),
							'names' => array(
								'type'        => 'array',
								'items'       => array(
									'type'      => 'string',
									'minLength' => 1,
									'maxLength' => 200,
								),
								'maxItems'    => 50,
								'uniqueItems' => true,
								'description' => __( 'Names of groups; one that does not exist is made.', 'affibloom' ),
							),
						),
					),
					'dry_run' => Schemas::dry_run(),
				) + $changes,
				'required'             => array( 'id' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'dry_run'          => array( 'type' => 'boolean' ),
					'product'          => self::output_schema(),
					'warnings'         => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'quota_left_today' => $int,
					'valid'            => array(
						'type'        => 'boolean',
						'description' => __( 'A dry run only: whether every field would be accepted.', 'affibloom' ),
					),
					'fields'           => array(
						'type'                 => 'object',
						'additionalProperties' => array( 'type' => 'string' ),
						'description'          => __( 'A dry run only: the message for each refused field, by field name.', 'affibloom' ),
					),
				),
				'required'   => array( 'dry_run' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$id = (int) ( $input['id'] ?? 0 );
				try {
					$saved = ( $this->save )()->save( $id, self::fields( $input ), self::group_ids( $input ), self::group_names( $input ) );
				} catch ( DuplicateLink $duplicate ) {
					throw $this->duplicate( $duplicate, $id ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return array(
					'dry_run'          => false,
					'product'          => ( $this->view )()->of( $saved['product'], ( $this->now )() ),
					'warnings'         => array_map( static fn( array $warning ): string => Messages::slug_in_use( $warning['slug'], $warning['type'] ), $saved['warnings'] ),
					'quota_left_today' => ( $this->quota )()->left_today(),
				);
			},
			array(
				'rest:POST /products/(?P<id>\d+)',
				'rest:PUT /products/(?P<id>\d+)',
				'rest:PATCH /products/(?P<id>\d+)',
				'ext:Api::check_product',
				'ext:Api::update_product',
			),
			array(),
			Confirm::Never,
			null,
			'would_remove',
			function ( array $input ): array {
				$refused = ( $this->save )()->check( (int) ( $input['id'] ?? 0 ), self::fields( $input ) );

				return array(
					'valid'  => array() === $refused,
					'fields' => Schemas::map( array_map( array( Messages::class, 'for_reason' ), $refused ) ),
				);
			},
			true,
			false,
			// Refused at the reserve only when the call may spend quota: a link that may ask Amazon, or an Amazon product whose save schedules a link check that asks the product API. Any other edit runs.
			fn( array $input ): bool => ( is_string( $input['url'] ?? null ) && ( $this->products )()->may_spend_quota( $input['url'] ) ) || ( $this->products )()->may_check_amazon( (int) ( $input['id'] ?? 0 ) )
		);
	}

	/**
	 * The create-products ability.
	 */
	private function create_products(): Ability {
		$int = array( 'type' => 'integer' );

		return new Ability(
			'affibloom/create-products',
			__( 'Add products', 'affibloom' ),
			__( 'Adds products as Add A New Link does, with the same rules. Send exactly one of url (a link, or a bare Amazon ASIN, which becomes the product link in the Default Tracking ID\'s store) or search_selections (1 to 10 ASINs from this user\'s last Amazon search, made on the Products screen or with search-amazon; one that is not a result you were shown is a 400 and nothing is added). Neither or both is a 400. A new Amazon link may ask Amazon for the item, which spends the day\'s request quota (quota_left_today says what is left); at the reserve kept for the screens it is refused with 429 affibloom_quota_low, and past 30 outside calls a minute with 429 affibloom_rate_limited (retry_after seconds). A link the site already has makes no new product: duplicate is true and ids holds the existing product, which is saved again so it becomes the most recently changed one (as the screen does; its name changes only when Amazon\'s error-page title was stored as the name, such as "Sorry!"). Several search_selections are added one by one: failed lists each ASIN that was refused with the reason, ids lists the products added or found, and what was added before a refusal stays added (the adds are not atomic). A link that is not a link is a 422 on url. Answers ids, duplicate (url only; always false for search_selections), failed and quota_left_today. Use update-product to change a product afterwards.', 'affibloom' ),
			Category::Products,
			new Annotations( false, false, false, true ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'url'               => array(
						'type'        => 'string',
						'maxLength'   => 2000,
						'description' => __( 'One link, or a bare Amazon ASIN. Leave it out when you send search_selections.', 'affibloom' ),
					),
					'search_selections' => array(
						'type'        => 'array',
						'items'       => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 20,
						),
						'minItems'    => 1,
						'maxItems'    => 10,
						'uniqueItems' => true,
						'description' => __( 'ASINs of results from this user\'s last Amazon search (made on the Products screen, or with search-amazon). Leave it out when you send url.', 'affibloom' ),
					),
				),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'ids'              => array(
						'type'  => 'array',
						'items' => $int,
					),
					'duplicate'        => array( 'type' => 'boolean' ),
					'failed'           => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'asin'   => array( 'type' => 'string' ),
								'reason' => array( 'type' => 'string' ),
							),
							'required'   => array( 'asin', 'reason' ),
						),
					),
					'quota_left_today' => $int,
				),
				'required'   => array( 'ids', 'duplicate', 'failed', 'quota_left_today' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$has_url        = array_key_exists( 'url', $input );
				$has_selections = array_key_exists( 'search_selections', $input );
				if ( $has_url === $has_selections ) {
					throw Errors::invalid_input( __( 'Send exactly one of url or search_selections.', 'affibloom' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}
				$add = ( $this->add )();

				if ( $has_url ) {
					$added = $add->from_url( is_string( $input['url'] ) ? $input['url'] : '' );

					return array(
						'ids'              => array( $added['id'] ),
						'duplicate'        => $added['duplicate'],
						'failed'           => array(),
						'quota_left_today' => ( $this->quota )()->left_today(),
					);
				}

				$asins = array();
				foreach ( is_array( $input['search_selections'] ) ? $input['search_selections'] : array() as $asin ) {
					if ( is_string( $asin ) ) {
						$asins[] = $asin;
					}
				}
				$added = $add->from_selections( get_current_user_id(), $asins );

				return array(
					'ids'              => $added['ids'],
					'duplicate'        => false,
					'failed'           => array_map(
						static fn( array $failure ): array => array(
							'asin'   => $failure['asin'],
							'reason' => 'not_stored' === $failure['reason'] ? __( 'The product could not be saved.', 'affibloom' ) : Messages::for_reason( $failure['reason'] ),
						),
						$added['failed']
					),
					'quota_left_today' => ( $this->quota )()->left_today(),
				);
			},
			array( 'rest:POST /products' ),
			array(),
			Confirm::Never,
			null,
			'would_remove',
			null,
			true
		);
	}

	/**
	 * The start-bulk-add ability.
	 */
	private function start_bulk_add(): Ability {
		$int = array( 'type' => 'integer' );

		return new Ability(
			'affibloom/start-bulk-add',
			__( 'Start a bulk add', 'affibloom' ),
			__( 'Starts a background run that adds up to 10 links, one by one, as the Dashboard\'s Bulk Add does, and answers at once with total (how many links the run has) while the links are added afterwards. Send urls: 1 to 10 links or bare Amazon ASINs, one per item; blank items are ignored, and more than 10 links is refused with a 422 and nothing is started (the screen would silently drop the rest); over 50 items the input schema refuses it with a 400 first, and at the quota reserve the answer is the 429 below before anything else. A line that is not a link counts in the total and is skipped later; a link the site already has makes no new product. Amazon links may ask Amazon for the item, which spends the day\'s request quota; as background work it is refused with a 429 when the day\'s quota is down to the reserve kept for people (quota_left_today says what is left) or when other background jobs fill both of Affibloom\'s slots. Only one run goes at a time: while one is going this is a 409. Follow the run with get-bulk-add-status. With dry_run: true nothing is started or asked of Amazon: it answers total and amazon_links, the number of links that may spend quota: Amazon links, bare ASINs and geni.us links (when Keep geni.us formatting is off); other short links that redirect to Amazon are not counted, and a link the site already has costs none.', 'affibloom' ),
			Category::Products,
			new Annotations( false, false, false, true ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'urls'    => array(
						'type'        => 'array',
						'items'       => array(
							'type'      => 'string',
							'maxLength' => 2000,
						),
						'minItems'    => 1,
						// A wide ceiling for core's check (which would answer 400); the 10-link limit is checked in the ability and answers 422.
						'maxItems'    => 50,
						'description' => __( 'The links or bare ASINs to add, 1 to 10 once blank items are left out.', 'affibloom' ),
					),
					'dry_run' => Schemas::dry_run(),
				),
				'required'             => array( 'urls' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'dry_run'          => array( 'type' => 'boolean' ),
					'total'            => array(
						'type'        => 'integer',
						'description' => __( 'How many links the run has (or would have).', 'affibloom' ),
					),
					'quota_left_today' => $int,
					'amazon_links'     => array(
						'type'        => 'integer',
						'description' => __( 'A dry run only: how many of the links are Amazon links, bare ASINs or geni.us links that may spend request quota.', 'affibloom' ),
					),
				),
				'required'   => array( 'dry_run', 'total', 'quota_left_today' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$total = ( $this->bulk )()->start( self::bulk_lines( $input ) );

				return array(
					'dry_run'          => false,
					'total'            => $total,
					'quota_left_today' => ( $this->quota )()->left_today(),
				);
			},
			array( 'rest:POST /products/bulk', 'cron:affibloom_bulk_add' ),
			array(),
			Confirm::Never,
			null,
			'would_remove',
			function ( array $input ): array {
				$preview = ( $this->bulk )()->preview( self::bulk_lines( $input ) );

				return array(
					'total'            => $preview['total'],
					'amazon_links'     => $preview['amazon_links'],
					'quota_left_today' => ( $this->quota )()->left_today(),
				);
			},
			true,
			true
		);
	}

	/**
	 * The trash-products ability.
	 */
	private function trash_products(): Ability {
		return new Ability(
			'affibloom/trash-products',
			__( 'Trash products', 'affibloom' ),
			__( 'Moves products to the trash, as the Dashboard\'s Delete does: they leave the library and every list, and keep everything stored on them; restore-products undoes it. Send ids (1 to 50) and confirm: true (see the first sentence; without it nothing is changed and the answer is a 400). It is all or nothing: when a post or page still uses any of the products the answer is a 409 that lists those ids in ids, and nothing is trashed. An id that is not a published product (already trashed, retired, another kind of post, or missing) is skipped, so compare trashed with ids. Answers trashed, the ids moved to the trash. delete-product removes one product for good.', 'affibloom' ),
			Category::Products,
			new Annotations( false, true, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'ids'     => Schemas::ids( 50 ) + array( 'description' => __( 'The ids of the products to move to the trash.', 'affibloom' ) ),
					'confirm' => Schemas::confirm(),
				),
				'required'             => array( 'ids' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'trashed' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'integer' ),
						'description' => __( 'The ids moved to the trash, in the order sent.', 'affibloom' ),
					),
				),
				'required'   => array( 'trashed' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				return array( 'trashed' => ( $this->products )()->trash( self::ids( $input ) ) );
			},
			array( 'rest:DELETE /products', 'ext:Api::trash_product' ),
			array(),
			Confirm::Always,
			reversibility: Reversibility::Reversible
		);
	}

	/**
	 * The restore-products ability.
	 */
	private function restore_products(): Ability {
		return new Ability(
			'affibloom/restore-products',
			__( 'Restore products', 'affibloom' ),
			__( 'Brings products back from the trash: they are published again with the address they had and everything stored on them, and appear in list-products. Send ids (1 to 50). It undoes trash-products, so it asks for no confirmation. It acts only on trashed products: any other id is skipped with a reason, "not_a_product" (no such product) or "not_trashed" (it is published or retired, so there is nothing to restore). Answers restored (the ids brought back) and skipped. list-products with status "trash" shows what can be restored. A product deleted for good cannot come back.', 'affibloom' ),
			Category::Products,
			new Annotations( false, false, true, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'ids' => Schemas::ids( 50 ) + array( 'description' => __( 'The ids of the trashed products to bring back.', 'affibloom' ) ),
				),
				'required'             => array( 'ids' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'restored' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'integer' ),
						'description' => __( 'The ids brought back, in the order sent.', 'affibloom' ),
					),
					'skipped'  => array(
						'type'        => 'array',
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'id'     => array( 'type' => 'integer' ),
								'reason' => array(
									'type' => 'string',
									'enum' => array( 'not_a_product', 'not_trashed' ),
								),
							),
							'required'   => array( 'id', 'reason' ),
						),
						'description' => __( 'The ids left as they were, each with why.', 'affibloom' ),
					),
				),
				'required'   => array( 'restored', 'skipped' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				return ( $this->restore )()->restore( self::ids( $input ) );
			},
			array( 'new:restore-products' )
		);
	}

	/**
	 * The delete-product ability.
	 */
	private function delete_product(): Ability {
		return new Ability(
			'affibloom/delete-product',
			__( 'Delete a product for good', 'affibloom' ),
			__( 'Deletes one product permanently, as the product page\'s Delete This Link does, skipping the trash: it also removes the product from every comparison table and deletes its variants, and it cannot be restored (trash-products is the reversible one). Send the product id and confirm: true (see the first sentence; without it nothing is changed and the answer is a 400). Only a published product can be deleted, as on the screen: a trashed or retired one is a 404, and so is an unknown id. A post or page that still uses the product refuses it with a 409 listing it in ids. Answers id and deleted: true.', 'affibloom' ),
			Category::Products,
			new Annotations( false, true, false, false ),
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
					'confirm' => Schemas::confirm(),
				),
				'required'             => array( 'id' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'id'      => array( 'type' => 'integer' ),
					'deleted' => array( 'type' => 'boolean' ),
				),
				'required'   => array( 'id', 'deleted' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$id = (int) ( $input['id'] ?? 0 );
				try {
					( $this->products )()->delete( $id );
				} catch ( ProductInUse | ProductNotFound $known ) {
					// Answered by the Runner's own table (409 with the ids, 404).
					throw $known;
				} catch ( RuntimeException ) {
					// The storage refused: REST's 500, not the generic failure.
					throw Errors::not_deleted(); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return array(
					'id'      => $id,
					'deleted' => true,
				);
			},
			array( 'rest:DELETE /products/(?P<id>\d+)' ),
			array(),
			Confirm::Always,
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The repoint-product ability.
	 */
	private function repoint_product(): Ability {
		return new Ability(
			'affibloom/repoint-product',
			__( 'Retire a product in favour of another', 'affibloom' ),
			__( 'Retires one product in favour of another that already has the link, as "This Product Already Exists" does on the screen (update-product answers 409 with both products when a new link belongs to another one): the product id is retired, its boxes draw the product to instead, and its places and cloaked address keep working; no post is changed. Send id (the product to retire), to (the product that keeps the link) and confirm: true (see the first sentence; without it nothing is changed and the answer is a 400). It is refused with a 400 and nothing changed when the two are the same, either is not a published product, or to has no link of its own. It is also refused with a 400 when two published products share a link: the link belongs to the one with the lower id, so a repoint toward the higher one is refused. Answers retired (the id retired) and to.', 'affibloom' ),
			Category::Products,
			new Annotations( false, true, false, false ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'id'      => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The id of the product to retire.', 'affibloom' ),
					),
					'to'      => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The id of the product that has the link and takes its place.', 'affibloom' ),
					),
					'confirm' => Schemas::confirm(),
				),
				'required'             => array( 'id', 'to' ),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'retired' => array( 'type' => 'integer' ),
					'to'      => array( 'type' => 'integer' ),
				),
				'required'   => array( 'retired', 'to' ),
			),
			Permissions::products(),
			function ( array $input ): array {
				$from    = (int) ( $input['id'] ?? 0 );
				$to      = (int) ( $input['to'] ?? 0 );
				$service = ( $this->products )();
				// The screen sends the link the person typed; here it is the link of the product that keeps it, read as stored
				// (get() would rename a product called "Amazon" before repoint() has made its own checks).
				try {
					$kept = $service->repoint( $from, $to, $service->stored_url( $to ) );
				} catch ( RepointRefused $refused ) {
					$failure = Errors::from( $refused );
					if ( 'repoint_mismatch' !== $refused->reason || null === $failure ) {
						throw $refused;
					}
					// The screen's sentence is about a URL typed there; the agent sent none.
					throw new AbilityFailure( $failure->error_code, __( 'Another product owns the target\'s link, so this repoint cannot be done.', 'affibloom' ), $failure->status, $failure->data ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
				}

				return array(
					'retired' => $from,
					'to'      => (int) $kept->id,
				);
			},
			array( 'rest:POST /products/(?P<id>\d+)/repoint' ),
			array(),
			Confirm::Always,
			reversibility: Reversibility::Permanent
		);
	}

	/**
	 * The ids an ability was sent, as integers.
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 * @return list<int>
	 */
	private static function ids( array $input ): array {
		return array_values( array_map( 'intval', is_array( $input['ids'] ?? null ) ? $input['ids'] : array() ) );
	}

	/**
	 * The links of a bulk add, trimmed and without blank items; more than the 10 a run holds is refused.
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 * @return list<string>
	 * @throws AbilityFailure With 422 when there are more than 10.
	 */
	private static function bulk_lines( array $input ): array {
		$lines = array();
		foreach ( is_array( $input['urls'] ?? null ) ? $input['urls'] : array() as $line ) {
			if ( is_string( $line ) && '' !== trim( $line ) ) {
				$lines[] = trim( $line );
			}
		}
		if ( count( $lines ) > BulkRun::LIMIT ) {
			$failure = Errors::too_many( __( 'A bulk add takes at most 10 links. Send fewer, or start another run once this one is done.', 'affibloom' ) );
			throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the sentence goes into a JSON answer for an agent, never into a page.
		}

		return $lines;
	}

	/**
	 * The product fields an update sends on: the ones the product page saves, without the groups.
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 * @return array<string, mixed>
	 */
	private static function fields( array $input ): array {
		return array_diff_key( array_intersect_key( $input, ProductsController::field_args() ), array( 'groups' => true ) );
	}

	/**
	 * The ids of the groups to store: null when the agent sent no groups.
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 * @return list<int>|null
	 */
	private static function group_ids( array $input ): ?array {
		if ( ! is_array( $input['groups'] ?? null ) ) {
			return null;
		}
		$ids = array();
		foreach ( is_array( $input['groups']['ids'] ?? null ) ? $input['groups']['ids'] : array() as $value ) {
			if ( is_int( $value ) ) {
				$ids[] = $value;
			}
		}

		return $ids;
	}

	/**
	 * The names of the groups to store, which are looked up (or made) as names only, even when they are digits.
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 * @return list<string>
	 */
	private static function group_names( array $input ): array {
		$names = array();
		foreach ( is_array( $input['groups']['names'] ?? null ) ? $input['groups']['names'] : array() as $value ) {
			if ( is_string( $value ) ) {
				$names[] = $value;
			}
		}

		return $names;
	}

	/**
	 * The 409 for a link another product has: the REST answer, with the product being saved as `from` (the exception does not carry it) and what to do next.
	 *
	 * @param DuplicateLink $duplicate The refusal.
	 * @param int           $id        The product being saved.
	 */
	private function duplicate( DuplicateLink $duplicate, int $id ): AbilityFailure {
		$failure = Errors::from( $duplicate ) ?? new AbilityFailure( 'affibloom_duplicate', '', 409 );
		$current = ( $this->lookup )()->find( array( 'id' => $id ) );

		return new AbilityFailure(
			$failure->error_code,
			__( 'This Product Already Exists: another product has this link, so nothing was saved. To retire this product in favour of that one, use repoint-product.', 'affibloom' ),
			$failure->status,
			array(
				'from' => null === $current ? null : self::offer( $current ),
				'to'   => self::offer( $duplicate->other ),
			)
		);
	}

	/**
	 * One side of "This Product Already Exists", as the REST answer gives it but without its admin `page` address: an ability answers with data only.
	 *
	 * @param Product $product A stored product.
	 * @return array{id: int, name: string, url: string}
	 */
	private static function offer( Product $product ): array {
		return array(
			'id'   => (int) $product->id,
			'name' => $product->name,
			'url'  => $product->url->value(),
		);
	}

	/**
	 * What each field of an update means, for the agent.
	 *
	 * @return array<string, string>
	 */
	private static function field_help(): array {
		return array(
			'name'             => __( 'The name; not empty.', 'affibloom' ),
			'url'              => __( "The product's primary link. A link another product has is refused (409).", 'affibloom' ),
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
			'features'         => __( 'The feature bullets, in order; replaces the whole list.', 'affibloom' ),
			'buttons'          => __( 'The buttons after the main one, in order; replaces the whole list. A toggle left out is on.', 'affibloom' ),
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
