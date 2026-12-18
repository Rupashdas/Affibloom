<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Dashboard\SavedViewService;
use Affibloom\Application\Exports\CsvBuilder;
use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\LinkHealth\IssueLinksExport;
use Affibloom\Application\Opportunities\ContentExport;
use Affibloom\Application\LinkIndex\ContentSource;
use Affibloom\Domain\Clicks\ImportedClicks;
use Affibloom\Domain\Opportunity\CsvRow;
use Affibloom\Domain\Opportunity\OpportunityQuery;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\ReportAbilities;
use Affibloom\Interface\Abilities\HiddenHosts;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Interface\Rest\ProductResource;
use Affibloom\Tests\Unit\Fakes\DashboardKit;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG18: list-link-issues and export-data.
 */
final class ExportAbilitiesTest extends TestCase {

	private DashboardKit $kit;

	private OpportunityRepository $opportunities;

	/** @var list<int> The index's candidate hosts. */
	private array $candidates = array();

	/** @var list<bool> Whether each candidate read was for the published hosts only. */
	private array $published = array();

	/** @var list<int> The posts the acting user may not read. */
	private array $hidden = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( static fn( $value ): string => (string) json_encode( $value ) );
		Functions\when( 'current_user_can' )->alias(
			function ( string $cap, int $post = 0 ): bool {
				return 'read_post' === $cap ? ! in_array( $post, $this->hidden, true ) : 'affibloom_products' === $cap;
			}
		);
		$this->opportunities = $this->createMock( OpportunityRepository::class );
		$this->kit           = new DashboardKit( new InMemoryProductRepository(), $this->opportunities );
	}

	private function definitions(): ReportAbilities {
		$products = $this->kit->products;
		$issues   = new IssueLinksExport(
			$products,
			$this->kit->issues,
			new FieldsService( new InMemoryFieldRepository(), $products, new InMemoryFieldUsage( $products ) ),
			static fn( array $ids ): array => array(),
			static fn( array $ids ): array => array(),
			$this->kit->alerts()
		);
		$source   = $this->createMock( ContentSource::class );
		$content  = new ContentExport( $this->opportunities, $source, static fn( int $id ): string => 'https://site.test/edit/' . $id );
		$csv      = new CsvBuilder( $this->kit->product_service(), $this->kit->group_service(), ( new ProductResource() )->full( ... ) );
		$never    = static fn() => throw new LogicException( 'Not used by these abilities.' );

		return new ReportAbilities(
			fn() => $this->kit->query(),
			static fn(): int => 1797588000,
			$never,
			$never,
			$never,
			$never,
			static fn(): IssueLinksExport => $issues,
			static fn(): ContentExport => $content,
			static fn(): CsvBuilder => $csv,
			fn(): HiddenHosts => new HiddenHosts(
				function ( int $limit, bool $published ): array {
					$this->published[] = $published;

					return $this->candidates;
				},
				fn( bool $published ): array => array() === $this->candidates ? array() : array( 'post' => true )
			)
		);
	}

	private function ability( string $name ): Ability {
		foreach ( $this->definitions()->abilities() as $ability ) {
			if ( 'affibloom/' . $name === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( $name );
	}

	private function run_ability( string $name, ?array $input = array() ): mixed {
		$agents = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};

		return ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	private function add( string $name, string $url = '' ): Product {
		return $this->kit->products->save( Product::draft( $name, AffiliateUrl::from_string( '' !== $url ? $url : 'https://shop.example/' . strtolower( preg_replace( '/\W+/', '-', $name ) ) ), Settings::from_array( array() ) ) );
	}

	/** @return list<list<string>> */
	private static function lines( string $csv ): array {
		return array_map( static fn( string $line ): array => str_getcsv( $line, ',', '"', '\\' ), array_values( array_filter( explode( "\n", $csv ), static fn( string $line ): bool => '' !== $line ) ) );
	}

	/**
	 * The items' schema for one dataset: the two keys a product and a Dashboard row spell alike but not as the same type.
	 *
	 * @param array<string, mixed> $schema The ability's output schema.
	 * @param string               $type   The type those keys have in this dataset.
	 * @return array<string, mixed>
	 */
	private static function with_switches( array $schema, string $type ): array {
		$schema['properties']['items']['items']['properties']['show_price']      = array( 'type' => array( $type, 'null' ) );
		$schema['properties']['items']['items']['properties']['show_disclosure'] = array( 'type' => $type );

		return $schema;
	}

	public function test_the_abilities_and_what_they_cover(): void {
		$issues = $this->ability( 'list-link-issues' );
		$export = $this->ability( 'export-data' );

		foreach ( array( $issues, $export ) as $ability ) {
			$this->assertSame( Category::Reports, $ability->category, $ability->name );
			$this->assertSame( Toolset::Main, $ability->toolset, $ability->name );
			$this->assertTrue( $ability->annotations->readonly, $ability->name );
			$this->assertFalse( $ability->input_schema['additionalProperties'], $ability->name );
			$this->assertSame( array(), $ability->input_schema['default'], $ability->name );
		}
		$this->assertSame( array(), $issues->covers );
		$this->assertSame( array( 'rest:GET /products/export', 'rest:GET /dashboard/export', 'rest:GET /opportunities/content/export' ), $export->covers );
		$this->assertSame( array( 'filter' ), $issues->input_schema['required'] );
		$this->assertSame( array( 'dataset' ), $export->input_schema['required'] );
		$this->assertSame( array(), CatalogRules::problems( $this->definitions()->abilities() ) );
	}

	public function test_the_inputs_have_ceilings_and_enums(): void {
		foreach ( array( 'list-link-issues', 'export-data' ) as $name ) {
			$props = $this->ability( $name )->input_schema['properties'];

			$this->assertSame( 50, $props['per_page']['maximum'], $name );
			$this->assertSame( 1, $props['per_page']['minimum'], $name );
			$this->assertSame( 1, $props['page']['minimum'], $name );
			$this->assertSame( 200, $props['search']['maxLength'], $name );
			$this->assertSame( -1, $props['group']['minimum'], $name );
		}
		$this->assertSame( array( 'broken', 'out_of_stock' ), $this->ability( 'list-link-issues' )->input_schema['properties']['filter']['enum'] );
		$this->assertSame( array( 'products', 'broken-links', 'out-of-stock', 'content-opportunities' ), $this->ability( 'export-data' )->input_schema['properties']['dataset']['enum'] );
		$this->assertSame( array( 'json', 'csv' ), $this->ability( 'export-data' )->input_schema['properties']['format']['enum'] );
	}

	public function test_both_need_the_products_capability(): void {
		$can = array( 'edit_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);
		foreach ( array( 'list-link-issues', 'export-data' ) as $name ) {
			$this->assertFalse( ( $this->ability( $name )->permission )( array() ), $name );
		}

		$can = array( 'affibloom_products' );
		foreach ( array( 'list-link-issues', 'export-data' ) as $name ) {
			$this->assertTrue( ( $this->ability( $name )->permission )( array() ), $name );
		}
	}

	public function test_the_services_are_built_only_when_called(): void {
		$built = 0;
		$fail  = static function () use ( &$built ) {
			++$built;
			throw new LogicException( 'built' );
		};

		$this->assertCount( 6, ( new ReportAbilities( $fail, $fail, $fail, $fail, $fail, $fail, $fail, $fail, $fail, $fail ) )->abilities() );
		$this->assertSame( 0, $built );
	}

	public function test_list_link_issues_answers_the_24_columns_by_name_and_pages(): void {
		$this->add( 'Boots' );
		$this->add( 'Shoes' );
		$this->add( 'Hats' );

		$first  = $this->run_ability(
			'list-link-issues',
			array(
				'filter'   => 'broken',
				'per_page' => 2,
			)
		);
		$second = $this->run_ability(
			'list-link-issues',
			array(
				'filter'   => 'broken',
				'per_page' => 2,
				'page'     => 2,
			)
		);

		$this->assertSame( array( 'filter', 'items', 'total', 'page', 'per_page', 'pages' ), array_keys( $first ) );
		$this->assertSame( 'broken', $first['filter'] );
		$this->assertSame( array( 3, 1, 2, 2 ), array( $first['total'], $first['page'], $first['per_page'], $first['pages'] ) );
		$this->assertSame( IssueLinksExport::COLUMNS, array_keys( $first['items'][0] ) );
		$this->assertSame( array( 'Hats', 'Shoes' ), array_column( $first['items'], 'title' ) );
		$this->assertSame( array( 'Boots' ), array_column( $second['items'], 'title' ) );
		$this->assertSame( 'https://shop.example/hats', $first['items'][0]['custom_redirect'] );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'list-link-issues' )->output_schema, $first ) );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'list-link-issues' )->output_schema, $second ) );
	}

	public function test_list_link_issues_gives_data_as_stored_not_a_spreadsheets_guard(): void {
		$this->add( '=SUM(A1)' );

		$answer = $this->run_ability( 'list-link-issues', array( 'filter' => 'out_of_stock' ) );

		$this->assertSame( '=SUM(A1)', $answer['items'][0]['title'] );
		$this->assertSame( 'out_of_stock', $answer['filter'] );
	}

	public function test_csv_is_paged(): void {
		$this->add( 'Boots' );
		$this->add( 'Shoes' );
		$this->add( 'Hats' );
		$header = array_keys( ( new ProductResource() )->full( $this->kit->products->saved[0] ) );

		$first = $this->run_ability(
			'export-data',
			array(
				'dataset'  => 'products',
				'format'   => 'csv',
				'per_page' => 2,
			)
		);
		$last  = $this->run_ability(
			'export-data',
			array(
				'dataset'  => 'products',
				'format'   => 'csv',
				'per_page' => 2,
				'page'     => 2,
			)
		);
		$after = $this->run_ability(
			'export-data',
			array(
				'dataset'  => 'products',
				'format'   => 'csv',
				'per_page' => 2,
				'page'     => 9,
			)
		);

		$this->assertSame( array( 'dataset', 'format', 'csv', 'total', 'page', 'per_page', 'pages' ), array_keys( $first ) );
		$this->assertSame( array( 3, 1, 2, 2 ), array( $first['total'], $first['page'], $first['per_page'], $first['pages'] ) );
		$rows = self::lines( $first['csv'] );
		$this->assertSame( $header, $rows[0] );
		$this->assertSame( array( 'Hats', 'Shoes' ), array_column( array_slice( $rows, 1 ), 1 ) );
		$rows = self::lines( $last['csv'] );
		$this->assertSame( $header, $rows[0], 'The header is on every page.' );
		$this->assertSame( array( 'Boots' ), array_column( array_slice( $rows, 1 ), 1 ) );
		$this->assertSame( array( $header ), self::lines( $after['csv'] ), 'A page past the end still has its header.' );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'export-data' )->output_schema, $first ) );
	}

	public function test_csv_writes_the_same_cells_as_the_download_and_guards_formulas(): void {
		$this->add( '=SUM(A1)' );

		$csv = $this->run_ability(
			'export-data',
			array(
				'dataset' => 'broken-links',
				'format'  => 'csv',
			)
		)['csv'];

		$rows = self::lines( $csv );
		$this->assertSame( IssueLinksExport::COLUMNS, $rows[0] );
		$this->assertSame( "\t=SUM(A1)", $rows[1][0] );
		$this->assertStringEndsWith( "\n", $csv );
	}

	public function test_json_pages_in_every_dataset_and_matches_its_schema(): void {
		$this->add( 'Boots' );
		$this->add( 'Shoes' );

		$products = $this->run_ability(
			'export-data',
			array(
				'dataset'  => 'products',
				'per_page' => 1,
			)
		);
		$issues   = $this->run_ability( 'export-data', array( 'dataset' => 'out-of-stock' ) );

		$this->assertSame( array( 'dataset', 'format', 'items', 'total', 'page', 'per_page', 'pages' ), array_keys( $products ) );
		$this->assertSame( array( 'json', 2, 2 ), array( $products['format'], $products['total'], $products['pages'] ) );
		$this->assertCount( 1, $products['items'] );
		$this->assertTrue( $products['items'][0]['new_tab'] );
		$this->assertSame( array(), OutputSchema::violations( self::with_switches( $this->ability( 'export-data' )->output_schema, 'boolean' ), $products ) );
		$this->assertCount( 2, $issues['items'] );
		$this->assertSame( array(), OutputSchema::violations( self::with_switches( $this->ability( 'export-data' )->output_schema, 'string' ), $issues ) );
	}

	public function test_a_sort_the_dataset_does_not_have_is_refused(): void {
		$dashboard = $this->run_ability(
			'export-data',
			array(
				'dataset' => 'broken-links',
				'orderby' => 'count',
			)
		);
		$content   = $this->run_ability(
			'export-data',
			array(
				'dataset' => 'content-opportunities',
				'orderby' => 'alert',
			)
		);

		foreach ( array( $dashboard, $content ) as $answer ) {
			$this->assertInstanceOf( WP_Error::class, $answer );
			$this->assertSame( 'affibloom_invalid_input', $answer->get_error_code() );
		}
	}

	/**
	 * @param list<array<string, string>> $posts The posts the export lists.
	 * @param list<array<string, string>> $links Their links.
	 */
	private function content( array $posts, array $links ): void {
		$this->opportunities->method( 'export_posts' )->willReturn( $posts );
		$this->opportunities->method( 'export_links' )->willReturn( $links );
		$this->opportunities->method( 'categories' )->willReturn(
			array(
				5 => 'News',
				6 => 'Secret',
			)
		);
		$this->opportunities->method( 'suggestions' )->willReturn( array() );
		$this->opportunities->method( 'export_count' )->willReturn( count( $links ) );
	}

	private function two_posts(): void {
		$post = static fn( string $id, string $title ): array => array(
			'host_id'       => $id,
			'post_title'    => $title,
			'host_url'      => 'https://site.test/' . strtolower( $title ),
			'post_type'     => 'post',
			'post_modified' => '2026-12-01 10:00:00',
			'clicks'        => '2',
			'unmonetized'   => '1',
		);
		$link = static fn( string $row, string $host, string $url ): array => array(
			'id'           => $row,
			'host_id'      => $host,
			'anchor_text'  => 'Buy it',
			'url'          => $url,
			'domain'       => 'shop.example',
			'link_type'    => 'text',
			'display_type' => 'text',
			'source'       => 'content',
			'occurrence'   => '0',
		);
		$this->content( array( $post( '5', 'Open' ), $post( '6', 'Hidden' ) ), array( $link( '11', '5', 'https://shop.example/a' ), $link( '12', '6', 'https://shop.example/b' ) ) );
	}

	public function test_content_opportunities_never_name_a_post_the_user_cannot_read(): void {
		$this->two_posts();
		$this->hidden = array( 6 );

		$answer = $this->run_ability( 'export-data', array( 'dataset' => 'content-opportunities' ) );

		$this->assertSame( array( 'dataset', 'format', 'items', 'total', 'page', 'per_page', 'pages' ), array_keys( $answer ) );
		$this->assertSame( 2, $answer['total'] );
		$this->assertCount( 2, $answer['items'] );
		$this->assertSame( array_keys( $answer['items'][0] ), CsvRow::HEADERS );
		$this->assertSame( 'Open', $answer['items'][0]['post_title'] );
		$this->assertSame( 'https://shop.example/a', $answer['items'][0]['destination_url'] );
		$this->assertSame( 'News', $answer['items'][0]['post_categories'] );
		$hidden = $answer['items'][1];
		$this->assertSame( '6', $hidden['post_id'] );
		$this->assertSame( '12', $hidden['link_location_id'] );
		foreach ( array( 'post_title', 'post_url', 'post_categories', 'anchor_text', 'anchor_context', 'destination_url', 'link_domain' ) as $key ) {
			$this->assertSame( '', $hidden[ $key ], $key );
		}
		$this->assertStringNotContainsString( 'Hidden', (string) json_encode( $answer ) );
		$this->assertStringNotContainsString( 'Secret', (string) json_encode( $answer ) );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'export-data' )->output_schema, $answer ) );
	}

	public function test_the_hosts_the_user_cannot_read_are_left_out_of_the_content_export_query_itself(): void {
		$this->two_posts();
		$this->candidates = array( 6 );
		$this->hidden     = array( 6 );
		$seen             = array();
		$this->opportunities->expects( $this->atLeastOnce() )->method( 'export_count' )->with( $this->callback( static function ( OpportunityQuery $query ) use ( &$seen ): bool {
			$seen[] = $query->hidden;

			return true;
		} ), $this->anything(), $this->anything() );

		$this->run_ability( 'export-data', array( 'dataset' => 'content-opportunities', 'search' => 'secret' ) );

		$this->assertSame( array( array( 6 ) ), array_slice( $seen, 0, 1 ) );
		$this->assertSame( array( true ), $this->published, 'The export lists published posts only.' );
	}

	public function test_the_other_datasets_never_ask_for_hosts(): void {
		$this->run_ability( 'export-data', array( 'dataset' => 'products' ) );

		$this->assertSame( array(), $this->published );
	}

	public function test_the_same_rule_holds_in_csv(): void {
		$this->two_posts();
		$this->hidden = array( 6 );

		$csv = $this->run_ability(
			'export-data',
			array(
				'dataset' => 'content-opportunities',
				'format'  => 'csv',
			)
		)['csv'];

		$this->assertStringContainsString( 'Open', $csv );
		$this->assertStringNotContainsString( 'Hidden', $csv );
		$this->assertStringNotContainsString( 'shop.example/b', $csv );
		$this->assertCount( 3, self::lines( $csv ) );
	}

	public function test_content_opportunities_are_paged_by_anchor(): void {
		$this->two_posts();

		$second = $this->run_ability(
			'export-data',
			array(
				'dataset'  => 'content-opportunities',
				'per_page' => 1,
				'page'     => 2,
			)
		);

		$this->assertSame( array( 2, 2, 2 ), array( $second['total'], $second['page'], $second['pages'] ) );
		$this->assertSame( array( '6' ), array_column( $second['items'], 'post_id' ) );
	}

	public function test_a_read_writes_nothing_and_asks_nobody(): void {
		foreach ( array( 'update_option', 'add_option', 'delete_option', 'set_transient', 'update_post_meta', 'update_user_meta', 'wp_schedule_single_event', 'wp_schedule_event', 'spawn_cron', 'wp_remote_get', 'wp_remote_post' ) as $writer ) {
			Functions\expect( $writer )->never();
		}
		$this->add( 'Boots' );
		$this->two_posts();

		foreach ( array( 'products', 'broken-links', 'out-of-stock', 'content-opportunities' ) as $dataset ) {
			foreach ( array( 'json', 'csv' ) as $format ) {
				$answer = $this->run_ability(
					'export-data',
					array(
						'dataset' => $dataset,
						'format'  => $format,
					)
				);
				$this->assertIsArray( $answer, "$dataset $format" );
			}
		}
		$this->assertIsArray( $this->run_ability( 'list-link-issues', array( 'filter' => 'broken' ) ) );
	}
}
