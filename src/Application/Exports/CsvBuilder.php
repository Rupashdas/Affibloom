<?php
/**
 * The library's products as CSV rows, and the CSV writer every export shares.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Exports;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Export\SpreadsheetCell;
use Affibloom\Domain\Group\Group;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\SearchTerm;
use Closure;
use Generator;

/**
 * What the products export (Task 38; F37 N1) and the export-data ability (Phase A, Task AG18) share: every published
 * product with every field, the columns being the product resource's keys in its order; switches are 1 or 0, lists
 * JSON, every cell guarded against spreadsheet formulas. Also the one writer of CSV text (RFC 4180, as fputcsv() writes
 * it) used by the REST downloads and the ability.
 */
final class CsvBuilder {

	/** Products read per page by the download. */
	private const PAGE = 100;

	/**
	 * Builds the builder.
	 *
	 * @param ProductService                                      $products The library.
	 * @param GroupService                                        $groups   Each product's groups, one query per page.
	 * @param Closure(Product, list<Group>): array<string, mixed> $full     A product's fields, as the REST API gives them.
	 */
	public function __construct( private ProductService $products, private GroupService $groups, private Closure $full ) {}

	/**
	 * The header row, then one row per product, every product, a hundred at a time.
	 *
	 * @return Generator<int, list<string>>
	 */
	public function product_rows(): Generator {
		$header = null;
		$page   = 1;
		do {
			$list = $this->products->list( SearchTerm::from_input( '' ), LinkKind::All, $page, self::PAGE );
			foreach ( $this->values( $list->items ) as $values ) {
				if ( null === $header ) {
					$header = array_keys( $values );
					yield $header;
				}
				yield array_map( array( self::class, 'cell' ), array_values( $values ) );
			}
			++$page;
		} while ( $page <= $list->pages() );
	}

	/**
	 * One page of products with every field, as stored (switches and lists as they are, nothing guarded).
	 *
	 * @param int $page     The page, from 1.
	 * @param int $per_page Products a page.
	 * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int, pages: int}
	 */
	public function product_page( int $page, int $per_page ): array {
		$list = $this->products->list( SearchTerm::from_input( '' ), LinkKind::All, max( 1, $page ), max( 1, $per_page ) );

		return array(
			'items'    => $this->values( $list->items ),
			'total'    => $list->total,
			'page'     => $list->page,
			'per_page' => $list->per_page,
			'pages'    => $list->pages(),
		);
	}

	/**
	 * One field as a CSV cell.
	 *
	 * @param mixed $value The field.
	 */
	public static function cell( mixed $value ): string {
		$text = match ( true ) {
			is_bool( $value )  => $value ? '1' : '0',
			is_array( $value ) => (string) wp_json_encode( $value ),
			null === $value    => '',
			default            => (string) $value,
		};

		return SpreadsheetCell::guard( $text );
	}

	/**
	 * The rows as CSV text.
	 *
	 * @param iterable<list<string>> $rows The header row first, then the data; the cells already guarded.
	 */
	public static function csv( iterable $rows ): string {
		$csv = '';
		foreach ( $rows as $row ) {
			$csv .= self::row( $row );
		}

		return $csv;
	}

	/**
	 * One CSV row, as RFC 4180 and as PHP's own fputcsv() writes it: a cell holding a comma, a semicolon (some
	 * spreadsheets' separator), a double quote, a space, a tab or a line break is wrapped in double quotes and its own quotes doubled; every row ends in a newline. Kept here,
	 * rather than fputcsv() over a stream, so the file needs no stream handle.
	 *
	 * @param list<string> $row The cells.
	 */
	public static function row( array $row ): string {
		$cells = array();
		foreach ( $row as $cell ) {
			$cells[] = 1 === preg_match( '/[",;\t\r\n ]/', $cell ) ? '"' . str_replace( '"', '""', $cell ) . '"' : $cell;
		}

		return implode( ',', $cells ) . "\n";
	}

	/**
	 * Each product's fields.
	 *
	 * @param list<Product> $items The products.
	 * @return list<array<string, mixed>>
	 */
	private function values( array $items ): array {
		$groups = $this->groups->for_products( array_map( static fn( Product $product ): int => (int) $product->id, $items ) );

		return array_map( fn( Product $product ): array => ( $this->full )( $product, $groups[ (int) $product->id ] ?? array() ), $items );
	}
}
