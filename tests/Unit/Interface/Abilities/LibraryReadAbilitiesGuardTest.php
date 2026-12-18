<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Locations\LocationService;
use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Application\Products\BulkAddService;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductLookup;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\BulkRun;
use Affibloom\Domain\Product\BulkRunRepository;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Definitions\FieldAbilities;
use Affibloom\Interface\Abilities\HiddenHosts;
use Affibloom\Interface\Abilities\Definitions\GroupAbilities;
use Affibloom\Interface\Abilities\Definitions\ProductAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\DashboardKit;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\FixedLocationClicks;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\Fakes\ProductPreviewKit;
use Affibloom\Tests\Unit\Fakes\ProductViewKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_Error;

/**
 * Phase A, batch A.3 (AG5 to AG9): what all eight library reads share. Who may call each, which inputs the schema
 * lets through, that a bulk-add status never wakes the job, and that a preview saves nothing.
 */
final class LibraryReadAbilitiesGuardTest extends TestCase {

	private const NOW = 1797588000;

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
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text ): string => htmlspecialchars_decode( $text, ENT_QUOTES ) );
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $title ), '-' ) ) );
	}

	/**
	 * All eight abilities of the batch, and list-products, by name.
	 *
	 * @return array<string, Ability>
	 */
	private function all(): array {
		$settings = new InMemorySettingsRepository();
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );
		$service  = new ProductService( $this->kit->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$lookup   = new ProductLookup( $service, $this->kit->products );
		$view     = $this->kit->view();
		$places   = new LocationService( $this->kit->locations, new ClickReport( new FixedLocationClicks( array() ) ) );
		$bulk     = new BulkAddService( $service, $this->runs, $this->job, static fn(): float => (float) self::NOW );
		$products = new InMemoryProductRepository();
		$groups   = new GroupService( new InMemoryGroupRepository(), $products );
		$fields   = new FieldsService( new InMemoryFieldRepository(), $products, new InMemoryFieldUsage( $products ) );
		$opps     = $this->createMock( OpportunityRepository::class );
		$opps->method( 'counts_for' )->willReturn( array() );
		$query = ( new DashboardKit( $this->kit->products, $opps ) )->query();

		$abilities = array_merge(
			( new GroupAbilities( static fn() => $groups ) )->abilities(),
			( new FieldAbilities( static fn() => $fields, static fn() => throw new \LogicException( 'not used' ) ) )->abilities(),
			( new ProductAbilities( static fn() => $lookup, static fn() => $view, static fn(): int => self::NOW, static fn() => $places, static fn() => $bulk, fn() => $this->preview->builder(), static fn() => $query, static fn() => new HiddenHosts( static fn( int $limit ): array => array(), static fn(): array => array() ), static fn() => null, static fn() => null, static fn() => null, static fn() => null, static fn() => null ) )->abilities()
		);
		$named     = array();
		foreach ( $abilities as $ability ) {
			// This guard is about reading; the writes of the product area have their own tests (ProductWriteAbilitiesTest).
			if ( $ability->annotations->readonly ) {
				$named[ $ability->name ] = $ability;
			}
		}

		return $named;
	}

	private function ability( string $name ): Ability {
		return $this->all()[ $name ];
	}

	private function run_ability( string $name, ?array $input = array() ): mixed {

		return ( new Runner( AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	/**
	 * A small JSON Schema check: the keywords these abilities' input schemas use.
	 *
	 * @param array<string, mixed> $schema The schema.
	 * @param mixed                $value  The value.
	 * @return list<string> What is wrong; empty when the value is accepted.
	 */
	private static function problems( array $schema, mixed $value, string $at = '$' ): array {
		$out   = array();
		$types = (array) ( $schema['type'] ?? array() );
		if ( array() !== $types ) {
			$ok = false;
			foreach ( $types as $type ) {
				$ok = $ok || match ( $type ) {
					'integer' => is_int( $value ),
					'string'  => is_string( $value ),
					'boolean' => is_bool( $value ),
					'array'   => is_array( $value ) && array_is_list( $value ),
					'object'  => is_array( $value ),
					'null'    => null === $value,
					default   => false,
				};
			}
			if ( ! $ok ) {
				return array( "$at: wrong type" );
			}
		}
		if ( isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
			$out[] = "$at: not in enum";
		}
		if ( is_int( $value ) && isset( $schema['minimum'] ) && $value < $schema['minimum'] ) {
			$out[] = "$at: below minimum";
		}
		if ( is_int( $value ) && isset( $schema['maximum'] ) && $value > $schema['maximum'] ) {
			$out[] = "$at: above maximum";
		}
		if ( is_string( $value ) && isset( $schema['minLength'] ) && strlen( $value ) < $schema['minLength'] ) {
			$out[] = "$at: too short";
		}
		if ( is_string( $value ) && isset( $schema['maxLength'] ) && strlen( $value ) > $schema['maxLength'] ) {
			$out[] = "$at: too long";
		}
		if ( is_array( $value ) && isset( $schema['maxItems'] ) && count( $value ) > $schema['maxItems'] ) {
			$out[] = "$at: too many items";
		}
		if ( is_array( $value ) && in_array( 'object', $types, true ) ) {
			foreach ( $schema['required'] ?? array() as $name ) {
				if ( ! array_key_exists( $name, $value ) ) {
					$out[] = "$at.$name: required";
				}
			}
			foreach ( $value as $name => $item ) {
				if ( isset( $schema['properties'][ $name ] ) ) {
					$out = array_merge( $out, self::problems( $schema['properties'][ $name ], $item, "$at.$name" ) );
				} elseif ( false === ( $schema['additionalProperties'] ?? true ) ) {
					$out[] = "$at.$name: unknown key";
				}
			}
		}

		return $out;
	}

	private function accepts( string $name, array $input ): bool {
		return array() === self::problems( $this->ability( $name )->input_schema, $input );
	}

	/**
	 * Who may call what.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function permissions(): array {
		return array(
			'list-groups'            => array( 'affibloom/list-groups', true ),
			'get-group'              => array( 'affibloom/get-group', false ),
			'list-fields'            => array( 'affibloom/list-fields', false ),
			'get-field'              => array( 'affibloom/get-field', false ),
			'get-product'            => array( 'affibloom/get-product', false ),
			'list-product-locations' => array( 'affibloom/list-product-locations', false ),
			'get-bulk-add-status'    => array( 'affibloom/get-bulk-add-status', false ),
			'preview-product'        => array( 'affibloom/preview-product', false ),
		);
	}

	/**
	 * @dataProvider permissions
	 */
	public function test_an_author_may_only_run_the_abilities_that_insert_boxes( string $name, bool $author_may ): void {
		$can = array( 'edit_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);
		$permit = ( new Runner( AgentLogTest::silent()
		) )->permit( $this->ability( $name ) );

		$this->assertSame( $author_may, $permit( array() ), 'An author with insert_boxes only.' );

		$can = array( 'affibloom_products', 'edit_posts' );
		$this->assertTrue( $permit( array() ), 'Whoever manages products.' );

		$can = array( 'read' );
		$this->assertFalse( $permit( array() ), 'A subscriber with neither.' );
	}

	public function test_every_ability_of_the_batch_is_read_only_and_closed_to_unknown_keys(): void {
		$this->assertCount( 9, $this->all() ); // The batch's eight, and list-products (AG10).
		foreach ( $this->all() as $name => $ability ) {
			$this->assertTrue( $ability->annotations->readonly, $name );
			$this->assertFalse( $ability->input_schema['additionalProperties'], $name );
			$this->assertFalse( $this->accepts( $name, array( 'nonsense' => 1 ) + $this->valid_input( $name ) ), "$name takes an unknown key." );
			$this->assertTrue( $this->accepts( $name, $this->valid_input( $name ) ), "$name refuses its own valid input." );
		}
	}

	private function valid_input( string $name ): array {
		return match ( $name ) {
			'affibloom/get-group', 'affibloom/get-field', 'affibloom/list-product-locations', 'affibloom/preview-product' => array( 'id' => 1 ),
			default => array(),
		};
	}

	public function test_page_must_be_one_or_more_where_an_ability_pages(): void {
		foreach ( array( 'affibloom/list-groups', 'affibloom/list-fields' ) as $name ) {
			$this->assertTrue( $this->accepts( $name, array( 'page' => 1 ) ), $name );
			$this->assertFalse( $this->accepts( $name, array( 'page' => 0 ) ), "$name page 0" );
			$this->assertFalse( $this->accepts( $name, array( 'page' => -1 ) ), "$name page -1" );
			$this->assertFalse( $this->accepts( $name, array( 'page' => '2' ) ), "$name page as text" );
		}
		foreach ( array( 'affibloom/get-group', 'affibloom/get-field', 'affibloom/list-product-locations' ) as $name ) {
			$this->assertTrue(
				$this->accepts(
					$name,
					array(
						'id'   => 1,
						'page' => 3,
					)
				),
				$name
			); // phpcs:ignore Universal.Arrays.MultiLineArrayItem
			$this->assertFalse(
				$this->accepts(
					$name,
					array(
						'id'   => 1,
						'page' => 0,
					)
				),
				"$name page 0"
			); // phpcs:ignore Universal.Arrays.MultiLineArrayItem
			$this->assertFalse(
				$this->accepts(
					$name,
					array(
						'id'   => 1,
						'page' => -2,
					)
				),
				"$name page -2"
			); // phpcs:ignore Universal.Arrays.MultiLineArrayItem
		}
	}

	public function test_per_page_is_one_to_fifty_on_the_two_lists_that_choose_it(): void {
		foreach ( array( 'affibloom/list-groups', 'affibloom/list-fields' ) as $name ) {
			$this->assertTrue( $this->accepts( $name, array( 'per_page' => 1 ) ), $name );
			$this->assertTrue( $this->accepts( $name, array( 'per_page' => 50 ) ), $name );
			$this->assertFalse( $this->accepts( $name, array( 'per_page' => 51 ) ), "$name per_page 51" );
			$this->assertFalse( $this->accepts( $name, array( 'per_page' => 0 ) ), "$name per_page 0" );
		}
		foreach ( array( 'affibloom/get-group', 'affibloom/get-field', 'affibloom/list-product-locations' ) as $name ) {
			$this->assertFalse(
				$this->accepts(
					$name,
					array(
						'id'       => 1,
						'per_page' => 5,
					)
				),
				"$name has a fixed page size."
			); // phpcs:ignore Universal.Arrays.MultiLineArrayItem
		}
	}

	public function test_free_text_and_lists_have_ceilings(): void {
		$text   = array(
			array( 'affibloom/list-groups', 'search', 200 ),
			array( 'affibloom/list-fields', 'search', 200 ),
			array( 'affibloom/list-product-locations', 'search', 200 ),
			array( 'affibloom/get-product', 'url', 2000 ),
			array( 'affibloom/get-product', 'slug', 200 ),
			array( 'affibloom/get-product', 'asin', 10 ),
		);
		$extras = array( 'affibloom/list-product-locations' => array( 'id' => 1 ) );
		foreach ( $text as list( $name, $key, $max ) ) {
			$base = $extras[ $name ] ?? array();
			$this->assertTrue( $this->accepts( $name, $base + array( $key => str_repeat( 'a', $max ) ) ), "$name $key at $max" );
			$this->assertFalse( $this->accepts( $name, $base + array( $key => str_repeat( 'a', $max + 1 ) ) ), "$name $key over $max" );
		}
		$this->assertTrue( $this->accepts( 'affibloom/list-fields', array( 'omit' => range( 1, 100 ) ) ) );
		$this->assertFalse( $this->accepts( 'affibloom/list-fields', array( 'omit' => range( 1, 101 ) ) ), 'omit over 100' );
	}

	public function test_ids_are_required_and_positive_where_one_is_asked_for(): void {
		foreach ( array( 'affibloom/get-group', 'affibloom/get-field', 'affibloom/list-product-locations', 'affibloom/preview-product' ) as $name ) {
			$this->assertFalse( $this->accepts( $name, array() ), "$name without an id" );
			$this->assertFalse( $this->accepts( $name, array( 'id' => 0 ) ), "$name id 0" );
			$this->assertFalse( $this->accepts( $name, array( 'id' => '1' ) ), "$name id as text" );
		}
	}

	public function test_get_product_takes_a_country_in_the_schema_but_the_callback_refuses_it_without_an_asin(): void {
		$this->assertTrue(
			$this->accepts(
				'affibloom/get-product',
				array(
					'asin'    => 'B0TEST0001',
					'country' => 'gb',
				)
			)
		); // phpcs:ignore Universal.Arrays.MultiLineArrayItem
		$this->assertFalse(
			$this->accepts(
				'affibloom/get-product',
				array(
					'asin'    => 'B0TEST0001',
					'country' => 'gbr',
				)
			),
			'Two letters only.'
		); // phpcs:ignore Universal.Arrays.MultiLineArrayItem
		$this->assertFalse( $this->accepts( 'affibloom/get-product', array( 'id' => 0 ) ) );

		$result = $this->run_ability( 'affibloom/get-product', array( 'country' => 'gb' ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_invalid_input', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	public function test_an_asin_alone_looks_in_the_sites_default_store_not_in_every_store(): void {
		$gb = $this->kit->products->save(
			Product::draft( 'GB boots', AffiliateUrl::from_string( 'https://www.amazon.co.uk/dp/B0TEST0001' ), Settings::from_array( array() ) )->with(
				array(
					'type'           => ProductType::Amazon,
					'asin'           => 'B0TEST0001',
					'amazon_country' => 'gb',
					'slug'           => 'gb',
				)
			)
		);

		$result = $this->run_ability( 'affibloom/get-product', array( 'asin' => 'B0TEST0001' ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'The default store is us, so the gb product is not found.' );
		$this->assertSame( 'affibloom_product_not_found', $result->get_error_code() );

		$found = $this->run_ability(
			'affibloom/get-product',
			array(
				'asin'    => 'B0TEST0001',
				'country' => 'gb',
			)
		);
		$this->assertSame( $gb->id, $found['id'] );
	}

	/**
	 * @return array<string, array{?BulkRun}>
	 */
	public static function runs(): array {
		return array(
			'no run'      => array( null ),
			'a stale run' => array( BulkRun::start( array( 'https://a.example/1', 'https://a.example/2' ), self::NOW - BulkRun::AGE_OUT_SECONDS - 60 ) ),
			'running'     => array( BulkRun::start( array( 'https://a.example/1', 'https://a.example/2', 'https://a.example/3' ), self::NOW - 30 )->advanced() ),
			'finished'    => array( BulkRun::start( array( 'https://a.example/1' ), self::NOW - 30 )->advanced() ),
		);
	}

	/**
	 * @dataProvider runs
	 */
	public function test_the_bulk_status_never_wakes_the_job_in_any_state( ?BulkRun $run ): void {
		$this->runs->run = $run;

		$answer = $this->run_ability( 'affibloom/get-bulk-add-status' );

		$this->assertSame( array( 'running', 'percent', 'done', 'total' ), array_keys( $answer ) );
		$this->assertSame( 0, $this->job->dispatched );
		$this->assertSame( $run, $this->runs->run, 'The run is left as it was.' );
	}

	public function test_a_stale_run_is_not_running(): void {
		$this->runs->run = BulkRun::start( array( 'https://a.example/1', 'https://a.example/2' ), self::NOW - BulkRun::AGE_OUT_SECONDS - 60 );

		$answer = $this->run_ability( 'affibloom/get-bulk-add-status' );

		$this->assertFalse( $answer['running'] );
		$this->assertSame( 100, $answer['percent'] );
		$this->assertSame( 2, $answer['total'] );
	}

	public function test_a_preview_writes_nothing(): void {
		foreach ( array( 'update_post_meta', 'update_option', 'wp_update_post', 'set_transient', 'add_option', 'delete_option', 'wp_insert_post', 'set_site_transient' ) as $writer ) {
			Functions\expect( $writer )->never();
		}
		$product = $this->preview->product();
		$before  = $this->preview->products->get( (int) $product->id );

		$answer = $this->run_ability(
			'affibloom/preview-product',
			array(
				'id'    => $product->id,
				'name'  => 'Changed name',
				'price' => '$99',
			)
		);

		$this->assertIsArray( $answer );
		$this->assertStringContainsString( 'Changed name', $answer['html'] );
		$this->assertEquals( $before, $this->preview->products->get( (int) $product->id ), 'The stored product is untouched.' );
	}

	/**
	 * The 404 each ability of the batch answers with.
	 *
	 * @return array<string, array{string, array<string, mixed>, string, string}>
	 */
	public static function not_found(): array {
		return array(
			'get-group'              => array( 'affibloom/get-group', array( 'id' => 4242 ), 'affibloom_not_found', 'This group does not exist.' ),
			'get-field'              => array( 'affibloom/get-field', array( 'id' => 4242 ), 'affibloom_not_found', 'That field does not exist.' ),
			'get-product'            => array( 'affibloom/get-product', array( 'id' => 4242 ), 'affibloom_product_not_found', 'This product does not exist.' ),
			'list-product-locations' => array( 'affibloom/list-product-locations', array( 'id' => 4242 ), 'affibloom_product_not_found', 'This product does not exist.' ),
			'preview-product'        => array( 'affibloom/preview-product', array( 'id' => 4242 ), 'affibloom_product_not_found', 'This product does not exist.' ),
		);
	}

	/**
	 * @dataProvider not_found
	 */
	public function test_the_runner_turns_each_not_found_into_a_wp_error_with_status_404( string $name, array $input, string $code, string $message ): void {
		$result = $this->run_ability( $name, $input );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $message, $result->get_error_message() );
		$this->assertSame( array( 'status' => 404 ), $result->get_error_data() );
	}
}
