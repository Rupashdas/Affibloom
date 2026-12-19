<?php
namespace Affibloom\Tests\Unit\Extension;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\BannerDismissals;
use Affibloom\Application\Amazon\BulkSyncService;
use Affibloom\Application\Dashboard\SavedViewService;
use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Application\Shell\TourState;
use Affibloom\Domain\Amazon\BulkSyncRun;
use Affibloom\Domain\Amazon\BulkSyncRunRepository;
use Affibloom\Domain\Amazon\PendingAmazonSync;
use Affibloom\Domain\Clicks\ImportedClicks;
use Affibloom\Domain\Dashboard\SavedViewRepository;
use Affibloom\Domain\Dashboard\SavedViews;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Domain\LinkIndex\LocationKey;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Extension\Api;
use Affibloom\Extension\ClickAccess;
use Affibloom\Extension\IssueAccess;
use Affibloom\Extension\ProductAccess;
use Affibloom\Extension\ViewAccess;
use Affibloom\Infrastructure\WordPress\PostMetaAlertDismissals;
use Affibloom\Infrastructure\WordPress\PostTypeProductRepository;
use Affibloom\Infrastructure\WordPress\WpPostDates;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Admin\ExtensionScreen;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkIssues;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use InvalidArgumentException;

/**
 * The tripwire for the Extension API's trusted code API (Phase A, Task AG58; "Extension API stays a trusted code API").
 *
 * The Lasso Migrator 1.0.10 (a separate helper plugin) calls 58 Api methods from WP-CLI, with no signed-in user, and
 * catches only InvalidArgumentException. This file pins what those methods do TODAY: the answer of each, the one
 * refusal each write can give (exact class and message), and that every write succeeds with no user and no capability,
 * both on the command line and in cron. A refactor that changes any of it fails here; the few changes that are meant
 * (named in the docblocks of the test_today_* tests) are made by editing the test with the change.
 */
final class ExtensionContractTest extends TestCase {

	/** The 58 methods the Lasso Migrator calls (the Api's other public methods: version, capability, add_page, check_product). */
	private const MIGRATOR_METHODS = array(
		'ai_text',
		'amazon_product',
		'block_for_shortcode',
		'bulk_sync_dismissed',
		'bulk_sync_pending',
		'check_product',
		'create_field',
		'create_group',
		'date_product',
		'dismiss_bulk_sync',
		'dismiss_issue',
		'dismiss_opportunity',
		'dismiss_sitestripe_notice',
		'display_settings',
		'field_definitions',
		'finish_tour',
		'group_members',
		'groups',
		'import_amazon_product',
		'import_clicks',
		'import_link_issue',
		'import_product',
		'imported_clicks',
		'issue_dismissed_until',
		'link_issue',
		'link_ties',
		'opportunity_dismissed',
		'original_link',
		'product_address',
		'product_at_slug',
		'product_domain',
		'product_field_rows',
		'product_fields',
		'product_variants',
		'product_with_link',
		'put_table',
		'rename_field',
		'retire_product',
		'save_display',
		'save_settings',
		'save_view',
		'set_group_members',
		'set_original_link',
		'set_product_address',
		'set_product_domain',
		'set_product_field_rows',
		'set_product_variants',
		'settings',
		'sitestripe_notice_dismissed',
		'store_ai_text',
		'table',
		'tie_link',
		'tour_done',
		'trash_product',
		'untie_link',
		'update_group',
		'update_product',
		'views',
	);

	private const URL = 'https://www.amazon.com/dp/B0TEST0001';

	private InMemoryProductRepository $products;
	private InMemorySettingsRepository $settings_store;
	private InMemoryLinkLocations $locations;
	private \stdClass $dates;
	private \stdClass $clicks;
	private \stdClass $flags;
	private \stdClass $bulk;
	private \Affibloom\Extension\AmazonAccess $amazon;
	private Api $api;

	protected function setUp(): void {
		parent::setUp();
		$this->products       = new InMemoryProductRepository();
		$this->settings_store = new InMemorySettingsRepository();
		$this->locations      = new InMemoryLinkLocations();
		$this->amazon         = ApiTest::amazon();

		// What the dates writer was asked, and what a product's stored dates are.
		$this->dates        = new \stdClass();
		$this->dates->calls = array();

		$this->clicks       = new \stdClass();
		$this->clicks->rows = array();

		$this->flags              = new \stdClass();
		$this->flags->notice      = false;
		$this->flags->notice_sets = 0;

		$this->bulk            = new \stdClass();
		$this->bulk->pending   = array();
		$this->bulk->dismissed = array();

		$this->api = $this->build();
	}

	/**
	 * The helper plugin's runs: WP-CLI (no cron) and cron, in both no one is signed in and no capability is held.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function contexts(): array {
		return array(
			'cli'  => array( false ),
			'cron' => array( true ),
		);
	}

	/** No signed-in user, no capability; cron or not. Every helper-plugin write must still work. */
	private function run_as( bool $cron ): void {
		Functions\when( 'wp_doing_cron' )->justReturn( $cron );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'sanitize_title' )->alias( 'strtolower' );
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'is_wp_error' )->alias( static fn( $value ): bool => $value instanceof \WP_Error );
	}

	/**
	 * Builds the Api on the in-memory fakes, wired as Plugin.php wires it (Product access with its dates writer and
	 * stored-dates reader; View access with Bulk sync and the SiteStripe notice; Click access).
	 *
	 * @param ProductRepository|null $repository What Product access reads and writes through; the fake by default.
	 * @param IssueAccess|null       $issues     Issue access; the fake's by default.
	 * @param \Closure|null          $dates      The dates writer; records into $this->dates by default.
	 */
	private function build( ?ProductRepository $repository = null, ?IssueAccess $issues = null, ?\Closure $dates = null ): Api {
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $this->settings_store );
		$service  = new ProductService( $this->products, $resolver, $this->settings_store, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$log      = $this->dates;
		$access   = new ProductAccess(
			$service,
			$repository ?? $this->products,
			$dates ?? static function ( int $id, string $created, string $modified ) use ( $log ): void {
				$log->calls[] = array( $id, $created, $modified );
			},
			static fn ( int $id ): array => array( '2026-01-01 00:00:00', '2026-01-02 00:00:00' )
		);

		$navigation = new AdminNavigation();
		$template   = new Template( __DIR__, $navigation, new NoticeBoard( array(), static function (): void {} ) );
		$store      = $this->clicks;

		return new Api(
			'1.2.3',
			$navigation,
			new ExtensionScreen( $template ),
			$access,
			ApiTest::settings( $this->settings_store ),
			ApiTest::display(),
			ApiTest::fields( $this->products ),
			ApiTest::groups( $this->products ),
			$this->amazon,
			$this->views(),
			ApiTest::variants( $this->products ),
			$issues ?? ApiTest::issues( $this->products ),
			ApiTest::tables( $this->products ),
			ApiTest::opportunities( $this->locations ),
			ApiTest::blocks(),
			ApiTest::ai_texts(),
			new ClickAccess(
				new class( $store ) implements ImportedClicks {
					public function __construct( private \stdClass $store ) {}
					public function imported( int $product_id ): int {
						return $this->store->rows[ $product_id ][0] ?? 0;
					}
					public function import( int $product_id, int $clicks, string $day ): void {
						unset( $this->store->rows[ $product_id ] );
						if ( $clicks > 0 ) {
							$this->store->rows[ $product_id ] = array( $clicks, $day );
						}
					}
				},
				$this->products,
				static fn (): string => '2026-12-01'
			)
		);
	}

	/** View access with the tour, the saved views, the bulk Amazon sync banner and the SiteStripe notice, all in memory. */
	private function views(): ViewAccess {
		$repository = new class() implements SavedViewRepository {
			/** @var array<int, SavedViews> */
			public array $stored = array();
			public function for_user( int $user ): SavedViews {
				return $this->stored[ $user ] ?? new SavedViews();
			}
			public function save( int $user, SavedViews $views ): void {
				$this->stored[ $user ] = $views;
			}
		};
		$tour       = new class() implements TourState {
			public bool $done = false;
			public function done(): bool {
				return $this->done;
			}
			public function finish(): void {
				$this->done = true;
			}
		};
		$bulk       = $this->bulk;
		$pending    = new class( $bulk ) implements PendingAmazonSync {
			public function __construct( private \stdClass $bulk ) {}
			public function ids( int $limit = 0 ): array {
				return $limit > 0 ? array_slice( $this->bulk->pending, 0, $limit ) : $this->bulk->pending;
			}
		};
		$runs       = new class() implements BulkSyncRunRepository {
			public function get(): ?BulkSyncRun {
				return null;
			}
			public function save( BulkSyncRun $run ): void {}
		};
		$banner     = new class( $bulk ) implements BannerDismissals {
			public function __construct( private \stdClass $bulk ) {}
			public function get( int $user ): string {
				return $this->bulk->dismissed[ $user ] ?? '';
			}
			public function set( int $user, string $fingerprint ): void {
				$this->bulk->dismissed[ $user ] = $fingerprint;
			}
		};
		$job        = new class() implements BackgroundJob {
			public function dispatch( int $delay = 0 ): void {}
		};
		$library    = new InMemoryProductRepository();
		$data       = new AmazonDataService( new InMemoryCredentials(), new FakeAmazonCatalog(), new InMemoryAmazonProducts(), $library );
		$links      = new LinkNormaliser( new LinkResolver( new FakePageFetcher( array() ) ), $this->settings_store );
		$sync       = new BulkSyncService( $pending, $runs, $banner, $job, $data, $library, $links, $this->settings_store );
		$flags      = $this->flags;

		return new ViewAccess(
			new SavedViewService( $repository ),
			$tour,
			$sync,
			static fn (): bool => $flags->notice,
			static function () use ( $flags ): void {
				$flags->notice = true;
				++$flags->notice_sets;
			}
		);
	}

	/** Saves a published product in the fake and gives its ID. */
	private function product( string $name = 'Shoe', string $link = '' ): int {
		$link = '' === $link ? 'https://www.example.com/' . strtolower( $name ) : $link;

		return (int) $this->products->save( Product::draft( $name, AffiliateUrl::from_string( $link ), Settings::from_array( array() ) ) )->id;
	}

	/**
	 * Runs a call that must refuse as the Migrator expects, and gives the message. The class is asserted exactly: the
	 * Migrator catches InvalidArgumentException and nothing else, so a subclass or any other exception would stop its run.
	 */
	private function refusal( callable $call ): string {
		try {
			$call();
		} catch ( \Throwable $thrown ) {
			self::assertSame( InvalidArgumentException::class, get_class( $thrown ), 'Only a plain InvalidArgumentException, which the Migrator catches: ' . $thrown->getMessage() );

			return $thrown->getMessage();
		}
		self::fail( 'The call was not refused.' );
	}

	/** A link-index row of post 7 for a link, tied to a product and assigned to another. */
	private function link_row( int $occurrence, int $product, int $assigned = 0 ): LinkLocation {
		return ( new LinkLocation( 7, 'https://site.example/p/', 'content', $occurrence, $product, 'product', 'Text', self::URL, LocationKey::md5( self::URL ), original_url: self::URL ) )->keeping( self::URL, false, $assigned, false );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// The surface.
	// ---------------------------------------------------------------------------------------------------------------

	/** The Api offers the 58 methods the Migrator calls, and the two it reads at start-up. */
	public function test_the_api_offers_every_method_the_migrator_calls(): void {
		$public = array();
		foreach ( ( new \ReflectionClass( Api::class ) )->getMethods( \ReflectionMethod::IS_PUBLIC ) as $method ) {
			$public[] = $method->getName();
		}

		self::assertCount( 58, self::MIGRATOR_METHODS );
		self::assertSame( array(), array_values( array_diff( self::MIGRATOR_METHODS, $public ) ), 'A method the Migrator calls is gone.' );
		self::assertTrue( method_exists( Api::class, 'version' ) );
		self::assertTrue( method_exists( Api::class, 'capability' ) );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_the_start_up_answers_are_a_version_and_a_capability( bool $cron ): void {
		$this->run_as( $cron );

		self::assertSame( '1.2.3', $this->api->version() );
		self::assertSame( \Affibloom\Interface\Admin\Capabilities::SETTINGS, $this->api->capability() );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_the_contexts_have_no_user_and_no_capability( bool $cron ): void {
		$this->run_as( $cron );

		self::assertSame( $cron, wp_doing_cron() );
		self::assertSame( 0, get_current_user_id() );
		self::assertFalse( current_user_can( 'manage_options' ) );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Settings and display.
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * @dataProvider contexts
	 */
	public function test_save_settings_of_the_permission_works_with_no_user_and_is_stored( bool $cron ): void {
		$this->run_as( $cron );

		$refused = $this->api->save_settings( 'general', array( 'permission' => 'editor' ) );

		self::assertSame( array(), $refused, 'An empty refusal list.' );
		self::assertSame( 'editor', $this->settings_store->stored->string( 'permission' ) );
		self::assertSame( 'editor', $this->api->settings()['permission'] );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_save_settings_keeps_what_is_not_given_returns_what_is_refused_and_refuses_an_unknown_tab( bool $cron ): void {
		$this->run_as( $cron );

		self::assertSame( array(), $this->api->save_settings( 'import', array( 'tracking_id_blacklist' => array( 'old-20' ) ) ) );
		self::assertSame( array( 'old-20' ), $this->api->settings()['tracking_id_blacklist'] );
		self::assertSame( array( 'tracking_id' ), $this->api->save_settings( 'amazon', array( 'tracking_id' => 'not a tag!' ) ) );
		self::assertIsArray( $this->api->settings() );
		self::assertSame( 'Unknown settings tab.', $this->refusal( fn () => $this->api->save_settings( 'nope', array() ) ) );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_display_settings_are_saved_read_and_an_unknown_type_is_refused( bool $cron ): void {
		$this->run_as( $cron );

		$before = $this->api->display_settings();
		self::assertArrayHasKey( 'columns', $before );
		self::assertSame( array( 'single', 'grid', 'list' ), array_values( array_intersect( array( 'single', 'grid', 'list' ), array_keys( $before ) ) ) );

		$refused = $this->api->save_display( 'grid', array( 'palette' => array( 'main' => '#111111', 'button' => 'not a colour!' ), 'columns' => 2 ) );

		self::assertSame( array( 'button' ), $refused );
		self::assertSame( '#111111', $this->api->display_settings()['grid']['palette']['main'] );
		self::assertSame( 2, $this->api->display_settings()['columns'] );
		self::assertSame( 'Unknown display type nope.', $this->refusal( fn () => $this->api->save_display( 'nope', array() ) ) );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Fields.
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * @dataProvider contexts
	 */
	public function test_fields_are_created_renamed_listed_and_a_products_rows_set_and_read( bool $cron ): void {
		$this->run_as( $cron );
		$product = $this->product();

		$id = $this->api->create_field( 'DETAILS', 'text', 'About it' );
		$this->api->rename_field( $id, 'Details 2' );
		$this->api->set_product_field_rows( $product, array( array( 'field' => $id, 'value' => 'Light' ) ) );

		self::assertIsInt( $id );
		$definitions = $this->api->field_definitions();
		$created     = array_values( array_filter( $definitions, static fn ( array $field ): bool => $field['id'] === $id ) )[0];
		self::assertSame( array( 'id' => $id, 'name' => 'Details 2', 'type' => 'text', 'description' => 'About it', 'built_in' => false ), $created );
		self::assertSame( array( array( 'field' => $id, 'value' => 'Light', 'visible' => true, 'show_name' => false ) ), $this->api->product_field_rows( $product ) );
		self::assertNull( $this->api->product_field_rows( 999 ) );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_field_writes_refuse_with_the_exact_exception( bool $cron ): void {
		$this->run_as( $cron );
		$product = $this->product();

		self::assertSame( 'name: field_title_required', $this->refusal( fn () => $this->api->create_field( '', 'text' ) ) );
		self::assertSame( 'No field 4242.', $this->refusal( fn () => $this->api->rename_field( 4242, 'X' ) ) );
		self::assertSame( 'No published product 999.', $this->refusal( fn () => $this->api->set_product_field_rows( 999, array() ) ) );
		self::assertSame( 'field: not_found', $this->refusal( fn () => $this->api->set_product_field_rows( $product, array( array( 'field' => 4242, 'value' => 'x' ) ) ) ) );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Groups.
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * @dataProvider contexts
	 */
	public function test_groups_are_created_updated_listed_and_their_members_set_in_order( bool $cron ): void {
		$this->run_as( $cron );
		$a = $this->product( 'a' );
		$b = $this->product( 'b' );
		$c = $this->product( 'c' );

		$id = $this->api->create_group( 'Best shoes', 'Our picks' );
		$this->api->update_group( $id, 'Best shoes now', 'Changed' );
		$this->api->set_group_members( $id, array( $b, $a ) );
		self::assertSame( array( $b, $a ), $this->api->group_members( $id ) );
		$this->api->set_group_members( $id, array( $c, $b ) );

		self::assertSame( array( $c, $b ), $this->api->group_members( $id ) );
		$groups = $this->api->groups();
		self::assertCount( 1, $groups );
		self::assertSame( array( 'id', 'name', 'slug', 'description' ), array_keys( $groups[0] ) );
		self::assertSame( 'Best shoes now', $groups[0]['name'] );
		self::assertSame( 'Changed', $groups[0]['description'] );
		self::assertSame( $id, $groups[0]['id'] );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_group_writes_refuse_with_the_exact_exception( bool $cron ): void {
		$this->run_as( $cron );
		$id = $this->api->create_group( 'Best shoes', '' );

		self::assertSame( 'name: ' . $this->name_reason( fn () => $this->api->create_group( 'Best shoes', '' ) ), $this->refusal( fn () => $this->api->create_group( 'Best shoes', '' ) ) );
		self::assertSame( 'No group 999.', $this->refusal( fn () => $this->api->update_group( 999, 'X', '' ) ) );
		self::assertSame( 'No group 999, or a product that is not published.', $this->refusal( fn () => $this->api->set_group_members( 999, array() ) ) );
		self::assertSame( array(), $this->api->group_members( $id ) );
	}

	/** The reason after "name: " a refusal gives, so one assertion pins the whole message. */
	private function name_reason( callable $call ): string {
		return substr( $this->refusal( $call ), strlen( 'name: ' ) );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_set_group_members_with_one_unpublished_product_throws_invalid_argument( bool $cron ): void {
		$this->run_as( $cron );
		$published  = $this->product( 'a' );
		// The in-memory fake has no draft status, so a missing ID stands for the unpublished product; tools/extension-contract.php
		// covers a real draft on a live site.
		$unpublished = 4242;
		$id         = $this->api->create_group( 'Best shoes', '' );
		$this->api->set_group_members( $id, array( $published ) );

		$message = $this->refusal( fn () => $this->api->set_group_members( $id, array( $published, $unpublished ) ) );

		self::assertSame( "No group $id, or a product that is not published.", $message );
		self::assertSame( array( $published ), $this->api->group_members( $id ), 'The published one stays; the unpublished one is not added.' );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Amazon, views, tour, bulk sync, SiteStripe notice.
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * @dataProvider contexts
	 */
	public function test_an_amazon_product_is_imported_and_read_back_marked_imported( bool $cron ): void {
		$this->run_as( $cron );
		self::assertNull( $this->api->amazon_product( 'B0TEST0001', 'us' ) );

		$this->api->import_amazon_product( 'B0TEST0001', 'us', array( 'name' => 'Shoe', 'price' => '$89.99', 'is_prime' => true, 'last_updated' => '2026-10-01 10:00:00' ) );

		$stored = $this->api->amazon_product( 'B0TEST0001', 'us' );
		self::assertSame( 'Shoe', $stored['name'] );
		self::assertSame( '$89.99', $stored['price'] );
		self::assertTrue( $stored['is_prime'] );
		self::assertSame( 'imported', $stored['source'] );
		self::assertSame( 'Not an ASIN and store: nope, us.', $this->refusal( fn () => $this->api->import_amazon_product( 'nope', 'us', array() ) ) );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_views_are_saved_per_user_the_tour_ends_and_a_bad_view_is_refused( bool $cron ): void {
		$this->run_as( $cron );

		$this->api->save_view( 3, array( 'id' => 'v1', 'name' => 'Amazon shoes', 'filters' => array( 's' => 'shoes', 'link_type' => 'amazon', 'per_page' => 25, 'group' => 12, 'filter' => 'no-such-tab', 'placements' => '', 'orderby' => '', 'order' => '', 'comparison_table' => '' ) ) );

		$stored = $this->api->views( 3 );
		self::assertCount( 1, $stored );
		self::assertSame( 'v1', $stored[0]['id'] );
		self::assertSame( 'Amazon shoes', $stored[0]['name'] );
		self::assertSame( 'shoes', $stored[0]['filters']['s'] );
		self::assertSame( 12, $stored[0]['filters']['group'] );
		self::assertSame( '', $stored[0]['filters']['filter'], 'An unknown filter falls back.' );
		self::assertSame( array(), $this->api->views( 4 ) );
		self::assertFalse( $this->api->tour_done() );
		$this->api->finish_tour();
		self::assertTrue( $this->api->tour_done() );
		self::assertSame( 'name: view_name_empty', $this->refusal( fn () => $this->api->save_view( 3, array( 'id' => 'v2', 'name' => '' ) ) ) );
		self::assertSame( 'view: invalid', $this->refusal( fn () => $this->api->save_view( 3, array( 'nonsense' => true ) ) ) );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_the_bulk_sync_banner_is_read_and_dismissed_for_the_user_given( bool $cron ): void {
		$this->run_as( $cron );

		self::assertSame( array(), $this->api->bulk_sync_pending() );
		self::assertTrue( $this->api->bulk_sync_dismissed( 3 ), 'Nothing pending: the banner is hidden.' );

		$this->bulk->pending = array( 5, 9 );
		self::assertSame( array( 5, 9 ), $this->api->bulk_sync_pending() );
		self::assertFalse( $this->api->bulk_sync_dismissed( 3 ) );

		$this->api->dismiss_bulk_sync( 0 );
		self::assertSame( array(), $this->bulk->dismissed, 'No user (0): nothing is written, and nothing is refused.' );
		$this->api->dismiss_bulk_sync( 3 );
		self::assertCount( 1, $this->bulk->dismissed );
		self::assertTrue( $this->api->bulk_sync_dismissed( 3 ) );
		self::assertFalse( $this->api->bulk_sync_dismissed( 4 ) );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_the_sitestripe_notice_is_dismissed_for_the_site( bool $cron ): void {
		$this->run_as( $cron );

		self::assertFalse( $this->api->sitestripe_notice_dismissed() );
		$this->api->dismiss_sitestripe_notice();
		self::assertTrue( $this->api->sitestripe_notice_dismissed() );
		self::assertSame( 1, $this->flags->notice_sets );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Products.
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * @dataProvider contexts
	 */
	public function test_check_product_answers_with_the_save_rules( bool $cron ): void {
		$this->run_as( $cron );

		self::assertSame( array( 'name' => 'required' ), $this->api->check_product( array( 'name' => '' ) ) );
		self::assertSame( array(), $this->api->check_product( array( 'name' => 'Shoe' ) ) );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_import_product_stores_a_published_product_with_the_dates_given( bool $cron ): void {
		$this->run_as( $cron );

		$id = $this->api->import_product( array( 'name' => 'Shoe', 'url' => 'https://www.example.com/shoe' ), '2025-05-01 10:00:00', '2025-06-01 11:00:00' );

		self::assertGreaterThan( 0, $id );
		self::assertNotNull( $this->products->get( $id ) );
		self::assertSame( array( array( $id, '2025-05-01 10:00:00', '2025-06-01 11:00:00' ) ), $this->dates->calls );
		$fields = $this->api->product_fields( $id );
		self::assertSame( 'Shoe', $fields['name'] );
		self::assertSame( 'https://www.example.com/shoe', $fields['url'] );
		self::assertArrayNotHasKey( 'id', $fields );
		self::assertArrayNotHasKey( 'slug', $fields );
		self::assertNull( $this->api->product_fields( 999 ) );
		self::assertSame( 'url: invalid_url', $this->refusal( fn () => $this->api->import_product( array( 'name' => 'Bad', 'url' => 'not a url' ) ) ) );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_update_product_changes_the_fields_keeps_the_dates_and_refuses_what_it_must( bool $cron ): void {
		$this->run_as( $cron );
		$id = $this->product();

		$this->api->update_product( $id, array( 'name' => 'Shoe 2' ) );

		self::assertSame( 'Shoe 2', $this->api->product_fields( $id )['name'] );
		self::assertSame( array( array( $id, '2026-01-01 00:00:00', '2026-01-02 00:00:00' ) ), $this->dates->calls, 'The product keeps the dates it had.' );
		self::assertSame( 'No published product 999.', $this->refusal( fn () => $this->api->update_product( 999, array( 'name' => 'X' ) ) ) );
		self::assertSame( 'name: required', $this->refusal( fn () => $this->api->update_product( $id, array( 'name' => '' ) ) ) );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_update_product_with_a_url_owned_by_another_product_throws_invalid_argument( bool $cron ): void {
		$this->run_as( $cron );
		$owner = $this->product( 'Owner', 'https://www.example.com/owned' );
		$other = $this->product( 'Other', 'https://www.example.com/other' );

		$message = $this->refusal( fn () => $this->api->update_product( $other, array( 'url' => 'https://www.example.com/owned' ) ) );

		self::assertSame( 'url: already_exists', $message );
		self::assertSame( 'https://www.example.com/owned', $this->api->product_fields( $owner )['url'] );
		self::assertSame( 'https://www.example.com/other', $this->api->product_fields( $other )['url'], 'Nothing was written.' );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_a_products_domain_address_and_link_are_set_and_read( bool $cron ): void {
		$this->run_as( $cron );
		$id = $this->product( 'Shoe', 'https://sjv.io/shoe' );

		self::assertSame( '', $this->api->product_domain( $id ) );
		$this->api->set_product_domain( $id, 'usa.mizuno.com' );
		$this->api->set_product_domain( 999, 'usa.mizuno.com' );
		self::assertSame( 'usa.mizuno.com', $this->api->product_domain( $id ) );
		self::assertSame( '', $this->api->product_domain( 999 ) );

		self::assertSame( $id, $this->api->product_with_link( 'https://sjv.io/shoe' ) );
		self::assertSame( 0, $this->api->product_with_link( 'https://sjv.io/none' ) );

		$this->api->set_product_address( $id, 'shoe-go', array( 'old-shoe' ), true );
		$address = $this->api->product_address( $id );
		self::assertSame( array( 'slug' => 'shoe-go', 'old_slugs' => array( 'old-shoe' ), 'cloak' => true, 'retired' => false ), $address );
		self::assertSame( $id, $this->api->product_at_slug( 'shoe-go' ) );
		self::assertSame( $id, $this->api->product_at_slug( 'old-shoe' ) );
		self::assertSame( 0, $this->api->product_at_slug( 'none' ) );
		self::assertNull( $this->api->product_address( 999 ) );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_set_product_address_refuses_a_missing_product_a_blank_slug_and_a_taken_slug( bool $cron ): void {
		$this->run_as( $cron );
		$a = $this->product( 'a' );
		$b = $this->product( 'b' );
		$this->api->set_product_address( $a, 'taken-slug', array(), false );

		self::assertSame( 'No product 999.', $this->refusal( fn () => $this->api->set_product_address( 999, 'x', array(), false ) ) );
		self::assertSame( 'slug: invalid', $this->refusal( fn () => $this->api->set_product_address( $b, '', array(), false ) ) );
		self::assertSame( "slug: taken (taken-slug, product $a)", $this->refusal( fn () => $this->api->set_product_address( $b, 'taken-slug', array(), false ) ) );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_set_product_variants_sets_reads_and_refuses_a_key_a_post_has( bool $cron ): void {
		$this->run_as( $cron );
		$id = $this->product();

		$this->api->set_product_variants( $id, array( array( 'name' => 'Blue', 'key' => 'Ball-Blue' ) ) );

		self::assertSame( array( array( 'name' => 'Blue', 'key' => 'ball-blue', 'kind' => 'permalink' ) ), $this->api->product_variants( $id ) );
		self::assertNull( $this->api->product_variants( 999 ) );
		self::assertSame( 'variants.0.key: variant_key_post', $this->refusal( fn () => $this->api->set_product_variants( $id, array( array( 'name' => 'About', 'key' => 'about' ) ) ) ) );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Retire, date, trash.
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * @dataProvider contexts
	 */
	public function test_retire_product_with_no_pointer_succeeds( bool $cron ): void {
		$this->run_as( $cron );
		$id = $this->product();

		$this->api->retire_product( $id, 0 );

		self::assertNull( $this->products->get( $id ) );
		self::assertSame( array( $id => 0 ), $this->products->retired );
		self::assertTrue( $this->api->product_address( $id )['retired'] ?? false, 'A retired product still answers at its address.' );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_retire_product_points_at_the_product_that_took_its_place_and_refuses_a_missing_one( bool $cron ): void {
		$this->run_as( $cron );
		$old = $this->product( 'Old' );
		$new = $this->product( 'New' );

		$this->api->retire_product( $old, $new );

		self::assertSame( array( $old => $new ), $this->products->retired );
		self::assertSame( "No product $old.", $this->refusal( fn () => $this->api->retire_product( $old, 0 ) ), 'Retired already: not a published product.' );
		self::assertSame( 'No product 999.', $this->refusal( fn () => $this->api->retire_product( 999, 0 ) ) );
	}

	/**
	 * Changed by AG53, on purpose (plan AG58, the `retire_product` row): a pointer to a post that is no Affibloom product,
	 * or to the product itself, is refused with "to: …", and nothing is retired.
	 *
	 * @dataProvider contexts
	 */
	public function test_retire_product_refuses_a_pointer_to_no_product_or_to_itself( bool $cron ): void {
		$this->run_as( $cron );
		$id = $this->product();

		self::assertSame( 'to: not_a_product', $this->refusal( fn () => $this->api->retire_product( $id, 987654 ) ) );
		self::assertSame( 'to: same_product', $this->refusal( fn () => $this->api->retire_product( $id, $id ) ) );

		self::assertSame( array(), $this->products->retired, 'Nothing was retired.' );
		self::assertNotNull( $this->products->get( $id ) );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_date_product_on_a_trashed_product_succeeds( bool $cron ): void {
		$this->run_as( $cron );
		$id = $this->product();
		$this->api->trash_product( $id );
		self::assertNull( $this->products->get( $id ), 'Trashed.' );

		$this->api->date_product( $id, '2024-01-02 03:04:05', '2024-02-03 04:05:06' );

		self::assertSame( array( array( $id, '2024-01-02 03:04:05', '2024-02-03 04:05:06' ) ), $this->dates->calls );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_trash_product_trashes_a_product_and_refuses_one_it_cannot( bool $cron ): void {
		$this->run_as( $cron );
		$id = $this->product();

		$this->api->trash_product( $id );

		self::assertSame( array( $id ), $this->products->trashed );
		self::assertNull( $this->api->product_fields( $id ) );
		self::assertSame( 'Could not trash product 999.', $this->refusal( fn () => $this->api->trash_product( 999 ) ) );
	}

	/**
	 * Changed by AG32, on purpose (plan AG58, the `trash_product` row): a post that is not an Affibloom product is refused.
	 *
	 * Through the real repository: trash_product used to run wp_update_post() on any ID.
	 *
	 * @dataProvider contexts
	 */
	public function test_trash_product_refuses_a_post_that_is_not_a_product( bool $cron ): void {
		$this->run_as( $cron );
		Functions\when( 'get_post' )->justReturn( null );
		Functions\expect( 'wp_update_post' )->never();
		$api = $this->build( new PostTypeProductRepository() );

		self::assertSame( 'Could not trash product 555.', $this->refusal( fn () => $api->trash_product( 555 ) ) );
	}

	/**
	 * Changed by AG53, on purpose (plan AG58, the `date_product` row): a post that is no Affibloom product is refused
	 * with "No product N.", and its row is not written.
	 *
	 * Through the real dates writer and the real repository, which asks WordPress what the post is.
	 *
	 * @dataProvider contexts
	 */
	public function test_date_product_refuses_a_post_that_is_not_a_product( bool $cron ): void {
		$this->run_as( $cron );
		Functions\when( 'get_post' )->justReturn( null );
		Functions\expect( 'clean_post_cache' )->never();
		$wpdb            = new class() {
			public string $posts = 'wp_posts';
			/** @var list<array<int, mixed>> */
			public array $updates = array();
			public function update( ...$arguments ): int {
				$this->updates[] = $arguments;
				return 1;
			}
		};
		$before          = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;
		try {
			$api = $this->build( new PostTypeProductRepository(), null, ( new WpPostDates() )->set( ... ) );

			self::assertSame( 'No product 555.', $this->refusal( fn () => $api->date_product( 555, '2024-01-02 03:04:05', '2024-02-03 04:05:06' ) ) );
		} finally {
			if ( null === $before ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $before;
			}
		}

		self::assertSame( array(), $wpdb->updates, 'The row of a post that is no product is not written.' );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Link issues.
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * @dataProvider contexts
	 */
	public function test_a_link_issue_is_imported_read_and_a_bar_dismissed_until_a_time( bool $cron ): void {
		$this->run_as( $cron );
		$id  = $this->product();
		$row = array(
			'issue_type'      => '000',
			'checked_url'     => 'https://www.example.com/shoe',
			'detection_date'  => '2026-10-01 08:00:00',
			'resolved'        => false,
			'resolved_at'     => '',
			'last_checked_at' => '2026-11-01 09:00:00',
		);
		self::assertNull( $this->api->link_issue( $id ) );

		$this->api->import_link_issue( $id, $row );
		$this->api->dismiss_issue( $id, 'out-of-stock', 1900000000 );

		self::assertSame( $row, $this->api->link_issue( $id ) );
		self::assertSame( 1900000000, $this->api->issue_dismissed_until( $id, 'out-of-stock' ) );
		self::assertSame( 0, $this->api->issue_dismissed_until( $id, 'broken' ) );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_link_issue_writes_refuse_with_the_exact_exception( bool $cron ): void {
		$this->run_as( $cron );
		$id = $this->product();

		self::assertSame( 'No product 999.', $this->refusal( fn () => $this->api->import_link_issue( 999, array() ) ) );
		self::assertSame( 'issue: invalid', $this->refusal( fn () => $this->api->import_link_issue( $id, array( 'issue_type' => 'x', 'last_checked_at' => '2026-11-01 09:00:00' ) ) ) );
		self::assertSame( 'bar: invalid', $this->refusal( fn () => $this->api->dismiss_issue( $id, 'nope', 1 ) ) );
		self::assertSame( 'bar: invalid', $this->refusal( fn () => $this->api->issue_dismissed_until( $id, 'nope' ) ) );
	}

	/**
	 * Changed by AG33, on purpose (plan AG58, the `dismiss_issue` row): an ID that is not an Affibloom product is refused.
	 *
	 * Through the real dismissals: the meta of any post ID used to be written, with no check that it is a product.
	 *
	 * @dataProvider contexts
	 */
	public function test_dismiss_issue_refuses_an_id_that_is_not_a_product( bool $cron ): void {
		$this->run_as( $cron );
		Functions\expect( 'update_post_meta' )->never();
		$api = $this->build( null, new IssueAccess( new InMemoryLinkIssues(), new PostMetaAlertDismissals(), $this->products ) );

		self::assertSame( 'No product 555.', $this->refusal( fn () => $api->dismiss_issue( 555, 'broken', 1900000000 ) ) );
	}

	/**
	 * AG58's `dismiss_issue` row, the half that stays: a product of any status passes (a trashed one still closes its bar).
	 *
	 * @dataProvider contexts
	 */
	public function test_dismiss_issue_accepts_a_trashed_product( bool $cron ): void {
		$this->run_as( $cron );
		$id = $this->product();
		$this->products->trash( $id );

		$this->api->dismiss_issue( $id, 'broken', 1900000000 );

		self::assertSame( 1900000000, $this->api->issue_dismissed_until( $id, 'broken' ) );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Clicks.
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * @dataProvider contexts
	 */
	public function test_imported_clicks_are_given_replaced_removed_and_a_negative_figure_is_refused( bool $cron ): void {
		$this->run_as( $cron );
		$id = $this->product();

		self::assertSame( 0, $this->api->imported_clicks( $id ) );
		$this->api->import_clicks( $id, 42 );
		self::assertSame( 42, $this->api->imported_clicks( $id ) );
		self::assertSame( array( 42, '2026-12-01' ), $this->clicks->rows[ $id ] );
		$this->api->import_clicks( $id, 40 );
		self::assertSame( 40, $this->api->imported_clicks( $id ) );
		$this->api->import_clicks( $id, 0 );
		self::assertSame( 0, $this->api->imported_clicks( $id ) );
		self::assertSame( "clicks: invalid ($id, -1)", $this->refusal( fn () => $this->api->import_clicks( $id, -1 ) ) );
	}

	/**
	 * AG54 made this a refusal on purpose (it was the test_today_ tripwire): the click access now takes the product
	 * library, so an ID that is no Affibloom product (a page, an ID with nothing behind it) is refused as the other
	 * Extension writes refuse it, and nothing is stored.
	 *
	 * @dataProvider contexts
	 */
	public function test_import_clicks_refuses_an_id_that_is_no_product( bool $cron ): void {
		$this->run_as( $cron );

		self::assertSame( 'No product 555.', $this->refusal( fn () => $this->api->import_clicks( 555, 7 ) ) );

		self::assertSame( 0, $this->api->imported_clicks( 555 ) );
		self::assertSame( array(), $this->clicks->rows, 'Nothing was stored.' );
	}

	/**
	 * A product of any status (the Migrator dates and moves trashed and retired ones) may be given clicks.
	 *
	 * @dataProvider contexts
	 */
	public function test_import_clicks_accepts_a_trashed_product( bool $cron ): void {
		$this->run_as( $cron );
		$id = $this->product();
		$this->products->trash( $id );

		$this->api->import_clicks( $id, 9 );

		self::assertSame( 9, $this->api->imported_clicks( $id ) );
	}

	/** Without a click store the Api says so, and reads 0. */
	public function test_without_a_click_store_import_clicks_says_not_available(): void {
		$this->run_as( false );
		$navigation = new AdminNavigation();
		$api        = new Api( '1', $navigation, new ExtensionScreen( new Template( __DIR__, $navigation, new NoticeBoard( array(), static function (): void {} ) ) ), ApiTest::access(), ApiTest::settings(), ApiTest::display(), ApiTest::fields(), ApiTest::groups(), ApiTest::amazon(), ApiTest::views(), ApiTest::variants(), ApiTest::issues(), ApiTest::tables(), ApiTest::opportunities(), ApiTest::blocks(), ApiTest::ai_texts() );

		self::assertSame( 0, $api->imported_clicks( 7 ) );
		self::assertSame( 'clicks: not available', $this->refusal( fn () => $api->import_clicks( 7, 1 ) ) );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Tables.
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * @dataProvider contexts
	 */
	public function test_a_table_is_stored_whole_read_back_and_replaced_and_refused_as_it_must( bool $cron ): void {
		$this->run_as( $cron );
		$id    = $this->product( 'Ball' );
		$table = array(
			'name'            => 'Best Volleyball',
			'style'           => 'row',
			'theme'           => 'Cactus',
			'show_headers'    => true,
			'show_field_name' => false,
			'products'        => array( array( 'id' => $id, 'badge' => 'Best Overall' ) ),
			'groups'          => array( array( 'id' => 'group_1', 'fields' => array( 99991, 99990 ) ) ),
			'values'          => array( $id => array( 99990 => 'Ball' ) ),
		);
		self::assertNull( $this->api->table( 1 ) );

		$table_id = $this->api->put_table( 0, $table );

		self::assertSame( 1, $table_id );
		self::assertSame( $table, $this->api->table( $table_id ) );
		self::assertSame( $table_id, $this->api->put_table( $table_id, array( 'name' => 'Renamed' ) + $table ) );
		self::assertSame( 'Renamed', $this->api->table( $table_id )['name'] );
		self::assertSame( 'name: table_title_blank', $this->refusal( fn () => $this->api->put_table( 0, array( 'name' => ' ' ) ) ) );
		self::assertSame( 'products: product_invalid (999)', $this->refusal( fn () => $this->api->put_table( 0, array( 'products' => array( array( 'id' => 999 ) ) ) + $table ) ) );
		self::assertSame( 'groups: field_invalid (100000)', $this->refusal( fn () => $this->api->put_table( 0, array( 'groups' => array( array( 'id' => 'g', 'fields' => array( 100000 ) ) ) ) + $table ) ) );
		self::assertSame( 'No table 77.', $this->refusal( fn () => $this->api->put_table( 77, $table ) ) );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Opportunities and the link index.
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * @dataProvider contexts
	 */
	public function test_an_opportunity_is_dismissed_and_a_links_original_url_set_once( bool $cron ): void {
		$this->run_as( $cron );
		$this->locations->replace_host( 7, array( $this->link_row( 1, 0 ) ) );

		self::assertNull( $this->api->opportunity_dismissed( 7, 'https://other.example/' ) );
		self::assertFalse( $this->api->opportunity_dismissed( 7, self::URL ) );
		self::assertSame( 1, $this->api->dismiss_opportunity( 7, self::URL ) );
		self::assertSame( array( 1 => true ), $this->locations->ignored, 'The place is marked ignored (this fake does not read it back).' );
		self::assertSame( 0, $this->api->dismiss_opportunity( 8, self::URL ) );

		self::assertSame( self::URL, $this->api->original_link( 7, self::URL ) );
		self::assertNull( $this->api->original_link( 7, 'https://other.example/' ) );
		self::assertSame( 0, $this->api->set_original_link( 7, self::URL, '  ' ) );
		self::assertSame( 1, $this->api->set_original_link( 7, self::URL, 'https://www.amazon.com/dp/B0ORIGINAL' ) );
		self::assertSame( 'https://www.amazon.com/dp/B0ORIGINAL', $this->api->original_link( 7, self::URL ) );
		self::assertSame( 0, $this->api->set_original_link( 7, self::URL, 'https://other.example/' ), 'A second run changes nothing.' );
	}

	/**
	 * @dataProvider contexts
	 */
	public function test_a_link_is_tied_to_a_product_read_and_untied( bool $cron ): void {
		$this->run_as( $cron );
		$this->locations->replace_host( 7, array( $this->link_row( 1, 4 ), $this->link_row( 2, 0 ), $this->link_row( 3, 4, 9 ), $this->link_row( 4, 5 ) ) );

		self::assertSame( array(), $this->api->link_ties( 7, 'https://other.example/' ) );
		self::assertSame( 2, $this->api->tie_link( 7, self::URL, 5 ) );
		self::assertSame(
			array(
				array( 'product' => 5, 'assigned' => 5, 'original' => false ),
				array( 'product' => 5, 'assigned' => 5, 'original' => false ),
				array( 'product' => 9, 'assigned' => 9, 'original' => false ),
				array( 'product' => 5, 'assigned' => 0, 'original' => false ),
			),
			$this->api->link_ties( 7, self::URL )
		);
		self::assertSame( 0, $this->api->tie_link( 7, self::URL, 5 ) );
		self::assertSame( 0, $this->api->tie_link( 7, self::URL, 0 ), 'No product: nothing is tied.' );
		self::assertSame( 2, $this->api->untie_link( 7, self::URL, 5 ) );
		self::assertSame( array( 0, 0, 9, 0 ), array_column( $this->api->link_ties( 7, self::URL ), 'assigned' ) );
	}

	/**
	 * The link index is asked, not the product library: a draft product (one that is not published) is a fine target.
	 *
	 * @dataProvider contexts
	 */
	public function test_tie_link_ties_a_link_to_a_draft_product( bool $cron ): void {
		$this->run_as( $cron );
		// The in-memory fake has no draft status, so a missing ID stands for the draft; tools/extension-contract.php covers a real
		// draft on a live site. It is not in the published list: the access holds no product repository to ask.
		$draft = 4242;
		self::assertNull( $this->products->get( $draft ) );
		$this->locations->replace_host( 7, array( $this->link_row( 1, 0 ) ) );

		self::assertSame( 1, $this->api->tie_link( 7, self::URL, $draft ) );
		self::assertSame( array( array( 'product' => $draft, 'assigned' => $draft, 'original' => false ) ), $this->api->link_ties( 7, self::URL ) );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Blocks and AI text.
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * @dataProvider contexts
	 */
	public function test_a_shortcode_becomes_the_blocks_attributes_and_an_ai_text_is_stored_and_read( bool $cron ): void {
		$this->run_as( $cron );

		$single = $this->api->block_for_shortcode( array( 'id' => '7', 'badge' => 'Best', 'rating' => '4.5' ) );
		self::assertSame( array( 'type' => 'single', 'productId' => 7, 'overrides' => array( 'badge' => 'Best' ) ), $single['attributes'] );
		self::assertSame( array( 'rating' ), $single['lost'] );
		self::assertNull( $this->api->block_for_shortcode( array( 'badge' => 'x' ) ) );

		self::assertNull( $this->api->ai_text( 'Best shoes?', 'html' ) );
		$this->api->store_ai_text( 'Best shoes?', 'html', '<p>These.</p>' );
		self::assertSame( '<p>These.</p>', $this->api->ai_text( 'Best shoes?', '' ), "'' is html." );
		self::assertNull( $this->api->ai_text( 'Best shoes?', 'text' ) );
	}

	/** Every method of the Migrator's list is called in this file, through the Api. */
	public function test_every_migrator_method_is_called_in_this_file(): void {
		$source = (string) file_get_contents( __FILE__ );
		foreach ( self::MIGRATOR_METHODS as $method ) {
			self::assertSame( 1, preg_match( '/api->' . $method . '\(/', $source ), "Not called: $method" );
		}
	}
}
