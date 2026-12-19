<?php
/**
 * Custom field use cases (F1, Task 14C).
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Fields;

use Affibloom\Domain\Fields\Field;
use Affibloom\Domain\Fields\FieldLibrary;
use Affibloom\Domain\Fields\FieldPage;
use Affibloom\Domain\Fields\FieldRepository;
use Affibloom\Domain\Fields\FieldType;
use Affibloom\Domain\Fields\FieldUsageRepository;
use Affibloom\Domain\Fields\ProductField;
use Affibloom\Domain\Fields\ProductFields;
use Affibloom\Domain\InvalidField;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductPage;
use Affibloom\Domain\Product\ProductRepository;
use Closure;

/**
 * Custom field use cases: the library (search, create) and a product's fields (add, save, remove), each stored as
 * it happens, as Lasso's product page does (F1 requirements B6, D3). A product that is not a published product gives
 * null, which the routes answer with 404.
 */
final class FieldsService {

	/** Lasso's library dialog shows ten fields a page (view-js.php: limit 10 outside the tables screen). */
	public const PER_PAGE = 10;

	/**
	 * Builds the service.
	 *
	 * @param FieldRepository      $library  The field definitions.
	 * @param ProductRepository    $products The products, for their fields.
	 * @param FieldUsageRepository $usage    How many products have each field (the Fields list's Usage column).
	 * @param Closure|null         $held     The highest field ID the comparison tables hold, in their groups and stored values: fn(): int. It seeds the counter of a site that has none stored. Null: no tables.
	 * @param Closure|null         $tables_using The comparison tables that show a field: fn( int ): list<array{id: int, title: string}>. A field one of them shows is not deleted. Null: no tables.
	 */
	public function __construct(
		private FieldRepository $library,
		private ProductRepository $products,
		private FieldUsageRepository $usage,
		private ?Closure $held = null,
		private ?Closure $tables_using = null,
	) {}

	/**
	 * The whole library, for drawing a product's fields with their names and types.
	 */
	public function all(): FieldLibrary {
		return $this->library->load();
	}

	/**
	 * One page of the "Add from library" tab: the fields a product can take, which leaves out the six that comparison
	 * tables fill (F26 R24, D2); or a table's (F25 R27, Task T6): every field, those already in the table left out.
	 *
	 * @param string    $search   What was typed.
	 * @param int       $page     From 1.
	 * @param int       $per_page Fields a page (ten; a table's dialog shows six).
	 * @param bool      $table    A table's library.
	 * @param list<int> $exclude  The fields the table has.
	 */
	public function library( string $search, int $page, int $per_page = self::PER_PAGE, bool $table = false, array $exclude = array() ): FieldPage {
		return $this->library->load()->search( $search, $page, $per_page, ! $table, $exclude );
	}

	/**
	 * A field as the product page's dialog shows it.
	 *
	 * @param Field $field The field.
	 * @return array{id: int, name: string, type: string, type_label: string, description: string}
	 */
	public function row( Field $field ): array {
		return array(
			'id'          => $field->id,
			'name'        => $field->name,
			'type'        => $field->type->value,
			'type_label'  => $field->type->label(),
			'description' => $field->description,
		);
	}

	/**
	 * One page of the library as plain data, for an agent: each field as the dialog shows it, with whether it is built in
	 * and how many products have it. The same page library() answers.
	 *
	 * @param string    $search    What was typed.
	 * @param int       $page      From 1.
	 * @param int       $per_page  Fields a page.
	 * @param bool      $for_table A table's library, which includes the table-only fields.
	 * @param list<int> $omit      The fields left out.
	 * @return array{items: list<array{id: int, name: string, type: string, type_label: string, description: string, built_in: bool, usage: int}>, total: int, page: int, per_page: int, pages: int}
	 */
	public function catalog( string $search, int $page, int $per_page, bool $for_table, array $omit ): array {
		$found = $this->library( $search, $page, $per_page, $for_table, $omit );
		$usage = $this->usage->usage();

		return array(
			'items'    => array_map( fn( Field $field ): array => $this->entry( $field, $usage->of( $field->id ) ), $found->items ),
			'total'    => $found->total,
			'page'     => $found->page,
			'per_page' => $found->per_page,
			'pages'    => $found->pages,
		);
	}

	/**
	 * A field and one page of the published products that have it (the Links tab), as plain data; null when there is no such
	 * field. Ten a page; a page past the end answers the last page.
	 *
	 * @param int $id   The field's ID.
	 * @param int $page From 1.
	 * @return array{field: array{id: int, name: string, type: string, type_label: string, description: string, built_in: bool, usage: int}, products: list<array{id: int, name: string, url: string}>, total: int, page: int, per_page: int, pages: int}|null
	 */
	public function detail( int $id, int $page ): ?array {
		$field = $this->get( $id );
		if ( null === $field ) {
			return null;
		}
		$found = $this->products_using( $id, $page );

		return array(
			'field'    => $this->entry( $field, $this->usage_of( $id ) ),
			'products' => array_map(
				static fn( Product $product ): array => array(
					'id'   => (int) $product->id,
					'name' => $product->name,
					'url'  => $product->url->value(),
				),
				$found->items
			),
			'total'    => $found->total,
			'page'     => $found->page,
			'per_page' => $found->per_page,
			'pages'    => $found->pages(),
		);
	}

	/**
	 * A field's row with whether it is built in and how many products have it.
	 *
	 * @param Field $field The field.
	 * @param int   $usage How many products have it.
	 * @return array{id: int, name: string, type: string, type_label: string, description: string, built_in: bool, usage: int}
	 */
	public function entry( Field $field, int $usage ): array {
		return $this->row( $field ) + array(
			'built_in' => $field->built_in,
			'usage'    => $usage,
		);
	}

	/**
	 * One page of the Fields list (F26 R7-R9): every field, searched by name, with how many products have each.
	 *
	 * @param string $search What was typed in "Search Fields".
	 * @param int    $page   From 1.
	 */
	public function list( string $search, int $page ): FieldListing {
		return new FieldListing( $this->library->load()->search( $search, $page, self::PER_PAGE ), $this->usage->usage() );
	}

	/**
	 * "Create Field": a new definition, stored. It is not added to any product: Lasso's dialog then shows the library,
	 * where the editor adds it.
	 *
	 * @param string $name        1-80 characters.
	 * @param string $type        One of FieldType's values.
	 * @param string $description Its description.
	 * @throws InvalidField When the name or the type breaks its rule, or no ID is left (`fields_exhausted`).
	 */
	public function create( string $name, string $type, string $description ): Field {
		$kind = FieldType::tryFrom( $type );
		if ( null === $kind ) {
			throw new InvalidField( 'type', 'invalid_type' );
		}
		[ $library, $field ] = $this->seeded( $this->library->load() )->create( $name, $kind, $description );
		$this->library->save( $library );

		return $field;
	}

	/**
	 * The library with a counter. A site that stores none gets one above every field ID found in the library, the tables (groups
	 * and the values they keep for a field taken out) and the products, so an ID that was ever used is never given again. A
	 * stored counter is trusted, and nothing is read.
	 *
	 * @param FieldLibrary $library The library as stored.
	 */
	private function seeded( FieldLibrary $library ): FieldLibrary {
		if ( null !== $library->next() ) {
			return $library;
		}
		$held = null === $this->held ? 0 : ( $this->held )();

		return $library->with_floor( max( $held, $this->usage->usage()->highest() ) );
	}

	/**
	 * Keeps the counter above an ID a table holds values for, such as one the Extension API stored for a field the library lacks,
	 * so the field that takes that ID later does not inherit the values. A site with no counter stores nothing: its one-time scan
	 * reads the tables, which hold the ID by then. An ID above FieldLibrary::MAX_ID, or a built-in one, changes nothing.
	 *
	 * @param int $highest The highest field ID the tables now hold values for.
	 */
	public function raise_floor( int $highest ): void {
		$library = $this->library->load();
		if ( null === $library->next() || FieldLibrary::is_built_in( $highest ) ) {
			return;
		}
		$raised = $library->with_floor( $highest );
		if ( $raised->next() !== $library->next() ) {
			$this->library->save( $raised );
		}
	}

	/**
	 * One field, or null when there is none (a field's page, F26 R12).
	 *
	 * @param int $id The field's ID.
	 */
	public function get( int $id ): ?Field {
		return $this->library->load()->find( $id );
	}

	/**
	 * How many products have this field, in any status: what the Delete This Field button and rule go by.
	 *
	 * @param int $id The field's ID.
	 */
	public function usage_of( int $id ): int {
		return $this->usage->usage()->of( $id );
	}

	/**
	 * One page of the Links tab (F26 R20, D7): the published products that have the field, by name, ten a page. The total is
	 * what the tab's number shows.
	 *
	 * @param int $id   The field's ID.
	 * @param int $page From 1; a page past the end is the last page.
	 */
	public function products_using( int $id, int $page ): ProductPage {
		$ids   = $this->usage->published_with( $id );
		$pages = max( 1, (int) ceil( count( $ids ) / self::PER_PAGE ) );
		$page  = min( max( 1, $page ), $pages );

		$items = array();
		foreach ( array_slice( $ids, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE ) as $product ) {
			$found = $this->products->get( $product );
			if ( null !== $found ) {
				$items[] = $found;
			}
		}

		return new ProductPage( $items, count( $ids ), $page, self::PER_PAGE );
	}

	/**
	 * Saves a field's Details (F26 R15-R17). A built-in field takes only its title; the kind and the description in the
	 * request are ignored (D4). A created field takes all three, and a changed kind touches no product's value.
	 *
	 * @param int    $id          The field's ID.
	 * @param string $name        The title, 1-80 characters.
	 * @param string $type        One of FieldType's choosable values; ignored for a built-in field.
	 * @param string $description The description; ignored for a built-in field.
	 * @throws FieldNotFound When there is no such field.
	 * @throws InvalidField  When the title, the kind or the description breaks its rule.
	 */
	public function edit( int $id, string $name, string $type, string $description ): Field {
		$field = $this->get( $id );

		return $this->change(
			$id,
			null !== $field && $field->built_in
				? array( 'name' => $name )
				: array(
					'name'        => $name,
					'type'        => $type,
					'description' => $description,
				)
		);
	}

	/**
	 * Changes a field, each key only when sent: a key left out keeps what is stored (the abilities' partial update and the
	 * Extension API's rename). A built-in field takes only its title: a kind or a description sent for it is refused, where
	 * edit() ignores them. A created field's kind must be one a field can be created with.
	 *
	 * @param int                                                       $id      The field's ID.
	 * @param array{name?: string, type?: string, description?: string} $partial What to change.
	 * @throws FieldNotFound When there is no such field.
	 * @throws InvalidField  When a key breaks its rule; nothing is stored.
	 */
	public function change( int $id, array $partial ): Field {
		$library = $this->library->load();
		$field   = $library->find( $id );
		if ( null === $field ) {
			throw new FieldNotFound( 'No such field.' );
		}
		$name = $partial['name'] ?? $field->name;

		if ( $field->built_in ) {
			if ( array_key_exists( 'type', $partial ) ) {
				throw new InvalidField( 'type', 'field_built_in_locked' );
			}
			if ( array_key_exists( 'description', $partial ) ) {
				throw new InvalidField( 'description', 'field_built_in_locked' );
			}
			$library = $library->rename( $id, $name );
		} else {
			$kind = $field->type;
			if ( array_key_exists( 'type', $partial ) ) {
				$kind = FieldType::tryFrom( $partial['type'] );
				if ( null === $kind || ! $kind->is_choosable() ) {
					throw new InvalidField( 'type', 'invalid_type' );
				}
			}
			$library = $library->update( $id, $name, $kind, $partial['description'] ?? $field->description );
		}
		$this->library->save( $library );

		return $library->find( $id ) ?? $field;
	}

	/**
	 * Deletes a field, never a built-in one and never one a product has (F26 R18, D5): the server checks at this moment,
	 * where Lasso's checks nothing. No stored value is left behind to be orphaned.
	 *
	 * @param int $id The field's ID.
	 * @throws FieldNotFound When there is no such field.
	 * @throws FieldBuiltIn  When it is one of the built-in fields.
	 * @throws FieldInUse    When a product has it.
	 * @throws FieldInTables When a comparison table shows it: the column would vanish from the table.
	 */
	public function delete( int $id ): void {
		$library = $this->seeded( $this->library->load() );
		$field   = $library->find( $id );
		if ( null === $field ) {
			throw new FieldNotFound( 'No such field.' );
		}
		if ( $field->built_in ) {
			throw new FieldBuiltIn( 'A built-in field cannot be deleted.' );
		}
		if ( $this->usage->usage()->of( $id ) > 0 ) {
			throw new FieldInUse( 'A product has this field.' );
		}
		$tables = null === $this->tables_using ? array() : ( $this->tables_using )( $id );
		if ( array() !== $tables ) {
			throw new FieldInTables( $tables ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- carries data for the route to answer, never printed.
		}

		$this->library->save( $library->delete( $id ) );
	}

	/**
	 * A product's fields, or null when it is not a published product.
	 *
	 * @param int $product The product's ID.
	 */
	public function fields( int $product ): ?ProductFields {
		return $this->products->fields( $product );
	}

	/**
	 * Adds a field to a product (nothing changes if it has it already).
	 *
	 * @param int $product The product's ID.
	 * @param int $field   The field's ID.
	 * @throws InvalidField When there is no such field.
	 */
	public function attach( int $product, int $field ): ?ProductFields {
		$fields = $this->products->fields( $product );
		if ( null === $fields ) {
			return null;
		}
		$definition = $this->library->load()->find( $field );
		if ( null === $definition ) {
			throw new InvalidField( 'field', 'not_found' );
		}

		return $this->store( $product, $fields->attach( $definition ) );
	}

	/**
	 * Saves a product's fields as the editor left them: order, values and toggles.
	 *
	 * @param int                $product The product's ID.
	 * @param list<ProductField> $rows    The rows, in the order shown.
	 * @throws InvalidField When a value is longer than 1,000 characters; nothing is stored.
	 */
	public function update( int $product, array $rows ): ?ProductFields {
		$fields = $this->products->fields( $product );

		return null === $fields ? null : $this->store( $product, $fields->update( $this->library->load(), $rows ) );
	}

	/**
	 * Makes a product's fields exactly these rows, in this order (the set-product-fields ability): a field the product
	 * lacks is added, one not named is removed, and the others are saved as `update` saves them. Everything is checked
	 * before anything is stored, so a refused list leaves the fields as they were. A field named twice keeps its first row.
	 *
	 * @param int                $product The product's ID.
	 * @param list<ProductField> $rows    The rows, in the order wanted.
	 * @throws InvalidField When a field does not exist, or a value is longer than 1,000 characters; nothing is stored.
	 */
	public function replace( int $product, array $rows ): ?ProductFields {
		$fields = $this->products->fields( $product );
		if ( null === $fields ) {
			return null;
		}
		$library = $this->library->load();
		foreach ( $rows as $row ) {
			$definition = $library->find( $row->field_id );
			if ( null === $definition ) {
				throw new InvalidField( 'field', 'not_found' );
			}
			$fields = $fields->attach( $definition );
		}

		return $this->store( $product, $fields->update( $library, $rows ) );
	}

	/**
	 * Removes a field from a product.
	 *
	 * @param int $product The product's ID.
	 * @param int $field   The field's ID.
	 */
	public function detach( int $product, int $field ): ?ProductFields {
		$fields = $this->products->fields( $product );

		return null === $fields ? null : $this->store( $product, $fields->detach( $field ) );
	}

	/**
	 * Stores a product's fields; returns them.
	 *
	 * @param int           $product The product's ID.
	 * @param ProductFields $fields  Its fields.
	 */
	private function store( int $product, ProductFields $fields ): ProductFields {
		$this->products->save_fields( $product, $fields );

		return $fields;
	}
}
