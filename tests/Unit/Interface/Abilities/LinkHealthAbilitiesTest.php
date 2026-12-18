<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Jobs\DueJobs;
use Affibloom\Application\Jobs\DueJobsRun;
use Affibloom\Application\Jobs\JobSlots;
use Affibloom\Application\Jobs\ScheduledEvents;
use Affibloom\Application\LinkHealth\AmazonProductCheck;
use Affibloom\Application\LinkHealth\LinkCheckService;
use Affibloom\Application\LinkHealth\LinkStatusChecker;
use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Upgrade\UpgradeLock;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\RequestLog;
use Affibloom\Domain\LinkHealth\CheckPass;
use Affibloom\Domain\LinkHealth\CheckPassRepository;
use Affibloom\Domain\LinkHealth\CheckResult;
use Affibloom\Domain\LinkHealth\IssueType;
use Affibloom\Domain\LinkHealth\LinkIssue;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\LinkHealthAbilities;
use Affibloom\Interface\Abilities\RateGuard;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkIssues;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryRequestLedger;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use DateTimeImmutable;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG42: check-product-link and run-due-jobs, over the real LinkCheckService, ProductService and DueJobsRun
 * on in-memory storage.
 */
final class LinkHealthAbilitiesTest extends TestCase {

	private const NOW = 1797588000;

	private InMemoryProductRepository $products;

	private InMemoryLinkIssues $issues;

	private InMemorySettingsRepository $settings;

	/** @var array<string, CheckResult> URL => what the merchant answers; others answer 200. */
	private array $answers = array();

	/** @var list<string> The links requested. */
	private array $requested = array();

	/** @var array<string, CheckResult> ASIN => the product API's answer; others in stock. */
	private array $amazon_answers = array();

	/** @var list<string> The ASINs asked of the product API. */
	private array $amazon_asked = array();

	private bool $amazon_set_up = false;

	private bool $send_blocked = false;

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_products' );

	private bool $slots_full = false;

	private int $left = GuardedCatalog::DAILY_LIMIT;

	private bool $cron_works = true;

	/** @var list<string> The due events run inline. */
	private array $ran = array();

	/** @var array<string, mixed> The transients the rate limit keeps. */
	private array $transients = array();

	/** @var list<string> The services the definitions were asked to build. */
	private array $built = array();

	/** @var list<array{int, string, array<int, mixed>}> The single events scheduled. */
	private array $scheduled = array();

	/** @var list<array{string, array<int, mixed>}> The hooks cleared, with their arguments. */
	private array $cleared = array();

	/** @var list<string> 'clear' and 'schedule', in the order they happened. */
	private array $calls = array();

	protected function setUp(): void {
		parent::setUp();
		$this->products   = new InMemoryProductRepository();
		$this->issues     = new InMemoryLinkIssues();
		$this->settings   = new InMemorySettingsRepository( array( 'manual_process_limit' => 3 ) );
		$this->transients = array();
		Functions\when( '__' )->returnArg();
		Functions\when( '_n' )->alias( static fn( string $one, string $many, int $count ): string => 1 === $count ? $one : $many );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_transient' )->alias( fn( string $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $name, $value ): bool {
				$this->transients[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( int $time, string $hook, array $args = array() ): bool {
				$this->calls[]     = 'schedule';
				$this->scheduled[] = array( $time, $hook, $args );

				return true;
			}
		);
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			function ( string $hook, array $args = array() ): int {
				$this->calls[]   = 'clear';
				$this->cleared[] = array( $hook, $args );

				return 1;
			}
		);
	}

	public function answer( string $url ): CheckResult {
		$this->requested[] = $url;

		return $this->send_blocked ? CheckResult::not_executed() : ( $this->answers[ $url ] ?? CheckResult::ok() );
	}

	public function amazon( string $asin ): CheckResult {
		$this->amazon_asked[] = $asin;

		return $this->amazon_answers[ $asin ] ?? CheckResult::certain( IssueType::OK );
	}

	public function amazon_set_up(): bool {
		return $this->amazon_set_up;
	}

	private function quota(): GuardedCatalog {
		return new GuardedCatalog( new FakeAmazonCatalog(), new InMemoryRequestLedger( new RequestLog( gmdate( 'Y-m-d', self::NOW ), GuardedCatalog::DAILY_LIMIT - $this->left, 0.0, 0 ) ), static fn(): float => (float) self::NOW );
	}

	private function link_checks(): LinkCheckService {
		$test    = $this;
		$passes  = new class() implements CheckPassRepository {
			public CheckPass $pass;

			public function __construct() {
				$this->pass = CheckPass::from_array( null );
			}

			public function get(): CheckPass {
				return $this->pass;
			}

			public function save( CheckPass $pass ): void {
				$this->pass = $pass;
			}
		};
		$checker = new class( $test ) implements LinkStatusChecker {
			public function __construct( private LinkHealthAbilitiesTest $test ) {}

			public function status( string $url ): CheckResult {
				return $this->test->answer( $url );
			}
		};
		$amazon  = new class( $test ) implements AmazonProductCheck {
			public function __construct( private LinkHealthAbilitiesTest $test ) {}

			public function is_configured(): bool {
				return $this->test->amazon_set_up();
			}

			public function status( string $asin, string $country ): CheckResult {
				return $this->test->amazon( $asin );
			}
		};
		$job     = new class() implements BackgroundJob {
			public function dispatch( int $delay = 0 ): void {}
		};

		return new LinkCheckService( $this->issues, $passes, $checker, $amazon, $job, $this->settings, static fn(): DateTimeImmutable => new DateTimeImmutable( '@' . self::NOW ), static function ( int $id, string $url, string $type ): void {} );
	}

	private function product_service(): ProductService {
		$resolver    = new LinkResolver( new FakePageFetcher() );
		$links       = new LinkNormaliser( $resolver, $this->settings );
		$credentials = $this->amazon_set_up ? new Credentials( 'id', 'secret', 'tag-20', '3.1' ) : new Credentials();
		$data        = new AmazonDataService( new InMemoryCredentials( $credentials ), new FakeAmazonCatalog(), new InMemoryAmazonProducts(), $this->products );

		return new ProductService( $this->products, $resolver, $this->settings, new ProductInput( $links ), $links, $data );
	}

	private function due_run(): DueJobsRun {
		$test   = $this;
		$events = new class( $test ) implements ScheduledEvents {
			public function __construct( private LinkHealthAbilitiesTest $test ) {}

			public function due( array $hooks, int $now ): array {
				return array_map(
					static fn( int $i ): array => array(
						'hook' => 'affibloom_job_' . $i,
						'time' => $i,
						'args' => array(),
					),
					range( 1, 3 )
				);
			}

			public function run( array $event ): void {
				$this->test->ran( $event['hook'] );
			}
		};

		return new DueJobsRun( new DueJobs( $events, array( 'affibloom_job_1' ), $this->settings ), fn(): bool => $this->cron_works );
	}

	public function ran( string $hook ): void {
		$this->ran[] = $hook;
	}

	/** @return list<Ability> */
	private function abilities(): array {
		return ( new LinkHealthAbilities(
			function (): LinkCheckService {
				$this->built[] = 'link-checks';

				return $this->link_checks();
			},
			function (): ProductService {
				$this->built[] = 'products';

				return $this->product_service();
			},
			function (): DueJobsRun {
				$this->built[] = 'due-jobs';

				return $this->due_run();
			},
			function (): GuardedCatalog {
				$this->built[] = 'quota';

				return $this->quota();
			},
			static fn(): int => self::NOW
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

		return new Runner( AgentLogTest::silent(), static fn(): RateGuard => $guard );
	}

	private function call( string $name, array $input ): mixed {
		return $this->runner()->execute( $this->ability( $name ) )( $input );
	}

	private function permitted( string $name, array $input ): bool {
		return $this->runner()->permit( $this->ability( $name ) )( $input );
	}

	/** A published product with an ordinary link the check covers. */
	private function other( string $url = 'https://shop.example/boots' ): int {
		$id = (int) $this->products->save( Product::draft( 'Boots', AffiliateUrl::from_string( $url ), Settings::from_array( array() ) ) )->id;
		$this->issues->destinations[ $id ] = $url;

		return $id;
	}

	/** A published Amazon product with an ASIN; the check covers it only while the Amazon API is set up. */
	private function amazon_product( string $asin = 'B0TEST0001' ): int {
		$url     = 'https://www.amazon.com/dp/' . $asin;
		$product = Product::draft( 'Kettle', AffiliateUrl::from_string( $url ), Settings::from_array( array() ) )->with(
			array(
				'type'           => ProductType::Amazon,
				'asin'           => $asin,
				'amazon_country' => 'us',
			)
		);
		$id      = (int) $this->products->save( $product )->id;
		$this->issues->amazon[ $id ] = array( $url, $asin, 'us' );

		return $id;
	}

	private function failing_row( int $id, string $url, int $hours_ago ): void {
		$then = new DateTimeImmutable( '@' . ( self::NOW - $hours_ago * 3600 ) );
		$this->issues->save( new LinkIssue( $id, IssueType::NONE, $url, null, false, null, $then, 1, $then, '404' ) );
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

	// What the abilities are.

	public function test_the_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$check = $this->ability( 'check-product-link' );
		$run   = $this->ability( 'run-due-jobs' );

		$this->assertSame( array( 'cli:wp affibloom check-links', 'cron:affibloom_link_check_product' ), $check->covers );
		$this->assertSame( array( 'rest:POST /jobs/run-due' ), $run->covers );
		foreach ( array( $check, $run ) as $ability ) {
			$this->assertFalse( $ability->annotations->readonly, $ability->name );
			$this->assertFalse( $ability->annotations->destructive, $ability->name );
			$this->assertFalse( $ability->annotations->idempotent, $ability->name );
			$this->assertTrue( $ability->annotations->open_world, $ability->name );
			$this->assertTrue( $ability->spends_quota, $ability->name );
			$this->assertSame( Confirm::Never, $ability->confirm, $ability->name );
			$this->assertNull( $ability->preview, $ability->name );
		}
		$this->assertFalse( $check->background );
		$this->assertNotNull( $check->spends_quota_when, 'Only an Amazon product spends quota' );
		$this->assertTrue( $run->background );
		$this->assertNull( $run->spends_quota_when );
		$this->assertSame( array( 'result', 'issue', 'since', 'quota_left_today' ), $check->output_schema['required'] );
		$this->assertSame( array( 'ok', 'broken', 'out_of_stock', 'not_sent', 'skipped' ), $check->output_schema['properties']['result']['enum'] );
		$this->assertSame( array( 'ran', 'cron_works', 'quota_left_today' ), $run->output_schema['required'] );
	}

	public function test_the_descriptions_say_what_is_true_by_code_and_status(): void {
		$check = $this->ability( 'check-product-link' )->description;
		foreach ( array( 'ok', 'broken', 'out_of_stock', 'not_sent', 'skipped', 'second check', 'an hour', 'affibloom_product_not_found', '404', 'affibloom_quota_low', 'affibloom_rate_limited', 'retry_after', 'ability_invalid_input', 'quota_left_today', 'reserve' ) as $words ) {
			$this->assertStringContainsString( $words, $check, $words );
		}
		$this->assertStringContainsString( 'Amazon did not answer: throttled, out of quota or an error', $check, 'not_sent is not only a blocked host' );
		$this->assertStringContainsString( 'try again later', $check );
		$this->assertStringContainsString( 'not_sent (the check could not be made', $this->ability( 'check-product-link' )->output_schema['properties']['result']['description'] );
		$run = $this->ability( 'run-due-jobs' )->description;
		foreach ( array( 'WP-Cron', 'cron_works', 'ran', 'affibloom_quota_low', 'affibloom_busy', 'affibloom_rate_limited', 'retry_after', 'ability_invalid_input', 'quota_left_today', 'limit', '429' ) as $words ) {
			$this->assertStringContainsString( $words, $run, $words );
		}
	}

	public function test_the_input_schemas_take_what_the_abilities_say(): void {
		$check = $this->ability( 'check-product-link' );
		$run   = $this->ability( 'run-due-jobs' );

		$this->assertTrue( self::accepts( $check, array( 'id' => 5 ) ) );
		$this->assertFalse( self::accepts( $check, array() ), 'id is required' );
		$this->assertFalse( self::accepts( $check, array( 'id' => 0 ) ) );
		$this->assertFalse( self::accepts( $check, array( 'id' => '5' ) ) );
		$this->assertFalse( self::accepts( $check, array( 'id' => 5, 'url' => 'https://x.example' ) ) );

		$this->assertTrue( self::accepts( $run, array() ) );
		foreach ( array( 1, 2, 3 ) as $limit ) {
			$this->assertTrue( self::accepts( $run, array( 'limit' => $limit ) ) );
		}
		foreach ( array( 0, -1, '2', 1.5 ) as $limit ) {
			$this->assertFalse( self::accepts( $run, array( 'limit' => $limit ) ), json_encode( $limit ) );
		}
		$this->assertSame( 3, $run->input_schema['properties']['limit']['maximum'], 'The shared schema check has no maximum; the schema carries it for core' );
		$this->assertSame( 1, $run->input_schema['properties']['limit']['minimum'] );
		$this->assertFalse( self::accepts( $run, array( 'limit' => 1, 'force' => true ) ) );
	}

	// Permission.

	public function test_without_the_products_right_nothing_is_built(): void {
		$this->caps = array( 'edit_posts' );

		$this->assertFalse( $this->permitted( 'check-product-link', array( 'id' => 5 ) ) );
		$this->assertFalse( $this->permitted( 'run-due-jobs', array() ) );
		$this->assertSame( array(), $this->built, 'The permission callback built no service' );
		$this->caps = array( 'affibloom_products' );
		$this->assertTrue( $this->permitted( 'check-product-link', array( 'id' => 5 ) ) );
		$this->assertTrue( $this->permitted( 'run-due-jobs', array() ) );
		$this->assertSame( array(), $this->built );
	}

	// check-product-link: the five results.

	public function test_a_link_that_answers_200_is_ok(): void {
		$id = $this->other();

		$answer = $this->call( 'check-product-link', array( 'id' => $id ) );

		$this->assertSame(
			array(
				'result'           => 'ok',
				'issue'            => '',
				'since'            => '',
				'quota_left_today' => GuardedCatalog::DAILY_LIMIT,
			),
			$answer
		);
		$this->assertSame( array( 'https://shop.example/boots' ), $this->requested );
		$this->assertSame( array(), $this->scheduled );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'check-product-link' )->output_schema, $answer ) );
	}

	public function test_a_first_failure_is_broken_and_schedules_the_second_check_in_an_hour_as_cron_does(): void {
		$id = $this->other();
		$this->answers['https://shop.example/boots'] = CheckResult::failed( 404 );
		$before = time();

		$answer = $this->call( 'check-product-link', array( 'id' => $id ) );
		$after  = time();

		$this->assertSame( 'broken', $answer['result'] );
		$this->assertSame( 'second check due in an hour', $answer['issue'], 'A first failure is not an issue yet' );
		$this->assertSame( '', $answer['since'] );
		$this->assertCount( 1, $this->scheduled );
		[ $time, $hook, $args ] = $this->scheduled[0];
		$this->assertSame( 'affibloom_link_check_product', $hook );
		$this->assertSame( array( $id ), $args );
		$this->assertGreaterThanOrEqual( $before + 3600, $time );
		$this->assertLessThanOrEqual( $after + 3600, $time );
		$this->assertSame( 1, $this->issues->get( $id )->failures );
		$this->assertSame( array( array( 'affibloom_link_check_product', array( $id ) ) ), $this->cleared, 'Any second check already waiting goes first' );
		$this->assertSame( array( 'clear', 'schedule' ), $this->calls, 'Cleared, then scheduled' );
	}

	public function test_a_second_failure_an_hour_later_opens_the_issue_and_schedules_nothing(): void {
		$id = $this->other();
		$this->failing_row( $id, 'https://shop.example/boots', 2 );
		$this->answers['https://shop.example/boots'] = CheckResult::failed( 404 );

		$answer = $this->call( 'check-product-link', array( 'id' => $id ) );

		$this->assertSame( 'broken', $answer['result'] );
		$this->assertSame( '404 Not Found', $answer['issue'] );
		$this->assertSame( gmdate( 'Y-m-d', self::NOW - 2 * 3600 ), $answer['since'], 'Dated by the first failure' );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_a_second_check_inside_the_hour_changes_nothing_and_does_not_schedule_again(): void {
		$id = $this->other();
		$this->failing_row( $id, 'https://shop.example/boots', 0 );
		$this->answers['https://shop.example/boots'] = CheckResult::failed( 404 );

		$answer = $this->call( 'check-product-link', array( 'id' => $id ) );

		$this->assertSame( 'broken', $answer['result'] );
		$this->assertSame( 'second check due in an hour', $answer['issue'] );
		$this->assertSame( array(), $this->scheduled, 'The event from the first failure is still waiting' );
	}

	public function test_a_blank_destination_is_broken_at_once_with_no_second_check(): void {
		$id = $this->other();
		$this->issues->destinations[ $id ] = '';

		$answer = $this->call( 'check-product-link', array( 'id' => $id ) );

		$this->assertSame( 'broken', $answer['result'] );
		$this->assertSame( '404 Not Found', $answer['issue'] );
		$this->assertSame( gmdate( 'Y-m-d', self::NOW ), $answer['since'] );
		$this->assertSame( array(), $this->requested );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_an_amazon_item_that_is_out_of_stock_is_out_of_stock(): void {
		$this->amazon_set_up = true;
		$id                  = $this->amazon_product( 'B0STOCK001' );
		$this->amazon_answers['B0STOCK001'] = CheckResult::certain( IssueType::OUT_OF_STOCK );

		$answer = $this->call( 'check-product-link', array( 'id' => $id ) );

		$this->assertSame( 'out_of_stock', $answer['result'] );
		$this->assertSame( '000 Amazon Out of Stock', $answer['issue'] );
		$this->assertSame( gmdate( 'Y-m-d', self::NOW ), $answer['since'] );
		$this->assertSame( array( 'B0STOCK001' ), $this->amazon_asked );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_an_amazon_item_the_api_does_not_find_is_broken_at_once(): void {
		$this->amazon_set_up = true;
		$id                  = $this->amazon_product( 'B0GONE0001' );
		$this->amazon_answers['B0GONE0001'] = CheckResult::certain( IssueType::NOT_FOUND );

		$answer = $this->call( 'check-product-link', array( 'id' => $id ) );

		$this->assertSame( 'broken', $answer['result'] );
		$this->assertSame( '404 Not Found', $answer['issue'] );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_a_request_wordpress_did_not_send_is_not_sent_and_changes_nothing(): void {
		$id                = $this->other();
		$this->send_blocked = true;

		$answer = $this->call( 'check-product-link', array( 'id' => $id ) );

		$this->assertSame( 'not_sent', $answer['result'] );
		$this->assertSame( '', $answer['issue'] );
		$this->assertSame( '', $answer['since'] );
		$this->assertNull( $this->issues->get( $id ), 'No row was stored' );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_a_working_link_clears_an_open_issue_from_the_answer(): void {
		$id   = $this->other();
		$then = new DateTimeImmutable( '@' . ( self::NOW - 86400 ) );
		$this->issues->save( new LinkIssue( $id, '404', 'https://shop.example/boots', $then, false, null, $then ) );

		$answer = $this->call( 'check-product-link', array( 'id' => $id ) );

		$this->assertSame( 'ok', $answer['result'] );
		$this->assertSame( '', $answer['issue'] );
		$this->assertSame( '', $answer['since'] );
	}

	public function test_a_product_the_check_does_not_cover_is_skipped_and_nothing_is_asked(): void {
		$id = $this->amazon_product();

		$answer = $this->call( 'check-product-link', array( 'id' => $id ) );

		$this->assertSame( 'skipped', $answer['result'], 'An Amazon product while the Amazon API is not set up' );
		$this->assertSame( '', $answer['issue'] );
		$this->assertSame( '', $answer['since'] );
		$this->assertSame( array(), $this->requested );
		$this->assertSame( array(), $this->amazon_asked );
		$this->assertNull( $this->issues->get( $id ) );
	}

	public function test_an_unknown_product_is_404_and_nothing_is_checked(): void {
		$this->other();

		$answer = $this->call( 'check-product-link', array( 'id' => 999 ) );

		$this->assertRefused( $answer, 'affibloom_product_not_found', 404 );
		$this->assertSame( array(), $this->requested );
	}

	// check-product-link: quota and the rate limit.

	public function test_an_amazon_product_is_429_quota_low_at_the_reserve_and_nothing_is_asked(): void {
		$this->amazon_set_up = true;
		$id                  = $this->amazon_product();
		$this->left          = GuardedCatalog::RESERVE;

		$answer = $this->call( 'check-product-link', array( 'id' => $id ) );

		$this->assertRefused( $answer, 'affibloom_quota_low', 429 );
		$this->assertSame( array(), $this->amazon_asked );
		$this->assertNull( $this->issues->get( $id ) );
		$this->assertNotContains( 'link-checks', $this->built );
	}

	public function test_a_link_that_is_not_amazons_is_still_checked_at_the_reserve(): void {
		$this->amazon_set_up = true;
		$id                  = $this->other();
		$this->left          = GuardedCatalog::RESERVE;

		$answer = $this->call( 'check-product-link', array( 'id' => $id ) );

		$this->assertSame( 'ok', $answer['result'] );
		$this->assertSame( GuardedCatalog::RESERVE, $answer['quota_left_today'] );
	}

	public function test_an_amazon_product_is_checked_at_the_reserve_while_the_api_is_not_set_up(): void {
		$id         = $this->amazon_product();
		$this->left = GuardedCatalog::RESERVE;

		$answer = $this->call( 'check-product-link', array( 'id' => $id ) );

		$this->assertSame( 'skipped', $answer['result'], 'It spends nothing, so the reserve does not stop it' );
	}

	public function test_an_amazon_product_one_above_the_reserve_is_checked(): void {
		$this->amazon_set_up = true;
		$id                  = $this->amazon_product();
		$this->left          = GuardedCatalog::RESERVE + 1;

		$answer = $this->call( 'check-product-link', array( 'id' => $id ) );

		$this->assertSame( 'ok', $answer['result'] );
		$this->assertSame( GuardedCatalog::RESERVE + 1, $answer['quota_left_today'] );
	}

	public function test_an_unknown_product_at_the_reserve_is_404_not_a_quota_refusal(): void {
		$this->amazon_set_up = true;
		$this->left          = GuardedCatalog::RESERVE;

		$this->assertRefused( $this->call( 'check-product-link', array( 'id' => 999 ) ), 'affibloom_product_not_found', 404 );
	}

	public function test_full_job_slots_do_not_stop_a_link_check(): void {
		$id               = $this->other();
		$this->slots_full = true;

		$this->assertSame( 'ok', $this->call( 'check-product-link', array( 'id' => $id ) )['result'], 'It is not background work' );
	}

	public function test_the_thirty_first_call_in_a_minute_is_429_rate_limited_even_for_a_link_that_is_not_amazons(): void {
		$id = $this->other();
		for ( $i = 0; $i < RateGuard::LIMIT; ++$i ) {
			$this->assertIsArray( $this->call( 'check-product-link', array( 'id' => $id ) ) );
		}
		$requested = count( $this->requested );

		$answer = $this->call( 'check-product-link', array( 'id' => $id ) );

		$error = $this->assertRefused( $answer, 'affibloom_rate_limited', 429 );
		$this->assertIsInt( $error->get_error_data()['retry_after'] );
		$this->assertSame( $requested, count( $this->requested ), 'The refused call asked nobody' );
	}

	// run-due-jobs.

	public function test_where_wp_cron_works_nothing_runs_and_the_answer_says_so(): void {
		$answer = $this->call( 'run-due-jobs', array() );

		$this->assertSame(
			array(
				'ran'              => array(),
				'cron_works'       => true,
				'quota_left_today' => GuardedCatalog::DAILY_LIMIT,
			),
			$answer
		);
		$this->assertSame( array(), $this->ran );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'run-due-jobs' )->output_schema, $answer ) );
	}

	public function test_where_wp_cron_is_broken_the_due_jobs_run_up_to_the_manual_limit(): void {
		$this->cron_works = false;

		$answer = $this->call( 'run-due-jobs', array() );

		$this->assertSame( array( 'affibloom_job_1', 'affibloom_job_2', 'affibloom_job_3' ), $answer['ran'] );
		$this->assertFalse( $answer['cron_works'] );
		$this->assertSame( $answer['ran'], $this->ran );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'run-due-jobs' )->output_schema, $answer ) );
	}

	public function test_a_limit_lowers_the_run_and_the_setting_stays_the_ceiling(): void {
		$this->cron_works = false;

		$this->assertSame( array( 'affibloom_job_1' ), $this->call( 'run-due-jobs', array( 'limit' => 1 ) )['ran'] );

		$this->settings->save( $this->settings->get()->with( array( 'manual_process_limit' => 2 ) ) );
		$this->ran = array();
		$this->assertSame( array( 'affibloom_job_1', 'affibloom_job_2' ), $this->call( 'run-due-jobs', array( 'limit' => 3 ) )['ran'] );
	}

	public function test_full_job_slots_are_429_busy_and_nothing_runs(): void {
		$this->cron_works = false;
		$this->slots_full = true;

		$answer = $this->call( 'run-due-jobs', array() );

		$error = $this->assertRefused( $answer, 'affibloom_busy', 429 );
		$this->assertStringContainsString( 'background work', $error->get_error_message() );
		$this->assertSame( array(), $this->ran );
		$this->assertSame( array(), $this->built, 'Nothing was built for a refused call' );
	}

	public function test_background_work_is_429_quota_low_at_the_reserve_and_nothing_runs(): void {
		$this->cron_works = false;
		$this->left       = GuardedCatalog::RESERVE;

		$answer = $this->call( 'run-due-jobs', array() );

		$this->assertRefused( $answer, 'affibloom_quota_low', 429 );
		$this->assertSame( array(), $this->ran );
		$this->assertSame( array(), $this->built );
	}

	public function test_one_above_the_reserve_still_runs_the_due_jobs(): void {
		$this->cron_works = false;
		$this->left       = GuardedCatalog::RESERVE + 1;

		$answer = $this->call( 'run-due-jobs', array() );

		$this->assertCount( 3, $answer['ran'] );
		$this->assertSame( GuardedCatalog::RESERVE + 1, $answer['quota_left_today'] );
	}

	public function test_the_thirty_first_call_in_a_minute_is_429_rate_limited(): void {
		for ( $i = 0; $i < RateGuard::LIMIT; ++$i ) {
			$this->assertIsArray( $this->call( 'run-due-jobs', array() ) );
		}

		$answer = $this->call( 'run-due-jobs', array() );

		$error = $this->assertRefused( $answer, 'affibloom_rate_limited', 429 );
		$this->assertIsInt( $error->get_error_data()['retry_after'] );
	}
}
