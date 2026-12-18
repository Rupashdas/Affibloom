<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\AmazonLookup;
use Affibloom\Application\Amazon\AmazonSearchService;
use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Amazon\SearchRefused;
use Affibloom\Application\Amazon\SearchResults;
use Affibloom\Application\Jobs\JobSlots;
use Affibloom\Application\Upgrade\UpgradeLock;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Amazon\Availability;
use Affibloom\Domain\Amazon\CatalogItem;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\Marketplace;
use Affibloom\Domain\Amazon\Refusal;
use Affibloom\Domain\Amazon\RequestLog;
use Affibloom\Domain\Amazon\SearchPage;
use Affibloom\Extension\AmazonAccess;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\AmazonWriteAbilities;
use Affibloom\Interface\Abilities\RateGuard;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryRequestLedger;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG43: search-amazon and lookup-amazon-item, over the real search, lookup and quota guard with Amazon
 * itself mocked (FakeAmazonCatalog). The credentials are made-up values; no test asks the real Amazon.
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

	protected function setUp(): void {
		parent::setUp();
		$this->catalog     = new FakeAmazonCatalog();
		$this->credentials = new InMemoryCredentials( new Credentials( self::CREDENTIAL_ID, self::SECRET, 'tag-20', '3.1' ) );
		$this->products    = new InMemoryAmazonProducts();
		$this->settings    = new InMemorySettingsRepository( array( 'default_country' => 'us' ) );
		$this->transients  = array();
		$this->shown       = array();
		$this->built       = array();
		Functions\when( '__' )->returnArg();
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
		return new AmazonDataService( $this->credentials, $this->catalog, $this->products, new InMemoryProductRepository() );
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
		$slot  = new class() implements UpgradeLock {
			public function acquire(): bool {
				return true;
			}
			public function release(): void {}
			public function is_held(): bool {
				return false;
			}
		};
		$guard = new RateGuard( $this->quota(), new JobSlots( array( $slot, $slot ), new InMemorySettingsRepository( array( 'process_limit' => true ) ) ), static fn(): int => self::NOW );

		return new Runner( AgentLogTest::silent(), static fn(): RateGuard => $guard );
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
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'lookup-amazon-item' )->output_schema, $this->call( 'lookup-amazon-item', array( 'asin' => 'B0CACHED01', 'cached_only' => true ) ) ) );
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

	public function test_credentials_amazon_refused_are_409_with_the_time_and_reason(): void {
		$this->credentials->refusal = new Refusal( 'HTTP 401, invalid_client', '2026-12-19 10:00:00' );

		$answer = $this->assertRefused( $this->call( 'lookup-amazon-item', array( 'asin' => 'B0LIVE0001' ) ), 'affibloom_amazon_refused', 409 );

		$this->assertStringContainsString( '2026-12-19 10:00:00 UTC (HTTP 401, invalid_client)', $answer->get_error_message() );
		$this->assertSame( 0, $this->catalog->asked );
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

		foreach ( $seen as $text ) {
			$this->assertIsString( $text );
			$this->assertStringNotContainsString( self::SECRET, $text );
			$this->assertStringNotContainsString( self::CREDENTIAL_ID, $text );
		}
		$this->assertGreaterThan( 10, count( $seen ) );
	}
}
