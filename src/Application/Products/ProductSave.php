<?php
/**
 * Save Changes on a product, as the product page and the update-product ability do it.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Products;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Domain\Group\Group;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Closure;

/**
 * Save Changes: the product's fields (ProductService::update), then its groups, then the slug-conflict check (F24 R5, N7;
 * Task CL3). The answer carries the product, its groups and the warnings as data; each caller words them (the REST route
 * with the editor's link, the ability with data only). `check` is the read-only preview: it refuses what a save would
 * refuse in the fields, and writes nothing. The Extension API's `update_product` does not come through here: it keeps
 * calling ProductService::update, so its exceptions stay the ones the Migrator catches.
 */
final class ProductSave {

	/**
	 * Builds the service.
	 *
	 * @param ProductService                                             $products  Saves the fields and checks them.
	 * @param GroupService                                               $groups    The product's groups.
	 * @param (Closure(string): ?array{type: string, edit: string})|null $conflicts The post that uses a slug, as its type's name and edit address; null knows none.
	 * @param ProductService|null                                        $offline  The service `check` reads with, built so that it fetches no page (a dry run asks nothing of the web); null uses $products.
	 */
	public function __construct( private ProductService $products, private GroupService $groups, private ?Closure $conflicts = null, private ?ProductService $offline = null ) {}

	/**
	 * Stores the fields sent and the groups, when given.
	 *
	 * @param int                  $id     Product ID.
	 * @param array<string, mixed> $fields Field => value; a field not sent is kept.
	 * @param list<mixed>|null     $groups The groups the product is in: IDs, or names that become groups; null leaves them.
	 * @param list<string>         $names  More groups, strictly by name (an all-digit name is a name, not an ID): found or made. Only counts when $groups is given.
	 * @return array{product: Product, groups: list<Group>, warnings: list<array{slug: string, type: string, edit: string}>}
	 * @throws ProductNotFound  When there is no published product with that ID.
	 * @throws ValidationFailed When a field is refused.
	 * @throws DuplicateLink    When the new Primary URL is another product's.
	 */
	public function save( int $id, array $fields, ?array $groups, array $names = array() ): array {
		$product = $this->products->update( $id, $fields );

		// After the product is stored: a refused save (422, 409) stores no groups either.
		if ( null !== $groups ) {
			$values = array();
			foreach ( $groups as $value ) {
				if ( is_int( $value ) || is_string( $value ) ) {
					$values[] = is_string( $value ) ? sanitize_text_field( $value ) : $value;
				}
			}
			// Names by name only: the IDs they come to are then plain IDs.
			$named = $this->groups->resolve_names( array_map( 'sanitize_text_field', $names ) );
			$this->groups->set_for_product( (int) $product->id, array_merge( $this->groups->resolve( $values ), $named ) );
		}
		$of = $this->groups->for_products( array( (int) $product->id ) );

		// F24 R5, N7 (Task CL3): a post or page with the slug takes its address; the save stands, the caller tells the editor.
		$warnings = array();
		$conflict = ProductType::Amazon === $product->type || null === $this->conflicts ? null : ( $this->conflicts )( $product->slug );
		if ( null !== $conflict ) {
			// Logged under Duplicate Slug Changes (F37 R3; Task TL3, LogHooks).
			do_action( 'affibloom_slug_conflict', (int) $product->id, $product->slug, $conflict['type'] );
			$warnings[] = array(
				'slug' => $product->slug,
				'type' => $conflict['type'],
				'edit' => $conflict['edit'],
			);
		}

		return array(
			'product'  => $product,
			'groups'   => $of[ (int) $product->id ] ?? array(),
			'warnings' => $warnings,
		);
	}

	/**
	 * What a save would refuse in these fields: field => reason code, empty when every field is accepted. It reads only:
	 * no page is fetched, no update, no group change, no hook, and a product named "Amazon" is not renamed.
	 *
	 * @param int                  $id     Product ID.
	 * @param array<string, mixed> $fields Field => value, as a save takes them.
	 * @return array<string, string>
	 * @throws ProductNotFound When there is no published product with that ID.
	 */
	public function check( int $id, array $fields ): array {
		if ( ! $this->products->exists( $id ) ) {
			$failure = new ProductNotFound( (string) $id );
			throw $failure;
		}

		return ( $this->offline ?? $this->products )->check( $fields );
	}
}
