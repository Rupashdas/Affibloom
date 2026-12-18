<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\AmazonSearchService;
use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Jobs\JobSlots;
use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Application\Products\BulkAddService;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductAdd;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Upgrade\UpgradeLock;
use Affibloom\Domain\Amazon\CatalogItem;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\RequestLog;
use Affibloom\Domain\InvalidField;
use Affibloom\Domain\Product\BulkRun;
use Affibloom\Domain\Product\BulkRunRepository;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\ProductAbilities;
use Affibloom\Interface\Abilities\RateGuard;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Domain\Amazon\CatalogItemTest;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryRequestLedger;
use Affibloom\Tests\Unit\Fakes\InMemorySearchResults;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG31: the create-products and start-bulk-add abilities, over the real services and in-memory storage.
 */
final class ProductAddAbilitiesTest extends TestCase {

	private const NOW = 1797588000;

	private InMemoryProductRepository $products;

	private InMemorySearchResults $results;

	private ?BulkRun $run = null;

	/** @var list<string> Every write the bulk add's stores were asked for. */
	public array $writes = array();

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_products' );

	private int $left = GuardedCatalog::DAILY_LIMIT;

	private bool $busy = false;

	/** @var array<string, mixed> The transients the rate limit keeps. */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$this->results  = new InMemorySearchResults();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $title ), '-' ) ) );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		$this->transients = array();
		Functions\when( 'get_transient' )->alias( fn( string $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $name, $value ): bool {
				$this->transients[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
	}

	private function quota(): GuardedCatalog {
		return new GuardedCatalog( new FakeAmazonCatalog(), new InMemoryRequestLedger( new RequestLog( gmdate( 'Y-m-d', self::NOW ), GuardedCatalog::DAILY_LIMIT - $this->left, 0.0, 0 ) ), static fn(): float => (float) self::NOW );
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$settings = new InMemorySettingsRepository( array( 'default_country' => 'us' ) );
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );
		$amazon   = new FakeAmazonCatalog();
		$data     = new AmazonDataService( new InMemoryCredentials( new Credentials( 'id', 'secret', 'tag-20', '3.1' ) ), $amazon, new InMemoryAmazonProducts(), $this->products );
		$service  = new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, $data );
		$add      = new ProductAdd( $service, new AmazonSearchService( $data, $amazon, $settings, $this->results ) );
		$test     = $this;
		$runs     = new class( $test ) implements BulkRunRepository {
			public function __construct( private ProductAddAbilitiesTest $test ) {}
			public function get(): ?BulkRun {
				return $this->test->current_run();
			}
			public function save( BulkRun $run ): void {
				$this->test->writes[] = 'save run';
				$this->test->keep( $run );
			}
		};
		$job      = new class( $test ) implements BackgroundJob {
			public function __construct( private ProductAddAbilitiesTest $test ) {}
			public function dispatch( int $delay = 0 ): void {
				$this->test->writes[] = 'dispatch';
			}
		};
		$bulk     = new BulkAddService( $service, $runs, $job, static fn(): float => (float) self::NOW );
		$quota    = $this->quota();
		$never    = static function (): never {
			throw new LogicException( 'Not used by these abilities.' );
		};

		return ( new ProductAbilities( $never, $never, static fn(): int => self::NOW, $never, static fn() => $bulk, $never, $never, $never, $never, static fn() => $quota, static fn() => $add, $never, $never ) )->abilities();
	}

	public function current_run(): ?BulkRun {
		return $this->run;
	}

	public function keep( BulkRun $run ): void {
		$this->run = $run;
	}

	private function ability( string $name ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( $name === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( "$name is not defined" );
	}

	private function runner(): Runner {
		$busy  = new class( $this->busy ) implements UpgradeLock {
			public function __construct( private bool $held ) {}
			public function acquire(): bool {
				return ! $this->held;
			}
			public function release(): void {}
			public function is_held(): bool {
				return $this->held;
			}
		};
		$guard = new RateGuard( $this->quota(), new JobSlots( array( $busy, $busy ), new InMemorySettingsRepository( array( 'process_limit' => true ) ) ), static fn(): int => self::NOW );

		return new Runner( AgentLogTest::silent(), static fn(): RateGuard => $guard );
	}

	private function call( string $name, array $input ): mixed {
		return $this->runner()->execute( $this->ability( $name ) )( $input );
	}

	private function shown( string ...$asins ): void {
		$items = array();
		foreach ( $asins as $asin ) {
			$item         = CatalogItemTest::recorded( 'getItems-ok.json' );
			$item['asin'] = $asin;
			$items[]      = CatalogItem::from_creators( $item );
		}
		$this->results->remember( 7, $items );
	}

	/**
	 * A small JSON Schema check: the keywords these input schemas use.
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
					default   => false,
				};
			}
			if ( ! $ok ) {
				return array( "$at: wrong type" );
			}
		}
		if ( is_string( $value ) ) {
			if ( isset( $schema['minLength'] ) && strlen( $value ) < $schema['minLength'] ) {
				$out[] = "$at: too short";
			}
			if ( isset( $schema['maxLength'] ) && strlen( $value ) > $schema['maxLength'] ) {
				$out[] = "$at: too long";
			}
		}
		if ( is_array( $value ) && array_is_list( $value ) && 'array' === ( $schema['type'] ?? null ) ) {
			if ( isset( $schema['minItems'] ) && count( $value ) < $schema['minItems'] ) {
				$out[] = "$at: too few items";
			}
			if ( isset( $schema['maxItems'] ) && count( $value ) > $schema['maxItems'] ) {
				$out[] = "$at: too many items";
			}
			if ( ! empty( $schema['uniqueItems'] ) && count( array_unique( $value, SORT_REGULAR ) ) !== count( $value ) ) {
				$out[] = "$at: duplicates";
			}
			foreach ( $value as $i => $item ) {
				$out = array_merge( $out, self::problems( $schema['items'] ?? array(), $item, "{$at}[{$i}]" ) );
			}
		} elseif ( is_array( $value ) && 'object' === ( $schema['type'] ?? null ) ) {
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

	// create-products.

	public function test_create_products_and_what_it_covers(): void {
		$ability = $this->ability( 'affibloom/create-products' );

		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );
		$this->assertFalse( $ability->annotations->readonly );
		$this->assertFalse( $ability->annotations->destructive );
		$this->assertFalse( $ability->annotations->idempotent );
		$this->assertTrue( $ability->annotations->open_world );
		$this->assertTrue( $ability->spends_quota );
		$this->assertFalse( $ability->background, 'A person adding a product may use the quota reserve' );
		$this->assertSame( Confirm::Never, $ability->confirm );
		$this->assertNull( $ability->preview );
		$this->assertArrayNotHasKey( 'oneOf', $ability->input_schema );
		$this->assertArrayNotHasKey( 'anyOf', $ability->input_schema );
		$this->assertArrayNotHasKey( 'required', $ability->input_schema );
		$this->assertSame( array( 'rest:POST /products' ), $ability->covers );
		foreach ( array( 'saved again', 'most recently changed', 'exactly one', 'not atomic' ) as $words ) {
			$this->assertStringContainsString( $words, $ability->description );
		}
	}

	public function test_update_product_is_interactive_and_may_use_the_reserve(): void {
		$this->assertFalse( $this->ability( 'affibloom/update-product' )->background );
		$this->assertTrue( $this->ability( 'affibloom/update-product' )->spends_quota );
	}

	public function test_create_products_schema_accepts_valid_input(): void {
		$this->assertTrue( $this->accepts( 'affibloom/create-products', array( 'url' => 'https://www.example.com/boots' ) ) );
		$this->assertTrue( $this->accepts( 'affibloom/create-products', array( 'url' => 'B0ABCDEFGH' ) ) );
		$this->assertTrue( $this->accepts( 'affibloom/create-products', array( 'search_selections' => array( 'B0ABCDEFGH' ) ) ) );
		$this->assertTrue( $this->accepts( 'affibloom/create-products', array( 'search_selections' => array_map( static fn( int $i ): string => 'B0ASIN000' . $i, range( 0, 9 ) ) ) ) );
	}

	public function test_create_products_schema_rejects_bad_input(): void {
		$bad = array(
			'an unknown key'          => array( 'url' => 'https://a.example', 'dry_run' => true ),
			'a url that is a number'  => array( 'url' => 5 ),
			'an overlong url'         => array( 'url' => str_repeat( 'a', 2001 ) ),
			'no selections'           => array( 'search_selections' => array() ),
			'eleven selections'       => array( 'search_selections' => array_map( static fn( int $i ): string => 'B0ASIN00' . str_pad( (string) $i, 2, '0', STR_PAD_LEFT ), range( 0, 10 ) ) ),
			'a selection twice'       => array( 'search_selections' => array( 'B0ABCDEFGH', 'B0ABCDEFGH' ) ),
			'a selection that is int' => array( 'search_selections' => array( 5 ) ),
			'an empty asin'           => array( 'search_selections' => array( '' ) ),
		);
		foreach ( $bad as $why => $input ) {
			$this->assertFalse( $this->accepts( 'affibloom/create-products', $input ), $why );
		}
	}

	public function test_create_products_permits_a_products_user_and_refuses_anyone_else(): void {
		$permit = ( new Runner( AgentLogTest::silent() ) )->permit( $this->ability( 'affibloom/create-products' ) );

		$this->assertTrue( $permit( array( 'url' => 'https://a.example/x' ) ) );
		$this->caps = array( 'edit_posts', 'affibloom_insert_boxes', 'affibloom_settings' );
		$this->assertFalse( $permit( array( 'url' => 'https://a.example/x' ) ) );
		$this->caps = array();
		$this->assertFalse( $permit( array( 'url' => 'https://a.example/x' ) ) );
	}

	public function test_a_link_is_added_and_the_answer_passes_the_output_schema(): void {
		$answer = $this->call( 'affibloom/create-products', array( 'url' => 'https://www.example.com/boots' ) );

		$this->assertSame(
			array(
				'ids'              => array( 100 ),
				'duplicate'        => false,
				'failed'           => array(),
				'quota_left_today' => GuardedCatalog::DAILY_LIMIT,
			),
			$answer
		);
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'affibloom/create-products' )->output_schema, $answer ) );
		$this->assertSame( 'https://www.example.com/boots', $this->products->saved[0]->url->value() );
	}

	public function test_a_bare_asin_is_the_default_stores_product(): void {
		$this->call( 'affibloom/create-products', array( 'url' => 'b0bareasin' ) );

		$this->assertSame( 'https://www.amazon.com/dp/B0BAREASIN', $this->products->saved[0]->url->value() );
	}

	public function test_a_link_the_site_has_answers_duplicate_and_adds_nothing(): void {
		$this->call( 'affibloom/create-products', array( 'url' => 'https://www.example.com/boots' ) );

		$answer = $this->call( 'affibloom/create-products', array( 'url' => 'https://www.example.com/boots' ) );

		$this->assertSame( array( 100 ), $answer['ids'] );
		$this->assertTrue( $answer['duplicate'] );
		$this->assertCount( 1, $this->products->saved );
	}

	public function test_the_answer_says_how_much_quota_is_left(): void {
		$this->left = 1234;

		$answer = $this->call( 'affibloom/create-products', array( 'url' => 'https://www.example.com/boots' ) );

		$this->assertSame( 1234, $answer['quota_left_today'] );
	}

	public function test_selections_are_added_and_pass_the_output_schema(): void {
		$this->shown( 'B0SELECT01', 'B0SELECT02' );

		$answer = $this->call( 'affibloom/create-products', array( 'search_selections' => array( 'B0SELECT01', 'B0SELECT02' ) ) );

		$this->assertSame( array( 100, 101 ), $answer['ids'] );
		$this->assertFalse( $answer['duplicate'] );
		$this->assertSame( array(), $answer['failed'] );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'affibloom/create-products' )->output_schema, $answer ) );
	}

	public function test_a_partial_success_is_reported_in_words(): void {
		$this->shown( 'B0SELECT01', 'B0SELECT02', 'B0SELECT03' );
		$this->products->failure = new InvalidField( 'url', 'invalid_url' );
		$this->products->fail_at = 2;

		$answer = $this->call( 'affibloom/create-products', array( 'search_selections' => array( 'B0SELECT01', 'B0SELECT02', 'B0SELECT03' ) ) );

		$this->assertSame( array( 100, 101 ), $answer['ids'] );
		$this->assertSame(
			array(
				array(
					'asin'   => 'B0SELECT02',
					'reason' => 'This is not a valid link.',
				),
			),
			$answer['failed']
		);
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'affibloom/create-products' )->output_schema, $answer ) );
	}

	public function test_a_selection_that_was_not_shown_is_400_and_adds_nothing(): void {
		$this->shown( 'B0SELECT01' );

		$answer = $this->call( 'affibloom/create-products', array( 'search_selections' => array( 'B0SELECT01', 'B0NOTSHOWN' ) ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_invalid_selection', $answer->get_error_code() );
		$this->assertSame( 400, $answer->get_error_data()['status'] );
		$this->assertSame( array(), $this->products->saved );
	}

	public function test_both_url_and_selections_is_400_and_adds_nothing(): void {
		$this->shown( 'B0SELECT01' );

		$answer = $this->call(
			'affibloom/create-products',
			array(
				'url'               => 'https://www.example.com/boots',
				'search_selections' => array( 'B0SELECT01' ),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_invalid_input', $answer->get_error_code() );
		$this->assertSame( 400, $answer->get_error_data()['status'] );
		$this->assertSame( array(), $this->products->saved );
	}

	public function test_neither_url_nor_selections_is_400(): void {
		$answer = $this->call( 'affibloom/create-products', array() );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_invalid_input', $answer->get_error_code() );
		$this->assertSame( 400, $answer->get_error_data()['status'] );
	}

	public function test_a_link_that_is_not_a_link_is_422_on_url(): void {
		$answer = $this->call( 'affibloom/create-products', array( 'url' => '   ' ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_invalid_field', $answer->get_error_code() );
		$this->assertSame( 422, $answer->get_error_data()['status'] );
		$this->assertSame( array( 'url' ), array_keys( $answer->get_error_data()['fields'] ) );
	}

	public function test_create_products_is_refused_at_the_quota_reserve_and_adds_nothing(): void {
		$this->left = GuardedCatalog::RESERVE;

		$answer = $this->call( 'affibloom/create-products', array( 'url' => 'https://www.example.com/boots' ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_quota_low', $answer->get_error_code() );
		$this->assertSame( 429, $answer->get_error_data()['status'] );
		$this->assertSame( array(), $this->products->saved );
	}

	public function test_create_products_runs_one_call_above_the_quota_reserve(): void {
		$this->left = GuardedCatalog::RESERVE + 1;

		$answer = $this->call( 'affibloom/create-products', array( 'url' => 'https://www.example.com/boots' ) );

		$this->assertSame( array( 100 ), $answer['ids'] );
		$this->assertSame( GuardedCatalog::RESERVE + 1, $answer['quota_left_today'] );
	}

	// start-bulk-add.

	public function test_start_bulk_add_and_what_it_covers(): void {
		$ability = $this->ability( 'affibloom/start-bulk-add' );

		$this->assertSame( array( 'rest:POST /products/bulk', 'cron:affibloom_bulk_add' ), $ability->covers );
		$this->assertFalse( $ability->annotations->readonly );
		$this->assertFalse( $ability->annotations->destructive );
		$this->assertTrue( $ability->annotations->open_world );
		$this->assertTrue( $ability->spends_quota );
		$this->assertTrue( $ability->background );
		$this->assertSame( Confirm::Never, $ability->confirm );
		$this->assertNotNull( $ability->preview );
		$this->assertArrayNotHasKey( 'confirm', $ability->input_schema['properties'] );
		$this->assertArrayHasKey( 'dry_run', $ability->input_schema['properties'] );
		$this->assertSame( array( 'urls' ), $ability->input_schema['required'] );
		$this->assertSame( array( 'dry_run', 'total', 'quota_left_today' ), $ability->output_schema['required'] );
		foreach ( array( 'get-bulk-add-status', '422', '409', '429', 'dry_run' ) as $words ) {
			$this->assertStringContainsString( $words, $ability->description );
		}
	}

	public function test_start_bulk_add_schema_accepts_valid_input(): void {
		$this->assertTrue( $this->accepts( 'affibloom/start-bulk-add', array( 'urls' => array( 'https://a.example/1' ) ) ) );
		$this->assertTrue( $this->accepts( 'affibloom/start-bulk-add', array( 'urls' => array_fill( 0, 10, 'https://a.example/1' ) ) ) );
		$this->assertTrue( $this->accepts( 'affibloom/start-bulk-add', array( 'urls' => array( 'B0ABCDEFGH', '' ), 'dry_run' => true ) ) );
	}

	public function test_start_bulk_add_schema_rejects_bad_input(): void {
		$bad = array(
			'no urls'            => array(),
			'an empty list'      => array( 'urls' => array() ),
			'a string'           => array( 'urls' => 'https://a.example/1' ),
			'a number in a list' => array( 'urls' => array( 5 ) ),
			'a wide ceiling'     => array( 'urls' => array_fill( 0, 51, 'https://a.example/1' ) ),
			'dry_run as a word'  => array( 'urls' => array( 'https://a.example/1' ), 'dry_run' => 'yes' ),
			'an unknown key'     => array( 'urls' => array( 'https://a.example/1' ), 'confirm' => true ),
		);
		foreach ( $bad as $why => $input ) {
			$this->assertFalse( $this->accepts( 'affibloom/start-bulk-add', $input ), $why );
		}
	}

	public function test_start_bulk_add_permits_a_products_user_and_refuses_anyone_else(): void {
		$permit = ( new Runner( AgentLogTest::silent() ) )->permit( $this->ability( 'affibloom/start-bulk-add' ) );

		$this->assertTrue( $permit( array( 'urls' => array( 'https://a.example/1' ) ) ) );
		$this->caps = array( 'edit_posts', 'affibloom_insert_boxes', 'affibloom_settings' );
		$this->assertFalse( $permit( array( 'urls' => array( 'https://a.example/1' ) ) ) );
		$this->caps = array();
		$this->assertFalse( $permit( array( 'urls' => array( 'https://a.example/1' ) ) ) );
	}

	public function test_a_run_is_started_with_the_cleaned_links_and_the_answer_passes_the_output_schema(): void {
		$this->left = 5000;

		$answer = $this->call( 'affibloom/start-bulk-add', array( 'urls' => array( '  https://a.example/1  ', '', '   ', 'https://a.example/2' ) ) );

		$this->assertSame(
			array(
				'dry_run'          => false,
				'total'            => 2,
				'quota_left_today' => 5000,
			),
			$answer
		);
		$this->assertSame( array( 'https://a.example/1', 'https://a.example/2' ), $this->run->pending );
		$this->assertSame( array( 'save run', 'dispatch' ), $this->writes );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'affibloom/start-bulk-add' )->output_schema, $answer ) );
	}

	public function test_ten_links_are_fine_and_blank_items_do_not_count_toward_the_limit(): void {
		$urls = array_map( static fn( int $i ): string => 'https://a.example/' . $i, range( 1, 10 ) );

		$answer = $this->call( 'affibloom/start-bulk-add', array( 'urls' => array_merge( $urls, array( '', ' ' ) ) ) );

		$this->assertSame( 10, $answer['total'] );
	}

	public function test_more_than_ten_links_is_422_and_nothing_is_started(): void {
		$urls = array_map( static fn( int $i ): string => 'https://a.example/' . $i, range( 1, 11 ) );

		$answer = $this->call( 'affibloom/start-bulk-add', array( 'urls' => $urls ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_invalid_input', $answer->get_error_code() );
		$this->assertSame( 422, $answer->get_error_data()['status'] );
		$this->assertSame( array(), $this->writes );
		$this->assertNull( $this->run );
	}

	public function test_more_than_ten_links_is_refused_in_a_dry_run_too(): void {
		$urls = array_map( static fn( int $i ): string => 'https://a.example/' . $i, range( 1, 11 ) );

		$answer = $this->call( 'affibloom/start-bulk-add', array( 'urls' => $urls, 'dry_run' => true ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 422, $answer->get_error_data()['status'] );
	}

	public function test_only_blank_items_is_422_on_urls(): void {
		$answer = $this->call( 'affibloom/start-bulk-add', array( 'urls' => array( '', '  ' ) ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_invalid_field', $answer->get_error_code() );
		$this->assertSame( 422, $answer->get_error_data()['status'] );
		$this->assertSame( array( 'urls' ), array_keys( $answer->get_error_data()['fields'] ) );
	}

	public function test_a_run_that_is_going_is_409(): void {
		$this->call( 'affibloom/start-bulk-add', array( 'urls' => array( 'https://a.example/1' ) ) );
		$this->writes = array();

		$answer = $this->call( 'affibloom/start-bulk-add', array( 'urls' => array( 'https://a.example/2' ) ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_bulk_running', $answer->get_error_code() );
		$this->assertSame( 409, $answer->get_error_data()['status'] );
		$this->assertSame( array(), $this->writes );
	}

	public function test_background_work_is_refused_at_the_quota_reserve_before_anything_starts(): void {
		$this->left = GuardedCatalog::RESERVE;

		$answer = $this->call( 'affibloom/start-bulk-add', array( 'urls' => array( 'https://a.example/1' ) ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_quota_low', $answer->get_error_code() );
		$this->assertSame( 429, $answer->get_error_data()['status'] );
		$this->assertSame( array(), $this->writes );
	}

	public function test_full_job_slots_refuse_with_429_busy_before_anything_starts(): void {
		$this->busy = true;

		$answer = $this->call( 'affibloom/start-bulk-add', array( 'urls' => array( 'https://a.example/1' ) ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_busy', $answer->get_error_code() );
		$this->assertSame( 429, $answer->get_error_data()['status'] );
		$this->assertSame( array(), $this->writes );
	}

	public function test_a_dry_run_counts_amazon_links_and_calls_no_write_method(): void {
		$this->left = GuardedCatalog::RESERVE;
		$this->busy = true;

		$answer = $this->call( 'affibloom/start-bulk-add', array( 'urls' => array( 'https://www.amazon.com/dp/B0AAAAAAA1', 'b0bbbbbbb2', 'https://example.com/boots', '' ), 'dry_run' => true ) );

		$this->assertSame(
			array(
				'total'            => 3,
				'amazon_links'     => 2,
				'quota_left_today' => GuardedCatalog::RESERVE,
				'dry_run'          => true,
			),
			$answer
		);
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'affibloom/start-bulk-add' )->output_schema, $answer ) );
		$this->assertSame( array(), $this->writes, 'No run is saved and no job woken' );
		$this->assertNull( $this->run );
		$this->assertSame( array(), $this->products->saved );
	}

	public function test_a_dry_run_with_confirm_true_is_still_a_dry_run(): void {
		// `confirm` is not in this ability's schema (core refuses it); the Runner still lets the dry run win if it arrives.
		$answer = $this->call( 'affibloom/start-bulk-add', array( 'urls' => array( 'https://example.com/boots' ), 'dry_run' => true, 'confirm' => true ) );

		$this->assertTrue( $answer['dry_run'] );
		$this->assertSame( array(), $this->writes );
	}
}
