<?php
/**
 * The broken and out-of-stock lists as a WP All Import CSV.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\LinkHealth;

use Affibloom\Application\Dashboard\DashboardFilters;
use Affibloom\Application\Fields\FieldsService;
use Affibloom\Domain\Export\SpreadsheetCell;
use Affibloom\Domain\Fields\FieldLibrary;
use Affibloom\Domain\LinkHealth\AlertListing;
use Affibloom\Domain\LinkHealth\IssueType;
use Affibloom\Domain\LinkHealth\LinkIssue;
use Affibloom\Domain\LinkHealth\LinkIssueRepository;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Domain\Product\ListOrder;
use Affibloom\Domain\Product\Placement;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Domain\Product\TableFilter;
use Closure;
use Generator;

/**
 * Lasso's "Export CSV" of the broken and out-of-stock views (F11 R28, D18; class-wp-all-import-csv-export.php): its 24
 * columns in its order for WP All Import, filled from Affibloom's products in the list's order, read 100 at a time. The
 * three columns Lasso named after itself are `fields`, `custom_redirect` and `custom_thumbnail` (no Lasso names in
 * Affibloom, deviation 149). `fields` is each custom field as `type >> name >> value`, joined by `||`;
 * switches are 0 or 1; a cell a spreadsheet would run as a formula gets a leading tab (Lasso's guard). Task 38 reuses it.
 */
final class IssueLinksExport {

	/** Lasso's columns, in its order. */
	public const COLUMNS = array( 'title', 'slug', 'categories', 'fields', 'custom_redirect', 'custom_thumbnail', 'buy_btn_text', 'open_new_tab', 'enable_nofollow', 'second_btn_url', 'second_btn_text', 'open_new_tab2', 'enable_nofollow2', 'custom_theme', 'badge_text', 'price', 'show_price', 'affiliate_desc', 'disclosure_text', 'show_disclosure', 'enable_sponsored', 'amazon_asin', 'alert_status', 'location_count' );

	/** Products read at a time (R28: pages of 100). */
	private const PAGE = 100;

	/**
	 * Builds the export.
	 *
	 * @param ProductRepository                            $products  The list.
	 * @param LinkIssueRepository                          $issues    Each product's row.
	 * @param FieldsService                                $fields    The custom fields.
	 * @param Closure(list<int>): array<int, list<string>> $groups    Each product's group names.
	 * @param Closure(list<int>): array<int, int>          $locations Each product's location count.
	 * @param LinkIssueQuery                               $alerts    The tab and the sort, with the grace days.
	 */
	public function __construct(
		private ProductRepository $products,
		private LinkIssueRepository $issues,
		private FieldsService $fields,
		private Closure $groups,
		private Closure $locations,
		private LinkIssueQuery $alerts,
	) {}

	/**
	 * The CSV's rows, the header first, in the list's order.
	 *
	 * @param SearchTerm   $term      The search.
	 * @param LinkKind     $link_kind The link-type filter.
	 * @param int          $group     The Group filter.
	 * @param AlertListing $listing   The tab and the sort.
	 * @return Generator<int, list<string>>
	 * @param Placement    $placement The Placements filter (Task 36D).
	 * @param TableFilter  $tables    The Comparison table filter (F25 R59, Task T16).
	 */
	public function rows( SearchTerm $term, LinkKind $link_kind, int $group, AlertListing $listing, Placement $placement = Placement::Any, TableFilter $tables = TableFilter::Any ): Generator {
		yield self::COLUMNS;
		$library = $this->fields->all();
		$page    = 1;
		do {
			$list = $this->products->page( $term, $link_kind, $page, self::PAGE, $group, 0, $listing, $placement, new ListOrder(), $tables );
			foreach ( $this->lines( $list->items, $library ) as $line ) {
				yield array_map( array( SpreadsheetCell::class, 'guard' ), $line );
			}
			++$page;
		} while ( $list->current() * self::PAGE < $list->total && array() !== $list->items );
	}

	/**
	 * One page of the list as data, for an agent: each product's 24 columns under their names, as stored (nothing
	 * guarded for a spreadsheet), in the list's order. The sort is the one asked for, as the download takes it.
	 *
	 * @param DashboardFilters $f        What was asked for (the search, the filters and the sort).
	 * @param string           $tab      AlertListing::BROKEN or AlertListing::OUT_OF_STOCK.
	 * @param int              $page     The page, from 1.
	 * @param int              $per_page Products a page.
	 * @return array{items: list<array<string, string>>, total: int, page: int, per_page: int, pages: int}
	 */
	public function page( DashboardFilters $f, string $tab, int $page, int $per_page ): array {
		$listing = $this->alerts->listing( $f->asked->direction_of( ListOrder::ALERT ), $tab );
		$list    = $this->products->page( $f->term, $f->link_kind, max( 1, $page ), max( 1, $per_page ), $f->group, 0, $listing, $f->placement, new ListOrder(), $f->tables );
		$items   = array();
		foreach ( $this->lines( $list->items, $this->fields->all() ) as $line ) {
			$items[] = array_combine( self::COLUMNS, $line );
		}

		return array(
			'items'    => $items,
			'total'    => $list->total,
			'page'     => $list->page,
			'per_page' => $list->per_page,
			'pages'    => $list->pages(),
		);
	}

	/**
	 * The unguarded row of each product on a page, in order; the product's issue, groups, fields and locations read once
	 * for the page.
	 *
	 * @param list<Product> $items   The products.
	 * @param FieldLibrary  $library The field library, read once by the caller (once for a whole download).
	 * @return list<list<string>>
	 */
	private function lines( array $items, FieldLibrary $library ): array {
		$ids   = array_map( static fn( Product $product ): int => (int) $product->id, $items );
		$rows  = $this->issues->rows( $ids );
		$tags  = ( $this->groups )( $ids );
		$used  = ( $this->locations )( $ids );
		$lines = array();
		foreach ( $items as $product ) {
			$id     = (int) $product->id;
			$custom = array();
			foreach ( $this->fields->fields( $id )?->all() ?? array() as $value ) {
				$field = $library->find( $value->field_id );
				if ( null !== $field ) {
					$custom[] = $field->type->value . ' >> ' . $field->name . ' >> ' . $value->value;
				}
			}
			$lines[] = self::row( $product, $rows[ $id ] ?? null, $tags[ $id ] ?? array(), implode( '||', $custom ), $used[ $id ] ?? 0 );
		}

		return $lines;
	}

	/**
	 * One product's row, unguarded.
	 *
	 * @param Product        $product   The product.
	 * @param LinkIssue|null $issue     Its link-health row.
	 * @param list<string>   $groups    Its group names.
	 * @param string         $fields    Its custom fields, formatted.
	 * @param int            $locations Its location count.
	 * @return list<string>
	 */
	public static function row( Product $product, ?LinkIssue $issue, array $groups, string $fields, int $locations ): array {
		$flag   = static fn( bool $on ): string => $on ? '1' : '0';
		$second = $product->buttons->all()[0] ?? null;

		return array(
			$product->name,
			$product->slug,
			implode( ', ', $groups ),
			$fields,
			$product->url->value(),
			$product->image_url,
			$product->button_text,
			$flag( $product->new_tab ),
			$flag( $product->nofollow ),
			null === $second ? '' : $second->url,
			null === $second ? '' : $second->text,
			null === $second ? '' : $flag( $second->new_tab ),
			null === $second ? '' : $flag( $second->nofollow ),
			null === $product->theme ? '' : $product->theme->name(),
			$product->badge,
			$product->price,
			null === $product->show_price ? '' : $flag( $product->show_price ),
			$product->description,
			$product->disclosure,
			$flag( $product->show_disclosure ),
			$flag( $product->sponsored ),
			$product->asin,
			self::status( $issue ),
			(string) $locations,
		);
	}

	/**
	 * Lasso's alert_status: "Out of stock", "Broken (<code>)" or "Checked"; '' for a product never checked.
	 *
	 * @param LinkIssue|null $issue The row.
	 */
	private static function status( ?LinkIssue $issue ): string {
		if ( null === $issue || IssueType::NONE === $issue->issue_type ) {
			return '';
		}
		if ( ! $issue->is_open() ) {
			return 'Checked';
		}

		return IssueType::OUT_OF_STOCK === $issue->issue_type ? 'Out of stock' : 'Broken (' . $issue->issue_type . ')';
	}
}
