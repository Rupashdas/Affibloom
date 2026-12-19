<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\LinkHealth\AlertDismissals;
use Affibloom\Application\LinkHealth\IssueRow;
use Affibloom\Application\Logs\Logger;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Clicks\ImportedClicks;
use Affibloom\Domain\LinkHealth\LinkIssue;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Domain\LinkIndex\LocationKey;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Extension\AmazonAccess;
use Affibloom\Extension\ClickAccess;
use Affibloom\Extension\IssueAccess;
use Affibloom\Extension\OpportunityAccess;
use Affibloom\Extension\ProductAccess;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AgentLog;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\MigrationAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkIssues;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use WP_Error;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG54: import-amazon-data, import-link-issue, import-clicks and set-original-link, over the real Extension
 * adapters on in-memory stores. Who may call, the confirm refusal, what each call replaces or keeps, each 422, and that a
 * refused call writes nothing.
 */
final class MigrationDataAbilitiesTest extends TestCase {

	private const URL = 'https://go.example/a';

	private InMemoryProductRepository $products;
	private InMemoryAmazonProducts $amazon;
	private InMemoryLinkIssues $issues;
	private InMemoryLinkLocations $locations;

	/** @var array<int, array{0: int, 1: string}> The imported click figures: product => figure, day. */
	private array $clicks = array();

	/** @var list<string> What was written to the click store, "product figure". */
	private array $click_writes = array();

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'manage_options' );

	/** @var list<string> The services the definitions were asked to build. */
	private array $built = array();

	/** @var list<string> What the agent log was asked to write. */
	public array $log_lines = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'wp_kses' )->returnArg();
		// A stand-in for esc_url_raw( $url, array( 'http', 'https' ) ): '' for another scheme, quotes and angle brackets stripped.
		Functions\when( 'esc_url_raw' )->alias(
			static fn ( string $url ): string => 1 === preg_match( '#^https?://#i', $url ) ? str_replace( array( '<', '>', '"', "'" ), '', $url ) : ''
		);
		Functions\when( 'current_user_can' )->alias( fn ( string $cap ): bool => in_array( $cap, $this->caps, true ) );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		$this->products     = new InMemoryProductRepository();
		$this->amazon       = new InMemoryAmazonProducts();
		$this->issues       = new InMemoryLinkIssues();
		$this->locations    = new InMemoryLinkLocations();
		$this->clicks       = array();
		$this->click_writes = array();
		$this->built        = array();
		$this->caps         = array( 'manage_options' );
	}

	private function product_access(): ProductAccess {
		$resolver = new LinkResolver( new FakePageFetcher() );
		$settings = new InMemorySettingsRepository();
		$links    = new LinkNormaliser( $resolver, $settings );

		return new ProductAccess(
			new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() ),
			$this->products,
			static function (): void {},
			static fn ( int $id ): ?array => null
		);
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$track      = function ( string $name, object $service ): \Closure {
			return function () use ( $name, $service ): object {
				$this->built[] = $name;

				return $service;
			};
		};
		$dismissals = new class() implements AlertDismissals {
			public function until( int $product_id, string $bar ): int {
				return 0;
			}
			public function close( int $product_id, string $bar, int $until ): void {}
		};
		$store      = new class( $this ) implements ImportedClicks {
			public function __construct( private MigrationDataAbilitiesTest $test ) {}
			public function imported( int $product_id ): int {
				return $this->test->figure( $product_id );
			}
			public function import( int $product_id, int $clicks, string $day ): void {
				$this->test->write_clicks( $product_id, $clicks, $day );
			}
		};

		return ( new MigrationAbilities(
			$track( 'access', $this->product_access() ),
			$track( 'products', $this->products ),
			$track( 'amazon', new AmazonAccess( $this->amazon ) ),
			$track( 'issues', new IssueAccess( $this->issues, $dismissals, $this->products ) ),
			$track( 'clicks', new ClickAccess( $store, $this->products, static fn (): string => '2026-12-19' ) ),
			$track( 'opportunities', new OpportunityAccess( $this->locations ) ),
			static function (): never {
				throw new LogicException( 'not in this test' );
			},
			static function (): never {
				throw new LogicException( 'not in this test' );
			}
		) )->abilities();
	}

	/**
	 * The click store's read.
	 *
	 * @param int $product The product.
	 */
	public function figure( int $product ): int {
		return $this->clicks[ $product ][0] ?? 0;
	}

	/**
	 * The click store's write: replaces the product's figure; 0 removes it.
	 *
	 * @param int    $product The product.
	 * @param int    $clicks  The figure.
	 * @param string $day     The day.
	 */
	public function write_clicks( int $product, int $clicks, string $day ): void {
		$this->click_writes[] = "$product $clicks";
		unset( $this->clicks[ $product ] );
		if ( $clicks > 0 ) {
			$this->clicks[ $product ] = array( $clicks, $day );
		}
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
		$logger = new class( $this ) implements Logger {
			public function __construct( private MigrationDataAbilitiesTest $test ) {}

			public function write( LogType $type, string $message, bool $force = false ): void {
				$this->test->log_lines[] = $type->name . ' ' . $message;
			}
		};

		return new Runner( new AgentLog( $logger, static fn(): string => 'admin', static fn(): bool => true ) );
	}

	/**
	 * A call as core makes it: the permission callback, then the runner.
	 *
	 * @param array<string, mixed> $input The call's input.
	 */
	private function call( string $name, array $input ): mixed {
		$ability = $this->ability( $name );
		if ( ! $this->runner()->permit( $ability )( $input ) ) {
			return new WP_Error( 'rest_forbidden', 'forbidden', array( 'status' => 403 ) );
		}

		return $this->runner()->execute( $ability )( $input );
	}

	private function assertRefused( mixed $answer, string $code, int $status ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( $status, $answer->get_error_data()['status'] );

		return $answer;
	}

	/** @param array<string, mixed> $input The call's input. */
	private static function accepts( Ability $ability, array $input ): bool {
		return array() === ProductWriteAbilitiesTest::problems( $ability->input_schema, $input );
	}

	private function product( string $name = 'Shoe' ): int {
		return (int) $this->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://a.example/' . strtolower( $name ) ), Settings::from_array( array() ) ) )->id;
	}

	private function creators_row(): AmazonProduct {
		return new AmazonProduct( 'B0TEST0001', 'us', 'Amazon title', '$50.00', 'USD', 'https://www.amazon.com/dp/B0TEST0001', 'https://www.amazon.com/dp/B0TEST0001?tag=x-20', 'https://img.example/a.jpg', true, '$5', 10, '$55', array( 'Light' ), 'creators', '2026-12-01 10:00:00', true, 50.0, 55.0 );
	}

	private static function place( int $occurrence, string $url, string $original ): LinkLocation {
		return new LinkLocation( 7, 'https://site.example/p/', 'content', $occurrence, 0, 'product', 'Text', $url, LocationKey::md5( $url ), original_url: $original );
	}

	/** Nothing was stored in any of the four stores. */
	private function assertNothingWritten(): void {
		$this->assertSame( array(), $this->amazon->rows, 'No Amazon row' );
		$this->assertSame( array(), $this->issues->rows, 'No link-health row' );
		$this->assertSame( array(), $this->click_writes, 'No click write' );
		$this->assertSame( array(), $this->locations->original_urls, 'No original URL was written' );
	}

	/**
	 * The four abilities, with an input each that would write if it ran.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function inputs(): array {
		$id = $this->product();

		return array(
			'import-amazon-data' => array(
				'asin'    => 'B0TEST0001',
				'country' => 'us',
				'name'    => 'Imported',
			),
			'import-link-issue'  => array(
				'product' => $id,
				'issue'   => '404',
				'since'   => '2026-10-01 08:00:00',
				'checked' => '2026-11-01 09:00:00',
			),
			'import-clicks'      => array(
				'product' => $id,
				'clicks'  => 42,
			),
			'set-original-link'  => array(
				'post'     => 7,
				'url'      => self::URL,
				'original' => 'https://orig.example/a',
			),
		);
	}

	/** @return array<string, array{string}> */
	public static function names(): array {
		return array(
			'import-amazon-data' => array( 'import-amazon-data' ),
			'import-link-issue'  => array( 'import-link-issue' ),
			'import-clicks'      => array( 'import-clicks' ),
			'set-original-link'  => array( 'set-original-link' ),
		);
	}

	// What the abilities are.

	public function test_the_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );
		$this->assertSame(
			array( 'affibloom/import-product', 'affibloom/migrate-product-meta', 'affibloom/import-amazon-data', 'affibloom/import-link-issue', 'affibloom/import-clicks', 'affibloom/set-original-link' ),
			array_slice( array_map( static fn( Ability $a ): string => $a->name, $this->abilities() ), 0, 6 )
		);
		$covers = array(
			'import-amazon-data' => 'ext:Api::import_amazon_product',
			'import-link-issue'  => 'ext:Api::import_link_issue',
			'import-clicks'      => 'ext:Api::import_clicks',
			'set-original-link'  => 'ext:Api::set_original_link',
		);
		foreach ( $covers as $name => $key ) {
			$ability = $this->ability( $name );
			$this->assertSame( array( $key ), $ability->covers, $name );
			// D: it skips the screens' rules and replaces stored data. A repeat with the same input changes nothing more. Never outside the site.
			$this->assertSame( array( false, true, true, false ), array( $ability->annotations->readonly, $ability->annotations->destructive, $ability->annotations->idempotent, $ability->annotations->open_world ), $name );
			$this->assertSame( Confirm::Always, $ability->confirm, $name );
			$this->assertNull( $ability->preview, $name );
			$this->assertFalse( $ability->spends_quota, $name );
			$this->assertStringContainsString( ' Migration: skips the checks the screens make.', $ability->description, $name );
			$this->assertArrayHasKey( 'confirm', $ability->input_schema['properties'], $name );
			$this->assertArrayNotHasKey( 'dry_run', $ability->input_schema['properties'], $name );
			$this->assertNotContains( 'confirm', $ability->input_schema['required'], $name );
		}
		$this->assertSame( array( 'asin', 'country' ), $this->ability( 'import-amazon-data' )->input_schema['required'] );
		$this->assertSame( array( 'product', 'issue', 'checked' ), $this->ability( 'import-link-issue' )->input_schema['required'] );
		$this->assertSame( array( 'product', 'clicks' ), $this->ability( 'import-clicks' )->input_schema['required'] );
		$this->assertSame( array( 'post', 'url', 'original' ), $this->ability( 'set-original-link' )->input_schema['required'] );
		$this->assertSame( array( 'clicks', 'previous' ), $this->ability( 'import-clicks' )->output_schema['required'] );
		$this->assertSame( array( 'updated' ), $this->ability( 'set-original-link' )->output_schema['required'] );
	}

	public function test_the_descriptions_say_what_each_call_can_overwrite(): void {
		$words = array(
			'import-amazon-data' => array( 'REPLACES the whole stored row', 'creators', 'source becomes "imported"', 'keeps the stored price', 'price_amount', 'basis_amount', 'is_prime', 'last_updated', 'no check that it is complete', 'lookup-amazon-item' ),
			'import-link-issue'  => array( 'REPLACES the product\'s whole stored row', 'checked address', 'resolved_at', 'failure waiting for confirmation', 'since: required', 'UTC', '"200"', '"000"', 'published', 'No product N.' ),
			'import-clicks'      => array( 'REPLACES today\'s imported figure', 'does not add', '30 days', 'clicks readers made', '0 removes it', 'later day', 'No product N.' ),
			'set-original-link'  => array( 'only of a row that has none yet', 'keeps it', 'never creates or deletes', 'updated 0', 'javascript:', 'a path starting with /', 'manage_options' ),
		);
		foreach ( $words as $name => $list ) {
			$description = $this->ability( $name )->description;
			foreach ( array_merge( $list, array( 'Migration: skips the checks the screens make.', 'confirm: true', 'affibloom_confirm_required', 'no preview', 'manage_options', 'There is no dry run' ) ) as $text ) {
				$this->assertStringContainsString( $text, $description, "$name: $text" );
			}
		}
	}

	public function test_the_input_schemas_take_what_the_abilities_say(): void {
		$base   = array(
			'asin'    => 'B0TEST0001',
			'country' => 'us',
		);
		$amazon = $this->ability( 'import-amazon-data' );
		$this->assertTrue( self::accepts( $amazon, $base ) );
		$this->assertTrue(
			self::accepts(
				$amazon,
				$base + array(
					'name'            => 'A',
					'price'           => '$1',
					'currency'        => 'USD',
					'base_url'        => 'https://a',
					'monetized_url'   => 'https://b',
					'image'           => 'https://c',
					'out_of_stock'    => true,
					'savings_amount'  => '$1',
					'savings_percent' => 5,
					'savings_basis'   => '$2',
					'features'        => array( 'a' ),
					'is_prime'        => true,
					'last_updated'    => '2026-10-01 10:00:00',
					'confirm'         => true,
				)
			)
		);
		$this->assertFalse( self::accepts( $amazon, array( 'country' => 'us' ) ), 'asin is required' );
		$this->assertFalse( self::accepts( $amazon, array( 'asin' => 'B0TEST0001' ) ), 'country is required' );
		$this->assertFalse( self::accepts( $amazon, $base + array( 'source' => 'creators' ) ), 'The source is always imported' );
		$this->assertFalse( self::accepts( $amazon, $base + array( 'last_updated' => 'yesterday' ) ) );
		$this->assertFalse( self::accepts( $amazon, $base + array( 'name' => str_repeat( 'x', 2001 ) ) ), 'name is varchar(2000)' );
		$this->assertFalse( self::accepts( $amazon, $base + array( 'price' => str_repeat( '1', 33 ) ) ), 'price is varchar(32)' );
		$this->assertSame( array( 0, 100 ), array( $amazon->input_schema['properties']['savings_percent']['minimum'], $amazon->input_schema['properties']['savings_percent']['maximum'] ), 'The test helper does not check a maximum' );
		$this->assertFalse( self::accepts( $amazon, $base + array( 'savings_percent' => -1 ) ) );
		$this->assertFalse( self::accepts( $amazon, $base + array( 'features' => array_fill( 0, 51, 'x' ) ) ) );
		$this->assertFalse( self::accepts( $amazon, $base + array( 'dry_run' => true ) ), 'No dry run' );
		$this->assertFalse( self::accepts( $amazon, $base + array( 'confirm' => 'yes' ) ) );

		$checked = array(
			'product' => 5,
			'checked' => '2026-11-01 09:00:00',
		);
		$issue   = $this->ability( 'import-link-issue' );
		$this->assertTrue( self::accepts( $issue, $checked + array( 'issue' => '404', 'since' => '2026-10-01 08:00:00', 'confirm' => true ) ) );
		$this->assertTrue( self::accepts( $issue, $checked + array( 'issue' => '000', 'since' => '2026-10-01 08:00:00' ) ) );
		$this->assertTrue( self::accepts( $issue, $checked + array( 'issue' => '200' ) ) );
		$this->assertContains( '200', $issue->input_schema['properties']['issue']['enum'] );
		$this->assertContains( '000', $issue->input_schema['properties']['issue']['enum'] );
		$this->assertContains( '404', $issue->input_schema['properties']['issue']['enum'] );
		$this->assertNotContains( '299', $issue->input_schema['properties']['issue']['enum'], 'Only 200 and the codes Affibloom knows' );
		$this->assertFalse( self::accepts( $issue, array( 'product' => 5, 'issue' => '404' ) ), 'checked is required' );
		$this->assertFalse( self::accepts( $issue, array( 'product' => 0, 'issue' => '404', 'checked' => '2026-11-01 09:00:00' ) ) );
		$this->assertFalse( self::accepts( $issue, array( 'product' => 5, 'issue' => '404', 'checked' => '2026-11-01' ) ) );
		$this->assertFalse( self::accepts( $issue, $checked + array( 'issue' => '404', 'resolved' => true ) ), 'resolved follows the code' );

		$clicks = $this->ability( 'import-clicks' );
		$this->assertTrue( self::accepts( $clicks, array( 'product' => 5, 'clicks' => 0 ) ) );
		$this->assertTrue( self::accepts( $clicks, array( 'product' => 5, 'clicks' => 1000000000, 'confirm' => true ) ) );
		$this->assertFalse( self::accepts( $clicks, array( 'product' => 5, 'clicks' => -1 ) ) );
		$this->assertSame( 1000000000, $clicks->input_schema['properties']['clicks']['maximum'], 'Under the column\'s unsigned int limit' );
		$this->assertFalse( self::accepts( $clicks, array( 'product' => 0, 'clicks' => 1 ) ) );
		$this->assertFalse( self::accepts( $clicks, array( 'clicks' => 1 ) ) );
		$this->assertFalse( self::accepts( $clicks, array( 'product' => 5, 'clicks' => 1.5 ) ) );

		$original = $this->ability( 'set-original-link' );
		$link     = array(
			'post' => 7,
			'url'  => self::URL,
		);
		$this->assertTrue( self::accepts( $original, $link + array( 'original' => 'https://orig.example/', 'confirm' => true ) ) );
		$this->assertFalse( self::accepts( $original, $link ), 'original is required' );
		$this->assertFalse( self::accepts( $original, array( 'post' => 7, 'url' => '', 'original' => 'https://orig.example/' ) ) );
		$this->assertFalse( self::accepts( $original, $link + array( 'original' => str_repeat( 'x', 2001 ) ) ) );
		$this->assertFalse( self::accepts( $original, array( 'post' => 0, 'url' => self::URL, 'original' => 'https://orig.example/' ) ) );
	}

	// Permission: manage_options only, and nothing built to decide it.

	/** @dataProvider names */
	public function test_a_user_with_the_product_and_settings_rights_but_not_manage_options_is_refused_before_anything_runs( string $name ): void {
		$input       = $this->inputs()[ $name ] + array( 'confirm' => true );
		$this->built = array();
		$this->caps  = array( 'affibloom_products', 'affibloom_settings', 'affibloom_insert_boxes', 'edit_posts', 'edit_others_posts', 'read' );
		$this->locations->replace_host( 7, array( self::place( 1, self::URL, self::URL ) ) );

		$this->assertFalse( $this->runner()->permit( $this->ability( $name ) )( $input ) );
		$this->assertRefused( $this->call( $name, $input ), 'rest_forbidden', 403 );

		$this->assertSame( array(), $this->built, 'No service was built to decide it' );
		$this->assertNothingWritten();
		$this->assertSame( self::URL, $this->locations->rows[7][0]->original_url );
		$this->caps = array( 'manage_options' );
		$this->assertTrue( $this->runner()->permit( $this->ability( $name ) )( $input ) );
		$this->assertSame( array(), $this->built );
	}

	// Confirm: always, and what the refusal says.

	/** @dataProvider names */
	public function test_without_confirm_the_call_is_refused_with_no_preview_and_writes_nothing( string $name ): void {
		$input = $this->inputs()[ $name ];
		$this->locations->replace_host( 7, array( self::place( 1, self::URL, self::URL ) ) );
		$this->built = array();

		foreach ( array( $input, $input + array( 'confirm' => false ) ) as $call ) {
			$answer = $this->assertRefused( $this->call( $name, $call ), 'affibloom_confirm_required', 400 );

			$this->assertSame( array( 'status' => 400 ), $answer->get_error_data(), 'No preview: the refusal lists nothing' );
			$this->assertStringContainsString( '"confirm": true', $answer->get_error_message() );
		}
		$this->assertSame( array(), $this->built, 'Nothing was built' );
		$this->assertNothingWritten();
		$this->assertSame( self::URL, $this->locations->rows[7][0]->original_url );
	}

	// import-amazon-data.

	public function test_an_amazon_import_stores_a_row_marked_imported_and_answers_that_none_was_replaced(): void {
		$answer = $this->call(
			'import-amazon-data',
			array(
				'asin'            => 'B0TEST0001',
				'country'         => 'us',
				'name'            => 'Imported',
				'price'           => '$89.99',
				'features'        => array( 'Light' ),
				'savings_percent' => 12,
				'last_updated'    => '2026-10-01 10:00:00',
				'confirm'         => true,
			)
		);

		$this->assertSame(
			array(
				'asin'            => 'B0TEST0001',
				'country'         => 'us',
				'replaced'        => false,
				'replaced_source' => '',
			),
			$answer
		);
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'import-amazon-data' )->output_schema, $answer ) );
		$row = $this->amazon->find( 'B0TEST0001', 'us' );
		$this->assertSame( 'imported', $row->source );
		$this->assertSame( 'Imported', $row->name );
		$this->assertSame( '$89.99', $row->price );
		$this->assertSame( array( 'Light' ), $row->features );
		$this->assertSame( 12, $row->savings_percent );
		$this->assertSame( '2026-10-01 10:00:00', $row->last_updated );
		$this->assertFalse( $row->complete(), 'A partial row is stored: no completeness check' );
	}

	public function test_an_amazon_import_replaces_a_refreshed_row_and_says_so(): void {
		$this->amazon->save( $this->creators_row() );
		$other = new AmazonProduct( 'B0TEST0001', 'ca', 'Canada', '', 'CAD', '', '', '', false, '', 0, '', array(), 'creators', '2026-12-01 10:00:00' );
		$this->amazon->save( $other );

		$answer = $this->call(
			'import-amazon-data',
			array(
				'asin'    => 'B0TEST0001',
				'country' => 'us',
				'name'    => 'Imported',
				'confirm' => true,
			)
		);

		$this->assertSame(
			array(
				'asin'            => 'B0TEST0001',
				'country'         => 'us',
				'replaced'        => true,
				'replaced_source' => 'creators',
			),
			$answer
		);
		$row = $this->amazon->find( 'B0TEST0001', 'us' );
		$this->assertSame( 'imported', $row->source );
		$this->assertSame( 'Imported', $row->name );
		$this->assertSame( '', $row->monetized_url, 'A field left out is not kept' );
		$this->assertSame( '$50.00', $row->price, 'An empty price keeps the stored one' );
		$this->assertSame( 'https://img.example/a.jpg', $row->image, 'An empty image keeps the stored one' );
		$this->assertTrue( $row->is_prime );
		$this->assertSame( $other, $this->amazon->find( 'B0TEST0001', 'ca' ), 'Another store is untouched' );

		$again = $this->call(
			'import-amazon-data',
			array(
				'asin'    => 'B0TEST0001',
				'country' => 'us',
				'name'    => 'Imported',
				'confirm' => true,
			)
		);
		$this->assertSame( 'imported', $again['replaced_source'], 'A repeat replaces the imported row' );
		$this->assertEquals( $row, $this->amazon->find( 'B0TEST0001', 'us' ), 'and changes nothing more' );
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function bad_amazon(): array {
		return array(
			'a lower-case asin'   => array(
				array(
					'asin'    => 'b0test0001',
					'country' => 'us',
				),
				'Not an ASIN and store: b0test0001, us.',
			),
			'a short asin'        => array(
				array(
					'asin'    => 'B0TEST',
					'country' => 'us',
				),
				'Not an ASIN and store: B0TEST, us.',
			),
			'a store of 3 chars'  => array(
				array(
					'asin'    => 'B0TEST0001',
					'country' => 'usa',
				),
				'Not an ASIN and store: B0TEST0001, usa.',
			),
			'an upper-case store' => array(
				array(
					'asin'    => 'B0TEST0001',
					'country' => 'US',
				),
				'Not an ASIN and store: B0TEST0001, US.',
			),
			'a date that is none' => array(
				array(
					'asin'         => 'B0TEST0001',
					'country'      => 'us',
					'last_updated' => '2026-02-31 10:00:00',
				),
				'last_updated: invalid_date',
			),
		);
	}

	/**
	 * @dataProvider bad_amazon
	 * @param array<string, mixed> $input   The call.
	 * @param string               $message What the refusal says.
	 */
	public function test_an_amazon_import_that_is_refused_is_a_422_and_stores_nothing( array $input, string $message ): void {
		$answer = $this->assertRefused( $this->call( 'import-amazon-data', $input + array( 'confirm' => true ) ), 'affibloom_invalid_input', 422 );

		$this->assertSame( $message, $answer->get_error_message() );
		$this->assertNothingWritten();
	}

	// import-link-issue.

	/** @return array<string, mixed>|null */
	private function issue_row( int $id ): ?array {
		$row = $this->issues->get( $id );

		return null === $row ? null : IssueRow::of( $row );
	}

	public function test_a_link_issue_is_stored_as_an_open_issue_and_a_200_as_resolved(): void {
		$id = $this->product();

		$answer = $this->call(
			'import-link-issue',
			array(
				'product' => $id,
				'issue'   => '404',
				'since'   => '2026-10-01 08:00:00',
				'checked' => '2026-11-01 09:00:00',
				'confirm' => true,
			)
		);

		$this->assertSame(
			array(
				'product'  => $id,
				'replaced' => false,
			),
			$answer
		);
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'import-link-issue' )->output_schema, $answer ) );
		$this->assertSame(
			array(
				'issue_type'      => '404',
				'checked_url'     => '',
				'detection_date'  => '2026-10-01 08:00:00',
				'resolved'        => false,
				'resolved_at'     => '',
				'last_checked_at' => '2026-11-01 09:00:00',
			),
			$this->issue_row( $id )
		);

		$ok = $this->call(
			'import-link-issue',
			array(
				'product' => $id,
				'issue'   => '200',
				'checked' => '2026-11-02 09:00:00',
				'confirm' => true,
			)
		);
		$this->assertSame(
			array(
				'product'  => $id,
				'replaced' => true,
			),
			$ok
		);
		$this->assertSame(
			array(
				'issue_type'      => '200',
				'checked_url'     => '',
				'detection_date'  => '',
				'resolved'        => true,
				'resolved_at'     => '',
				'last_checked_at' => '2026-11-02 09:00:00',
			),
			$this->issue_row( $id )
		);
	}

	public function test_a_link_issue_import_replaces_the_row_a_check_stored_and_only_that_products(): void {
		$id    = $this->product();
		$other = $this->product( 'Other' );
		$utc   = new DateTimeZone( 'UTC' );
		$this->issues->save( new LinkIssue( $id, '500', 'https://a.example/checked', new DateTimeImmutable( '2026-11-01 00:00:00', $utc ), false, null, new DateTimeImmutable( '2026-12-01 00:00:00', $utc ), 1, new DateTimeImmutable( '2026-12-01 00:00:00', $utc ), '404' ) );
		$kept = new LinkIssue( $other, '404', 'https://b.example/', null, false, null, new DateTimeImmutable( '2026-12-01 00:00:00', $utc ) );
		$this->issues->save( $kept );

		$this->call(
			'import-link-issue',
			array(
				'product' => $id,
				'issue'   => '000',
				'since'   => '2026-10-01 08:00:00',
				'checked' => '2026-10-02 09:00:00',
				'confirm' => true,
			)
		);

		$row = $this->issues->get( $id );
		$this->assertSame( '000', $row->issue_type );
		$this->assertSame( '', $row->checked_url );
		$this->assertSame( 0, $row->failures );
		$this->assertNull( $row->pending_type );
		$this->assertSame( $kept, $this->issues->get( $other ) );
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function bad_issues(): array {
		return array(
			'a time that is no time'  => array(
				array(
					'issue'   => '404',
					'checked' => '2026-13-45 09:00:00',
				),
				'checked: invalid_date',
			),
			'a since that is no time' => array(
				array(
					'issue'   => '404',
					'checked' => '2026-11-01 09:00:00',
					'since'   => '2026-02-31 00:00:00',
				),
				'since: invalid_date',
			),
			'a code outside the list' => array(
				array(
					'issue'   => '299',
					'checked' => '2026-11-01 09:00:00',
				),
				'issue: invalid',
			),
			'no check time'           => array(
				array(
					'issue' => '404',
					'since' => '2026-10-01 08:00:00',
				),
				'issue: invalid',
			),
			'a 404 with no since'     => array(
				array(
					'issue'   => '404',
					'checked' => '2026-11-01 09:00:00',
				),
				'since: required',
			),
			'a 000 with no since'     => array(
				array(
					'issue'   => '000',
					'checked' => '2026-11-01 09:00:00',
				),
				'since: required',
			),
		);
	}

	/**
	 * @dataProvider bad_issues
	 * @param array<string, mixed> $input   The call.
	 * @param string               $message What the refusal says.
	 */
	public function test_a_link_issue_that_is_refused_is_a_422_and_stores_nothing( array $input, string $message ): void {
		$id = $this->product();

		$answer = $this->assertRefused( $this->call( 'import-link-issue', array( 'product' => $id, 'confirm' => true ) + $input ), 'affibloom_invalid_input', 422 );

		$this->assertSame( $message, $answer->get_error_message() );
		$this->assertNothingWritten();
	}

	public function test_a_link_issue_for_a_trashed_product_or_a_page_is_a_422_no_product(): void {
		$trashed = $this->product( 'Gone' );
		$this->products->trash( $trashed );

		foreach ( array( $trashed, 555 ) as $id ) {
			$answer = $this->assertRefused( $this->call( 'import-link-issue', array( 'product' => $id, 'issue' => '404', 'since' => '2026-10-01 08:00:00', 'checked' => '2026-11-01 09:00:00', 'confirm' => true ) ), 'affibloom_invalid_input', 422 );
			$this->assertSame( "No product $id.", $answer->get_error_message() );
		}
		$this->assertNothingWritten();
	}

	// import-clicks.

	public function test_a_click_import_replaces_the_figure_and_answers_the_new_and_the_replaced_one(): void {
		$id                     = $this->product();
		$other                  = $this->product( 'Other' );
		$this->clicks[ $other ] = array( 5, '2026-12-01' );

		$first  = $this->call( 'import-clicks', array( 'product' => $id, 'clicks' => 42, 'confirm' => true ) );
		$second = $this->call( 'import-clicks', array( 'product' => $id, 'clicks' => 40, 'confirm' => true ) );

		$this->assertSame( array( 'clicks' => 42, 'previous' => 0 ), $first );
		$this->assertSame( array( 'clicks' => 40, 'previous' => 42 ), $second );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'import-clicks' )->output_schema, $second ) );
		$this->assertSame( array( 40, '2026-12-19' ), $this->clicks[ $id ], 'Replaced, not added to, and dated today' );
		$this->assertSame( array( 5, '2026-12-01' ), $this->clicks[ $other ], 'Another product is untouched' );
	}

	public function test_a_click_import_of_0_removes_the_figure_and_a_repeat_changes_nothing_more(): void {
		$id = $this->product();
		$this->call( 'import-clicks', array( 'product' => $id, 'clicks' => 42, 'confirm' => true ) );

		$removed = $this->call( 'import-clicks', array( 'product' => $id, 'clicks' => 0, 'confirm' => true ) );
		$again   = $this->call( 'import-clicks', array( 'product' => $id, 'clicks' => 0, 'confirm' => true ) );

		$this->assertSame( array( 'clicks' => 0, 'previous' => 42 ), $removed );
		$this->assertSame( array( 'clicks' => 0, 'previous' => 0 ), $again );
		$this->assertSame( array(), $this->clicks );
	}

	public function test_a_click_import_accepts_a_trashed_product(): void {
		$id = $this->product();
		$this->products->trash( $id );

		$answer = $this->call( 'import-clicks', array( 'product' => $id, 'clicks' => 3, 'confirm' => true ) );

		$this->assertSame( array( 'clicks' => 3, 'previous' => 0 ), $answer );
	}

	public function test_a_click_import_for_an_id_that_is_no_product_is_a_422_and_writes_nothing(): void {
		$this->product();

		$answer = $this->assertRefused( $this->call( 'import-clicks', array( 'product' => 555, 'clicks' => 7, 'confirm' => true ) ), 'affibloom_invalid_input', 422 );

		$this->assertSame( 'No product 555.', $answer->get_error_message() );
		$this->assertNothingWritten();
		$this->assertSame( array(), $this->clicks );
	}

	// set-original-link.

	public function test_an_original_is_given_to_the_rows_that_have_none_and_one_given_before_is_kept(): void {
		$this->locations->replace_host( 7, array( self::place( 1, self::URL, self::URL ), self::place( 2, self::URL, 'https://old.example/kept' ), self::place( 1, 'https://go.example/b', 'https://go.example/b' ) ) );

		$answer = $this->call( 'set-original-link', array( 'post' => 7, 'url' => self::URL, 'original' => ' https://orig.example/a ', 'confirm' => true ) );

		$this->assertSame( array( 'updated' => 1 ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'set-original-link' )->output_schema, $answer ) );
		$this->assertSame( 'https://orig.example/a', $this->locations->rows[7][0]->original_url );
		$this->assertSame( 'https://old.example/kept', $this->locations->rows[7][1]->original_url );
		$this->assertSame( 'https://go.example/b', $this->locations->rows[7][2]->original_url );

		$repeat = $this->call( 'set-original-link', array( 'post' => 7, 'url' => self::URL, 'original' => 'https://other.example/', 'confirm' => true ) );
		$this->assertSame( array( 'updated' => 0 ), $repeat, 'A second run changes nothing' );
		$this->assertSame( 'https://orig.example/a', $this->locations->rows[7][0]->original_url );
	}

	public function test_a_post_or_link_the_index_does_not_hold_answers_updated_0_and_creates_no_row(): void {
		$this->locations->replace_host( 7, array( self::place( 1, self::URL, self::URL ) ) );

		$no_post = $this->call( 'set-original-link', array( 'post' => 999, 'url' => self::URL, 'original' => 'https://orig.example/a', 'confirm' => true ) );
		$no_link = $this->call( 'set-original-link', array( 'post' => 7, 'url' => 'https://nowhere.example/', 'original' => 'https://orig.example/a', 'confirm' => true ) );
		$empty   = $this->call( 'set-original-link', array( 'post' => 7, 'url' => self::URL, 'original' => '   ', 'confirm' => true ) );

		$this->assertSame( array( 'updated' => 0 ), $no_post );
		$this->assertSame( array( 'updated' => 0 ), $no_link );
		$this->assertSame( array( 'updated' => 0 ), $empty );
		$this->assertSame( array( 7 ), array_keys( $this->locations->rows ), 'No row or post was added' );
		$this->assertSame( self::URL, $this->locations->rows[7][0]->original_url );
	}

	/** @return array<string, array{string}> */
	public static function bad_originals(): array {
		return array(
			'javascript' => array( 'javascript:alert(1)' ),
			'data'       => array( 'data:text/html,x' ),
			'a file'     => array( 'file:///etc/passwd' ),
			'mixed case' => array( ' JavaScript:alert(1)' ),
			'a tab in the scheme'        => array( "java\tscript:alert(1)" ),
			'a newline in the scheme'    => array( "java\nscript:alert(1)" ),
			'a CR in the scheme'         => array( "java\rscript:alert(1)" ),
			'a leading control char'     => array( "\x01javascript:alert(1)" ),
			'a leading tab'              => array( "\thttps://orig.example/a" ),
			'a trailing newline'         => array( "https://orig.example/a\n" ),
			'a space inside'             => array( 'https://orig.example/a b' ),
			'a DEL character'            => array( "https://orig.example/a\x7f" ),
			'a protocol-relative link'   => array( '//host.example/x' ),
			'a backslash host'           => array( '/\\host.example/x' ),
			'a path with no leading /'   => array( 'go/item' ),
			'a link esc_url_raw changes' => array( 'https://orig.example/<b>' ),
			'a bare scheme'              => array( 'https:' ),
			'a path with a double quote' => array( '/go/"onmouseover=x' ),
			'a path with a single quote' => array( "/go/'x" ),
			'a path with a less-than'    => array( '/go/<b' ),
			'a path with a greater-than' => array( '/go/b>' ),
			'a path with a backtick'     => array( '/go/`x' ),
		);
	}

	/** @dataProvider bad_originals */
	public function test_an_original_with_another_scheme_is_a_422_and_writes_nothing( string $original ): void {
		$this->locations->replace_host( 7, array( self::place( 1, self::URL, self::URL ) ) );

		$answer = $this->assertRefused( $this->call( 'set-original-link', array( 'post' => 7, 'url' => self::URL, 'original' => $original, 'confirm' => true ) ), 'affibloom_invalid_input', 422 );

		$this->assertSame( 'original: invalid', $answer->get_error_message() );
		$this->assertSame( array(), $this->locations->original_urls );
	}

	public function test_a_web_link_and_a_path_are_accepted_as_an_original(): void {
		$this->locations->replace_host( 7, array( self::place( 1, self::URL, self::URL ) ) );
		$this->locations->replace_host( 8, array( new LinkLocation( 8, 'https://site.example/q/', 'content', 1, 0, 'product', 'Text', self::URL, LocationKey::md5( self::URL ), original_url: self::URL ) ) );

		$http = $this->call( 'set-original-link', array( 'post' => 7, 'url' => self::URL, 'original' => 'HTTPS://orig.example/a', 'confirm' => true ) );
		$path = $this->call( 'set-original-link', array( 'post' => 8, 'url' => self::URL, 'original' => '/go/a', 'confirm' => true ) );

		$this->assertSame( array( 'updated' => 1 ), $http, 'An upper-case scheme is a web link' );
		$this->assertSame( array( 'updated' => 1 ), $path );
		$this->assertSame( 'HTTPS://orig.example/a', $this->locations->rows[7][0]->original_url );
		$this->assertSame( '/go/a', $this->locations->rows[8][0]->original_url );
	}

	public function test_a_plain_https_link_is_accepted_as_an_original(): void {
		$this->locations->replace_host( 7, array( self::place( 1, self::URL, self::URL ) ) );

		$answer = $this->call( 'set-original-link', array( 'post' => 7, 'url' => self::URL, 'original' => 'https://orig.example/a?x=1&y=2', 'confirm' => true ) );

		$this->assertSame( array( 'updated' => 1 ), $answer );
		$this->assertSame( 'https://orig.example/a?x=1&y=2', $this->locations->rows[7][0]->original_url );
	}
}
