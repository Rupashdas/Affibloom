<?php
namespace Affibloom\Tests\Unit\Application\LinkHealth;

use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\LinkHealth\IssueLinksExport;
use Affibloom\Domain\LinkHealth\AlertListing;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Domain\Product\Placement;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Domain\Product\TableFilter;
use Affibloom\Tests\Unit\Fakes\DashboardKit;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Domain\LinkHealth\LinkIssue;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Button;
use Affibloom\Domain\Product\Buttons;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use DateTimeImmutable;
use Brain\Monkey\Functions;
use Affibloom\Tests\Unit\TestCase;

/**
 * The broken and out-of-stock lists as Lasso's WP All Import CSV (Task 31D; F11 R28, D18; AC13).
 */
final class IssueLinksExportTest extends TestCase {

	private static function product( int $id, array $fields = array() ): Product {
		return Product::draft( 'Mizuno Wave', AffiliateUrl::from_string( 'https://shop.example/w' ), Settings::from_array( array() ) )
			->with(
				array(
					'id'   => $id,
					'slug' => 'mizuno-wave',
				) + $fields
			);
	}

	private static function issue( int $id, string $type, bool $open ): LinkIssue {
		return new LinkIssue( $id, $type, 'x', new DateTimeImmutable( '2026-11-01' ), ! $open, null, new DateTimeImmutable() );
	}

	public function test_the_header_is_lassos_24_columns(): void {
		$this->assertCount( 24, IssueLinksExport::COLUMNS );
		$this->assertSame( 'title', IssueLinksExport::COLUMNS[0] );
		$this->assertSame( 'alert_status', IssueLinksExport::COLUMNS[22] );
		$this->assertSame( 'location_count', IssueLinksExport::COLUMNS[23] );
	}

	public function test_a_row_carries_the_products_values_and_its_alert(): void {
		$product = self::product(
			7,
			array(
				'button_text' => 'Buy',
				'buttons'     => new Buttons( array( new Button( 'https://shop.example/2', 'More', false, true ) ) ),
				'badge'       => 'Best',
				'show_price'  => null,
				'asin'        => '',
			)
		);
		$row     = IssueLinksExport::row( $product, self::issue( 7, '404', true ), array( 'Balls', 'Shoes' ), 'text >> Size >> 10', 3 );

		$this->assertCount( 24, $row );
		$this->assertSame( 'Mizuno Wave', $row[0] );
		$this->assertSame( 'mizuno-wave', $row[1] );
		$this->assertSame( 'Balls, Shoes', $row[2] );
		$this->assertSame( 'text >> Size >> 10', $row[3] );
		$this->assertSame( 'https://shop.example/w', $row[4] );
		$this->assertSame( 'Buy', $row[6] );
		$this->assertSame( 'https://shop.example/2', $row[9] );
		$this->assertSame( 'More', $row[10] );
		$this->assertSame( '0', $row[11] );
		$this->assertSame( '1', $row[12] );
		$this->assertSame( 'Best', $row[14] );
		$this->assertSame( '', $row[16] );
		$this->assertSame( 'Broken (404)', $row[22] );
		$this->assertSame( '3', $row[23] );
	}

	public function test_alert_status_follows_lassos_words(): void {
		$this->assertSame( 'Out of stock', IssueLinksExport::row( self::product( 1 ), self::issue( 1, '000', true ), array(), '', 0 )[22] );
		$this->assertSame( 'Checked', IssueLinksExport::row( self::product( 1 ), self::issue( 1, '404', false ), array(), '', 0 )[22] );
		$this->assertSame( '', IssueLinksExport::row( self::product( 1 ), null, array(), '', 0 )[22] );
	}
	private function export( DashboardKit $kit ): IssueLinksExport {
		return new IssueLinksExport(
			$kit->products,
			$kit->issues,
			new FieldsService( new InMemoryFieldRepository(), $kit->products, new InMemoryFieldUsage( $kit->products ) ),
			static fn( array $ids ): array => array(),
			static fn( array $ids ): array => array(),
			$kit->alerts()
		);
	}

	public function test_a_page_is_the_downloads_rows_under_the_column_names(): void {
		Functions\when( 'sanitize_text_field' )->returnArg();
		$kit = new DashboardKit( new InMemoryProductRepository(), $this->createMock( OpportunityRepository::class ) );
		foreach ( array( '=1+1', 'Shoes', 'Hats' ) as $name ) {
			$kit->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://shop.example/' . strtolower( ltrim( $name, '=' ) ) ), Settings::from_array( array() ) ) );
		}
		$export  = $this->export( $kit );
		$filters = $kit->query()->filters( array( 'filter' => AlertListing::BROKEN ) );

		$page = $export->page( $filters, AlertListing::BROKEN, 1, 2 );
		$file = iterator_to_array( $export->rows( SearchTerm::from_input( '' ), LinkKind::All, 0, $kit->alerts()->listing( '', AlertListing::BROKEN ), Placement::Any, TableFilter::Any ), false );

		$this->assertSame( array( 3, 1, 2, 2 ), array( $page['total'], $page['page'], $page['per_page'], $page['pages'] ) );
		$this->assertSame( IssueLinksExport::COLUMNS, array_keys( $page['items'][0] ) );
		$this->assertSame( IssueLinksExport::COLUMNS, $file[0] );
		$this->assertCount( 4, $file );
		$this->assertSame( array_values( $page['items'][0] ), array_slice( $file, 1 )[0] );
		$this->assertSame( 'Hats', $page['items'][0]['title'] );
		$this->assertSame( "\t=1+1", $file[3][0], 'The download guards the cell.' );
		$this->assertSame( '=1+1', $export->page( $filters, AlertListing::BROKEN, 2, 2 )['items'][0]['title'], 'The page does not.' );
	}

	public function test_a_page_below_one_is_the_first_and_a_page_size_below_one_is_one(): void {
		Functions\when( 'sanitize_text_field' )->returnArg();
		$kit = new DashboardKit( new InMemoryProductRepository(), $this->createMock( OpportunityRepository::class ) );
		$kit->products->save( self::product( 0 ) );
		$kit->products->save( self::product( 0 ) );
		$filters = $kit->query()->filters( array() );

		$page = $this->export( $kit )->page( $filters, AlertListing::OUT_OF_STOCK, 0, 0 );

		$this->assertSame( array( 1, 1, 2 ), array( $page['page'], $page['per_page'], $page['pages'] ) );
		$this->assertCount( 1, $page['items'] );
	}

	public function test_the_field_library_is_read_once_for_a_whole_download(): void {
		Functions\when( 'sanitize_text_field' )->returnArg();
		$kit = new DashboardKit( new InMemoryProductRepository(), $this->createMock( OpportunityRepository::class ) );
		for ( $i = 0; $i < 205; $i++ ) {
			$kit->products->save( Product::draft( 'P' . $i, AffiliateUrl::from_string( 'https://shop.example/' . $i ), Settings::from_array( array() ) ) );
		}
		$library = new class() implements \Affibloom\Domain\Fields\FieldRepository {
			public int $loads = 0;
			public function load(): \Affibloom\Domain\Fields\FieldLibrary {
				++$this->loads;

				return \Affibloom\Domain\Fields\FieldLibrary::from_array( array() );
			}
			public function save( \Affibloom\Domain\Fields\FieldLibrary $library ): void {}
		};
		$export  = new IssueLinksExport( $kit->products, $kit->issues, new FieldsService( $library, $kit->products, new InMemoryFieldUsage( $kit->products ) ), static fn( array $ids ): array => array(), static fn( array $ids ): array => array(), $kit->alerts() );

		$file = iterator_to_array( $export->rows( SearchTerm::from_input( '' ), LinkKind::All, 0, $kit->alerts()->listing( '', AlertListing::BROKEN ), Placement::Any, TableFilter::Any ), false );

		$this->assertCount( 206, $file, 'The header and the 205 products, over three pages.' );
		$this->assertSame( 1, $library->loads );
	}
}
