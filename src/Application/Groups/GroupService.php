<?php
/**
 * Group use cases (F23).
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Groups;

use Affibloom\Application\Products\ProductNotFound;
use Affibloom\Domain\Group\Group;
use Affibloom\Domain\Group\GroupOrder;
use Affibloom\Domain\Group\GroupPage;
use Affibloom\Domain\Group\GroupRepository;
use Affibloom\Domain\InvalidField;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Domain\Product\SearchTerm;

/**
 * Group use cases: the list, a group's details, its products and their order, and the groups of a product.
 */
final class GroupService {

	/** Lasso's page size for the Groups list (`lasso_get_groups`). */
	public const PER_PAGE = 10;

	/** The characters a name may take as stored: the term name column is varchar(200). */
	public const NAME_MAX = 200;

	/** The group taxonomy, the second argument core gives the `pre_term_name` filters. */
	private const TAXONOMY = 'affibloom_group';

	/**
	 * Builds the service.
	 *
	 * @param GroupRepository   $groups   Where groups are kept.
	 * @param ProductRepository $products Where products are kept: a group's members are shown as products.
	 */
	public function __construct( private GroupRepository $groups, private ProductRepository $products ) {}

	/**
	 * One page of the list, newest first, searched by name with spaces as wildcards (R2).
	 *
	 * @param SearchTerm $term     What was typed in "Search Groups".
	 * @param int        $page     Page number, from 1.
	 * @param int        $per_page Groups a page: the screen's ten, the editor's "Choose a Group" five (F4 R17).
	 */
	public function list( SearchTerm $term, int $page, int $per_page = self::PER_PAGE ): GroupPage {
		return $this->groups->page( $term, max( 1, $page ), max( 1, $per_page ) );
	}

	/**
	 * One page of the list as plain data, for an agent: the groups with their slug, description and published count,
	 * names decoded as the editor's "Choose a Group" prints them (a term's name is stored with "&" as "&amp;").
	 *
	 * @param SearchTerm $term     What was typed in "Search Groups".
	 * @param int        $page     Page number, from 1.
	 * @param int        $per_page Groups a page.
	 * @return array{items: list<array{id: int, name: string, slug: string, description: string, count: int}>, total: int, page: int, per_page: int, pages: int}
	 */
	public function listing( SearchTerm $term, int $page, int $per_page = self::PER_PAGE ): array {
		$groups = $this->list( $term, $page, $per_page );

		return array(
			'items'    => array_map( self::row( ... ), $groups->items ),
			'total'    => $groups->total,
			'page'     => $groups->current(),
			'per_page' => $groups->per_page,
			'pages'    => $groups->pages(),
		);
	}

	/**
	 * A group and one page of its published products in display order, ten a page, as plain data; null when there is
	 * no such group. A page past the end answers the last page.
	 *
	 * @param int $id   The group's ID.
	 * @param int $page Page number, from 1.
	 * @return array{group: array{id: int, name: string, slug: string, description: string, count: int}, products: list<array{id: int, name: string, url: string, image_url: string, position: int}>, total: int, page: int, per_page: int, pages: int}|null
	 */
	public function detail( int $id, int $page ): ?array {
		$group = $this->get( $id );
		if ( null === $group ) {
			return null;
		}
		$ids      = $this->ordered( $id );
		$total    = count( $ids );
		$pages    = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page     = max( 1, min( $page, $pages ) );
		$offset   = ( $page - 1 ) * self::PER_PAGE;
		$shown    = array_slice( $ids, $offset, self::PER_PAGE );
		$products = array();

		$this->products->prime( $shown );
		foreach ( $shown as $index => $product_id ) {
			$product = $this->products->get( $product_id );
			if ( null !== $product ) {
				$products[] = array(
					'id'        => $product_id,
					'name'      => $product->name,
					'url'       => $product->url->value(),
					'image_url' => $product->image_url,
					'position'  => $offset + $index + 1,
				);
			}
		}

		return array(
			'group'    => self::row( $group ),
			'products' => $products,
			'total'    => $total,
			'page'     => $page,
			'per_page' => self::PER_PAGE,
			'pages'    => $pages,
		);
	}

	/**
	 * A group as an agent reads it, its name decoded.
	 *
	 * @param Group $group The group.
	 * @return array{id: int, name: string, slug: string, description: string, count: int}
	 */
	public static function row( Group $group ): array {
		return array(
			'id'          => $group->id,
			'name'        => wp_specialchars_decode( $group->name, ENT_QUOTES ),
			'slug'        => $group->slug,
			'description' => $group->description,
			'count'       => $group->count,
		);
	}

	/**
	 * The ID of the group with this slug, or null: a typed `[affibloom type="grid" group="…"]` in the editor's shortcode
	 * box (F4 R7, Task 24C), whose block keeps the group's ID.
	 *
	 * @param string $slug The group's slug.
	 */
	public function id_by_slug( string $slug ): ?int {
		return '' === trim( $slug ) ? null : $this->groups->find_id_by_slug( trim( $slug ) );
	}

	/**
	 * Every group by name, for the picker.
	 *
	 * @return list<Group>
	 */
	public function all(): array {
		return $this->groups->all();
	}

	/**
	 * One group with its published products counted, or null when there is none.
	 *
	 * @param int $id The group's ID.
	 */
	public function get( int $id ): ?Group {
		$group = $id > 0 ? $this->groups->find( $id ) : null;
		if ( null === $group ) {
			return null;
		}

		return new Group( $group->id, $group->name, $group->slug, $group->description, count( $this->groups->member_ids( $id ) ) );
	}

	/**
	 * The Group filter to use for a value that came from an address or a saved view: all groups (0) and "Not in Groups"
	 * (-1) as they are, a group's ID only while the group exists, else all groups (F23 edge case 5).
	 *
	 * @param int $value The asked-for filter.
	 */
	public function choose_filter( int $value ): int {
		if ( $value <= 0 ) {
			return $value < 0 ? -1 : 0;
		}

		return null === $this->groups->find( $value ) ? 0 : $value;
	}

	/**
	 * Makes a group (R7). The name is required and may not repeat (D3); the description may be empty.
	 *
	 * @param string $name        The name as typed; surrounding space is dropped.
	 * @param string $description The description as typed.
	 * @throws InvalidField With "group_name_required", "group_name_too_long" or "group_name_taken" on the field "name".
	 */
	public function create( string $name, string $description ): Group {
		$name = $this->checked_name( $name, 0 );

		$group = $this->groups->create( $name, trim( $description ) );
		if ( null === $group ) {
			// Storage refused a name the check let through (WordPress also compares slugs): the same sentence.
			throw new InvalidField( 'name', 'group_name_taken' );
		}

		return $group;
	}

	/**
	 * Changes a group's name and description; the slug is kept (R7).
	 *
	 * @param int    $id          The group's ID.
	 * @param string $name        The name as typed.
	 * @param string $description The description as typed.
	 * @throws GroupNotFound When there is no such group.
	 * @throws InvalidField  As create().
	 */
	public function update( int $id, string $name, string $description ): Group {
		if ( null === $this->groups->find( $id ) ) {
			throw new GroupNotFound( 'No such group.' );
		}
		$name = $this->checked_name( $name, $id );

		$group = $this->groups->update( $id, $name, trim( $description ) );
		if ( null === $group ) {
			throw new InvalidField( 'name', 'group_name_taken' );
		}

		return $group;
	}

	/**
	 * Changes a group's name and description, each only when sent: a key left out keeps what is stored; the slug is kept.
	 *
	 * @param int                                        $id      The group's ID.
	 * @param array{name?: string, description?: string} $partial What to change.
	 * @throws GroupNotFound When there is no such group; a name create() would refuse is refused as it does (InvalidField).
	 */
	public function change( int $id, array $partial ): Group {
		$stored = $this->groups->find( $id );
		if ( null === $stored ) {
			throw new GroupNotFound( 'No such group.' );
		}

		return $this->update( $id, $partial['name'] ?? $stored->name, $partial['description'] ?? $stored->description );
	}

	/**
	 * Deletes a group, never one that has products (R8, D4): the server checks the published products at this moment.
	 *
	 * @param int $id The group's ID.
	 * @throws GroupNotFound When there is no such group.
	 * @throws GroupInUse    When it has published products.
	 */
	public function delete( int $id ): void {
		if ( null === $this->groups->find( $id ) ) {
			throw new GroupNotFound( 'No such group.' );
		}
		if ( array() !== $this->groups->member_ids( $id ) ) {
			throw new GroupInUse( 'The group has products.' );
		}
		$this->groups->delete( $id );
	}

	/**
	 * A group's products in the group's order (D12).
	 *
	 * @param int $id The group's ID.
	 * @return list<Product>
	 */
	public function members( int $id ): array {
		$products = array();
		foreach ( $this->ordered( $id ) as $product_id ) {
			$product = $this->products->get( $product_id );
			if ( null !== $product ) {
				$products[] = $product;
			}
		}

		return $products;
	}

	/**
	 * The products a group display shows (F30 R6, R15; D2): the group's published products in its order, or newest
	 * first (by ID, Lasso's `p.ID DESC`), the first `limit` of them; none for an unknown group.
	 *
	 * @param string   $slug   The group's slug.
	 * @param int|null $limit  How many; null all.
	 * @param bool     $latest Newest first.
	 * @return list<Product>
	 */
	public function shown( string $slug, ?int $limit, bool $latest ): array {
		$id = $this->groups->find_id_by_slug( $slug );
		if ( null === $id ) {
			return array();
		}
		$products = $this->members( $id );
		if ( $latest ) {
			usort( $products, static fn( Product $a, Product $b ): int => (int) $b->id <=> (int) $a->id );
		}

		return null === $limit ? $products : array_slice( $products, 0, $limit );
	}

	/**
	 * Whether a product is in a group.
	 *
	 * @param int $id      The group's ID.
	 * @param int $product The product's ID.
	 */
	public function has_member( int $id, int $product ): bool {
		return in_array( $product, $this->groups->member_ids( $id ), true );
	}

	/**
	 * Puts a product in a group, last (R20).
	 *
	 * @param int $id      The group's ID.
	 * @param int $product The product's ID.
	 * @return Product The product, for its row.
	 * @throws GroupNotFound  When there is no such group, or no published product.
	 * @throws AlreadyInGroup When it is already in the group.
	 */
	public function add( int $id, int $product ): Product {
		$found = $this->products->get( $product );
		if ( null === $this->groups->find( $id ) || null === $found ) {
			throw new GroupNotFound( 'No such group or product.' );
		}
		if ( $this->has_member( $id, $product ) ) {
			throw new AlreadyInGroup( 'Link already exists.' );
		}
		$this->groups->add_to_groups( array( $product ), array( $id ) );
		$this->place_last( $id, $product );

		return $found;
	}

	/**
	 * Takes products out of a group; the products stay (R18, D6).
	 *
	 * @param int       $id       The group's ID.
	 * @param list<int> $products Product IDs.
	 * @throws GroupNotFound When there is no such group.
	 */
	public function remove( int $id, array $products ): void {
		if ( null === $this->groups->find( $id ) ) {
			throw new GroupNotFound( 'No such group.' );
		}
		$this->groups->remove_from_group( $id, $products );
		$order = $this->groups->saved_order( $id );
		foreach ( $products as $product ) {
			$order = GroupOrder::without( $order, $product );
		}
		$this->groups->save_order( $id, $order );
	}

	/**
	 * Puts these published products in the group, in this order, and takes out the published members left out; all or
	 * nothing: every product is checked before anything changes. A product listed twice counts once.
	 *
	 * @param int       $id       The group's ID.
	 * @param list<int> $products Product IDs, in order.
	 * @return list<int> The group's published members, in the order now stored.
	 * @throws GroupNotFound   When there is no such group.
	 * @throws ProductNotFound When a product is not published.
	 */
	public function set_members( int $id, array $products ): array {
		if ( null === $this->groups->find( $id ) ) {
			throw new GroupNotFound( 'No such group.' );
		}
		$products = array_values( array_unique( array_map( 'intval', $products ) ) );
		if ( ! $this->all_published( $products ) ) {
			throw new ProductNotFound( 'No published product.' );
		}
		$current = $this->groups->member_ids( $id );
		$leaving = array_values( array_diff( $current, $products ) );
		$joining = array_values( array_diff( $products, $current ) );
		if ( array() !== $leaving ) {
			$this->groups->remove_from_group( $id, $leaving );
		}
		if ( array() !== $joining ) {
			$this->groups->add_to_groups( $joining, array( $id ) );
		}
		$this->groups->save_order( $id, $products );

		return $products;
	}

	/**
	 * Puts published products in a group, last, in the order sent; the ones already in it are named, not refused. All or
	 * nothing: the group and every product are checked before anything changes.
	 *
	 * @param int       $id       The group's ID.
	 * @param list<int> $products Product IDs.
	 * @return array{added: list<int>, already: list<int>}
	 * @throws GroupNotFound   When there is no such group.
	 * @throws ProductNotFound When a product is not published.
	 */
	public function add_all( int $id, array $products ): array {
		if ( null === $this->groups->find( $id ) ) {
			throw new GroupNotFound( 'No such group.' );
		}
		$products = array_values( array_unique( array_map( 'intval', $products ) ) );
		if ( ! $this->all_published( $products ) ) {
			throw new ProductNotFound( 'No published product.' );
		}
		$added   = array();
		$already = array();
		foreach ( $products as $product ) {
			if ( $this->has_member( $id, $product ) ) {
				$already[] = $product;
				continue;
			}
			// Written without add()'s own checks: the group and every product were checked above, so a product
			// trashed meanwhile cannot leave the call half done.
			$this->groups->add_to_groups( array( $product ), array( $id ) );
			$this->place_last( $id, $product );
			$added[] = $product;
		}

		return array(
			'added'   => $added,
			'already' => $already,
		);
	}

	/**
	 * Takes products out of a group and names the ones that were in it; the products stay, and an ID that is no member is
	 * ignored.
	 *
	 * @param int       $id       The group's ID.
	 * @param list<int> $products Product IDs.
	 * @return list<int> The products that were members, in the order sent.
	 * @throws GroupNotFound When there is no such group.
	 */
	public function remove_members( int $id, array $products ): array {
		if ( null === $this->groups->find( $id ) ) {
			throw new GroupNotFound( 'No such group.' );
		}
		$members = $this->groups->member_ids( $id );
		$removed = array_values( array_filter( array_unique( array_map( 'intval', $products ) ), static fn( int $product ): bool => in_array( $product, $members, true ) ) );
		$this->remove( $id, $removed );

		return $removed;
	}

	/**
	 * Adds products to groups named by ID and by name, kept apart (a name of digits stays a name), and keeps the groups they
	 * have. All or nothing: every group ID and product is checked before a group is made or anything changes.
	 *
	 * @param list<int>    $products  Product IDs.
	 * @param list<int>    $group_ids IDs of groups that exist.
	 * @param list<string> $names     Group names: the group of that name, or a new one.
	 * @return array{groups: list<int>, updated: int} The groups the products joined (new ones included), and how many products were given.
	 * @throws GroupNotFound   When a group ID is no group.
	 * @throws ProductNotFound When a product is not published.
	 * @throws NoGroupToAddTo  When no group ID was sent and every name is blank or refused; a new name too long once stored is refused as create() does (InvalidField).
	 */
	public function add_to_groups( array $products, array $group_ids, array $names ): array {
		$group_ids = array_values( array_unique( array_map( 'intval', $group_ids ) ) );
		$products  = array_values( array_unique( array_map( 'intval', $products ) ) );
		foreach ( $group_ids as $group ) {
			if ( null === $this->groups->find( $group ) ) {
				throw new GroupNotFound( 'No such group.' );
			}
		}
		if ( ! $this->all_published( $products ) ) {
			throw new ProductNotFound( 'No published product.' );
		}
		foreach ( $names as $name ) {
			$this->check_length( trim( $name ) );
		}
		$resolved = array() === $names ? array() : $this->resolve_names( $names );
		$groups   = array_values( array_unique( array_merge( $group_ids, $resolved ) ) );
		if ( array() === $groups ) {
			throw new NoGroupToAddTo( 'No group to add the products to.' );
		}

		return array(
			'groups'  => $groups,
			'updated' => $this->append( $products, $groups ),
		);
	}

	/**
	 * Stores the order the editor made by dragging or with the Move buttons (R19, D7): the members, ranked by the list
	 * sent, so an ID that is not a member is ignored and a member left out comes last.
	 *
	 * @param int       $id  The group's ID.
	 * @param list<int> $ids Product IDs in the new order.
	 * @throws GroupNotFound When there is no such group.
	 */
	public function reorder( int $id, array $ids ): void {
		if ( null === $this->groups->find( $id ) ) {
			throw new GroupNotFound( 'No such group.' );
		}
		$this->groups->save_order( $id, GroupOrder::rank( $this->groups->member_ids( $id ), $ids ) );
	}

	/**
	 * Turns what the picker sent into group IDs (R14): a whole number is a group that exists, a name finds the group of
	 * that name or makes one. A group that does not exist, or a name WordPress refuses, is left out (edge case 4).
	 *
	 * @param list<int|string> $values Group IDs and names.
	 * @return list<int>
	 */
	public function resolve( array $values ): array {
		$ids = array();
		foreach ( $values as $value ) {
			$id = $this->resolve_one( $value );
			if ( null !== $id && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * Turns names into group IDs, strictly as names: the group of that name, or a new one. A name of digits is a name, not
	 * a group ID (unlike resolve()). A name WordPress refuses is left out.
	 *
	 * @param list<string> $names Group names.
	 * @return list<int>
	 */
	public function resolve_names( array $names ): array {
		$ids = array();
		foreach ( $names as $name ) {
			$id = $this->resolve_name( $name );
			if ( null !== $id && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * Makes a product's groups exactly these (R14): new ones are joined last, dropped ones leave their order.
	 *
	 * @param int              $product The product's ID.
	 * @param list<int|string> $values  Group IDs and names.
	 */
	public function set_for_product( int $product, array $values ): void {
		$ids    = $this->resolve( $values );
		$before = array_map( static fn( Group $group ): int => $group->id, $this->groups->groups_of( array( $product ) )[ $product ] ?? array() );

		$this->groups->set_groups( $product, $ids );
		foreach ( array_diff( $ids, $before ) as $joined ) {
			$this->place_last( $joined, $product );
		}
		foreach ( array_diff( $before, $ids ) as $left ) {
			$this->groups->save_order( $left, GroupOrder::without( $this->groups->saved_order( $left ), $product ) );
		}
	}

	/**
	 * Adds products to groups and keeps the ones they have (R23).
	 *
	 * @param list<int>        $products Product IDs.
	 * @param list<int|string> $values   Group IDs and names.
	 * @return int How many products were given.
	 */
	public function append( array $products, array $values ): int {
		$ids      = $this->resolve( $values );
		$existing = $this->groups->groups_of( $products );
		$given    = 0;
		foreach ( $products as $product ) {
			if ( null === $this->products->get( $product ) ) {
				continue;
			}
			$before = array_map( static fn( Group $group ): int => $group->id, $existing[ $product ] ?? array() );
			$this->groups->add_to_groups( array( $product ), $ids );
			foreach ( array_diff( $ids, $before ) as $joined ) {
				$this->place_last( $joined, $product );
			}
			++$given;
		}

		return $given;
	}

	/**
	 * The groups of each product on a page, by name, in one query (R16).
	 *
	 * @param list<int> $products Product IDs.
	 * @return array<int, list<Group>>
	 */
	public function for_products( array $products ): array {
		return array() === $products ? array() : $this->groups->groups_of( $products );
	}

	/**
	 * Whether every product is published.
	 *
	 * @param list<int> $products Product IDs.
	 */
	private function all_published( array $products ): bool {
		foreach ( $products as $product ) {
			if ( null === $this->products->get( $product ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A group's published members in display order.
	 *
	 * @param int $id The group's ID.
	 * @return list<int>
	 */
	private function ordered( int $id ): array {
		return GroupOrder::rank( $this->groups->member_ids( $id ), $this->groups->saved_order( $id ) );
	}

	/**
	 * Stores the order with the product last: the members as they were, then the product.
	 *
	 * @param int $id      The group's ID.
	 * @param int $product The product that has just joined.
	 */
	private function place_last( int $id, int $product ): void {
		$others = array_values( array_diff( $this->groups->member_ids( $id ), array( $product ) ) );
		$this->groups->save_order( $id, GroupOrder::append( GroupOrder::rank( $others, $this->groups->saved_order( $id ) ), $product ) );
	}

	/**
	 * A group's ID for one picker value, or null.
	 *
	 * @param int|string $value An ID or a name.
	 */
	private function resolve_one( int|string $value ): ?int {
		if ( is_int( $value ) || ctype_digit( $value ) ) {
			$found = $this->groups->find( (int) $value );
			if ( null !== $found ) {
				return $found->id;
			}
			if ( is_int( $value ) ) {
				return null;
			}
		}

		return $this->resolve_name( (string) $value );
	}

	/**
	 * The ID of the group with this name, made when there is none; null for an empty name or one WordPress refuses.
	 *
	 * @param string $name A group name, as typed.
	 */
	private function resolve_name( string $name ): ?int {
		$name = trim( $name );
		if ( '' === $name ) {
			return null;
		}
		$id = $this->groups->find_id_by_name( $name );
		if ( null !== $id ) {
			return $id;
		}
		$made = $this->groups->create( $name, '' );

		return null === $made ? null : $made->id;
	}

	/**
	 * The name as stored: trimmed, present and not another group's.
	 *
	 * @param string $name   The name as typed.
	 * @param int    $except The group being renamed; 0 for a new one.
	 * @throws InvalidField With "group_name_required", "group_name_too_long" or "group_name_taken".
	 */
	private function checked_name( string $name, int $except ): string {
		$name = trim( $name );
		if ( '' === $name ) {
			throw new InvalidField( 'name', 'group_name_required' );
		}
		$this->check_length( $name );
		if ( $this->groups->name_taken( $name, $except ) ) {
			throw new InvalidField( 'name', 'group_name_taken' );
		}

		return $name;
	}

	/**
	 * Refuses a name that would not fit once stored. Core stores the name after its `pre_term_name` filters, which turn "&"
	 * into "&amp;" and "<" into "&lt;", so a name within the limit as typed can be longer as stored, and the insert
	 * would then fail as if the name were taken.
	 *
	 * @param string $name The name, trimmed.
	 * @throws InvalidField With "group_name_too_long" on the field "name".
	 */
	private function check_length( string $name ): void {
		$stored = apply_filters( 'pre_term_name', $name, self::TAXONOMY ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, applied to see what core will store.
		if ( mb_strlen( is_string( $stored ) ? $stored : $name ) > self::NAME_MAX ) {
			throw new InvalidField( 'name', 'group_name_too_long' );
		}
	}
}
