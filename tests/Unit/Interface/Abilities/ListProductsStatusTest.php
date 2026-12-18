<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Definitions\ProductAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\DashboardKit;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG32: list-products with a status. The default answer is the one it always gave; trash and retired list
 * the products that are no longer in the library, and accept paging only.
 */
final class ListProductsStatusTest extends TestCase {

	private InMemoryProductRepository $products;

	private DashboardKit $dashboard;

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$opportunities  = $this->createMock( OpportunityRepository::class );
		$opportunities->method( 'counts_for' )->willReturn( array() );
		$this->dashboard = new DashboardKit( $this->products, $opportunities );
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
	}

	private function ability(): Ability {
		$query    = $this->dashboard->query();
		$products = $this->dashboard->product_service();
		$never    = static function (): never {
			throw new LogicException( 'Not used by list-products.' );
		};
		foreach ( ( new ProductAbilities( $never, $never, static fn(): int => 1797588000, $never, $never, $never, static fn() => $query, $never, $never, $never, $never, static fn(): ProductService => $products, $never ) )->abilities() as $ability ) {
			if ( 'affibloom/list-products' === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( 'list-products is not defined' );
	}

	private function call( array $input ): mixed {
		return ( new Runner( AgentLogTest::silent() ) )->execute( $this->ability() )( $input );
	}

	private function product( string $name ): int {
		return (int) $this->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://www.example.com/' . $name ), Settings::from_array( array() ) )->with( array( 'slug' => $name ) ) )->id;
	}

	public function test_the_default_answer_is_the_same_with_and_without_status_published(): void {
		$this->product( 'boots' );
		$this->product( 'hats' );
		$trashed = $this->product( 'gone' );
		$this->products->trash( $trashed );

		$plain     = $this->call( array() );
		$published = $this->call( array( 'status' => 'published' ) );

		$this->assertSame( wp_json_encode_compat( $plain ), wp_json_encode_compat( $published ) );
		$this->assertSame( 2, $plain['total'] );
		$this->assertSame( array( 'hats', 'boots' ), array_column( $plain['items'], 'name' ) );
		$this->assertSame( array( 'items', 'total', 'page', 'per_page', 'pages', 'library', 'counts', 'locations_known', 'orderby', 'order', 'filter', 'sort_downgraded' ), array_keys( $plain ), 'No key was added to the answer.' );
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $plain ) );
	}

	public function test_the_schema_offers_the_three_statuses_with_published_as_the_default(): void {
		$status = $this->ability()->input_schema['properties']['status'];

		$this->assertSame( array( 'published', 'trash', 'retired' ), $status['enum'] );
		$this->assertSame( 'published', $status['default'] );
		$this->assertContains( 'status', array_keys( $this->ability()->input_schema['properties'] ) );
		$this->assertArrayNotHasKey( 'required', $this->ability()->input_schema );
	}

	public function test_trash_lists_only_the_trashed_products_newest_first(): void {
		$this->product( 'kept' );
		$one = $this->product( 'one' );
		$two = $this->product( 'two' );
		$this->products->trash( $one );
		$this->products->trash( $two );

		$answer = $this->call( array( 'status' => 'trash' ) );

		$this->assertSame( array( $two, $one ), array_column( $answer['items'], 'id' ) );
		$this->assertSame( 2, $answer['total'] );
		$this->assertSame( 1, $answer['library'], 'The library still counts what is published.' );
		$this->assertSame( 0, $answer['items'][0]['locations'] );
		$this->assertSame( 'none', $answer['items'][0]['alerts']['kind'] );
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
	}

	public function test_retired_lists_only_the_retired_products(): void {
		$old    = $this->product( 'old' );
		$target = $this->product( 'target' );
		$gone   = $this->product( 'gone' );
		$this->products->retire( $this->products->get( $old ), $target );
		$this->products->trash( $gone );

		$answer = $this->call( array( 'status' => 'retired' ) );

		$this->assertSame( array( $old ), array_column( $answer['items'], 'id' ) );
		$this->assertSame( 1, $answer['total'] );
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
	}

	public function test_a_removed_list_is_paged(): void {
		$ids = array();
		foreach ( array( 'a', 'b', 'c' ) as $name ) {
			$ids[] = $this->product( $name );
			$this->products->trash( end( $ids ) );
		}

		$second = $this->call( array( 'status' => 'trash', 'page' => 2, 'per_page' => 2 ) );

		$this->assertSame( array( $ids[0] ), array_column( $second['items'], 'id' ) );
		$this->assertSame( 2, $second['page'] );
		$this->assertSame( 2, $second['per_page'] );
		$this->assertSame( 2, $second['pages'] );
		$this->assertSame( 3, $second['total'] );
	}

	public function test_an_empty_removed_list_answers_one_page_and_no_rows(): void {
		$answer = $this->call( array( 'status' => 'trash' ) );

		$this->assertSame( array(), $answer['items'] );
		$this->assertSame( 0, $answer['total'] );
		$this->assertSame( 1, $answer['pages'] );
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function filters(): array {
		return array(
			'search'           => array( array( 'search' => 'boots' ) ),
			'link type'        => array( array( 'link_type' => 'amazon' ) ),
			'group'            => array( array( 'group' => -1 ) ),
			'placements'       => array( array( 'placements' => 'used' ) ),
			'comparison table' => array( array( 'comparison_table' => 'in_table' ) ),
			'post id'          => array( array( 'post_id' => 5 ) ),
			'orderby'          => array( array( 'orderby' => 'clicks', 'order' => 'desc' ) ),
			'filter'           => array( array( 'filter' => 'broken' ) ),
		);
	}

	/**
	 * @dataProvider filters
	 *
	 * @param array<string, mixed> $filter A filter the Dashboard's list takes.
	 */
	public function test_a_removed_list_refuses_filters_with_a_400( array $filter ): void {
		foreach ( array( 'trash', 'retired' ) as $status ) {
			$answer = $this->call( array( 'status' => $status ) + $filter );

			$this->assertInstanceOf( WP_Error::class, $answer );
			$this->assertSame( 'affibloom_invalid_input', $answer->get_error_code() );
			$this->assertSame( 400, $answer->get_error_data()['status'] );
		}
	}

	public function test_blank_filters_are_not_a_refusal(): void {
		$answer = $this->call( array( 'status' => 'trash', 'search' => '', 'link_type' => '', 'group' => 0, 'filter' => '' ) );

		$this->assertNotInstanceOf( WP_Error::class, $answer );
	}

	public function test_listing_writes_nothing(): void {
		$one = $this->product( 'one' );
		$this->products->trash( $one );
		$before = array( $this->products->trashed, $this->products->deleted, $this->products->retired, $this->products->untrashed, count( $this->products->saved ) );

		$this->call( array( 'status' => 'trash' ) );
		$this->call( array( 'status' => 'retired' ) );

		$this->assertSame( $before, array( $this->products->trashed, $this->products->deleted, $this->products->retired, $this->products->untrashed, count( $this->products->saved ) ) );
	}
}

/**
 * The answer as the JSON a connector would send, so two answers compare byte for byte.
 *
 * @param mixed $value The answer.
 */
function wp_json_encode_compat( mixed $value ): string {
	return (string) json_encode( $value );
}
