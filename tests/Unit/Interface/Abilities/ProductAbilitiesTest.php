<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Locations\LocationService;
use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Application\Products\BulkAddService;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductLookup;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\LinkIndex\LocationHost;
use Affibloom\Domain\LinkIndex\LocationPage;
use Affibloom\Domain\LinkIndex\ProductLocation;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\BulkRun;
use Affibloom\Domain\Product\BulkRunRepository;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\ProductAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Interface\HostAccess;
use Affibloom\Interface\Rest\ProductsController;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\FixedLocationClicks;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\Fakes\ProductPreviewKit;
use Affibloom\Tests\Unit\Fakes\ProductViewKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Tasks AG7 to AG9: get-product, list-product-locations, get-bulk-add-status and preview-product.
 */
final class ProductAbilitiesTest extends TestCase {

	private ProductViewKit $kit;

	private ProductPreviewKit $preview;

	/** @var BulkRunRepository&object{run: ?BulkRun} */
	private $runs;

	/** @var BackgroundJob&object{dispatched: int} */
	private $job;

	protected function setUp(): void {
		parent::setUp();
		$this->kit     = new ProductViewKit();
		$this->preview = new ProductPreviewKit();
		ProductPreviewKit::stub();
		$this->runs = new class() implements BulkRunRepository {
			public ?BulkRun $run = null;
			public function get(): ?BulkRun {
				return $this->run;
			}
			public function save( BulkRun $run ): void {
				$this->run = $run;
			}
		};
		$this->job  = new class() implements BackgroundJob {
			public int $dispatched = 0;
			public function dispatch( int $delay = 0 ): void {
				++$this->dispatched;
			}
		};
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $title ), '-' ) ) );
	}

	private function abilities(): array {
		$settings = new InMemorySettingsRepository();
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );
		$service  = new ProductService( $this->kit->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$lookup   = new ProductLookup( $service, $this->kit->products );
		$view     = $this->kit->view();
		$places   = new LocationService( $this->kit->locations, new ClickReport( new FixedLocationClicks( array( 31 => 4 ) ) ), HostAccess::can_read( ... ) );
		$bulk     = new BulkAddService( $service, $this->runs, $this->job, static fn(): float => 1797588000.0 );

		return ( new ProductAbilities( static fn() => $lookup, static fn() => $view, static fn(): int => 1797588000, static fn() => $places, static fn() => $bulk, fn() => $this->preview->builder() ) )->abilities();
	}

	private function ability( string $name = 'affibloom/get-product' ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( $ability->name === $name ) {
				return $ability;
			}
		}
		throw new LogicException( $name );
	}

	private static function agents(): AgentSwitch {
		return new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};
	}

	private function run_ability( ?array $input, string $name = 'affibloom/get-product' ): mixed {
		return ( new Runner( self::agents(), AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	private function product( array $changes = array() ): Product {
		return $this->kit->products->save( Product::draft( 'Boots', AffiliateUrl::from_string( 'https://www.example.com/boots' ), Settings::from_array( array() ) )->with( array( 'slug' => 'boots' ) + $changes ) );
	}

	public function test_the_ability_and_what_it_covers(): void {
		$ability = $this->ability();

		$this->assertCount( 4, $this->abilities() );
		$this->assertSame( 'affibloom/get-product', $ability->name );
		$this->assertSame( Category::Products, $ability->category );
		$this->assertSame( Toolset::Main, $ability->toolset );
		$this->assertTrue( $ability->annotations->readonly );
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );
		$this->assertStringContainsString( 'Amazon', $ability->description );
		$this->assertContains( 'ext:Api::product_with_link', $ability->covers );
		$this->assertContains( 'ext:Api::product_at_slug', $ability->covers );
	}

	public function test_the_input_schema_takes_each_key_and_requires_none(): void {
		$schema = $this->ability()->input_schema;

		$this->assertSame( array(), $schema['default'] );
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertArrayNotHasKey( 'required', $schema );
		$this->assertArrayNotHasKey( 'oneOf', $schema );
		$this->assertSame( array( 'id', 'url', 'slug', 'asin', 'country' ), array_keys( $schema['properties'] ) );
		$this->assertSame( 1, $schema['properties']['id']['minimum'] );
		$this->assertSame( array( 2, 2 ), array( $schema['properties']['country']['minLength'], $schema['properties']['country']['maxLength'] ) );
	}

	public function test_it_needs_the_products_capability(): void {
		$can = array( 'edit_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);
		$this->assertFalse( ( $this->ability()->permission )( array() ) );

		$can = array( 'affibloom_products' );
		$this->assertTrue( ( $this->ability()->permission )( array() ) );
	}

	public function test_each_way_of_naming_finds_the_same_product(): void {
		$product = $this->product( array( 'old_slugs' => array( 'old-boots' ) ) );

		foreach ( array( array( 'id' => $product->id ), array( 'url' => 'https://www.example.com/boots/' ), array( 'slug' => 'boots' ), array( 'slug' => 'old-boots' ) ) as $input ) {
			$answer = $this->run_ability( $input );
			$this->assertSame( $product->id, $answer['id'], json_encode( $input ) );
			$this->assertSame( 'Boots', $answer['name'] );
		}
	}

	public function test_an_amazon_product_is_found_by_asin_and_store(): void {
		$us = $this->product(
			array(
				'type'           => ProductType::Amazon,
				'asin'           => 'B0TEST0001',
				'amazon_country' => 'us',
				'slug'           => 'us',
			)
		);
		$gb = $this->product(
			array(
				'type'           => ProductType::Amazon,
				'asin'           => 'B0TEST0001',
				'amazon_country' => 'gb',
				'slug'           => 'gb',
				'url'            => AffiliateUrl::from_string( 'https://www.amazon.co.uk/dp/B0TEST0001' ),
			)
		);

		$this->assertSame( $us->id, $this->run_ability( array( 'asin' => 'B0TEST0001' ) )['id'] );
		$this->assertSame(
			$gb->id,
			$this->run_ability(
				array(
					'asin'    => 'B0TEST0001',
					'country' => 'gb',
				)
			)['id']
		);
	}

	public function test_two_keys_are_refused(): void {
		$product = $this->product();

		$result = $this->run_ability(
			array(
				'id'   => $product->id,
				'slug' => 'boots',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_invalid_input', $result->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
	}

	public function test_no_key_and_a_country_without_an_asin_are_refused(): void {
		foreach ( array(
			array(),
			null,
			array( 'country' => 'us' ),
			array(
				'id'      => 1,
				'country' => 'us',
			),
		) as $input ) {
			$result = $this->run_ability( $input );

			$this->assertInstanceOf( WP_Error::class, $result, json_encode( $input ) );
			$this->assertSame( 'affibloom_invalid_input', $result->get_error_code() );
			$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
		}
	}

	public function test_an_unknown_product_is_a_404(): void {
		foreach ( array( array( 'id' => 4242 ), array( 'slug' => 'nobody' ), array( 'url' => 'https://www.example.com/none' ), array( 'asin' => 'B0NOTHERE1' ) ) as $input ) {
			$result = $this->run_ability( $input );

			$this->assertInstanceOf( WP_Error::class, $result, json_encode( $input ) );
			$this->assertSame( 'affibloom_product_not_found', $result->get_error_code() );
			$this->assertSame( 'This product does not exist.', $result->get_error_message() );
			$this->assertSame( array( 'status' => 404 ), $result->get_error_data() );
		}
	}

	public function test_the_answer_matches_its_output_schema(): void {
		$plain  = $this->product();
		$amazon = $this->product(
			array(
				'type'           => ProductType::Amazon,
				'asin'           => 'B0TEST0001',
				'amazon_country' => 'us',
				'slug'           => 'a',
				'url'            => AffiliateUrl::from_string( 'https://www.amazon.com/dp/B0TEST0001?tag=v-20' ),
			)
		);
		$schema = $this->ability()->output_schema;

		foreach ( array( $plain->id, $amazon->id ) as $id ) {
			$answer = $this->run_ability( array( 'id' => $id ) );
			$this->assertSame( array(), OutputSchema::violations( $schema, $answer ) );
		}
		$this->assertEqualsCanonicalizing( array_keys( $schema['properties'] ), $schema['required'] );
	}

	public function test_the_services_are_built_only_when_called(): void {
		$built     = 0;
		$fail      = static function () use ( &$built ) {
			++$built;
			throw new LogicException( 'built' );
		};
		$abilities = ( new ProductAbilities( $fail, $fail, static fn(): int => 0, $fail, $fail, $fail ) )->abilities();

		$this->assertCount( 4, $abilities );
		$this->assertSame( 0, $built );
	}

	public function test_the_locations_and_bulk_abilities_and_what_they_cover(): void {
		$list   = $this->ability( 'affibloom/list-product-locations' );
		$status = $this->ability( 'affibloom/get-bulk-add-status' );

		foreach ( array( $list, $status ) as $ability ) {
			$this->assertSame( Category::Products, $ability->category );
			$this->assertSame( Toolset::Main, $ability->toolset );
			$this->assertTrue( $ability->annotations->readonly );
		}
		$this->assertSame( array( 'rest:GET /products/(?P<id>\d+)/locations' ), $list->covers );
		$this->assertSame( array( 'rest:GET /products/bulk' ), $status->covers );
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );
	}

	public function test_the_locations_schema_takes_an_id_and_refuses_the_rest(): void {
		$schema = $this->ability( 'affibloom/list-product-locations' )->input_schema;

		$this->assertSame( array( 'id' ), $schema['required'] );
		$this->assertSame( array( 'id', 'search', 'order', 'page' ), array_keys( $schema['properties'] ) );
		$this->assertSame( array( '', 'asc', 'desc' ), $schema['properties']['order']['enum'] );
		$this->assertSame( 1, $schema['properties']['page']['minimum'] );
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertArrayNotHasKey( 'required', $this->ability( 'affibloom/get-bulk-add-status' )->input_schema );
		$this->assertFalse( $this->ability( 'affibloom/get-bulk-add-status' )->input_schema['additionalProperties'] );
	}

	public function test_locations_and_bulk_status_need_the_products_capability(): void {
		$can = array( 'edit_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);
		foreach ( array( 'affibloom/list-product-locations', 'affibloom/get-bulk-add-status' ) as $name ) {
			$this->assertFalse( ( $this->ability( $name )->permission )( array() ), $name );
		}

		$can = array( 'affibloom_products' );
		foreach ( array( 'affibloom/list-product-locations', 'affibloom/get-bulk-add-status' ) as $name ) {
			$this->assertTrue( ( $this->ability( $name )->permission )( array() ), $name );
		}
	}

	public function test_locations_are_asked_with_cleaned_input_and_answer_their_schema(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$product                       = $this->product();
		$this->kit->locations->located = new LocationPage( array( new LocationHost( 7, 'Best boots', 'publish', 'https://site.test/best-boots/', array( new ProductLocation( 31, 'Text', 'https://www.example.com/boots', 'buy' ) ) ) ), 11, 2 );

		$answer = $this->run_ability(
			array(
				'id'     => $product->id,
				'search' => ' boots ',
				'order'  => 'asc',
				'page'   => 2,
			),
			'affibloom/list-product-locations'
		);

		$this->assertSame( array( array( $product->id, 'boots', 'asc', 2, 10 ) ), $this->kit->locations->asked );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'affibloom/list-product-locations' )->output_schema, $answer ) );
		$this->assertSame( 4, $answer['items'][0]['clicks_30d'] );
		$this->assertSame( array( 11, 2, 10, 2 ), array( $answer['total'], $answer['page'], $answer['per_page'], $answer['pages'] ) );
	}

	public function test_locations_hide_the_title_and_address_of_a_post_the_user_cannot_read(): void {
		$read = array();
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap, int ...$args ) use ( &$read ): bool {
				if ( 'read_post' === $cap ) {
					$read[] = $args[0];
					return 9 === $args[0];
				}
				return true;
			}
		);
		$product                       = $this->product();
		$this->kit->locations->located = new LocationPage(
			array(
				new LocationHost( 7, 'Secret draft', 'draft', 'https://site.test/?p=7', array( new ProductLocation( 31, 'Text', 'https://www.example.com/boots', 'buy' ) ) ),
				new LocationHost( 9, 'Socks', 'publish', 'https://site.test/socks/', array( new ProductLocation( 40, 'Grid', 'affibloom/product-box {}' ) ) ),
			),
			2,
			1
		);

		$answer = $this->run_ability( array( 'id' => $product->id ), 'affibloom/list-product-locations' );

		$this->assertSame( array( 7, 9 ), $read );
		$this->assertSame( array( array( 7, '', '' ), array( 9, 'Socks', 'https://site.test/socks/' ) ), array_map( static fn( array $row ): array => array( $row['post_id'], $row['title'], $row['url'] ), $answer['items'] ) );
		$this->assertSame( 2, $answer['total'] );
	}

	public function test_an_empty_list_answers_its_schema_and_an_unknown_product_is_a_404(): void {
		$product = $this->product();
		$answer  = $this->run_ability( array( 'id' => $product->id ), 'affibloom/list-product-locations' );

		$this->assertSame( array(), $answer['items'] );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'affibloom/list-product-locations' )->output_schema, $answer ) );
		$this->assertSame( array( array( $product->id, '', 'desc', 1, 10 ) ), $this->kit->locations->asked );

		$result = $this->run_ability( array( 'id' => 4242 ), 'affibloom/list-product-locations' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_product_not_found', $result->get_error_code() );
		$this->assertSame( 'This product does not exist.', $result->get_error_message() );
		$this->assertSame( array( 'status' => 404 ), $result->get_error_data() );
	}

	public function test_the_bulk_status_answers_its_schema_without_waking_the_job(): void {
		$schema = $this->ability( 'affibloom/get-bulk-add-status' )->output_schema;

		$idle = $this->run_ability( array(), 'affibloom/get-bulk-add-status' );
		$this->assertSame(
			array(
				'running' => false,
				'percent' => 100,
				'done'    => 0,
				'total'   => 0,
			),
			$idle
		);
		$this->assertSame( array(), OutputSchema::violations( $schema, $idle ) );

		$this->runs->run = BulkRun::start( array( 'https://a.example/1', 'https://a.example/2' ), 1797588000 )->advanced();
		$running         = $this->run_ability( null, 'affibloom/get-bulk-add-status' );
		$this->assertSame(
			array(
				'running' => true,
				'percent' => 50,
				'done'    => 1,
				'total'   => 2,
			),
			$running
		);
		$this->assertSame( array(), OutputSchema::violations( $schema, $running ) );
		$this->assertSame( 0, $this->job->dispatched );
	}

	public function test_the_preview_ability_and_what_it_covers(): void {
		$ability = $this->ability( 'affibloom/preview-product' );

		$this->assertSame( Category::Products, $ability->category );
		$this->assertSame( Toolset::Main, $ability->toolset );
		$this->assertTrue( $ability->annotations->readonly );
		$this->assertSame( array( 'rest:POST /products/(?P<id>\d+)/preview' ), $ability->covers );
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );
	}

	public function test_the_preview_schema_is_the_save_payload_without_url_and_groups(): void {
		$schema = $this->ability( 'affibloom/preview-product' )->input_schema;
		$fields = array_diff_key(
			ProductsController::field_args(),
			array(
				'url'    => 1,
				'groups' => 1,
			)
		);

		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array(), $schema['default'] );
		$this->assertSame( array( 'id' ), $schema['required'] );
		$this->assertSame( 1, $schema['properties']['id']['minimum'] );
		$this->assertSame( array_merge( array( 'id' ), array_keys( $fields ) ), array_keys( $schema['properties'] ) );
		$this->assertArrayNotHasKey( 'url', $schema['properties'] );
		$this->assertArrayNotHasKey( 'groups', $schema['properties'] );
		foreach ( $fields as $name => $field ) {
			$this->assertSame( $field['type'], $schema['properties'][ $name ]['type'], $name );
		}
	}

	public function test_the_preview_needs_the_products_capability(): void {
		$can = array( 'edit_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);
		$this->assertFalse( ( $this->ability( 'affibloom/preview-product' )->permission )( array() ) );

		$can = array( 'affibloom_products' );
		$this->assertTrue( ( $this->ability( 'affibloom/preview-product' )->permission )( array() ) );
	}

	public function test_the_preview_draws_the_changes_and_saves_nothing(): void {
		$product = $this->preview->product();

		$answer = $this->run_ability(
			array(
				'id'   => $product->id,
				'name' => 'Changed name',
			),
			'affibloom/preview-product'
		);

		$this->assertSame( array( 'html', 'styles', 'script', 'root' ), array_keys( $answer ) );
		$this->assertStringContainsString( 'Changed name', $answer['html'] );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'affibloom/preview-product' )->output_schema, $answer ) );
		$this->assertSame( 'Boots', $this->preview->products->get( (int) $product->id )->name );
	}

	public function test_the_preview_of_an_unknown_product_is_a_404(): void {
		$error = $this->run_ability( array( 'id' => 4242 ), 'affibloom/preview-product' );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'affibloom_product_not_found', $error->get_error_code() );
		$this->assertSame( 404, $error->get_error_data()['status'] );
	}
}
