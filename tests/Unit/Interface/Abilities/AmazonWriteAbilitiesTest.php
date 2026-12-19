<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\AmazonLookup;
use Affibloom\Application\Amazon\AmazonSearchService;
use Affibloom\Application\Amazon\BannerDismissals;
use Affibloom\Application\Amazon\BulkSyncService;
use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Amazon\SearchRefused;
use Affibloom\Application\Amazon\SearchResults;
use Affibloom\Application\Jobs\JobSlots;
use Affibloom\Application\Logs\LoggedCatalog;
use Affibloom\Application\Logs\Logger;
use Affibloom\Application\Settings\SettingsService;
use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Upgrade\UpgradeLock;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Amazon\Availability;
use Affibloom\Domain\Amazon\BulkSyncRun;
use Affibloom\Domain\Amazon\BulkSyncRunRepository;
use Affibloom\Domain\Amazon\CatalogItem;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\CredentialsRepository;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Domain\Amazon\Marketplace;
use Affibloom\Domain\Amazon\PendingAmazonSync;
use Affibloom\Domain\Amazon\Refusal;
use Affibloom\Domain\Amazon\RequestLog;
use Affibloom\Domain\Amazon\SearchPage;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Extension\AmazonAccess;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AgentLog;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\AmazonWriteAbilities;
use Affibloom\Interface\Abilities\RateGuard;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryRequestLedger;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use RuntimeException;
use WP_Error;

/**
 * Phase A, Tasks AG43 and AG44: search-amazon, lookup-amazon-item, refresh-product-amazon and start-amazon-bulk-sync, over
 * the real search, lookup, refresh, bulk sync and quota guard with Amazon itself mocked (FakeAmazonCatalog). The credentials are made-up values; no test asks the real Amazon.
 */
final class AmazonWriteAbilitiesTest extends TestCase {

	private const NOW = 1797588000;

	private const SECRET = 'test-secret-9f3a';

	private const CREDENTIAL_ID = 'test-credential-id-77b';

	private FakeAmazonCatalog $catalog;

	private InMemoryCredentials $credentials;

	private InMemoryAmazonProducts $products;

	private InMemorySettingsRepository $settings;

	/** @var array<string, CatalogItem> What the person was shown, by ASIN. */
	private array $shown = array();

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_products' );

	private int $left = GuardedCatalog::DAILY_LIMIT;

	/** @var array<string, mixed> The transients the rate limit keeps. */
	private array $transients = array();

	/** @var list<string> The services the definitions were asked to build. */
	private array $built = array();

	private InMemoryProductRepository $library;

	/** @var list<int> The products bulk sync would offer. */
	public array $pending = array();

	/** The bulk sync run the site holds. */
	public ?BulkSyncRun $run = null;

	/** How many times a run was saved. */
	public int $run_saves = 0;

	/** How many times the background job was woken. */
	public int $woken = 0;

	/** Whether both background slots are taken. */
	private bool $slots_full = false;

	/** @var list<string> Every line the agent log and the Amazon log were asked to write. */
	public array $log_lines = array();

	/** @var list<string> Every action a call did (name and arguments, as JSON). */
	private array $actions = array();

	/** Where the card's service keeps the credentials, when a test replaces the in-memory ones. */
	private ?CredentialsRepository $credentials_repository = null;

	protected function setUp(): void {
		parent::setUp();
		$this->catalog     = new FakeAmazonCatalog();
		$this->credentials = new InMemoryCredentials( new Credentials( self::CREDENTIAL_ID, self::SECRET, 'tag-20', '3.1' ) );
		$this->products    = new InMemoryAmazonProducts();
		$this->settings    = new InMemorySettingsRepository( array( 'default_country' => 'us' ) );
		$this->transients  = array();
		$this->shown       = array();
		$this->built       = array();
		$this->library     = new InMemoryProductRepository();
		$this->pending     = array();
		$this->run         = null;
		$this->run_saves   = 0;
		$this->woken       = 0;
		$this->slots_full  = false;
		$this->log_lines   = array();
		$this->actions     = array();
		$this->credentials_repository = null;
		Functions\when( '__' )->returnArg();
		Functions\when( 'do_action' )->alias(
			function ( string $name, ...$arguments ): void {
				$this->actions[] = $name . ' ' . json_encode( $arguments );
			}
		);
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ): string => (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) );
		Functions\when( '_n' )->alias( static fn( string $one, string $many, int $count ): string => 1 === $count ? $one : $many );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'get_transient' )->alias( fn( string $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $name, $value ): bool {
				$this->transients[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
	}

	public function shown( int $user, array $items ): void {
		foreach ( $items as $item ) {
			$this->shown[ strtoupper( $item->asin ) ] = $item;
		}
	}

	public function shown_item( string $asin ): ?CatalogItem {
		return $this->shown[ strtoupper( $asin ) ] ?? null;
	}

	private function data(): AmazonDataService {
		return new AmazonDataService( $this->credentials, $this->catalog, $this->products, $this->library );
	}

	private function sync_service(): BulkSyncService {
		$test     = $this;
		$pending  = new class( $test ) implements PendingAmazonSync {
			public function __construct( private AmazonWriteAbilitiesTest $test ) {}

			public function ids( int $limit = 0 ): array {
				return $limit > 0 ? array_slice( $this->test->pending, 0, $limit ) : $this->test->pending;
			}
		};
		$runs     = new class( $test ) implements BulkSyncRunRepository {
			public function __construct( private AmazonWriteAbilitiesTest $test ) {}

			public function get(): ?BulkSyncRun {
				return $this->test->run;
			}

			public function save( BulkSyncRun $run ): void {
				++$this->test->run_saves;
				$this->test->run = $run;
			}
		};
		$none     = new class() implements BannerDismissals {
			public function get( int $user ): string {
				return '';
			}

			public function set( int $user, string $fingerprint ): void {}
		};
		$job      = new class( $test ) implements BackgroundJob {
			public function __construct( private AmazonWriteAbilitiesTest $test ) {}

			public function dispatch( int $delay = 0 ): void {
				++$this->test->woken;
			}
		};

		return new BulkSyncService( $pending, $runs, $none, $job, $this->data(), $this->library, new LinkNormaliser( new LinkResolver( new FakePageFetcher( array() ) ), $this->settings ), $this->settings, static fn(): float => (float) self::NOW, static function ( int $seconds ): void {} );
	}

	private function product_service(): ProductService {
		$resolver = new LinkResolver( new FakePageFetcher( array() ) );
		$links    = new LinkNormaliser( $resolver, $this->settings );

		return new ProductService( $this->library, $resolver, $this->settings, new ProductInput( $links ), $links, $this->data() );
	}

	private function search_service(): AmazonSearchService {
		$test    = $this;
		$results = new class( $test ) implements SearchResults {
			public function __construct( private AmazonWriteAbilitiesTest $test ) {}

			public function remember( int $user, array $items ): void {
				$this->test->shown( $user, $items );
			}

			public function find( int $user, string $asin ): ?CatalogItem {
				return $this->test->shown_item( $asin );
			}
		};

		return new AmazonSearchService( $this->data(), $this->catalog, $this->settings, $results );
	}

	private function lookup_service(): AmazonLookup {
		return new AmazonLookup( new CredentialsService( $this->credentials, $this->catalog, $this->settings ), $this->catalog, $this->products );
	}

	/** The Amazon log's and the agent log's writer: both end in $log_lines. */
	private function logger(): Logger {
		return new class( $this ) implements Logger {
			public function __construct( private AmazonWriteAbilitiesTest $test ) {}

			public function write( LogType $type, string $message, bool $force = false ): void {
				$this->test->log_lines[] = $type->name . ' ' . $message;
			}
		};
	}

	private function agent_log(): AgentLog {
		return new AgentLog( $this->logger(), static fn(): string => 'admin', static fn(): bool => true );
	}

	/** The card's service, over Amazon as the plugin logs it (LoggedCatalog). */
	private function credentials_service( ?CredentialsRepository $repository = null ): CredentialsService {
		return new CredentialsService( $repository ?? $this->credentials, new LoggedCatalog( $this->catalog, $this->logger() ), $this->settings );
	}

	private function quota(): GuardedCatalog {
		return new GuardedCatalog( new FakeAmazonCatalog(), new InMemoryRequestLedger( new RequestLog( gmdate( 'Y-m-d', self::NOW ), GuardedCatalog::DAILY_LIMIT - $this->left, 0.0, 0 ) ), static fn(): float => (float) self::NOW );
	}

	/** @return list<Ability> */
	private function abilities(): array {
		return ( new AmazonWriteAbilities(
			function (): AmazonSearchService {
				$this->built[] = 'search';

				return $this->search_service();
			},
			function (): AmazonLookup {
				$this->built[] = 'lookup';

				return $this->lookup_service();
			},
			function (): GuardedCatalog {
				$this->built[] = 'quota';

				return $this->quota();
			},
			function (): AmazonDataService {
				$this->built[] = 'refresh';

				return $this->data();
			},
			function (): BulkSyncService {
				$this->built[] = 'sync';

				return $this->sync_service();
			},
			function (): ProductService {
				$this->built[] = 'products';

				return $this->product_service();
			},
			function (): CredentialsService {
				$this->built[] = 'credentials';

				return $this->credentials_service( $this->credentials_repository );
			},
			function (): SettingsService {
				$this->built[] = 'settings';

				return new SettingsService( $this->settings );
			}
		) )->abilities();
	}

	private function ability( string $name ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( 'affibloom/' . $name === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( "$name is not defined" );
	}

	private function runner(): Runner {
		$slot  = new class( $this->slots_full ) implements UpgradeLock {
			public function __construct( private bool $held ) {}
			public function acquire(): bool {
				return ! $this->held;
			}
			public function release(): void {}
			public function is_held(): bool {
				return $this->held;
			}
		};
		$guard = new RateGuard( $this->quota(), new JobSlots( array( $slot, $slot ), new InMemorySettingsRepository( array( 'process_limit' => true ) ) ), static fn(): int => self::NOW );

		return new Runner( $this->agent_log(), static fn(): RateGuard => $guard );
	}

	private function call( string $name, array $input ): mixed {
		return $this->runner()->execute( $this->ability( $name ) )( $input );
	}

	private function permitted( string $name, array $input ): bool {
		return $this->runner()->permit( $this->ability( $name ) )( $input );
	}

	private function assertRefused( mixed $answer, string $code, int $status ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( $status, $answer->get_error_data()['status'] );

		return $answer;
	}

	private static function accepts( Ability $ability, array $input ): bool {
		return array() === ProductWriteAbilitiesTest::problems( $ability->input_schema, $input );
	}

	private static function result( string $asin, string $title = 'A kettle' ): CatalogItem {
		return new CatalogItem( $asin, $title, 'https://m.media-amazon.com/images/I/1.jpg', '$9.99', 'USD', '$2.00', 17, '$11.99', Availability::from_listing( 'IN_STOCK', 'In Stock' ), array( 'Fast', 'Quiet' ), 'https://www.amazon.com/dp/' . $asin );
	}

	private static function stored( string $asin = 'B0CACHED01', string $country = 'us' ): AmazonProduct {
		return new AmazonProduct( $asin, $country, 'Cached kettle', '$19.99', 'USD', 'https://www.amazon.com/dp/' . $asin, 'https://www.amazon.com/dp/' . $asin . '?tag=x-20', 'https://m.media-amazon.com/2.jpg', true, '$5.00', 20, '$24.99', array( 'Fast' ), 'imported', '2026-12-18 10:00:00', true );
	}

	/** Amazon knows an item, and the day's quota has this many calls left. */
	private function known( string $asin = 'B0LIVE0001' ): void {
		$this->catalog->items[ $asin ] = self::result( $asin );
	}

	// What the abilities are.

	public function test_the_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$search = $this->ability( 'search-amazon' );
		$lookup = $this->ability( 'lookup-amazon-item' );

		$this->assertSame( array( 'rest:GET /amazon/search' ), $search->covers );
		$this->assertSame( array( 'cli:wp affibloom amazon get', 'ext:Api::amazon_product' ), $lookup->covers );
		foreach ( array( $search, $lookup ) as $ability ) {
			$this->assertFalse( $ability->annotations->readonly, $ability->name );
			$this->assertFalse( $ability->annotations->destructive, $ability->name );
			$this->assertFalse( $ability->annotations->idempotent, $ability->name );
			$this->assertTrue( $ability->annotations->open_world, $ability->name );
			$this->assertTrue( $ability->spends_quota, $ability->name );
			$this->assertFalse( $ability->background, $ability->name );
			$this->assertSame( Confirm::Never, $ability->confirm, $ability->name );
			$this->assertNull( $ability->preview, $ability->name );
			$this->assertNotNull( $ability->spends_quota_when, $ability->name );
		}
		$this->assertSame( array( 'items', 'page', 'has_more', 'quota_left_today' ), $search->output_schema['required'] );
		$this->assertSame( array( 'source', 'item', 'raw', 'quota_left_today' ), $lookup->output_schema['required'] );
	}

	public function test_the_descriptions_say_what_is_true_by_code_and_status(): void {
		$search = $this->ability( 'search-amazon' )->description;
		foreach ( array( 'an hour', 'create-products', 'search_selections', 'affibloom_quota_low', '429', 'affibloom_rate_limited', 'retry_after', 'affibloom_search_not_configured', '409', 'affibloom_search_unavailable', '503', 'affibloom_search_failed', '502', 'ability_invalid_input', 'quota_left_today', 'reserve', 'has_more' ) as $words ) {
			$this->assertStringContainsString( $words, $search, $words );
		}
		$lookup = $this->ability( 'lookup-amazon-item' )->description;
		foreach ( array( 'cached_only', 'amazon_product', 'raw', 'settings right', 'all_resources', 'resources', 'affibloom_amazon_not_configured', 'affibloom_amazon_refused', 'affibloom_amazon_item_not_found', 'affibloom_amazon_unavailable', 'affibloom_amazon_failed', 'affibloom_invalid_input', 'affibloom_quota_low', 'affibloom_rate_limited', 'retry_after', 'ability_invalid_input', 'never answered', 'still counts towards the 30', 'quota_left_today' ) as $words ) {
			$this->assertStringContainsString( $words, $lookup, $words );
		}
	}

	public function test_the_input_schemas_take_what_the_abilities_say(): void {
		$search = $this->ability( 'search-amazon' );
		$lookup = $this->ability( 'lookup-amazon-item' );

		$this->assertTrue( self::accepts( $search, array( 'keywords' => 'kettle' ) ) );
		$this->assertTrue( self::accepts( $search, array( 'keywords' => 'kettle', 'page' => 10 ) ) );
		$this->assertFalse( self::accepts( $search, array() ), 'keywords is required' );
		$this->assertFalse( self::accepts( $search, array( 'keywords' => '' ) ) );
		$this->assertFalse( self::accepts( $search, array( 'keywords' => str_repeat( 'k', 201 ) ) ), 'keywords are bounded' );
		$this->assertFalse( self::accepts( $search, array( 'keywords' => 'kettle', 'page' => 0 ) ) );
		$this->assertSame( 10, $search->input_schema['properties']['page']['maximum'], 'The shared schema check has no maximum; the schema carries it for core' );
		$this->assertSame( 1, $search->input_schema['properties']['page']['minimum'] );
		$this->assertFalse( self::accepts( $search, array( 'keywords' => 'kettle', 'page' => '2' ) ) );
		$this->assertFalse( self::accepts( $search, array( 'keywords' => 'kettle', 'country' => 'us' ) ) );

		$this->assertTrue( self::accepts( $lookup, array( 'asin' => 'B0LIVE0001' ) ) );
		$this->assertTrue( self::accepts( $lookup, array( 'asin' => 'b0live0001', 'country' => 'gb', 'cached_only' => true ) ) );
		$this->assertTrue( self::accepts( $lookup, array( 'asin' => 'B0LIVE0001', 'raw' => true, 'resources' => array( 'itemInfo.title' ) ) ) );
		$this->assertFalse( self::accepts( $lookup, array() ), 'asin is required' );
		foreach ( array( '', 'B0 LIVE', 'B0-LIVE', str_repeat( 'A', 21 ), 5 ) as $asin ) {
			$this->assertFalse( self::accepts( $lookup, array( 'asin' => $asin ) ), json_encode( $asin ) );
		}
		$this->assertFalse( self::accepts( $lookup, array( 'asin' => 'B0LIVE0001', 'raw' => 'true' ) ) );
		$this->assertFalse( self::accepts( $lookup, array( 'asin' => 'B0LIVE0001', 'resources' => array() ) ) );
		$this->assertFalse( self::accepts( $lookup, array( 'asin' => 'B0LIVE0001', 'resources' => array( 'a b' ) ) ) );
		$this->assertFalse( self::accepts( $lookup, array( 'asin' => 'B0LIVE0001', 'resources' => 'itemInfo.title' ) ) );
		$this->assertFalse( self::accepts( $lookup, array( 'asin' => 'B0LIVE0001', 'secret' => 'x' ) ), 'no credential is ever input' );
		$this->assertSame( array_keys( Marketplace::names() ), $lookup->input_schema['properties']['country']['enum'], 'The shared schema check has no enum; the schema carries it for core' );
		$this->assertContains( 'gb', $lookup->input_schema['properties']['country']['enum'] );
		$this->assertNotContains( 'zz', $lookup->input_schema['properties']['country']['enum'] );
	}

	// Permission.

	public function test_without_the_products_right_nothing_is_built(): void {
		$this->caps = array( 'edit_posts' );

		$this->assertFalse( $this->permitted( 'search-amazon', array( 'keywords' => 'kettle' ) ) );
		$this->assertFalse( $this->permitted( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ) );
		$this->assertSame( array(), $this->built, 'The permission callback built no service' );
		$this->caps = array( 'affibloom_products' );
		$this->assertTrue( $this->permitted( 'search-amazon', array( 'keywords' => 'kettle' ) ) );
		$this->assertTrue( $this->permitted( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ) );
		$this->assertTrue( $this->permitted( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001', 'cached_only' => true ) ) );
		$this->assertSame( array(), $this->built );
	}

	public function test_raw_needs_the_settings_right_as_well(): void {
		$raw = array(
			'asin' => 'B0LIVE0001',
			'raw'  => true,
		);

		$this->assertFalse( $this->permitted( 'lookup-amazon-item', $raw ), 'The products right alone is not enough for raw' );
		$this->assertFalse( $this->permitted( 'lookup-amazon-item', $raw + array( 'all_resources' => true ) ) );
		$this->assertTrue( $this->permitted( 'lookup-amazon-item', array_merge( $raw, array( 'raw' => false ) ) ), 'raw: false is an ordinary lookup' );
		$this->caps = array( 'affibloom_settings' );
		$this->assertFalse( $this->permitted( 'lookup-amazon-item', $raw ), 'The settings right alone is not enough either' );
		$this->assertFalse( $this->permitted( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ) );
		$this->caps = array( 'affibloom_products', 'affibloom_settings' );
		$this->assertTrue( $this->permitted( 'lookup-amazon-item', $raw ) );
		$this->assertSame( array(), $this->built, 'No service was built to decide' );
	}

	public function test_a_refused_raw_call_asks_amazon_nothing(): void {
		$answer = $this->runner()->permit( $this->ability( 'lookup-amazon-item' ) )( array( 'asin' => 'B0LIVE0001', 'raw' => true ) );

		$this->assertFalse( $answer );
		$this->assertSame( array(), $this->catalog->raw );
	}

	// search-amazon.

	public function test_a_search_answers_the_tabs_items_and_keeps_them_for_create_products(): void {
		$this->catalog->search = new SearchPage( array( self::result( 'B0SEARCH01', 'First' ), self::result( 'B0SEARCH02', '' ) ), 35, 2 );

		$answer = $this->call(
			'search-amazon',
			array(
				'keywords' => ' <b>kettle</b> ',
				'page'     => 2,
			)
		);

		$this->assertSame( 'B0SEARCH01', $answer['items'][0]['asin'] );
		$this->assertSame( 'First', $answer['items'][0]['title'] );
		$this->assertSame( 'B0SEARCH02', $answer['items'][1]['title'], 'The title falls back to the ASIN' );
		$this->assertSame( 2, $answer['page'] );
		$this->assertTrue( $answer['has_more'] );
		$this->assertSame( GuardedCatalog::DAILY_LIMIT, $answer['quota_left_today'] );
		$this->assertSame( array( array( 'kettle', 2, 'us' ) ), $this->catalog->searched, 'Cleaned as the REST route cleans it' );
		$this->assertSame( array( 'https://www.amazon.com/dp/B0SEARCH01', 'https://www.amazon.com/dp/B0SEARCH02' ), $this->search_service()->selected( 7, array( 'b0search01', 'B0SEARCH02' ) ), 'create-products reads these results' );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'search-amazon' )->output_schema, $answer ) );
	}

	public function test_a_search_answers_what_rest_answers(): void {
		$this->catalog->search = new SearchPage( array( self::result( 'B0SEARCH01' ) ), 1, 1 );
		$this->settings        = new InMemorySettingsRepository( array( 'default_country' => 'gb' ) );
		$this->catalog->search = new SearchPage( array( new CatalogItem( 'B0SEARCH01', 'Kettle', 'http://insecure.example/1.jpg', '$9', 'USD', '', 0, '', Availability::none(), array(), '' ) ), 1, 1 );

		$answer = $this->call( 'search-amazon', array( 'keywords' => 'kettle' ) );

		$this->assertSame(
			array(
				array(
					'asin'  => 'B0SEARCH01',
					'title' => 'Kettle',
					'image' => '',
					'price' => '$9',
					'url'   => 'https://www.amazon.co.uk/dp/B0SEARCH01',
				),
			),
			$answer['items']
		);
		$this->assertFalse( $answer['has_more'] );
		$this->assertSame( 1, $answer['page'] );
	}

	public function test_blank_keywords_ask_amazon_nothing_and_still_work_at_the_reserve(): void {
		$this->left = GuardedCatalog::RESERVE;

		$answer = $this->call( 'search-amazon', array( 'keywords' => '  ' ) );

		$this->assertSame( array( 'items' => array(), 'page' => 1, 'has_more' => false, 'quota_left_today' => GuardedCatalog::RESERVE ), $answer );
		$this->assertSame( array(), $this->catalog->searched );
	}

	public function test_a_search_at_the_reserve_is_refused_before_amazon_is_asked(): void {
		$this->left = GuardedCatalog::RESERVE;

		$this->assertRefused( $this->call( 'search-amazon', array( 'keywords' => 'kettle' ) ), 'affibloom_quota_low', 429 );
		$this->left = GuardedCatalog::RESERVE + 1;
		$this->assertIsArray( $this->call( 'search-amazon', array( 'keywords' => 'kettle' ) ) );
		$this->assertCount( 1, $this->catalog->searched, 'Only the call above the reserve asked Amazon' );
	}

	public function test_the_thirty_first_call_in_a_minute_is_rate_limited(): void {
		$this->transients['affibloom_ability_rate_7'] = array(
			'start' => self::NOW - 20,
			'count' => 30,
		);

		$answer = $this->assertRefused( $this->call( 'search-amazon', array( 'keywords' => 'kettle' ) ), 'affibloom_rate_limited', 429 );

		$this->assertSame( 40, $answer->get_error_data()['retry_after'] );
		$this->assertSame( array(), $this->catalog->searched );
		$this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ), 'affibloom_rate_limited', 429 );
		$this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0CACHED01', 'cached_only' => true ) ), 'affibloom_rate_limited', 429 );
	}

	public function test_a_search_without_credentials_or_with_refused_ones_is_409(): void {
		$this->credentials->stored = new Credentials();
		$this->assertRefused( $this->call( 'search-amazon', array( 'keywords' => 'kettle' ) ), 'affibloom_search_not_configured', 409 );

		$this->credentials->stored  = new Credentials( self::CREDENTIAL_ID, self::SECRET, 'tag-20', '3.1' );
		$this->credentials->refusal = new Refusal( 'HTTP 401, invalid_client', '2026-12-19 10:00:00' );
		$this->assertRefused( $this->call( 'search-amazon', array( 'keywords' => 'kettle' ) ), 'affibloom_search_not_configured', 409 );
		$this->assertSame( array(), $this->catalog->searched );
	}

	public function test_a_throttled_or_unavailable_amazon_is_503_and_an_error_answer_502(): void {
		$this->catalog->throttled = 30;
		$this->assertRefused( $this->call( 'search-amazon', array( 'keywords' => 'kettle' ) ), 'affibloom_search_unavailable', 503 );

		$this->catalog->throttled = 0;
		$this->catalog->failing   = true;
		$this->assertRefused( $this->call( 'search-amazon', array( 'keywords' => 'kettle' ) ), 'affibloom_search_unavailable', 503 );

		$this->catalog->failing   = false;
		$this->catalog->api_error = true;
		$this->assertRefused( $this->call( 'search-amazon', array( 'keywords' => 'kettle' ) ), 'affibloom_search_failed', 502 );
		$this->assertSame( array(), $this->shown, 'A failed search keeps nothing' );
	}

	public function test_the_search_refusal_reasons_are_the_ones_the_description_lists(): void {
		$this->assertSame( array( 'not_configured', 'unavailable', 'failed' ), array( SearchRefused::NOT_CONFIGURED, SearchRefused::UNAVAILABLE, SearchRefused::FAILED ) );
	}

	// lookup-amazon-item.

	public function test_a_lookup_answers_the_item_from_amazon(): void {
		$this->known();

		$answer = $this->call( 'lookup-amazon-item', array( 'asin' => 'b0live0001' ) );

		$this->assertSame(
			array(
				'source'           => 'amazon',
				'item'             => array(
					'asin'            => 'B0LIVE0001',
					'country'         => 'us',
					'title'           => 'A kettle',
					'image'           => 'https://m.media-amazon.com/images/I/1.jpg',
					'price'           => '$9.99',
					'currency'        => 'USD',
					'savings'         => '$2.00',
					'savings_percent' => 17,
					'basis'           => '$11.99',
					'in_stock'        => true,
					'availability'    => 'IN_STOCK: In Stock',
					'features'        => array( 'Fast', 'Quiet' ),
					'url'             => 'https://www.amazon.com/dp/B0LIVE0001',
				),
				'raw'              => null,
				'quota_left_today' => GuardedCatalog::DAILY_LIMIT,
			),
			$answer
		);
		$this->assertSame( 1, $this->catalog->asked );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'lookup-amazon-item' )->output_schema, $answer ) );
	}

	public function test_the_store_is_the_one_named_or_the_default(): void {
		$this->known();
		$this->settings = new InMemorySettingsRepository( array( 'default_country' => 'gb' ) );

		$this->assertSame( 'gb', $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) )['item']['country'] );
		$this->assertSame( 'de', $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001', 'country' => 'de' ) )['item']['country'] );
	}

	public function test_a_lookup_at_the_reserve_is_refused_but_cached_only_still_works(): void {
		$this->known();
		$this->products->save( self::stored() );
		$this->left = GuardedCatalog::RESERVE;

		$this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ), 'affibloom_quota_low', 429 );
		$this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001', 'raw' => true ) + array() ), 'affibloom_quota_low', 429 );
		$this->assertSame( 0, $this->catalog->asked );

		$answer = $this->call( 'lookup-amazon-item', array( 'asin' => 'B0CACHED01', 'cached_only' => true ) );

		$this->assertSame( 'cache', $answer['source'] );
		$this->assertSame( 'Cached kettle', $answer['item']['title'] );
		$this->assertSame( GuardedCatalog::RESERVE, $answer['quota_left_today'] );
		$this->assertSame( 0, $this->catalog->asked );
	}

	public function test_a_cached_call_makes_no_amazon_call_and_needs_no_credentials(): void {
		$this->credentials->stored = new Credentials();
		$this->products->save( self::stored() );

		$this->call( 'lookup-amazon-item', array( 'asin' => 'B0CACHED01', 'cached_only' => true ) );
		$this->call( 'lookup-amazon-item', array( 'asin' => 'B0NOTHING1', 'cached_only' => true ) );

		$this->assertSame( 0, $this->catalog->asked );
		$this->assertSame( array(), $this->catalog->raw );
		$this->assertSame( array(), $this->catalog->batches );
		$this->assertSame( array(), $this->catalog->searched );
	}

	public function test_a_cached_answer_is_what_the_extension_api_gives(): void {
		$this->products->save( self::stored() );
		$extension = ( new AmazonAccess( $this->products ) )->product( 'B0CACHED01', 'us' );

		$answer = $this->call( 'lookup-amazon-item', array( 'asin' => 'b0cached01', 'cached_only' => true ) )['item'];

		$this->assertNotNull( $extension );
		$this->assertSame( $extension['name'], $answer['title'] );
		$this->assertSame( $extension['price'], $answer['price'] );
		$this->assertSame( $extension['currency'], $answer['currency'] );
		$this->assertSame( $extension['base_url'], $answer['url'] );
		$this->assertSame( $extension['image'], $answer['image'] );
		$this->assertSame( ! $extension['out_of_stock'], $answer['in_stock'] );
		$this->assertSame( $extension['savings_amount'], $answer['savings'] );
		$this->assertSame( $extension['savings_percent'], $answer['savings_percent'] );
		$this->assertSame( $extension['savings_basis'], $answer['basis'] );
		$this->assertSame( $extension['features'], $answer['features'] );
		$this->assertSame( $extension['last_updated'], $answer['last_updated'] );
		$this->assertSame( $extension['source'], $answer['stored_source'] );
		$this->assertSame( $extension['monetized_url'], $answer['monetized_url'] );
		$this->assertSame( $extension['is_prime'], $answer['is_prime'] );
		$this->assertSame( array_diff( AmazonAccess::FIELDS, array( 'name', 'base_url', 'image', 'out_of_stock', 'savings_amount', 'savings_basis', 'savings_percent', 'features', 'price', 'currency', 'monetized_url', 'is_prime', 'last_updated', 'source' ) ), array(), 'Every Extension field is in the cached item' );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'lookup-amazon-item' )->output_schema, $this->call( 'lookup-amazon-item', array( 'asin' => 'B0CACHED01', 'cached_only' => true ) ) ) );
	}

	public function test_the_cached_item_declares_the_extension_fields_the_live_item_cannot_give(): void {
		$item = $this->ability( 'lookup-amazon-item' )->output_schema['properties']['item'];

		$this->assertSame( 'string', $item['properties']['monetized_url']['type'] );
		$this->assertSame( 'boolean', $item['properties']['is_prime']['type'] );
		$this->assertNotContains( 'monetized_url', $item['required'] );
		$this->assertNotContains( 'is_prime', $item['required'] );
		$this->known();
		$live = $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) )['item'];
		$this->assertArrayNotHasKey( 'monetized_url', $live );
		$this->assertArrayNotHasKey( 'is_prime', $live );
	}

	public function test_the_lookup_description_explains_prices_currency_and_availability_of_stored_items(): void {
		$lookup = $this->ability( 'lookup-amazon-item' )->description;
		foreach ( array( 'display strings', 'defaults to USD', 'availability is always empty', 'monetized_url', 'is_prime', 'live item' ) as $words ) {
			$this->assertStringContainsString( $words, $lookup, $words );
		}
	}

	public function test_the_search_description_is_exact_about_blank_keywords_and_refused_credentials(): void {
		$search = $this->ability( 'search-amazon' )->description;
		$this->assertStringNotContainsString( 'Keywords that are empty once cleaned ask Amazon nothing, spend no quota and answer no items.', $search );
		foreach ( array( 'without credentials they are still a 409 affibloom_search_not_configured', 'get-amazon-status' ) as $words ) {
			$this->assertStringContainsString( $words, $search, $words );
		}
	}

	public function test_a_cached_call_for_an_item_the_site_does_not_store_answers_null_for_that_store_only(): void {
		$this->products->save( self::stored( 'B0CACHED01', 'gb' ) );

		$answer = $this->call( 'lookup-amazon-item', array( 'asin' => 'B0CACHED01', 'cached_only' => true ) );

		$this->assertSame(
			array(
				'source'           => 'cache',
				'item'             => null,
				'raw'              => null,
				'quota_left_today' => GuardedCatalog::DAILY_LIMIT,
			),
			$answer
		);
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'lookup-amazon-item' )->output_schema, $answer ) );
		$this->assertSame( 'gb', $this->call( 'lookup-amazon-item', array( 'asin' => 'B0CACHED01', 'country' => 'gb', 'cached_only' => true ) )['item']['country'] );
	}

	public function test_raw_answers_amazons_reply_as_received_and_asks_for_every_resource_by_default(): void {
		$this->caps                = array( 'affibloom_products', 'affibloom_settings' );
		$this->catalog->raw_answer = array(
			'status' => 200,
			'body'   => '{"itemsResult":{}}',
		);

		$answer = $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001', 'raw' => true ) );

		$this->assertSame(
			array(
				'source'           => 'amazon',
				'item'             => null,
				'raw'              => array(
					'status' => 200,
					'body'   => '{"itemsResult":{}}',
				),
				'quota_left_today' => GuardedCatalog::DAILY_LIMIT,
			),
			$answer
		);
		$this->assertSame( array( null ), $this->catalog->raw );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'lookup-amazon-item' )->output_schema, $answer ) );

		$this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001', 'raw' => true, 'all_resources' => true ) );
		$this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001', 'raw' => true, 'resources' => array( 'itemInfo.title', 'images.primary.large' ) ) );
		$this->assertSame( array( null, null, array( 'itemInfo.title', 'images.primary.large' ) ), $this->catalog->raw );
	}

	public function test_an_error_status_from_amazon_is_still_a_raw_answer(): void {
		$this->caps                = array( 'affibloom_products', 'affibloom_settings' );
		$this->catalog->raw_answer = array(
			'status' => 404,
			'body'   => '{"errors":[]}',
		);

		$answer = $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001', 'raw' => true ) );

		$this->assertSame( array( 'status' => 404, 'body' => '{"errors":[]}' ), $answer['raw'] );
	}

	public function test_a_combination_of_keys_that_makes_no_sense_is_400_before_anything_is_asked(): void {
		$this->caps = array( 'affibloom_products', 'affibloom_settings' );
		$bad        = array(
			array( 'cached_only' => true, 'raw' => true ),
			array( 'cached_only' => true, 'all_resources' => true ),
			array( 'cached_only' => true, 'resources' => array( 'itemInfo.title' ) ),
			array( 'resources' => array( 'itemInfo.title' ) ),
			array( 'all_resources' => true ),
			array( 'raw' => true, 'all_resources' => true, 'resources' => array( 'itemInfo.title' ) ),
		);
		foreach ( $bad as $extra ) {
			$this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) + $extra ), 'affibloom_invalid_input', 400 );
		}
		$this->assertSame( 0, $this->catalog->asked );
		$this->assertSame( array(), $this->catalog->raw );
		$this->assertIsArray( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0CACHED01', 'cached_only' => true, 'all_resources' => false ) ) );
	}

	public function test_an_asin_or_store_that_is_not_one_is_400(): void {
		$this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'not an asin' ) ), 'affibloom_invalid_input', 400 );
		$this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001', 'country' => 'zz' ) ), 'affibloom_invalid_input', 400 );
		$this->assertSame( 0, $this->catalog->asked );
	}

	public function test_without_credentials_the_lookup_is_409_and_asks_nothing(): void {
		$this->credentials->stored = new Credentials();

		$answer = $this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ), 'affibloom_amazon_not_configured', 409 );

		$this->assertSame( 'Needs the Amazon API', $answer->get_error_message() );
		$this->assertSame( 0, $this->catalog->asked );
	}

	public function test_credentials_amazon_refused_are_409_with_the_time_and_reason_in_data(): void {
		$this->credentials->refusal = new Refusal( 'HTTP 401, invalid_client', '2026-12-19 10:00:00' );

		$answer = $this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ), 'affibloom_amazon_refused', 409 );

		$this->assertStringNotContainsString( 'invalid_client', $answer->get_error_message() );
		$this->assertSame( 'HTTP 401, invalid_client', $answer->get_error_data()['reason'] );
		$this->assertSame( '2026-12-19 10:00:00', $answer->get_error_data()['at'] );
		$this->assertSame( 0, $this->catalog->asked );
	}

	public function test_a_refusal_reason_that_echoes_the_credentials_is_cleaned_everywhere(): void {
		$this->credentials->refusal = new Refusal( 'invalid_client for ' . self::CREDENTIAL_ID . ' with ' . self::SECRET, '2026-12-19 10:00:00' );

		$answer = $this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ), 'affibloom_amazon_refused', 409 );

		$text = json_encode( array( $answer->get_error_code(), $answer->get_error_message(), $answer->get_error_data() ) );
		$this->assertStringNotContainsString( self::CREDENTIAL_ID, $text );
		$this->assertStringNotContainsString( self::SECRET, $text );
		$this->assertStringContainsString( '[redacted]', $answer->get_error_data()['reason'] );
	}

	public function test_a_throttled_search_says_how_long_to_wait_in_data_only_when_amazon_did(): void {
		$this->catalog->throttled = 30;
		$answer                   = $this->assertRefused( $this->call( 'search-amazon', array( 'keywords' => 'kettle' ) ), 'affibloom_search_unavailable', 503 );
		$this->assertSame( 30, $answer->get_error_data()['retry_after'] );

		$this->catalog->throttled = 0;
		$this->catalog->failing   = true;
		$answer                   = $this->assertRefused( $this->call( 'search-amazon', array( 'keywords' => 'kettle' ) ), 'affibloom_search_unavailable', 503 );
		$this->assertArrayNotHasKey( 'retry_after', $answer->get_error_data() );
	}

	public function test_amazons_failures_are_404_503_and_502(): void {
		$this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0MISSING1' ) ), 'affibloom_amazon_item_not_found', 404 );

		$this->catalog->item_error = 'ItemNotAccessible';
		$this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0MISSING1' ) ), 'affibloom_amazon_item_not_found', 404 );

		$this->catalog->item_error = '';
		$this->catalog->throttled  = 45;
		$answer                    = $this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ), 'affibloom_amazon_unavailable', 503 );
		$this->assertSame( 45, $answer->get_error_data()['retry_after'] );

		$this->catalog->throttled = 0;
		$this->catalog->failing   = true;
		$answer                   = $this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ), 'affibloom_amazon_unavailable', 503 );
		$this->assertArrayNotHasKey( 'retry_after', $answer->get_error_data() );

		$this->catalog->failing    = false;
		$this->catalog->item_error = 'ApiError';
		$answer                    = $this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ), 'affibloom_amazon_failed', 502 );
		$this->assertSame( 'Amazon fetch failed (ApiError).', $answer->get_error_message() );
	}

	public function test_a_lookup_leaves_nothing_stored(): void {
		$this->known();

		$this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) );

		$this->assertSame( array(), $this->products->rows );
	}

	// refresh-product-amazon and start-amazon-bulk-sync (Task AG44).

	/** A published Amazon product with an ASIN, in the library. */
	private function amazon_product( string $name = 'My own words', string $asin = 'B0LIVE0001' ): int {
		$draft = Product::draft( $name, AffiliateUrl::from_string( "https://www.amazon.com/dp/$asin" ), Settings::from_array( array() ) )->with(
			array(
				'type'           => ProductType::Amazon,
				'asin'           => $asin,
				'amazon_country' => 'us',
				'image_url'      => 'https://example.com/old.jpg',
			)
		);

		return (int) $this->library->save( $draft )->id;
	}

	private function other_product(): int {
		return (int) $this->library->save( Product::draft( 'Shop', AffiliateUrl::from_string( 'https://shop.example/x' ), Settings::from_array( array() ) ) )->id;
	}

	/** @return array<string, mixed> */
	private function output( string $name ): array {
		return $this->ability( $name )->output_schema;
	}

	public function test_the_two_new_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$refresh = $this->ability( 'refresh-product-amazon' );
		$sync    = $this->ability( 'start-amazon-bulk-sync' );

		$this->assertSame( array( 'rest:POST /products/(?P<id>\d+)/amazon/refresh' ), $refresh->covers );
		$this->assertSame( array( 'rest:POST /amazon/bulk-sync', 'cron:affibloom_amazon_bulk_sync' ), $sync->covers );
		foreach ( array( $refresh, $sync ) as $ability ) {
			$this->assertFalse( $ability->annotations->readonly, $ability->name );
			$this->assertFalse( $ability->annotations->destructive, $ability->name );
			$this->assertTrue( $ability->annotations->open_world, $ability->name );
			$this->assertTrue( $ability->spends_quota, $ability->name );
			$this->assertSame( Confirm::Never, $ability->confirm, $ability->name );
		}
		$this->assertFalse( $refresh->background );
		$this->assertNotNull( $refresh->spends_quota_when );
		$this->assertNull( $refresh->preview );
		$this->assertTrue( $sync->background );
		$this->assertNull( $sync->spends_quota_when, 'A run always may spend quota' );
		$this->assertNotNull( $sync->preview );
		$this->assertSame( array( 'name', 'renamed', 'image_url', 'features', 'price', 'out_of_stock', 'last_updated', 'quota_left_today' ), $refresh->output_schema['required'] );
		$this->assertSame( array( 'dry_run', 'pending', 'quota_left_today' ), $sync->output_schema['required'] );
	}

	public function test_the_new_descriptions_say_what_is_true_by_code_and_status(): void {
		$refresh = $this->ability( 'refresh-product-amazon' )->description;
		foreach ( array( 'affibloom_not_found', '404', 'affibloom_not_amazon', '422', 'affibloom_amazon_not_configured', '409', 'affibloom_amazon_failed', '502', 'affibloom_amazon_no_image', 'https', 'affibloom_quota_low', '429', 'reserve', 'affibloom_rate_limited', 'retry_after', 'ability_invalid_input', 'quota_left_today', 'renamed', 'Features' ) as $words ) {
			$this->assertStringContainsString( $words, $refresh, $words );
		}
		$sync = $this->ability( 'start-amazon-bulk-sync' )->description;
		$this->assertStringNotContainsString( 'the most Amazon requests', $sync );
		$this->assertStringContainsString( 'refused unless the reserve still holds', $sync );
		$this->assertStringContainsString( 'it is stored only when the item has a title and an image', $refresh );
		foreach ( array( 'dry_run', 'would_sync', 'quota_needed', 'affibloom_bulk_sync_running', 'affibloom_bulk_sync_not_configured', 'affibloom_bulk_sync_nothing', '409', '400', '500', 'affibloom_quota_low', 'affibloom_busy', '429', 'affibloom_rate_limited', 'retry_after', 'ability_invalid_input', 'quota_left_today', 'get-amazon-status' ) as $words ) {
			$this->assertStringContainsString( $words, $sync, $words );
		}
	}

	public function test_the_new_input_schemas_take_what_the_abilities_say(): void {
		$refresh = $this->ability( 'refresh-product-amazon' );
		$sync    = $this->ability( 'start-amazon-bulk-sync' );

		$this->assertTrue( self::accepts( $refresh, array( 'id' => 5 ) ) );
		$this->assertFalse( self::accepts( $refresh, array() ), 'id is required' );
		$this->assertFalse( self::accepts( $refresh, array( 'id' => '5' ) ) );
		$this->assertFalse( self::accepts( $refresh, array( 'id' => 5, 'dry_run' => true ) ), 'a refresh has no dry run' );
		$this->assertFalse( self::accepts( $refresh, array( 'id' => 5, 'secret' => 'x' ) ), 'no credential is ever input' );
		$this->assertSame( 1, $refresh->input_schema['properties']['id']['minimum'] );

		$this->assertTrue( self::accepts( $sync, array() ) );
		$this->assertTrue( self::accepts( $sync, array( 'dry_run' => true ) ) );
		$this->assertFalse( self::accepts( $sync, array( 'dry_run' => 'yes' ) ) );
		$this->assertFalse( self::accepts( $sync, array( 'confirm' => true ) ), 'it needs no confirm' );
		$this->assertFalse( self::accepts( $sync, array( 'limit' => 5 ) ) );
	}

	public function test_without_the_products_right_the_new_abilities_build_nothing(): void {
		$this->caps = array( 'edit_posts' );

		$this->assertFalse( $this->permitted( 'refresh-product-amazon', array( 'id' => 5 ) ) );
		$this->assertFalse( $this->permitted( 'start-amazon-bulk-sync', array() ) );
		$this->assertFalse( $this->permitted( 'start-amazon-bulk-sync', array( 'dry_run' => true ) ) );
		$this->assertSame( array(), $this->built );
		$this->caps = array( 'affibloom_settings' );
		$this->assertFalse( $this->permitted( 'refresh-product-amazon', array( 'id' => 5 ) ), 'The settings right alone is not the products right' );
		$this->caps = array( 'affibloom_products' );
		$this->assertTrue( $this->permitted( 'refresh-product-amazon', array( 'id' => 5 ) ) );
		$this->assertTrue( $this->permitted( 'start-amazon-bulk-sync', array() ) );
		$this->assertSame( array(), $this->built );
	}

	// refresh-product-amazon.

	public function test_a_refresh_answers_what_the_rest_route_answers_and_the_quota(): void {
		$this->known( 'B0LIVE0001' );
		$id = $this->amazon_product( 'Amazon' );

		$answer = $this->call( 'refresh-product-amazon', array( 'id' => $id ) );

		$this->assertSame( array( 'name', 'renamed', 'image_url', 'features', 'price', 'out_of_stock', 'last_updated', 'quota_left_today' ), array_keys( $answer ) );
		$this->assertSame( 'A kettle', $answer['name'] );
		$this->assertTrue( $answer['renamed'] );
		$this->assertSame( 'https://m.media-amazon.com/images/I/1.jpg', $answer['image_url'] );
		$this->assertSame( array( 'Fast', 'Quiet' ), $answer['features'] );
		$this->assertSame( '$9.99', $answer['price'] );
		$this->assertFalse( $answer['out_of_stock'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $answer['last_updated'] );
		$this->assertSame( GuardedCatalog::DAILY_LIMIT, $answer['quota_left_today'] );
		$this->assertSame( 'https://m.media-amazon.com/images/I/1.jpg', $this->library->get( $id )?->image_url );
		$this->assertNotNull( $this->products->find( 'B0LIVE0001', 'us' ) );
		$this->assertSame( array(), OutputSchema::violations( $this->output( 'refresh-product-amazon' ), $answer ) );
	}

	public function test_a_refresh_keeps_an_editors_name_and_always_asks_amazon(): void {
		$this->known( 'B0LIVE0001' );
		$this->products->save( self::stored( 'B0LIVE0001' ) );
		$id = $this->amazon_product( 'My own words' );

		$answer = $this->call( 'refresh-product-amazon', array( 'id' => $id ) );

		$this->assertSame( 'My own words', $answer['name'] );
		$this->assertFalse( $answer['renamed'] );
		$this->assertSame( 1, $this->catalog->asked, 'It asks Amazon even with stored data' );
	}

	public function test_a_refresh_refuses_as_rest_does(): void {
		$this->known( 'B0LIVE0001' );

		$answer = $this->assertRefused( $this->call( 'refresh-product-amazon', array( 'id' => 999 ) ), 'affibloom_not_found', 404 );
		$this->assertSame( 'This product no longer exists.', $answer->get_error_message() );

		$answer = $this->assertRefused( $this->call( 'refresh-product-amazon', array( 'id' => $this->other_product() ) ), 'affibloom_not_amazon', 422 );
		$this->assertSame( 'Refresh is for Amazon products with an ASIN.', $answer->get_error_message() );
		$no_asin = (int) $this->library->save( Product::draft( 'Search', AffiliateUrl::from_string( 'https://www.amazon.com/s?k=kettle' ), Settings::from_array( array() ) )->with( array( 'type' => ProductType::Amazon ) ) )->id;
		$this->assertRefused( $this->call( 'refresh-product-amazon', array( 'id' => $no_asin ) ), 'affibloom_not_amazon', 422 );

		$id                        = $this->amazon_product();
		$this->credentials->stored = new Credentials();
		$answer                    = $this->assertRefused( $this->call( 'refresh-product-amazon', array( 'id' => $id ) ), 'affibloom_amazon_not_configured', 409 );
		$this->assertSame( 'Needs the Amazon API', $answer->get_error_message() );
		$this->credentials->stored  = new Credentials( self::CREDENTIAL_ID, self::SECRET, 'tag-20', '3.1' );
		$this->credentials->refusal = new Refusal( 'HTTP 401, invalid_client', '2026-12-19 10:00:00' );
		$this->assertRefused( $this->call( 'refresh-product-amazon', array( 'id' => $id ) ), 'affibloom_amazon_not_configured', 409 );
		$this->assertSame( 0, $this->catalog->asked );
	}

	public function test_an_amazon_error_is_502_with_its_kind_and_changes_nothing(): void {
		$id = $this->amazon_product();

		$answer = $this->assertRefused( $this->call( 'refresh-product-amazon', array( 'id' => $id ) ), 'affibloom_amazon_failed', 502 );
		$this->assertSame( 'Amazon fetch failed (NotFound).', $answer->get_error_message() );

		$this->catalog->throttled = 30;
		$answer                   = $this->assertRefused( $this->call( 'refresh-product-amazon', array( 'id' => $id ) ), 'affibloom_amazon_failed', 502 );
		$this->assertSame( 'Amazon fetch failed (Throttled).', $answer->get_error_message() );
		$this->assertSame( 'https://example.com/old.jpg', $this->library->get( $id )?->image_url );
		$this->assertSame( array(), $this->products->rows );
	}

	public function test_an_item_with_no_https_image_is_502_no_image_and_the_product_is_left_as_it_was(): void {
		$id = $this->amazon_product( 'Amazon' );

		// No image at all: the item is not complete, so no row is stored.
		$this->catalog->items['B0LIVE0001'] = new CatalogItem( 'B0LIVE0001', 'A kettle', '', '$9.99', 'USD', '', 0, '', Availability::none(), array( 'Fast' ), '' );
		$answer                             = $this->assertRefused( $this->call( 'refresh-product-amazon', array( 'id' => $id ) ), 'affibloom_amazon_no_image', 502 );
		$this->assertSame( 'Could not fetch Amazon product image.', $answer->get_error_message() );
		$this->assertSame( array(), $this->products->rows );

		// An http image: the complete row is stored, but the product is not touched.
		$this->catalog->items['B0LIVE0001'] = new CatalogItem( 'B0LIVE0001', 'A kettle', 'http://insecure.example/1.jpg', '$9.99', 'USD', '', 0, '', Availability::none(), array( 'Fast' ), '' );
		$this->assertRefused( $this->call( 'refresh-product-amazon', array( 'id' => $id ) ), 'affibloom_amazon_no_image', 502 );
		$this->assertSame( 'A kettle', $this->products->find( 'B0LIVE0001', 'us' )?->name );
		$product = $this->library->get( $id );
		$this->assertSame( 'https://example.com/old.jpg', $product?->image_url );
		$this->assertSame( 'Amazon', $product?->name );
		$this->assertSame( array(), $product?->features );
	}

	public function test_a_refresh_at_the_reserve_is_refused_only_when_it_would_ask_amazon(): void {
		$this->known( 'B0LIVE0001' );
		$amazon = $this->amazon_product();
		$other  = $this->other_product();
		$this->left = GuardedCatalog::RESERVE;

		$this->assertRefused( $this->call( 'refresh-product-amazon', array( 'id' => $amazon ) ), 'affibloom_quota_low', 429 );
		$this->assertSame( 0, $this->catalog->asked, 'Refused before Amazon was asked' );
		$this->assertSame( 'https://example.com/old.jpg', $this->library->get( $amazon )?->image_url );
		// What cannot spend quota is answered as it is without the reserve.
		$this->assertRefused( $this->call( 'refresh-product-amazon', array( 'id' => $other ) ), 'affibloom_not_amazon', 422 );
		$this->assertRefused( $this->call( 'refresh-product-amazon', array( 'id' => 999 ) ), 'affibloom_not_found', 404 );
		$this->credentials->stored = new Credentials();
		$this->assertRefused( $this->call( 'refresh-product-amazon', array( 'id' => $amazon ) ), 'affibloom_amazon_not_configured', 409 );

		$this->credentials->stored = new Credentials( self::CREDENTIAL_ID, self::SECRET, 'tag-20', '3.1' );
		$this->left                = GuardedCatalog::RESERVE + 1;
		$this->assertIsArray( $this->call( 'refresh-product-amazon', array( 'id' => $amazon ) ) );
		$this->assertSame( 1, $this->catalog->asked );
	}

	public function test_a_malformed_stored_asin_is_422_even_at_the_reserve(): void {
		$id         = $this->amazon_product( 'My own words', 'bad!' );
		$this->left = GuardedCatalog::RESERVE;

		$this->assertFalse( $this->product_service()->may_check_amazon( $id ), 'A malformed ASIN can never be asked of Amazon' );
		$this->assertRefused( $this->call( 'refresh-product-amazon', array( 'id' => $id ) ), 'affibloom_not_amazon', 422 );
		$this->assertSame( 0, $this->catalog->asked );
		$this->assertTrue( $this->product_service()->may_check_amazon( $this->amazon_product( 'Other', 'B0LIVE0002' ) ) );
	}

	public function test_the_rate_limit_stops_a_refresh_before_anything_is_asked(): void {
		$this->known( 'B0LIVE0001' );
		$id                                           = $this->amazon_product();
		$this->transients['affibloom_ability_rate_7'] = array(
			'start' => self::NOW - 20,
			'count' => 30,
		);

		$answer = $this->assertRefused( $this->call( 'refresh-product-amazon', array( 'id' => $id ) ), 'affibloom_rate_limited', 429 );

		$this->assertSame( 40, $answer->get_error_data()['retry_after'] );
		$this->assertSame( 0, $this->catalog->asked );
		$this->assertSame( 'https://example.com/old.jpg', $this->library->get( $id )?->image_url );
	}

	// start-amazon-bulk-sync.

	public function test_a_start_begins_the_run_and_answers_the_banners_status(): void {
		$this->pending = array( 4, 9 );

		$answer = $this->call( 'start-amazon-bulk-sync', array() );

		$this->assertSame( array( 'running', 'percent', 'total', 'counts', 'failures', 'completed', 'pending', 'dry_run', 'quota_left_today' ), array_keys( $answer ) );
		$this->assertTrue( $answer['running'] );
		$this->assertSame( 2, $answer['total'] );
		$this->assertSame( 2, $answer['pending'] );
		$this->assertFalse( $answer['dry_run'] );
		$this->assertSame( GuardedCatalog::DAILY_LIMIT, $answer['quota_left_today'] );
		$this->assertSame( array( 4, 9 ), $this->run?->pending );
		$this->assertGreaterThan( 0, $this->woken, 'The background job was woken' );
		$this->assertSame( 0, $this->catalog->asked, 'The run asks Amazon later, in the background' );
		$this->assertSame( array(), OutputSchema::violations( $this->output( 'start-amazon-bulk-sync' ), $answer ) );
	}

	public function test_a_run_is_at_most_500_products(): void {
		$this->pending = range( 1, 520 );

		$answer = $this->call( 'start-amazon-bulk-sync', array() );

		$this->assertSame( 500, $answer['total'] );
		$this->assertSame( 520, $answer['pending'] );
	}

	public function test_a_start_refuses_as_rest_does(): void {
		$this->pending = array( 4 );
		$this->run     = BulkSyncRun::start( array( 4 ), self::NOW - 60 );
		$answer        = $this->assertRefused( $this->call( 'start-amazon-bulk-sync', array() ), 'affibloom_bulk_sync_running', 409 );
		$this->assertSame( 'Bulk Amazon sync is already running.', $answer->get_error_message() );

		$this->run                 = null;
		$this->credentials->stored = new Credentials();
		$answer                    = $this->assertRefused( $this->call( 'start-amazon-bulk-sync', array() ), 'affibloom_bulk_sync_not_configured', 409 );
		$this->assertSame( 'Needs the Amazon API', $answer->get_error_message() );

		$this->credentials->stored = new Credentials( self::CREDENTIAL_ID, self::SECRET, 'tag-20', '3.1' );
		$this->pending             = array();
		$answer                    = $this->assertRefused( $this->call( 'start-amazon-bulk-sync', array() ), 'affibloom_bulk_sync_nothing', 400 );
		$this->assertSame( 'No Amazon links need syncing.', $answer->get_error_message() );
		$this->assertNull( $this->run );
		$this->assertSame( 0, $this->run_saves );
		$this->assertSame( 0, $this->woken );
	}

	public function test_a_start_at_the_reserve_is_refused_before_anything_starts(): void {
		$this->pending = array( 4 );
		$this->left    = GuardedCatalog::RESERVE;

		$this->assertRefused( $this->call( 'start-amazon-bulk-sync', array() ), 'affibloom_quota_low', 429 );

		$this->assertNull( $this->run );
		$this->assertSame( 0, $this->run_saves );
		$this->assertSame( 0, $this->woken );
		$this->left = GuardedCatalog::RESERVE + 1;
		$this->assertIsArray( $this->call( 'start-amazon-bulk-sync', array() ) );
	}

	public function test_a_start_that_could_spend_into_the_reserve_is_refused_before_anything_starts(): void {
		$this->pending = array( 4, 9, 12 );
		$this->left    = GuardedCatalog::RESERVE + 2; // The run's bound is 3, the room above the reserve 2.

		$answer = $this->assertRefused( $this->call( 'start-amazon-bulk-sync', array() ), 'affibloom_quota_low', 429 );

		$this->assertSame( 3, $answer->get_error_data()['quota_needed'] );
		$this->assertSame( GuardedCatalog::RESERVE + 2, $answer->get_error_data()['quota_left_today'] );
		$this->assertNull( $this->run );
		$this->assertSame( 0, $this->run_saves, 'No run was saved' );
		$this->assertSame( 0, $this->woken, 'The job was not woken' );

		$this->left = GuardedCatalog::RESERVE + 3; // The run can spend its whole bound and the reserve still holds.
		$this->assertIsArray( $this->call( 'start-amazon-bulk-sync', array() ) );
		$this->assertSame( 1, $this->run_saves );
	}

	public function test_the_screens_start_is_not_held_to_the_upper_bound(): void {
		$this->pending = array( 4, 9, 12 );
		$this->left    = GuardedCatalog::RESERVE + 2;

		// BulkSyncService::start() is what POST /amazon/bulk-sync calls: it keeps no reserve, as before.
		$status = $this->sync_service()->start();

		$this->assertTrue( $status['running'] );
		$this->assertSame( 1, $this->run_saves );
	}

	public function test_a_start_with_both_slots_taken_is_refused_before_anything_starts(): void {
		$this->pending    = array( 4 );
		$this->slots_full = true;

		$answer = $this->assertRefused( $this->call( 'start-amazon-bulk-sync', array() ), 'affibloom_busy', 429 );

		$this->assertNotSame( '', $answer->get_error_message() );
		$this->assertNull( $this->run );
		$this->assertSame( 0, $this->run_saves );
		$this->assertSame( 0, $this->woken );
	}

	public function test_the_rate_limit_stops_a_start_before_anything_starts(): void {
		$this->pending                                = array( 4 );
		$this->transients['affibloom_ability_rate_7'] = array(
			'start' => self::NOW - 20,
			'count' => 30,
		);

		$answer = $this->assertRefused( $this->call( 'start-amazon-bulk-sync', array() ), 'affibloom_rate_limited', 429 );

		$this->assertSame( 40, $answer->get_error_data()['retry_after'] );
		$this->assertNull( $this->run );
		$this->assertSame( 0, $this->woken );
	}

	public function test_a_dry_run_answers_the_figures_and_changes_nothing(): void {
		$this->pending = array( 4, 9, 12 );
		$this->left    = GuardedCatalog::RESERVE; // The reserve and the slots never meet a dry run.
		$this->slots_full = true;
		$before        = $this->transients;

		$answer = $this->call( 'start-amazon-bulk-sync', array( 'dry_run' => true ) );

		$this->assertSame(
			array(
				'pending'          => 3,
				'would_sync'       => 3,
				'quota_needed'     => 3,
				'running'          => false,
				'configured'       => true,
				'quota_left_today' => GuardedCatalog::RESERVE,
				'dry_run'          => true,
			),
			$answer
		);
		$this->assertNull( $this->run );
		$this->assertSame( 0, $this->run_saves, 'No run was saved' );
		$this->assertSame( 0, $this->woken, 'The job was not woken' );
		$this->assertSame( 0, $this->catalog->asked );
		$this->assertSame( array(), $this->catalog->batches );
		$this->assertSame( $before, $this->transients, 'A dry run is not counted by the rate limit' );
		$this->assertSame( array(), OutputSchema::violations( $this->output( 'start-amazon-bulk-sync' ), $answer ) );
	}

	public function test_a_dry_run_says_what_a_start_would_meet_instead_of_refusing(): void {
		$this->pending = range( 1, 520 );
		$answer        = $this->call( 'start-amazon-bulk-sync', array( 'dry_run' => true, 'confirm' => true ) );
		$this->assertSame( 520, $answer['pending'] );
		$this->assertSame( 500, $answer['would_sync'] );
		$this->assertSame( 500, $answer['quota_needed'] );

		$this->run = BulkSyncRun::start( array( 4 ), self::NOW - 60 );
		$this->assertTrue( $this->call( 'start-amazon-bulk-sync', array( 'dry_run' => true ) )['running'] );

		$this->run                 = null;
		$this->credentials->stored = new Credentials();
		$this->assertFalse( $this->call( 'start-amazon-bulk-sync', array( 'dry_run' => true ) )['configured'] );

		$this->credentials->stored = new Credentials( self::CREDENTIAL_ID, self::SECRET, 'tag-20', '3.1' );
		$this->pending             = array();
		$answer                    = $this->call( 'start-amazon-bulk-sync', array( 'dry_run' => true ) );
		$this->assertSame( array( 0, 0, 0 ), array( $answer['pending'], $answer['would_sync'], $answer['quota_needed'] ), 'Nothing pending is a figure, not a 400' );
		$this->assertSame( 0, $this->run_saves );
		$this->assertSame( 0, $this->woken );
	}

	// The secret.

	public function test_no_answer_description_or_refusal_holds_the_credential_id_or_the_secret(): void {
		$this->known();
		$this->caps                = array( 'affibloom_products', 'affibloom_settings' );
		$this->catalog->search     = new SearchPage( array( self::result( 'B0SEARCH01' ) ), 1, 1 );
		$this->catalog->raw_answer = array(
			'status' => 200,
			'body'   => '{"itemsResult":{}}',
		);
		$this->products->save( self::stored() );
		$seen = array();
		foreach ( $this->abilities() as $ability ) {
			$seen[] = json_encode( array( $ability->description, $ability->input_schema, $ability->output_schema ) );
		}
		$seen[] = json_encode( $this->call( 'search-amazon', array( 'keywords' => 'kettle' ) ) );
		$seen[] = json_encode( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ) );
		$seen[] = json_encode( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001', 'raw' => true ) ) );
		$seen[] = json_encode( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0CACHED01', 'cached_only' => true ) ) );
		$this->catalog->throttled = 5;
		$seen[]                   = json_encode( $this->call( 'search-amazon', array( 'keywords' => 'kettle' ) ) );
		$seen[]                   = json_encode( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ) );
		$this->catalog->throttled   = 0;
		$this->catalog->item_error  = 'ApiError';
		$seen[]                     = json_encode( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ) );
		$this->credentials->refusal = new Refusal( 'HTTP 401, invalid_client', '2026-12-19 10:00:00' );
		$seen[]                     = json_encode( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ) );
		$this->credentials->stored  = new Credentials();
		$seen[]                     = json_encode( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ) );

		// refresh-product-amazon and start-amazon-bulk-sync: answers and every refusal.
		$this->credentials->stored  = new Credentials( self::CREDENTIAL_ID, self::SECRET, 'tag-20', '3.1' );
		$this->credentials->refusal = null;
		$this->catalog->item_error  = '';
		$id                         = $this->amazon_product( 'Amazon' );
		$this->pending              = array( $id );
		$seen[]                     = json_encode( $this->call( 'refresh-product-amazon', array( 'id' => $id ) ) );
		$seen[]                     = json_encode( $this->call( 'refresh-product-amazon', array( 'id' => 999 ) ) );
		$seen[]                     = json_encode( $this->call( 'refresh-product-amazon', array( 'id' => $this->other_product() ) ) );
		$this->catalog->throttled   = 5;
		$seen[]                     = json_encode( $this->call( 'refresh-product-amazon', array( 'id' => $id ) ) );
		$this->catalog->throttled   = 0;
		$seen[]                     = json_encode( $this->call( 'start-amazon-bulk-sync', array( 'dry_run' => true ) ) );
		$seen[]                     = json_encode( $this->call( 'start-amazon-bulk-sync', array() ) );
		$seen[]                     = json_encode( $this->call( 'start-amazon-bulk-sync', array() ) );
		$this->run                  = null;
		$this->credentials->stored  = new Credentials();
		$seen[]                     = json_encode( $this->call( 'refresh-product-amazon', array( 'id' => $id ) ) );
		$seen[]                     = json_encode( $this->call( 'start-amazon-bulk-sync', array() ) );
		$seen[]                     = json_encode( $this->call( 'start-amazon-bulk-sync', array( 'dry_run' => true ) ) );

		foreach ( $seen as $text ) {
			$this->assertIsString( $text );
			$this->assertStringNotContainsString( self::SECRET, $text );
			$this->assertStringNotContainsString( self::CREDENTIAL_ID, $text );
		}
		$this->assertGreaterThan( 10, count( $seen ) );
	}

	// validate-amazon-credentials and set-default-tracking-id (Task AG45).

	private const TYPED_ID = 'TESTCREDID';

	private const TYPED_SECRET = 'test-secret-7c1e';

	/**
	 * What the card sends, in made-up values.
	 *
	 * @param array<string, mixed> $more Keys to change.
	 * @return array<string, mixed>
	 */
	private function typed( array $more = array() ): array {
		return array_merge(
			array(
				'credential_id' => self::TYPED_ID,
				'secret'        => self::TYPED_SECRET,
				'partner_tag'   => 'tag-20',
				'version'       => '3.1',
				'country'       => 'gb',
			),
			$more
		);
	}

	private function stored_before(): Credentials {
		return new Credentials( self::CREDENTIAL_ID, self::SECRET, 'tag-20', '3.1' );
	}

	/** @return list<string> Every text a person or log could read after the calls, to be searched for secrets. */
	private function everything_seen( array $answers ): array {
		$seen = array();
		foreach ( $answers as $answer ) {
			$seen[] = $answer instanceof WP_Error ? json_encode( array( $answer->get_error_code(), $answer->get_error_message(), $answer->get_error_data() ) ) : json_encode( $answer );
		}
		foreach ( array( 'validate-amazon-credentials', 'set-default-tracking-id' ) as $name ) {
			$ability = $this->ability( $name );
			$seen[]  = json_encode( array( $ability->name, $ability->label, $ability->description, $ability->input_schema, $ability->output_schema, $ability->meta ) );
		}
		$seen[] = json_encode( $this->log_lines );
		$seen[] = json_encode( $this->actions );

		return array_map( 'strval', $seen );
	}

	public function test_the_two_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$validate = $this->ability( 'validate-amazon-credentials' );
		$tracking = $this->ability( 'set-default-tracking-id' );

		$this->assertSame( array( 'rest:POST /amazon/validate' ), $validate->covers );
		$this->assertSame( array( 'rest:POST /settings/tracking-id' ), $tracking->covers );
		// W D O: it writes, may overwrite working credentials, and asks Amazon for a token.
		$this->assertSame( array( false, true, false, true ), array( $validate->annotations->readonly, $validate->annotations->destructive, $validate->annotations->idempotent, $validate->annotations->open_world ) );
		// W I: it writes, and the same call again changes nothing more.
		$this->assertSame( array( false, false, true, false ), array( $tracking->annotations->readonly, $tracking->annotations->destructive, $tracking->annotations->idempotent, $tracking->annotations->open_world ) );
		foreach ( array( $validate, $tracking ) as $ability ) {
			$this->assertFalse( $ability->spends_quota, $ability->name . ': a token is not a catalogue request' );
			$this->assertFalse( $ability->background, $ability->name );
			$this->assertNull( $ability->preview, $ability->name );
		}
		$this->assertSame( Confirm::When, $validate->confirm );
		$this->assertSame( 'would_change', $validate->confirm_key );
		$this->assertSame( Confirm::Never, $tracking->confirm );
		$this->assertSame( array( 'state', 'message' ), $validate->output_schema['required'] );
		$this->assertSame( array( 'tracking_id' ), $tracking->output_schema['required'] );
	}

	public function test_the_two_descriptions_say_what_is_true_by_code_and_status(): void {
		$validate = $this->ability( 'validate-amazon-credentials' )->description;
		foreach ( array( 'saved and replace the stored ones', 'Default Tracking ID', 'blank', 'the stored ones are then kept', 'affibloom_amazon_missing', '422', 'affibloom_amazon_rejected', '401', 'marked refused', 'affibloom_amazon_unavailable', '503', 'nothing is changed', 'data.state', 'never answered', 'affibloom_rate_limited', 'retry_after', '30 outside calls', 'ability_invalid_input', 'settings right', 'Validate', 'needs confirm: true', 'affibloom_confirm_required', 'would_change', 'never a value', 'nothing stored yet', 'a wrong value sent over working credentials stops the site\'s Amazon features' ) as $words ) {
			$this->assertStringContainsString( $words, $validate, $words );
		}
		$tracking = $this->ability( 'set-default-tracking-id' )->description;
		foreach ( array( 'affibloom_invalid_tracking_id', '422', 'nothing is saved', 'two or three digits', 'ASCII letters, digits', 'ability_invalid_input', 'settings right', 'tracking_id', 'A missing or empty tracking_id, one that is too long', 'percent-encoded characters', 'line breaks' ) as $words ) {
			$this->assertStringContainsString( $words, $tracking, $words );
		}
		$this->assertStringNotContainsString( 'tags and outer spaces', $tracking );
		$this->assertStringContainsString( 'lowercase two-letter store code, such as us', $this->ability( 'validate-amazon-credentials' )->input_schema['properties']['country']['description'] );
	}

	public function test_the_input_schemas_bound_every_value(): void {
		$validate = $this->ability( 'validate-amazon-credentials' );
		$tracking = $this->ability( 'set-default-tracking-id' );

		$this->assertTrue( self::accepts( $validate, $this->typed() ) );
		$this->assertTrue( self::accepts( $validate, array( 'partner_tag' => 'tag-20', 'version' => '3.1' ) ), 'The Credential ID, Secret and country may be left out' );
		$this->assertTrue( self::accepts( $validate, array( 'credential_id' => '', 'secret' => '' ) ), 'A blank one keeps the stored value, as the card' );
		$this->assertTrue( self::accepts( $validate, array() ), 'Whether enough is stored is the service\'s answer, a 422' );
		$this->assertSame( 'boolean', $validate->input_schema['properties']['confirm']['type'] );
		$this->assertArrayNotHasKey( 'dry_run', $validate->input_schema['properties'] );
		$this->assertNotContains( 'confirm', $validate->input_schema['required'] ?? array() );
		foreach ( array( 'credential_id' => 255, 'secret' => 255, 'partner_tag' => 100, 'version' => 10 ) as $key => $limit ) {
			$this->assertSame( $limit, $validate->input_schema['properties'][ $key ]['maxLength'], $key );
			$this->assertTrue( self::accepts( $validate, $this->typed( array( $key => str_repeat( 'a', $limit ) ) ) ), $key );
			$this->assertFalse( self::accepts( $validate, $this->typed( array( $key => str_repeat( 'a', $limit + 1 ) ) ) ), "$key is bounded" );
			$this->assertFalse( self::accepts( $validate, $this->typed( array( $key => 5 ) ) ), "$key is text" );
		}
		$this->assertTrue( self::accepts( $validate, $this->typed( array( 'confirm' => true ) ) ) );
		$this->assertFalse( self::accepts( $validate, $this->typed( array( 'confirm' => 'yes' ) ) ), 'confirm is a boolean' );
		$this->assertFalse( self::accepts( $validate, $this->typed( array( 'token' => 'x' ) ) ) );
		$this->assertSame( array_keys( Marketplace::names() ), $validate->input_schema['properties']['country']['enum'], 'The shared schema check has no enum; the schema carries it for core' );

		$this->assertTrue( self::accepts( $tracking, array( 'tracking_id' => 'mytag-20' ) ) );
		$this->assertFalse( self::accepts( $tracking, array() ), 'tracking_id is required' );
		$this->assertFalse( self::accepts( $tracking, array( 'tracking_id' => '' ) ) );
		$this->assertFalse( self::accepts( $tracking, array( 'tracking_id' => str_repeat( 'a', 101 ) ) ), 'bounded' );
		$this->assertFalse( self::accepts( $tracking, array( 'tracking_id' => 20 ) ) );
		$this->assertFalse( self::accepts( $tracking, array( 'tracking_id' => 'mytag-20', 'confirm' => true ) ) );
	}

	public function test_both_need_the_settings_right_and_build_nothing_to_decide(): void {
		foreach ( array( array( 'affibloom_products' ), array( 'edit_posts' ), array() ) as $caps ) {
			$this->caps = $caps;
			$this->assertFalse( $this->permitted( 'validate-amazon-credentials', $this->typed() ), implode( ',', $caps ) );
			$this->assertFalse( $this->permitted( 'set-default-tracking-id', array( 'tracking_id' => 'mytag-20' ) ), implode( ',', $caps ) );
		}
		$this->assertSame( array(), $this->built, 'The permission callback built no service' );
		$this->caps = array( 'affibloom_settings' );
		$this->assertTrue( $this->permitted( 'validate-amazon-credentials', $this->typed() ), 'S alone is enough: it is not a products ability' );
		$this->assertTrue( $this->permitted( 'set-default-tracking-id', array( 'tracking_id' => 'mytag-20' ) ) );
		$this->assertSame( array(), $this->built );
		$this->assertSame( array(), $this->catalog->verified );
	}

	// validate-amazon-credentials.

	public function test_valid_credentials_are_saved_and_answer_the_state_and_the_message(): void {
		$this->caps = array( 'affibloom_settings' );

		$answer = $this->call( 'validate-amazon-credentials', $this->typed( array( 'confirm' => true ) ) );

		$this->assertSame(
			array(
				'state'   => 'validated',
				'message' => 'Amazon Creators API credentials verified successfully.',
			),
			$answer
		);
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'validate-amazon-credentials' )->output_schema, $answer ) );
		$this->assertEquals( new Credentials( self::TYPED_ID, self::TYPED_SECRET, 'tag-20', '3.1' ), $this->credentials->stored, 'They replace the stored ones' );
		$this->assertSame( $this->credentials->stored->signature( 'gb' ), $this->credentials->signature, 'validated for the store sent' );
		$this->assertNull( $this->credentials->refusal );
		$this->assertSame( 'gb', $this->settings->get()->string( 'default_country' ), 'The Default Tracking ID store is saved too, as the screen does' );
		$this->assertCount( 1, $this->catalog->verified, 'One token call' );
		$this->assertSame( array( 'Agent admin affibloom/validate-amazon-credentials ok' ), $this->log_lines, 'One line, with no input' );
	}

	public function test_a_blank_credential_id_and_secret_keep_the_stored_ones_and_a_blank_tag_or_version_does_not(): void {
		$this->caps = array( 'affibloom_settings' );

		$this->call( 'validate-amazon-credentials', array( 'partner_tag' => ' <b>new-20</b> ', 'version' => '3.1', 'country' => 'us', 'confirm' => true ) );

		$this->assertEquals( new Credentials( self::CREDENTIAL_ID, self::SECRET, 'new-20', '3.1' ), $this->credentials->stored, 'The tag is cleaned as the card cleans it; the stored Credential ID and Secret stay' );

		$this->credentials->stored = $this->stored_before();
		$answer                    = $this->assertRefused( $this->call( 'validate-amazon-credentials', array( 'credential_id' => '', 'secret' => '', 'version' => '3.1' ) ), 'affibloom_amazon_missing', 422 );
		$this->assertSame( 'Missing required fields: Partner tag', $answer->get_error_message() );
	}

	public function test_missing_fields_are_422_with_their_names_and_nothing_is_asked_or_changed(): void {
		$this->caps                = array( 'affibloom_settings' );
		$this->credentials->stored = new Credentials();

		$answer = $this->assertRefused( $this->call( 'validate-amazon-credentials', array( 'credential_id' => self::TYPED_ID, 'country' => 'gb' ) ), 'affibloom_amazon_missing', 422 );

		$this->assertSame( 'Missing required fields: Secret, Version, Partner tag', $answer->get_error_message() );
		$this->assertSame( array( 'state' => 'not-set-up' ), array_diff_key( $answer->get_error_data(), array( 'status' => 1 ) ), 'The card\'s state, as REST says it' );
		$this->assertSame( array(), $this->catalog->verified );
		$this->assertEquals( new Credentials(), $this->credentials->stored );
		$this->assertNull( $this->credentials->refusal );
		$this->assertSame( 'us', $this->settings->get()->string( 'default_country' ) );
	}

	public function test_credentials_amazon_rejects_are_401_and_replace_the_stored_ones_marked_refused(): void {
		$this->caps                = array( 'affibloom_settings' );
		$this->catalog->answer     = 'reject';
		$this->credentials->signature = 'a-signature';

		$answer = $this->assertRefused( $this->call( 'validate-amazon-credentials', $this->typed( array( 'confirm' => true ) ) ), 'affibloom_amazon_rejected', 401 );

		$this->assertSame( 'Invalid Amazon Creators API credentials.', $answer->get_error_message() );
		$this->assertSame( array( 'state' => 'refused' ), array_diff_key( $answer->get_error_data(), array( 'status' => 1 ) ) );
		// What the screen does today (C1Q0): the typed values are kept, marked refused, and no longer count as validated.
		$this->assertEquals( new Credentials( self::TYPED_ID, self::TYPED_SECRET, 'tag-20', '3.1' ), $this->credentials->stored );
		$this->assertSame( '', $this->credentials->signature );
		$this->assertSame( 'HTTP 401, invalid_client', $this->credentials->refusal?->reason );
		$this->assertSame( 'us', $this->settings->get()->string( 'default_country' ), 'The store is not saved' );
	}

	public function test_an_unavailable_amazon_is_503_and_changes_nothing(): void {
		$this->caps                   = array( 'affibloom_settings' );
		$this->catalog->answer        = 'unavailable';
		$this->credentials->signature = 'a-signature';

		$answer = $this->assertRefused( $this->call( 'validate-amazon-credentials', $this->typed( array( 'confirm' => true ) ) ), 'affibloom_amazon_unavailable', 503 );

		$this->assertSame( 'Service temporarily unavailable.', $answer->get_error_message() );
		$this->assertSame( array( 'state' => 'saved' ), array_diff_key( $answer->get_error_data(), array( 'status' => 1 ) ) );
		$this->assertEquals( $this->stored_before(), $this->credentials->stored );
		$this->assertSame( 'a-signature', $this->credentials->signature );
		$this->assertNull( $this->credentials->refusal );
		$this->assertSame( 'us', $this->settings->get()->string( 'default_country' ) );
	}

	public function test_the_rate_limit_stops_a_validate_before_amazon_is_asked(): void {
		$this->caps                                   = array( 'affibloom_settings' );
		$this->transients['affibloom_ability_rate_7'] = array(
			'start' => self::NOW - 20,
			'count' => 30,
		);

		$answer = $this->assertRefused( $this->call( 'validate-amazon-credentials', $this->typed( array( 'confirm' => true ) ) ), 'affibloom_rate_limited', 429 );

		$this->assertSame( 40, $answer->get_error_data()['retry_after'] );
		$this->assertSame( array(), $this->catalog->verified );
		$this->assertEquals( $this->stored_before(), $this->credentials->stored );
	}

	public function test_a_validate_asks_for_a_token_and_spends_no_quota_even_at_the_reserve(): void {
		$this->caps = array( 'affibloom_settings' );
		$this->left = GuardedCatalog::RESERVE;

		$answer = $this->call( 'validate-amazon-credentials', $this->typed( array( 'confirm' => true ) ) );

		$this->assertSame( 'validated', $answer['state'] );
		$this->assertArrayNotHasKey( 'quota_left_today', $answer );
	}

	// validate-amazon-credentials: the confirm check (replacing stored credentials).

	/** @return array<string, mixed> What the card sends when it changes nothing. */
	private function unchanged(): array {
		return array(
			'credential_id' => self::CREDENTIAL_ID,
			'secret'        => self::SECRET,
			'partner_tag'   => 'tag-20',
			'version'       => '3.1',
			'country'       => 'us',
		);
	}

	public function test_the_first_setup_needs_no_confirm(): void {
		$this->caps                = array( 'affibloom_settings' );
		$this->credentials->stored = new Credentials();

		$answer = $this->call( 'validate-amazon-credentials', $this->typed() );

		$this->assertSame( 'validated', $answer['state'] );
		$this->assertEquals( new Credentials( self::TYPED_ID, self::TYPED_SECRET, 'tag-20', '3.1' ), $this->credentials->stored );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function rechecks(): array {
		return array(
			'every value the same'            => array( array() ),
			'blank Credential ID and Secret'  => array( array( 'credential_id' => '', 'secret' => '' ) ),
			'Credential ID and Secret left out' => array( array( 'credential_id' => null, 'secret' => null ) ),
			'the same values with spaces'     => array( array( 'secret' => '  ' . self::SECRET . ' ', 'partner_tag' => ' tag-20 ' ) ),
			'no country'                      => array( array( 'country' => null ) ),
			'a country that is not a store'   => array( array( 'country' => 'ZZ!' ) ),
		);
	}

	/**
	 * @dataProvider rechecks
	 * @param array<string, mixed> $change Keys to change in the unchanged call (null leaves one out).
	 */
	public function test_a_recheck_of_the_stored_values_needs_no_confirm( array $change ): void {
		$this->caps = array( 'affibloom_settings' );
		$input      = array_filter( array_merge( $this->unchanged(), $change ), static fn( $value ): bool => null !== $value );

		$answer = $this->call( 'validate-amazon-credentials', $input );

		$this->assertSame( 'validated', $answer['state'] );
		$this->assertCount( 1, $this->catalog->verified );
	}

	/** @return array<string, array{array<string, mixed>, list<string>}> */
	public static function replacements(): array {
		return array(
			'a new Secret'        => array( array( 'secret' => 'made-up-new-secret-1' ), array( 'secret' ) ),
			'a new Credential ID' => array( array( 'credential_id' => 'made-up-new-id-1' ), array( 'credential_id' ) ),
			'a new Partner tag'   => array( array( 'partner_tag' => 'other-21' ), array( 'partner_tag' ) ),
			'a new Version'       => array( array( 'version' => '2.1' ), array( 'version' ) ),
			'a new store'         => array( array( 'country' => 'gb' ), array( 'country' ) ),
			'everything'          => array(
				array(
					'credential_id' => 'made-up-new-id-1',
					'secret'        => 'made-up-new-secret-1',
					'partner_tag'   => 'other-21',
					'version'       => '2.1',
					'country'       => 'gb',
				),
				array( 'credential_id', 'secret', 'version', 'partner_tag', 'country' ),
			),
			'a new Secret over stored credentials marked refused' => array( array( 'secret' => 'made-up-new-secret-1' ), array( 'secret' ), true ),
		);
	}

	/**
	 * @dataProvider replacements
	 * @param array<string, mixed> $change  Keys to change in the unchanged call.
	 * @param list<string>         $named   The fields the refusal names, in order.
	 * @param bool                 $refused Whether the stored credentials are marked refused first.
	 */
	public function test_replacing_a_stored_value_needs_confirm_names_the_field_and_changes_nothing( array $change, array $named, bool $refused = false ): void {
		$this->caps = array( 'affibloom_settings' );
		if ( $refused ) {
			$this->credentials->refusal = new Refusal( 'HTTP 401, invalid_client', '2026-12-19 10:00:00' );
		}
		$input    = array_merge( $this->unchanged(), $change );
		$settings = $this->settings->get()->to_array();

		$answer = $this->assertRefused( $this->call( 'validate-amazon-credentials', $input ), 'affibloom_confirm_required', 400 );

		$this->assertSame(
			array(
				'would_change' => array_map( static fn( string $key ): array => array( 'key' => $key ), $named ),
				'status'       => 400,
			),
			$answer->get_error_data()
		);
		$this->assertSame( array(), $this->catalog->verified, 'Amazon is not asked' );
		$this->assertEquals( $this->stored_before(), $this->credentials->stored );
		$this->assertSame( $settings, $this->settings->get()->to_array() );
		$this->assertSame( $refused ? 'HTTP 401, invalid_client' : null, $this->credentials->refusal?->reason, 'The refusal mark is as it was' );
		$this->assertSame( array( 'Agent admin affibloom/validate-amazon-credentials refused affibloom_confirm_required' ), $this->log_lines );
		foreach ( $this->everything_seen( array( $answer ) ) as $text ) {
			foreach ( array( self::SECRET, self::CREDENTIAL_ID, 'made-up-new-secret-1', 'made-up-new-id-1', self::TYPED_SECRET, self::TYPED_ID ) as $value ) {
				$this->assertStringNotContainsString( $value, $text, $value );
			}
		}
	}

	public function test_the_refusal_costs_no_outside_call_and_confirm_true_proceeds_as_before(): void {
		$this->caps                                   = array( 'affibloom_settings' );
		$this->transients['affibloom_ability_rate_7'] = array(
			'start' => self::NOW - 20,
			'count' => 29,
		);

		$this->assertRefused( $this->call( 'validate-amazon-credentials', $this->typed() ), 'affibloom_confirm_required', 400 );
		$this->assertSame( 29, $this->transients['affibloom_ability_rate_7']['count'], 'The rate guard was not reached' );

		$answer = $this->call( 'validate-amazon-credentials', $this->typed( array( 'confirm' => true ) ) );

		$this->assertSame( 'validated', $answer['state'] );
		$this->assertEquals( new Credentials( self::TYPED_ID, self::TYPED_SECRET, 'tag-20', '3.1' ), $this->credentials->stored );
		$this->assertSame( 'gb', $this->settings->get()->string( 'default_country' ) );
		$this->assertCount( 1, $this->catalog->verified );
	}

	public function test_a_value_added_to_a_field_that_is_not_stored_is_filled_in_not_replaced(): void {
		$this->caps                = array( 'affibloom_settings' );
		$this->credentials->stored = new Credentials( self::CREDENTIAL_ID, '', 'tag-20', '3.1' );

		$answer = $this->call( 'validate-amazon-credentials', array_merge( $this->unchanged(), array( 'secret' => self::TYPED_SECRET ) ) );

		$this->assertSame( 'validated', $answer['state'] );
		// Something is stored, so a change to what is stored still asks.
		$this->credentials->stored = new Credentials( self::CREDENTIAL_ID, '', 'tag-20', '3.1' );
		$answer                    = $this->assertRefused( $this->call( 'validate-amazon-credentials', array_merge( $this->unchanged(), array( 'secret' => self::TYPED_SECRET, 'credential_id' => 'made-up-new-id-1' ) ) ), 'affibloom_confirm_required', 400 );
		$this->assertSame( array( array( 'key' => 'credential_id' ) ), $answer->get_error_data()['would_change'] );
	}

	public function test_a_non_administrator_is_refused_before_the_confirm_check_is_read(): void {
		foreach ( array( array( 'affibloom_products' ), array( 'edit_posts' ), array() ) as $caps ) {
			$this->caps = $caps;
			$this->assertFalse( $this->permitted( 'validate-amazon-credentials', $this->typed( array( 'confirm' => true ) ) ), implode( ',', $caps ) );
		}
		$this->assertSame( array(), $this->built );
	}

	// set-default-tracking-id.

	public function test_a_valid_tracking_id_is_saved_alone_and_answered(): void {
		$this->caps = array( 'affibloom_settings' );
		$before     = $this->settings->get()->to_array();

		$answer = $this->call( 'set-default-tracking-id', array( 'tracking_id' => ' <b>newtag-21</b> ' ) );

		$this->assertSame( array( 'tracking_id' => 'newtag-21' ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'set-default-tracking-id' )->output_schema, $answer ) );
		$this->assertSame( array_merge( $before, array( 'tracking_id' => 'newtag-21' ) ), $this->settings->get()->to_array(), 'Every other setting stays' );
		$this->assertEquals( $this->stored_before(), $this->credentials->stored, 'The credentials are not touched' );
		$this->assertSame( array(), $this->catalog->verified );
		$this->assertSame( $answer, $this->call( 'set-default-tracking-id', array( 'tracking_id' => 'newtag-21' ) ), 'Idempotent' );
	}

	/** @return array<string, array{string}> */
	public static function refused_tracking_ids(): array {
		return array(
			'empty'               => array( '' ),
			'spaces only'         => array( '   ' ),
			'only tags'           => array( '<b></b>' ),
			'no number'           => array( 'vbvault' ),
			'one digit'           => array( 'vbvault-2' ),
			'four digits'         => array( 'vbvault-2021' ),
			'inner space'         => array( 'vb vault-20' ),
			'a forbidden letter'  => array( 'vb$vault-20' ),
			'nothing before dash' => array( '-20' ),
		);
	}

	/** @dataProvider refused_tracking_ids */
	public function test_a_refused_tracking_id_is_422_and_saves_nothing( string $id ): void {
		$this->caps = array( 'affibloom_settings' );
		$this->settings->save( $this->settings->get()->with( array( 'tracking_id' => 'vbvault-20' ) ) );
		$before = $this->settings->get()->to_array();

		$answer = $this->assertRefused( $this->call( 'set-default-tracking-id', array( 'tracking_id' => $id ) ), 'affibloom_invalid_tracking_id', 422 );

		$this->assertSame( 'That was not a valid Tracking ID, so it was not saved.', $answer->get_error_message(), 'REST\'s words' );
		$this->assertSame( $before, $this->settings->get()->to_array() );
		$this->assertContains( 'Agent admin affibloom/set-default-tracking-id refused affibloom_invalid_tracking_id', $this->log_lines );
	}

	// The secret.

	public function test_the_secret_is_in_no_output_and_no_log_line(): void {
		$this->caps = array( 'affibloom_settings' );
		$answers    = array();

		// Every way a validate ends, with the typed secret and the stored one both in play.
		$answers[] = $this->call( 'validate-amazon-credentials', $this->typed() );
		$this->assertContains( 'Agent admin affibloom/validate-amazon-credentials refused affibloom_confirm_required', $this->log_lines );
		$answers[] = $this->call( 'validate-amazon-credentials', $this->typed( array( 'confirm' => true ) ) );
		$this->credentials->stored = $this->stored_before();
		$answers[] = $this->call( 'validate-amazon-credentials', array( 'partner_tag' => 'tag-20', 'version' => '3.1' ) );
		$this->catalog->answer = 'reject';
		$answers[] = $this->call( 'validate-amazon-credentials', $this->typed( array( 'confirm' => true ) ) );
		$this->catalog->answer = 'unavailable';
		$answers[] = $this->call( 'validate-amazon-credentials', $this->typed( array( 'confirm' => true ) ) );
		$this->catalog->answer = 'ok';
		$this->credentials->stored = new Credentials();
		$answers[] = $this->call( 'validate-amazon-credentials', array( 'credential_id' => self::TYPED_ID, 'secret' => self::TYPED_SECRET ) );
		$this->transients['affibloom_ability_rate_7'] = array(
			'start' => self::NOW - 20,
			'count' => 30,
		);
		$answers[] = $this->call( 'validate-amazon-credentials', $this->typed( array( 'confirm' => true ) ) );
		$this->transients = array();
		// A failure nobody planned for, whose own message holds the secret: the Runner logs such a message, so the ability must not let it out.
		$this->credentials_repository = new class( $this->credentials ) implements CredentialsRepository {
			public function __construct( private InMemoryCredentials $inner ) {}

			public function get(): Credentials {
				return $this->inner->get();
			}

			public function signature(): string {
				return $this->inner->signature();
			}

			public function save( Credentials $credentials, string $signature ): void {
				throw new RuntimeException( 'could not store ' . $credentials->secret . ' for ' . $credentials->credential_id );
			}

			public function refusal(): ?Refusal {
				return $this->inner->refusal();
			}

			public function refuse( Credentials $credentials, Refusal $refusal ): void {
				throw new RuntimeException( 'could not store ' . $credentials->secret );
			}
		};
		$unexpected = $this->call( 'validate-amazon-credentials', $this->typed( array( 'confirm' => true ) ) );
		$answers[]  = $unexpected;
		$this->assertRefused( $unexpected, 'affibloom_failed', 500 );
		$this->assertContains( 'Agent admin affibloom/validate-amazon-credentials error RuntimeException: RuntimeException', $this->log_lines, 'The log names the class of the error, and only that' );
		$this->credentials_repository = null;
		// The other ability, and the status that reports the refusal, hold none of it either.
		$answers[] = $this->call( 'set-default-tracking-id', array( 'tracking_id' => 'mytag-20' ) );

		$seen = $this->everything_seen( $answers );
		foreach ( $seen as $text ) {
			foreach ( array( self::TYPED_SECRET, self::TYPED_ID, self::SECRET, self::CREDENTIAL_ID ) as $secret ) {
				$this->assertStringNotContainsString( $secret, $text, $secret );
			}
		}
		$this->assertContains( 'Agent admin affibloom/validate-amazon-credentials ok', $this->log_lines, 'The calls are logged, without their input' );
		$this->assertContains( 'Agent admin affibloom/validate-amazon-credentials refused affibloom_amazon_rejected', $this->log_lines );
		$this->assertNotSame( array(), array_filter( $this->log_lines, static fn( string $line ): bool => str_starts_with( $line, 'AmazonApiError ' ) ), 'The Amazon log wrote its own lines about the refusal and holds none of it' );
		$this->assertSame( array(), $this->actions, 'No action carried an input' );
	}
}
