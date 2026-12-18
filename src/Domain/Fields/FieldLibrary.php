<?php
/**
 * Every custom field (F1 Task 14C; F26 Task FL1).
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Domain\Fields;

use Affibloom\Domain\InvalidField;

/**
 * Every custom field: Lasso's nine built-in ones, which live in code with Lasso's IDs, and the ones created here
 * (100 and up). A built-in field's title can be changed (F26 R2, R14); the rename is kept beside the fields created
 * here. Six built-ins (99989-99994) are comparison-table columns: they are listed on the Fields screens but are not
 * offered to a product (F26 D2).
 */
final class FieldLibrary {

	/** The first ID of a field created here, clear of Lasso's built-in ones. */
	private const FIRST_ID = 100;

	/** The highest ID a field may take. A stored ID above it is not trusted, so a bad value cannot push the counter into a float. */
	public const MAX_ID = 2147483647;

	/**
	 * Lasso's built-in fields (`models/class-fields.php` 16-24 and the rows `Fields::create_table` writes): ID, name, kind,
	 * description, whether tables fill it. Field 1's name is this site's, "Primary Rating" (Lasso 369 says "Our Rating").
	 */
	private const BUILT_IN = array(
		array( 1, 'Primary Rating', FieldType::Rating, 'Editor Rating. Position in display is fixed.', false ),
		array( 2, 'Pros', FieldType::Textarea, 'A list of all of the Pros. One per line.', false ),
		array( 3, 'Cons', FieldType::Textarea, 'A list of all of the Cons. One per line.', false ),
		array( 99989, 'Description', FieldType::Editor, 'Add rich text to describe a product.', true ),
		array( 99990, 'Product name', FieldType::ProductName, 'Product name.', true ),
		array( 99991, 'Product Image', FieldType::Image, 'Feature image.', true ),
		array( 99992, 'Primary Button', FieldType::Button, 'Button uses the Primary URL.', true ),
		array( 99993, 'Secondary Button', FieldType::Button, 'Button uses the Secondary URL.', true ),
		array( 99994, 'Price', FieldType::Label, 'Prices automatically update every 24 hours with integrations like Amazon.', true ),
	);

	/**
	 * Whether this is the ID of one of Lasso's nine built-in fields.
	 *
	 * @param int $id The ID.
	 */
	public static function is_built_in( int $id ): bool {
		foreach ( self::BUILT_IN as [ $built_in ] ) {
			if ( $built_in === $id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The fields created here, in creation order.
	 *
	 * @var list<Field>
	 */
	private array $created;

	/**
	 * The titles given to built-in fields, by ID. Only a title that differs from the default is kept.
	 *
	 * @var array<int, string>
	 */
	private array $names;

	/**
	 * The lowest ID a new field may take: a counter that only goes up, so an ID is never given twice, even after its field
	 * is deleted. Null on a site that has not stored one yet.
	 *
	 * @var int|null
	 */
	private ?int $next;

	/**
	 * Builds the library.
	 *
	 * @param list<Field>        $created The fields created here.
	 * @param array<int, string> $names   The built-in fields' own titles, by ID.
	 * @param int|null           $next    The counter, or null when none is stored.
	 */
	private function __construct( array $created, array $names, ?int $next = null ) {
		$this->created = $created;
		$this->names   = $names;
		$this->next    = $next;
	}

	/**
	 * Lasso's nine built-in fields, under their own titles where one was given.
	 *
	 * @param array<int, string> $names The titles given to built-in fields, by ID.
	 * @return list<Field>
	 */
	public static function built_in( array $names = array() ): array {
		$fields = array();
		foreach ( self::BUILT_IN as [ $id, $name, $type, $description, $table_only ] ) {
			$fields[] = new Field( $id, $names[ $id ] ?? $name, $type, $description, true, $table_only );
		}

		return $fields;
	}

	/**
	 * The library from storage. A row that is not a valid field, or that claims a built-in ID or one above MAX_ID, is skipped; so is a
	 * title for a field that is not built in, or that is not a valid title.
	 *
	 * @param array<mixed> $stored Rows as to_array() writes them (the fields created here).
	 * @param array<mixed> $names  The built-in fields' own titles, by ID, as names() writes them.
	 * @param mixed        $next   The stored counter, as next() writes it; anything but an integer is no counter.
	 */
	public static function from_array( array $stored, array $names = array(), mixed $next = null ): self {
		$created = array();
		foreach ( $stored as $row ) {
			$type = is_array( $row ) && is_string( $row['type'] ?? null ) ? FieldType::tryFrom( $row['type'] ) : null;
			$id   = is_array( $row ) && is_int( $row['id'] ?? null ) ? $row['id'] : 0;
			if ( null === $type || $id < self::FIRST_ID || $id > self::MAX_ID ) {
				continue;
			}
			try {
				$created[] = new Field( $id, is_string( $row['name'] ?? null ) ? $row['name'] : '', $type, is_string( $row['description'] ?? null ) ? $row['description'] : '' );
			} catch ( InvalidField ) {
				continue;
			}
		}

		$kept = array();
		foreach ( self::BUILT_IN as [ $id, $default ] ) {
			$name = $names[ $id ] ?? null;
			if ( is_string( $name ) && trim( $name ) !== $default && '' !== trim( $name ) && mb_strlen( trim( $name ) ) <= Field::NAME_MAX ) {
				$kept[ $id ] = trim( $name );
			}
		}

		return new self( $created, $kept, is_int( $next ) && $next >= self::FIRST_ID && $next <= self::MAX_ID ? $next : null );
	}

	/**
	 * The fields created here, as stored.
	 *
	 * @return list<array{id: int, name: string, type: string, description: string}>
	 */
	public function to_array(): array {
		return array_map(
			static fn( Field $field ): array => array(
				'id'          => $field->id,
				'name'        => $field->name,
				'type'        => $field->type->value,
				'description' => $field->description,
			),
			$this->created
		);
	}

	/**
	 * The counter as stored: the lowest ID a new field may take, or null when the site has none yet.
	 */
	public function next(): ?int {
		return $this->next;
	}

	/**
	 * A library whose counter is above this ID, and above every ID created here. The counter only goes up: a lower ID
	 * changes nothing. Used to seed a site that has no counter, from the IDs found in its tables and products.
	 *
	 * @param int $highest The highest field ID found anywhere; one above the ceiling is not an ID, and is ignored.
	 */
	public function with_floor( int $highest ): self {
		$above = $highest > self::MAX_ID ? 0 : $highest + 1;

		return new self( $this->created, $this->names, self::clear_of_built_in( max( $this->next ?? 0, $above, self::FIRST_ID, $this->after_created() ) ) );
	}

	/**
	 * The titles given to built-in fields, as stored.
	 *
	 * @return array<int, string>
	 */
	public function names(): array {
		return $this->names;
	}

	/**
	 * Every field, by ID: the nine built-in ones, then the created ones in creation order (Lasso's list has no ORDER
	 * BY, which comes to the same).
	 *
	 * @return list<Field>
	 */
	public function all(): array {
		return array_merge( self::built_in( $this->names ), $this->created );
	}

	/**
	 * The field with this ID, or null.
	 *
	 * @param int $id The ID.
	 */
	public function find( int $id ): ?Field {
		foreach ( $this->all() as $field ) {
			if ( $field->id === $id ) {
				return $field;
			}
		}
		return null;
	}

	/**
	 * A library with a new field, and that field (Lasso's "Create Field").
	 *
	 * @param string    $name        1-80 characters, trimmed.
	 * @param FieldType $type        The kind of value.
	 * @param string    $description Its description, at most 1,000 characters.
	 * @return array{0: self, 1: Field}
	 * @throws InvalidField When the name or the description breaks its rule, or no ID is left (`fields_exhausted`).
	 */
	public function create( string $name, FieldType $type, string $description ): array {
		$id = self::clear_of_built_in( max( $this->next ?? 0, $this->after_created() ) );
		if ( $id > self::MAX_ID ) {
			throw new InvalidField( 'field', 'fields_exhausted' );
		}
		$field = new Field( $id, trim( $name ), $type, trim( $description ) );

		return array( new self( array_merge( $this->created, array( $field ) ), $this->names, self::clear_of_built_in( $id + 1 ) ), $field );
	}

	/**
	 * The first ID from this one up that is not a built-in field's, so the counter never lands on one.
	 *
	 * @param int $id The ID.
	 */
	private static function clear_of_built_in( int $id ): int {
		while ( self::is_built_in( $id ) ) {
			++$id;
		}

		return $id;
	}

	/**
	 * The ID after the highest created one, and never below the first.
	 */
	private function after_created(): int {
		return array_reduce( $this->created, static fn( int $max, Field $field ): int => max( $max, $field->id + 1 ), self::FIRST_ID );
	}

	/**
	 * A library with a built-in field under another title. The title is the one thing a save changes on a built-in field: its
	 * kind and description are never taken from the request (F26 D4), which fixes Lasso's bug of writing the select's value
	 * into the type (R16). The default title is no rename; another ID is ignored.
	 *
	 * @param int    $id   The built-in field's ID.
	 * @param string $name The new title, 1-80 characters.
	 * @throws InvalidField When the title breaks its rule.
	 */
	public function rename( int $id, string $name ): self {
		foreach ( self::BUILT_IN as [ $built_in, $default ] ) {
			if ( $built_in !== $id ) {
				continue;
			}
			$title = ( new Field( $id, trim( $name ), FieldType::Text, '' ) )->name; // The title's rules, in one place.
			$names = $this->names;
			if ( $title === $default ) {
				unset( $names[ $id ] );
			} else {
				$names[ $id ] = $title;
			}

			return new self( $this->created, $names, $this->next );
		}

		return $this;
	}

	/**
	 * A library with a created field changed: title, kind and description (a changed kind keeps every product's stored
	 * value: values are kept by field, read under the new kind, F26 R17). A built-in or unknown ID changes nothing.
	 *
	 * @param int       $id          The field's ID.
	 * @param string    $name        The new title, 1-80 characters.
	 * @param FieldType $type        The new kind.
	 * @param string    $description The new description, at most 1,000 characters.
	 * @throws InvalidField When the title or the description breaks its rule.
	 */
	public function update( int $id, string $name, FieldType $type, string $description ): self {
		$changed = array();
		foreach ( $this->created as $field ) {
			$changed[] = $field->id === $id ? new Field( $id, trim( $name ), $type, trim( $description ) ) : $field;
		}

		return new self( $changed, $this->names, $this->next );
	}

	/**
	 * A library without a created field. A built-in or unknown ID changes nothing.
	 *
	 * @param int $id The field's ID.
	 */
	public function delete( int $id ): self {
		// A counter that is stored keeps the deleted field's ID behind it, so the ID is never given again.
		return new self( array_values( array_filter( $this->created, static fn( Field $field ): bool => $field->id !== $id ) ), $this->names, null === $this->next ? null : self::clear_of_built_in( max( $this->next, $this->after_created() ) ) );
	}

	/**
	 * One page of fields whose name holds the words typed, in any case, in that order: Lasso's `field_name LIKE %…%` with
	 * each space a wildcard (F26 R8, D11), so "pri rat" finds Primary Rating. `%` and `_` are ordinary characters here.
	 *
	 * @param string    $search        What was typed; '' for every field.
	 * @param int       $page          From 1.
	 * @param int       $per_page      Fields a page.
	 * @param bool      $products_only Leave out the table-only built-ins: the product page's library (R24).
	 * @param list<int> $exclude       Fields left out: those a comparison table has already (F25 R27).
	 */
	public function search( string $search, int $page, int $per_page, bool $products_only = false, array $exclude = array() ): FieldPage {
		$words   = preg_split( '/\s+/', trim( $search ), -1, PREG_SPLIT_NO_EMPTY );
		$words   = false === $words ? array() : $words;
		$matches = array_values(
			array_filter(
				$this->all(),
				static fn( Field $field ): bool => ( ! $products_only || ! $field->table_only ) && ! in_array( $field->id, $exclude, true ) && self::holds( $field->name, $words )
			)
		);
		$pages   = max( 1, (int) ceil( count( $matches ) / max( 1, $per_page ) ) );
		$page    = min( max( 1, $page ), $pages );

		return new FieldPage( array_slice( $matches, ( $page - 1 ) * $per_page, $per_page ), count( $matches ), $page, $pages, $per_page );
	}

	/**
	 * Whether a name holds every word, in order, in any case.
	 *
	 * @param string       $name  The field's name.
	 * @param list<string> $words The words typed.
	 */
	private static function holds( string $name, array $words ): bool {
		$from = 0;
		foreach ( $words as $word ) {
			$at = mb_stripos( $name, $word, $from );
			if ( false === $at ) {
				return false;
			}
			$from = $at + mb_strlen( $word );
		}

		return true;
	}
}
