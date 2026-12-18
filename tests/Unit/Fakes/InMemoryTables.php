<?php
namespace Affibloom\Tests\Unit\Fakes;

use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Domain\Table\Table;
use Affibloom\Domain\Table\TablePage;
use Affibloom\Domain\Table\TableRepository;

/**
 * Tables kept in an array, for the Application and Interface tests: the list runs oldest first, a search matches the
 * name without case.
 */
final class InMemoryTables implements TableRepository {
	/** @var array<int, Table> */
	public array $stored = array();

	/** @var int How many times page() was called. */
	public int $page_reads = 0;

	public function page( SearchTerm $term, int $page, int $per_page, bool $newest = false ): TablePage {
		++$this->page_reads;
		$found = array_values(
			array_filter(
				$this->stored,
				static fn( Table $table ): bool => '' === $term->text() || false !== stripos( $table->name, $term->text() )
			)
		);
		if ( $newest ) {
			$found = array_reverse( $found );
		}

		return new TablePage( array_slice( $found, ( $page - 1 ) * $per_page, $per_page ), count( $found ), $page, $per_page );
	}

	public function count(): int {
		return count( $this->stored );
	}

	public function get( int $id ): ?Table {
		return $this->stored[ $id ] ?? null;
	}

	public function save( Table $table ): Table {
		$saved                      = $table->with( array( 'id' => $table->id ?? count( $this->stored ) + 1 ) );
		$this->stored[ $saved->id ] = $saved;

		return $saved;
	}

	public function product_ids(): array {
		return array();
	}

	public function containing( int $product ): array {
		return array_values( array_filter( $this->stored, static fn( Table $table ): bool => $table->has_product( $product ) ) );
	}

	public function delete( int $id ): void {
		unset( $this->stored[ $id ] );
	}

	public function name_taken( string $name ): bool {
		foreach ( $this->stored as $table ) {
			if ( $table->name === $name ) {
				return true;
			}
		}

		return false;
	}
}
