<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Rest\ProductResource;
use Affibloom\Interface\Rest\ProductsExportController;
use Affibloom\Tests\Unit\Fakes\DashboardKit;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG18: what GET /products/export writes, pinned before the rows moved into CsvBuilder.
 */
final class ProductsExportControllerTest extends TestCase {

	private DashboardKit $kit;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_json_encode' )->alias( static fn( $value ): string => (string) json_encode( $value ) );
		Functions\when( 'wp_date' )->justReturn( '2026-12-18' );
		$opportunities = $this->createMock( \Affibloom\Domain\Opportunity\OpportunityRepository::class );
		$this->kit     = new DashboardKit( new InMemoryProductRepository(), $opportunities );
	}

	private function add( string $name, string $url, array $fields = array() ): Product {
		return $this->kit->products->save( Product::draft( $name, AffiliateUrl::from_string( $url ), Settings::from_array( array() ) )->with( $fields ) );
	}

	/** @return list<list<string>> */
	private function lines(): array {
		$controller = new ProductsExportController( $this->kit->product_service(), $this->kit->group_service(), new ProductResource() );
		$csv        = $controller->export()->get_data()['csv'];

		return array_map( static fn( string $line ): array => str_getcsv( $line, ',', '"', '\\' ), array_values( array_filter( explode( "\n", $csv ), static fn( string $line ): bool => '' !== $line ) ) );
	}

	public function test_the_header_is_the_full_product_keys(): void {
		$product = $this->add( 'Boots', 'https://shop.example/boots' );
		$keys    = array_keys( ( new ProductResource() )->full( $product ) );

		$lines = $this->lines();

		$this->assertSame( $keys, $lines[0] );
		$this->assertContains( 'id', $keys );
		$this->assertContains( 'groups', $keys );
		$this->assertCount( 2, $lines );
	}

	public function test_cells_turn_bools_arrays_and_nulls_into_text(): void {
		$this->add(
			'Boots',
			'https://shop.example/boots',
			array(
				'new_tab'  => true,
				'nofollow' => false,
			)
		);

		$lines = $this->lines();
		$row   = array_combine( $lines[0], $lines[1] );

		$this->assertSame( '1', $row['new_tab'] );
		$this->assertSame( '0', $row['nofollow'] );
		$this->assertSame( '[]', $row['groups'] );
		$this->assertSame( 'Boots', $row['name'] );
		$this->assertSame( '100', $row['id'] );
	}

	public function test_a_cell_a_spreadsheet_would_run_gets_a_leading_tab(): void {
		$this->add( '=SUM(A1)', 'https://shop.example/boots' );

		$lines = $this->lines();
		$row   = array_combine( $lines[0], $lines[1] );

		$this->assertSame( "\t=SUM(A1)", $row['name'] );
	}

	public function test_more_than_a_hundred_products_are_all_written(): void {
		for ( $i = 1; $i <= 130; $i++ ) {
			$this->add( 'Product ' . $i, 'https://shop.example/p' . $i );
		}

		$lines = $this->lines();

		$this->assertCount( 131, $lines );
		$this->assertSame( 130, count( array_unique( array_column( array_slice( $lines, 1 ), 0 ) ) ) );
	}

	public function test_trashed_products_are_left_out(): void {
		$keep = $this->add( 'Keep', 'https://shop.example/keep' );
		$gone = $this->add( 'Gone', 'https://shop.example/gone' );
		$this->kit->products->trash( (int) $gone->id );

		$lines = $this->lines();

		$this->assertCount( 2, $lines );
		$this->assertSame( (string) $keep->id, $lines[1][0] );
	}

	public function test_the_answer_is_a_csv_file_named_for_the_day_with_the_row_count(): void {
		$this->add( 'Boots', 'https://shop.example/boots' );
		$controller = new ProductsExportController( $this->kit->product_service(), $this->kit->group_service(), new ProductResource() );

		$response = $controller->export();
		$headers  = $response->get_headers();

		$this->assertSame( 'affibloom-products-2026-12-18.csv', $response->get_data()['filename'] );
		$this->assertSame( '1', $headers['X-Affibloom-Exported'] );
	}
}
