<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Jobs\JobSlots;
use Affibloom\Application\Monetize\AffiliateDetector;
use Affibloom\Application\Monetize\AutoDetectRun;
use Affibloom\Application\Opportunities\IntroBoxes;
use Affibloom\Application\Opportunities\OpportunityService;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Application\Upgrade\UpgradeLock;
use Affibloom\Domain\Amazon\RequestLog;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Domain\LinkIndex\LocationKey;
use Affibloom\Domain\Monetize\NetworkRegistry;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\ContentWriteAbilities;
use Affibloom\Interface\Abilities\RateGuard;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Rest\OpportunitiesController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryDetectedLinks;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryRequestLedger;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG41: set-opportunity-dismissed, assign-opportunity-product and create-products-from-detected-links, over
 * the real OpportunityService and AutoDetectRun on in-memory storage.
 */
final class ContentWriteAbilitiesTest extends TestCase {

	private const NOW  = 1797588000;
	private const URL  = 'https://shop.example/boots';
	private const HOST = 7;

	private InMemoryLinkLocations $locations;

	private InMemoryProductRepository $products;

	private InMemoryDetectedLinks $detected;

	private InMemorySettingsRepository $settings;

	private AffiliateDetector $detector;

	/** @var list<string> The capabilities the acting user holds besides edit_post. */
	private array $caps = array( 'affibloom_products' );

	/** @var list<int> The posts the acting user may edit. */
	private array $editable = array( self::HOST );

	/** @var list<int> Every post edit_post was asked about, in order. */
	private array $asked = array();

	/** @var list<int> The posts indexed again. */
	private array $reindexed = array();

	/** @var list<string> What the lock of a detection run was asked. */
	private array $lock_calls = array();

	private bool $lock_free = true;

	private bool $slots_full = false;

	private int $left = GuardedCatalog::DAILY_LIMIT;

	/** @var array<string, mixed> The transients the rate limit keeps. */
	private array $transients = array();

	/** @var list<string> The services the definitions were asked to build. */
	private array $built = array();

	protected function setUp(): void {
		parent::setUp();
		$this->locations = new InMemoryLinkLocations();
		$this->products  = new InMemoryProductRepository();
		$this->detected  = new InMemoryDetectedLinks();
		$this->settings  = new InMemorySettingsRepository();
		Functions\when( '__' )->returnArg();
		Functions\when( '_n' )->alias( static fn( string $one, string $many, int $count ): string => 1 === $count ? $one : $many );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		$this->transients = array();
		Functions\when( 'get_transient' )->alias( fn( string $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $name, $value ): bool {
				$this->transients[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'current_user_can' )->alias(
			function ( string $cap, mixed ...$args ): bool {
				if ( 'edit_post' === $cap ) {
					$this->asked[] = (int) ( $args[0] ?? 0 );

					return in_array( (int) ( $args[0] ?? 0 ), $this->editable, true );
				}

				return in_array( $cap, $this->caps, true );
			}
		);
		$resolver       = new LinkResolver( new FakePageFetcher() );
		$links          = new LinkNormaliser( $resolver, $this->settings );
		$service        = new ProductService( $this->products, $resolver, $this->settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$this->detector = new AffiliateDetector( NetworkRegistry::from_array( require dirname( __DIR__, 4 ) . '/resources/networks.php' ), $this->detected, $service );
	}

	public function lock( string $call ): bool {
		$this->lock_calls[] = $call;

		return 'acquire' !== $call || $this->lock_free;
	}

	private function service(): OpportunityService {
		return new OpportunityService(
			$this->createStub( OpportunityRepository::class ),
			$this->locations,
			$this->products,
			function ( int $host ): ?array {
				$this->reindexed[] = $host;

				return null;
			}
		);
	}

	private function quota(): GuardedCatalog {
		return new GuardedCatalog( new FakeAmazonCatalog(), new InMemoryRequestLedger( new RequestLog( gmdate( 'Y-m-d', self::NOW ), GuardedCatalog::DAILY_LIMIT - $this->left, 0.0, 0 ) ), static fn(): float => (float) self::NOW );
	}

	private function run_detection(): AutoDetectRun {
		$lock = new class( $this ) implements UpgradeLock {
			public function __construct( private ContentWriteAbilitiesTest $test ) {}
			public function acquire(): bool {
				return $this->test->lock( 'acquire' );
			}
			public function release(): void {
				$this->test->lock( 'release' );
			}
			public function is_held(): bool {
				return false;
			}
		};

		return new AutoDetectRun( $this->detector, $lock, $this->settings );
	}

	/** @return list<Ability> */
	private function abilities(): array {
		return ( new ContentWriteAbilities(
			function (): OpportunityService {
				$this->built[] = 'opportunities';

				return $this->service();
			},
			function (): AutoDetectRun {
				$this->built[] = 'auto-detect';

				return $this->run_detection();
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

	/**
	 * Puts one link in post 7 and answers its row's ID.
	 *
	 * @param int $product  The product the link's own address ties it to.
	 * @param int $assigned The product an editor assigned.
	 * @param int $host     The post.
	 */
	private function link( int $product = 0, int $assigned = 0, int $host = self::HOST ): int {
		$row = ( new LinkLocation( $host, 'https://site.example/p/', 'content', 1, $product, $product > 0 ? 'product' : 'external', 'Text', self::URL, LocationKey::md5( self::URL ), original_url: self::URL ) )->keeping( self::URL, false, $assigned );
		$this->locations->replace_host( $host, array( $row ) );

		return 1;
	}

	private function published(): int {
		return (int) $this->products->save( Product::draft( 'Boots', AffiliateUrl::from_string( 'https://www.example.com/boots' ), Settings::from_array( array() ) ) )->id;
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

		$dismiss = $this->ability( 'set-opportunity-dismissed' );
		$assign  = $this->ability( 'assign-opportunity-product' );
		$detect  = $this->ability( 'create-products-from-detected-links' );

		$this->assertSame( array( 'rest:POST /opportunities/locations/(?P<row>\d+)/dismiss', 'rest:DELETE /opportunities/locations/(?P<row>\d+)/dismiss', 'ext:Api::dismiss_opportunity' ), $dismiss->covers );
		$this->assertSame(
			array(
				'rest:POST /opportunities/locations/(?P<row>\d+)/assignment',
				'rest:PUT /opportunities/locations/(?P<row>\d+)/assignment',
				'rest:PATCH /opportunities/locations/(?P<row>\d+)/assignment',
				'rest:DELETE /opportunities/locations/(?P<row>\d+)/assignment',
				'ext:Api::tie_link',
				'ext:Api::untie_link',
			),
			$assign->covers
		);
		$this->assertSame( array( 'cron:affibloom_auto_detect', 'cron:affibloom_auto_detect_daily' ), $detect->covers );

		foreach ( array( $dismiss, $assign ) as $ability ) {
			$this->assertFalse( $ability->annotations->readonly, $ability->name );
			$this->assertFalse( $ability->annotations->destructive, $ability->name );
			$this->assertTrue( $ability->annotations->idempotent, $ability->name );
			$this->assertFalse( $ability->annotations->open_world, $ability->name );
			$this->assertFalse( $ability->spends_quota, $ability->name );
			$this->assertSame( Confirm::Never, $ability->confirm, $ability->name );
			$this->assertNull( $ability->preview, $ability->name );
			$this->assertArrayNotHasKey( 'confirm', $ability->input_schema['properties'], $ability->name );
		}
		$this->assertFalse( $detect->annotations->readonly );
		$this->assertFalse( $detect->annotations->destructive );
		$this->assertFalse( $detect->annotations->idempotent );
		$this->assertTrue( $detect->annotations->open_world );
		$this->assertTrue( $detect->spends_quota );
		$this->assertTrue( $detect->background );
		$this->assertSame( Confirm::Never, $detect->confirm );
		$this->assertNull( $detect->preview );
		$this->assertSame( array( 'created', 'quota_left_today' ), $detect->output_schema['required'] );
	}

	public function test_the_descriptions_name_every_refusal_by_code_and_status(): void {
		$dismiss = $this->ability( 'set-opportunity-dismissed' )->description;
		foreach ( array( 'row', 'post', 'url', 'affibloom_invalid_input', 'affibloom_location_gone', '404', '403', 'ability_invalid_input', 'never edited', 'dismissed' ) as $words ) {
			$this->assertStringContainsString( $words, $dismiss, $words );
		}
		$assign = $this->ability( 'assign-opportunity-product' )->description;
		foreach ( array( 'row', 'post', 'url', 'affibloom_invalid_input', 'affibloom_location_gone', 'affibloom_tied_in_content', 'affibloom_invalid_product', '404', '409', '422', '403', 'ability_invalid_input', 'never edited', 'product 0' ) as $words ) {
			$this->assertStringContainsString( $words, $assign, $words );
		}
		$detect = $this->ability( 'create-products-from-detected-links' )->description;
		foreach ( array( 'affibloom_auto_detect_off', 'affibloom_busy', 'affibloom_quota_low', 'affibloom_rate_limited', '409', '429', 'never edited', 'quota_left_today' ) as $words ) {
			$this->assertStringContainsString( $words, $detect, $words );
		}
	}

	public function test_the_two_busy_answers_are_told_apart_in_the_description(): void {
		$detect = $this->ability( 'create-products-from-detected-links' )->description;

		$this->assertMatchesRegularExpression( '/409 affibloom_busy[^.]*another/i', $detect );
		$this->assertMatchesRegularExpression( '/429 affibloom_busy[^.]*slots/i', $detect );
	}

	// Schemas.

	public function test_the_schemas_accept_valid_input(): void {
		$dismiss = $this->ability( 'set-opportunity-dismissed' );
		$this->assertTrue( self::accepts( $dismiss, array( 'row' => 4, 'dismissed' => true ) ) );
		$this->assertTrue( self::accepts( $dismiss, array( 'post' => 7, 'url' => self::URL, 'dismissed' => false ) ) );

		$assign = $this->ability( 'assign-opportunity-product' );
		$this->assertTrue( self::accepts( $assign, array( 'row' => 4, 'product' => 9 ) ) );
		$this->assertTrue( self::accepts( $assign, array( 'row' => 4, 'product' => 0 ) ) );
		$this->assertTrue( self::accepts( $assign, array( 'post' => 7, 'url' => self::URL, 'product' => 9 ) ) );

		$this->assertTrue( self::accepts( $this->ability( 'create-products-from-detected-links' ), array() ) );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function bad_inputs(): array {
		return array(
			'dismiss: no dismissed'          => array( 'set-opportunity-dismissed', array( 'row' => 4 ) ),
			'dismiss: dismissed a word'      => array( 'set-opportunity-dismissed', array( 'row' => 4, 'dismissed' => 'yes' ) ),
			'dismiss: row zero'              => array( 'set-opportunity-dismissed', array( 'row' => 0, 'dismissed' => true ) ),
			'dismiss: row a string'          => array( 'set-opportunity-dismissed', array( 'row' => '4', 'dismissed' => true ) ),
			'dismiss: post zero'             => array( 'set-opportunity-dismissed', array( 'post' => 0, 'url' => self::URL, 'dismissed' => true ) ),
			'dismiss: empty url'             => array( 'set-opportunity-dismissed', array( 'post' => 7, 'url' => '', 'dismissed' => true ) ),
			'dismiss: url too long'          => array( 'set-opportunity-dismissed', array( 'post' => 7, 'url' => str_repeat( 'a', 2001 ), 'dismissed' => true ) ),
			'dismiss: unknown key'           => array( 'set-opportunity-dismissed', array( 'row' => 4, 'dismissed' => true, 'confirm' => true ) ),
			'dismiss: dry_run'               => array( 'set-opportunity-dismissed', array( 'row' => 4, 'dismissed' => true, 'dry_run' => true ) ),
			'assign: no product'             => array( 'assign-opportunity-product', array( 'row' => 4 ) ),
			'assign: negative product'       => array( 'assign-opportunity-product', array( 'row' => 4, 'product' => -1 ) ),
			'assign: product a string'       => array( 'assign-opportunity-product', array( 'row' => 4, 'product' => '9' ) ),
			'assign: row zero'               => array( 'assign-opportunity-product', array( 'row' => 0, 'product' => 9 ) ),
			'assign: url too long'           => array( 'assign-opportunity-product', array( 'post' => 7, 'url' => str_repeat( 'a', 2001 ), 'product' => 9 ) ),
			'assign: unknown key'            => array( 'assign-opportunity-product', array( 'row' => 4, 'product' => 9, 'force' => true ) ),
			'detect: any key'                => array( 'create-products-from-detected-links', array( 'limit' => 5 ) ),
			'detect: dry_run'                => array( 'create-products-from-detected-links', array( 'dry_run' => true ) ),
		);
	}

	/**
	 * @dataProvider bad_inputs
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_the_schemas_reject_bad_input( string $name, array $input ): void {
		$this->assertFalse( self::accepts( $this->ability( $name ), $input ) );
	}

	public function test_row_or_post_with_url_is_not_a_schema_rule_so_the_ability_answers_it_itself(): void {
		foreach ( array( 'set-opportunity-dismissed' => 'dismissed', 'assign-opportunity-product' => 'product' ) as $name => $key ) {
			$schema = $this->ability( $name )->input_schema;

			$this->assertSame( array( $key ), $schema['required'], $name );
			$this->assertArrayNotHasKey( 'oneOf', $schema, $name );
			$this->assertArrayNotHasKey( 'anyOf', $schema, $name );
		}
	}

	// Who may call.

	public function test_a_row_only_call_checks_edit_post_on_the_rows_host_post(): void {
		$row = $this->link();
		foreach ( array( 'set-opportunity-dismissed' => array( 'row' => $row, 'dismissed' => true ), 'assign-opportunity-product' => array( 'row' => $row, 'product' => 5 ) ) as $name => $input ) {
			$this->asked = array();

			$this->assertTrue( $this->permitted( $name, $input ), $name );
			$this->assertSame( array( self::HOST ), $this->asked, "$name asks about the row's own post, and only that" );

			$this->editable = array( 99 );
			$this->assertFalse( $this->permitted( $name, $input ), "$name for an author who cannot edit post 7" );
			$this->editable = array( self::HOST );
		}
	}

	public function test_a_row_that_does_not_exist_is_refused(): void {
		$this->link();
		$this->editable = array( 0, 41, self::HOST );

		$this->assertFalse( $this->permitted( 'set-opportunity-dismissed', array( 'row' => 41, 'dismissed' => true ) ) );
		$this->assertFalse( $this->permitted( 'assign-opportunity-product', array( 'row' => 41, 'product' => 5 ) ) );
		$this->assertSame( array(), $this->asked, 'No post is asked about for a row that has none' );
	}

	public function test_an_author_who_cannot_edit_the_host_post_is_refused_by_row_or_by_post_and_url(): void {
		$row            = $this->link();
		$this->editable = array( 99 );

		foreach ( array( 'set-opportunity-dismissed' => array( 'dismissed' => true ), 'assign-opportunity-product' => array( 'product' => 5 ) ) as $name => $more ) {
			$this->assertFalse( $this->permitted( $name, array( 'row' => $row ) + $more ), "$name by row" );
			$this->assertFalse( $this->permitted( $name, array( 'post' => self::HOST, 'url' => self::URL ) + $more ), "$name by post and url" );
		}
		$this->assertSame( array(), $this->locations->ignored );
		$this->assertSame( array(), $this->locations->assigned );
	}

	public function test_without_the_products_right_nothing_is_built_and_no_post_is_asked_about(): void {
		$row        = $this->link();
		$this->caps = array( 'edit_posts' );
		$this->built = array();

		$this->assertFalse( $this->permitted( 'set-opportunity-dismissed', array( 'row' => $row, 'dismissed' => true ) ) );
		$this->assertFalse( $this->permitted( 'assign-opportunity-product', array( 'post' => self::HOST, 'url' => self::URL, 'product' => 5 ) ) );
		$this->assertFalse( $this->permitted( 'create-products-from-detected-links', array() ) );
		$this->assertSame( array(), $this->built, 'The permission callback built no service' );
		$this->assertSame( array(), $this->asked );
	}

	public function test_a_post_and_url_call_asks_edit_post_on_the_named_post_and_builds_no_service(): void {
		$this->link();
		$this->built = array();

		$this->assertTrue( $this->permitted( 'set-opportunity-dismissed', array( 'post' => self::HOST, 'url' => self::URL, 'dismissed' => true ) ) );
		$this->assertSame( array( self::HOST ), $this->asked );
		$this->assertSame( array(), $this->built );
	}

	public function test_a_call_that_names_its_link_wrongly_passes_the_permission_check_and_is_answered_400_before_anything_is_done(): void {
		$row = $this->link();

		// Nothing names a post to check, and nothing is done: the ability refuses it in its own words.
		$this->assertTrue( $this->permitted( 'set-opportunity-dismissed', array( 'dismissed' => true ) ) );
		$this->assertTrue( $this->permitted( 'assign-opportunity-product', array( 'row' => $row, 'post' => self::HOST, 'url' => self::URL, 'product' => 0 ) ) );
		$this->assertSame( array(), $this->asked );
	}

	public function test_a_url_alone_or_a_post_alone_passes_the_permission_check_so_the_ability_can_answer_400(): void {
		$row            = $this->link();
		$this->editable = array( 99 );

		foreach ( array( 'set-opportunity-dismissed' => array( 'dismissed' => true ), 'assign-opportunity-product' => array( 'product' => 5 ) ) as $name => $more ) {
			$this->asked = array();

			$this->assertTrue( $this->permitted( $name, array( 'url' => self::URL ) + $more ), "$name with a url alone" );
			$this->assertTrue( $this->permitted( $name, array( 'post' => self::HOST ) + $more ), "$name with a post alone, on a post the user cannot edit" );
			$this->assertTrue( $this->permitted( $name, array( 'row' => $row, 'url' => self::URL ) + $more ), "$name with a row and a url" );
			$this->assertTrue( $this->permitted( $name, array( 'row' => $row, 'post' => self::HOST, 'url' => self::URL ) + $more ), "$name with a row and a link" );
			$this->assertSame( array(), $this->asked, "$name asks about no post for a wrongly named link" );
			$this->assertFalse( $this->permitted( $name, array( 'post' => self::HOST, 'url' => self::URL ) + $more ), "$name with post and url on a post the user cannot edit" );
		}
	}

	public function test_a_wrongly_named_link_still_needs_the_products_right(): void {
		$this->caps = array( 'edit_posts' );

		$this->assertFalse( $this->permitted( 'set-opportunity-dismissed', array( 'url' => self::URL, 'dismissed' => true ) ) );
		$this->assertFalse( $this->permitted( 'assign-opportunity-product', array( 'post' => self::HOST, 'product' => 5 ) ) );
	}

	public function test_the_detection_ability_needs_only_the_products_right(): void {
		$this->assertTrue( $this->permitted( 'create-products-from-detected-links', array() ) );
		$this->editable = array();
		$this->assertTrue( $this->permitted( 'create-products-from-detected-links', array() ), 'It acts on no post' );
		$this->caps = array();
		$this->assertFalse( $this->permitted( 'create-products-from-detected-links', array() ) );
	}

	// set-opportunity-dismissed.

	public function test_a_row_is_dismissed_and_brought_back(): void {
		$row = $this->link();

		$answer = $this->call( 'set-opportunity-dismissed', array( 'row' => $row, 'dismissed' => true ) );

		$this->assertSame( array( 'row' => $row, 'dismissed' => true ), $answer );
		$this->assertSame( array( $row => true ), $this->locations->ignored );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'set-opportunity-dismissed' )->output_schema, $answer ) );

		$back = $this->call( 'set-opportunity-dismissed', array( 'row' => $row, 'dismissed' => false ) );

		$this->assertSame( array( 'row' => $row, 'dismissed' => false ), $back );
		$this->assertSame( array( $row => false ), $this->locations->ignored );
	}

	public function test_dismissing_twice_changes_nothing_more(): void {
		$row = $this->link();

		$first  = $this->call( 'set-opportunity-dismissed', array( 'row' => $row, 'dismissed' => true ) );
		$second = $this->call( 'set-opportunity-dismissed', array( 'row' => $row, 'dismissed' => true ) );

		$this->assertSame( $first, $second );
		$this->assertSame( array( $row => true ), $this->locations->ignored );
	}

	public function test_a_post_and_url_find_the_row_and_the_answer_names_it(): void {
		$row = $this->link();

		$answer = $this->call( 'set-opportunity-dismissed', array( 'post' => self::HOST, 'url' => self::URL . '/', 'dismissed' => true ) );

		$this->assertSame( array( 'row' => $row, 'dismissed' => true ), $answer );
		$this->assertSame( array( $row => true ), $this->locations->ignored );
	}

	public function test_a_post_and_url_the_index_has_no_row_for_are_404_gone(): void {
		$this->link();

		$answer = $this->call( 'set-opportunity-dismissed', array( 'post' => self::HOST, 'url' => 'https://other.example/', 'dismissed' => true ) );

		$gone = $this->assertRefused( $answer, 'affibloom_location_gone', 404 );
		$this->assertSame( 'This link is no longer on the page.', $gone->get_error_message() );
		$this->assertSame( array(), $this->locations->ignored );
	}

	public function test_a_row_removed_between_the_check_and_the_write_is_404_gone(): void {
		// The permission callback is not run here (as when the row is removed after it passed).
		$answer = $this->call( 'set-opportunity-dismissed', array( 'row' => 41, 'dismissed' => true ) );

		$this->assertRefused( $answer, 'affibloom_location_gone', 404 );
		$this->assertSame( array(), $this->locations->ignored );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function wrongly_named(): array {
		return array(
			'dismiss: both'              => array( 'set-opportunity-dismissed', array( 'row' => 1, 'post' => 7, 'url' => self::URL, 'dismissed' => true ) ),
			'dismiss: row and a post'    => array( 'set-opportunity-dismissed', array( 'row' => 1, 'post' => 7, 'dismissed' => true ) ),
			'dismiss: neither'           => array( 'set-opportunity-dismissed', array( 'dismissed' => true ) ),
			'dismiss: a post alone'      => array( 'set-opportunity-dismissed', array( 'post' => 7, 'dismissed' => true ) ),
			'dismiss: a url alone'       => array( 'set-opportunity-dismissed', array( 'url' => self::URL, 'dismissed' => true ) ),
			'assign: both'               => array( 'assign-opportunity-product', array( 'row' => 1, 'post' => 7, 'url' => self::URL, 'product' => 0 ) ),
			'assign: neither'            => array( 'assign-opportunity-product', array( 'product' => 5 ) ),
			'assign: a post alone'       => array( 'assign-opportunity-product', array( 'post' => 7, 'product' => 5 ) ),
			'assign: a url alone'        => array( 'assign-opportunity-product', array( 'url' => self::URL, 'product' => 5 ) ),
		);
	}

	/**
	 * @dataProvider wrongly_named
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_row_with_post_and_url_or_neither_is_400_invalid_input_and_nothing_is_written( string $name, array $input ): void {
		$this->link();

		$answer = $this->call( $name, $input );

		$this->assertRefused( $answer, 'affibloom_invalid_input', 400 );
		$this->assertSame( array(), $this->locations->ignored );
		$this->assertSame( array(), $this->locations->assigned );
		$this->assertSame( array(), $this->built, 'Nothing was looked up' );
	}

	// assign-opportunity-product.

	public function test_a_link_is_tied_to_a_published_product_and_the_post_is_not_edited(): void {
		$row     = $this->link();
		$product = $this->published();
		foreach ( array( 'wp_update_post', 'wp_insert_post', 'update_post_meta', 'add_post_meta', 'delete_post_meta' ) as $function ) {
			Functions\expect( $function )->never();
		}

		$answer = $this->call( 'assign-opportunity-product', array( 'row' => $row, 'product' => $product ) );

		$this->assertSame( array( 'row' => $row, 'product' => $product ), $answer );
		$this->assertSame( array( $row => $product ), $this->locations->assigned );
		$this->assertSame( array(), $this->reindexed, 'Assigning does not even index the post again' );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'assign-opportunity-product' )->output_schema, $answer ) );
	}

	public function test_a_post_and_url_find_the_row_to_tie(): void {
		$row     = $this->link();
		$product = $this->published();

		$answer = $this->call( 'assign-opportunity-product', array( 'post' => self::HOST, 'url' => self::URL, 'product' => $product ) );

		$this->assertSame( array( 'row' => $row, 'product' => $product ), $answer );
		$this->assertSame( array( $row => $product ), $this->locations->assigned );
	}

	public function test_a_post_and_url_the_index_has_no_row_for_are_404_gone_when_tying(): void {
		$this->link();

		$answer = $this->call( 'assign-opportunity-product', array( 'post' => 8, 'url' => self::URL, 'product' => $this->published() ) );

		$this->assertRefused( $answer, 'affibloom_location_gone', 404 );
		$this->assertSame( array(), $this->locations->assigned );
	}

	public function test_product_zero_undoes_the_assignment_and_indexes_the_post_again(): void {
		$product = $this->published();
		$row     = $this->link( $product, $product );

		$answer = $this->call( 'assign-opportunity-product', array( 'row' => $row, 'product' => 0 ) );

		$this->assertSame( array( 'row' => $row, 'product' => 0 ), $answer );
		$this->assertSame( array( $row => 0 ), $this->locations->assigned );
		$this->assertSame( array( self::HOST ), $this->reindexed );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'assign-opportunity-product' )->output_schema, $answer ) );
	}

	public function test_tying_twice_changes_nothing_more_and_undoing_a_link_that_was_never_assigned_answers_product_zero(): void {
		$row     = $this->link();
		$product = $this->published();

		$first  = $this->call( 'assign-opportunity-product', array( 'row' => $row, 'product' => $product ) );
		$second = $this->call( 'assign-opportunity-product', array( 'row' => $row, 'product' => $product ) );

		$this->assertSame( $first, $second );
		$this->assertSame( array( $row => $product ), $this->locations->assigned );

		$this->link();
		$this->locations->assigned = array();
		$this->assertSame( array( 'row' => $row, 'product' => 0 ), $this->call( 'assign-opportunity-product', array( 'row' => $row, 'product' => 0 ) ) );
	}

	public function test_the_refusals_are_the_rest_routes_code_status_and_message(): void {
		$controller = new OpportunitiesController( $this->service(), new IntroBoxes( new InMemorySettingsRepository() ), new Template( sys_get_temp_dir(), new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) ) );
		$tied       = $this->link( $this->published() );
		$free       = $this->published();

		// Tying a link its own address ties: 409.
		$rest    = $controller->assign( new WP_REST_Request( array( 'row' => $tied, 'product' => $free ) ) );
		$ability = $this->call( 'assign-opportunity-product', array( 'row' => $tied, 'product' => $free ) );
		$this->assertRefused( $ability, 'affibloom_tied_in_content', 409 );
		$this->assertSame( $rest->get_error_code(), $ability->get_error_code() );
		$this->assertSame( $rest->get_error_message(), $ability->get_error_message() );

		// A product that is not published: 422.
		$row     = $this->link();
		$rest    = $controller->assign( new WP_REST_Request( array( 'row' => $row, 'product' => 999 ) ) );
		$ability = $this->call( 'assign-opportunity-product', array( 'row' => $row, 'product' => 999 ) );
		$this->assertRefused( $ability, 'affibloom_invalid_product', 422 );
		$this->assertSame( $rest->get_error_code(), $ability->get_error_code() );
		$this->assertSame( $rest->get_error_message(), $ability->get_error_message() );

		// A row that is gone: 404, for both ways in.
		foreach ( array( array( 'row' => 41, 'product' => $free ), array( 'row' => 41, 'product' => 0 ) ) as $input ) {
			$rest    = $controller->assign( new WP_REST_Request( $input ) );
			$rest    = $input['product'] > 0 ? $rest : $controller->unassign( new WP_REST_Request( array( 'row' => 41 ) ) );
			$ability = $this->call( 'assign-opportunity-product', $input );
			$this->assertRefused( $ability, 'affibloom_location_gone', 404 );
			$this->assertSame( $rest->get_error_code(), $ability->get_error_code() );
			$this->assertSame( $rest->get_error_message(), $ability->get_error_message() );
		}
		$this->assertSame( array(), $this->locations->assigned );
	}

	public function test_undoing_a_link_tied_by_its_own_address_with_no_other_original_is_409_in_content(): void {
		$row = $this->link( $this->published() );

		$answer = $this->call( 'assign-opportunity-product', array( 'row' => $row, 'product' => 0 ) );

		$error = $this->assertRefused( $answer, 'affibloom_tied_in_content', 409 );
		$this->assertSame( "This link is in the post's content; edit the post to change it.", $error->get_error_message() );
		$this->assertSame( array(), $this->reindexed );
	}

	public function test_a_refused_call_is_not_an_unexpected_failure(): void {
		$row = $this->link( $this->published() );

		$answer = $this->call( 'assign-opportunity-product', array( 'row' => $row, 'product' => 5 ) );

		$this->assertNotSame( 'affibloom_failed', $answer->get_error_code() );
	}

	// create-products-from-detected-links.

	private function detect( string ...$urls ): void {
		foreach ( $urls as $url ) {
			$this->detector->detect( array( new LinkLocation( 7, 'https://site.example/p/', 'content', 1, 0, 'external', 'Text', $url, md5( $url ) ) ) );
		}
	}

	public function test_a_run_answers_how_many_products_it_made_and_the_quota_left(): void {
		$this->detect( 'https://mizunousa.sjv.io/jR4ZQP', 'https://mizunousa.sjv.io/QYX4zz' );
		$this->left = 5000;

		$answer = $this->call( 'create-products-from-detected-links', array() );

		$this->assertSame( array( 'created' => 2, 'quota_left_today' => 5000 ), $answer );
		$this->assertCount( 2, $this->products->saved );
		$this->assertSame( array( 'acquire', 'release' ), $this->lock_calls );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'create-products-from-detected-links' )->output_schema, $answer ) );
	}

	public function test_a_run_with_nothing_to_make_answers_zero(): void {
		$answer = $this->call( 'create-products-from-detected-links', array() );

		$this->assertSame( 0, $answer['created'] );
	}

	public function test_while_the_setting_is_off_it_is_409_auto_detect_off_and_makes_nothing(): void {
		$this->detect( 'https://mizunousa.sjv.io/jR4ZQP' );
		$this->settings->save( $this->settings->get()->with( array( 'auto_detect_links' => false ) ) );

		$answer = $this->call( 'create-products-from-detected-links', array() );

		$this->assertRefused( $answer, 'affibloom_auto_detect_off', 409 );
		$this->assertSame( array(), $this->products->saved );
		$this->assertSame( array(), $this->lock_calls );
	}

	public function test_while_another_run_holds_the_lock_it_is_409_busy_and_makes_nothing(): void {
		$this->detect( 'https://mizunousa.sjv.io/jR4ZQP' );
		$this->lock_free = false;

		$answer = $this->call( 'create-products-from-detected-links', array() );

		$error = $this->assertRefused( $answer, 'affibloom_busy', 409 );
		$this->assertStringContainsString( 'detection', strtolower( $error->get_error_message() ) );
		$this->assertSame( array(), $this->products->saved );
		$this->assertSame( array( 'acquire' ), $this->lock_calls, 'A lock somebody else holds is not released' );
	}

	public function test_full_job_slots_are_429_busy_before_the_lock_is_asked_for(): void {
		$this->detect( 'https://mizunousa.sjv.io/jR4ZQP' );
		$this->slots_full = true;

		$answer = $this->call( 'create-products-from-detected-links', array() );

		$error = $this->assertRefused( $answer, 'affibloom_busy', 429 );
		$this->assertStringContainsString( 'background work', $error->get_error_message() );
		$this->assertSame( array(), $this->lock_calls );
		$this->assertSame( array(), $this->products->saved );
		$this->assertSame( array(), $this->built, 'Nothing was built for a refused call' );
	}

	public function test_background_work_is_429_quota_low_at_the_reserve_and_nothing_runs(): void {
		$this->detect( 'https://mizunousa.sjv.io/jR4ZQP' );
		$this->left = GuardedCatalog::RESERVE;

		$answer = $this->call( 'create-products-from-detected-links', array() );

		$this->assertRefused( $answer, 'affibloom_quota_low', 429 );
		$this->assertSame( array(), $this->lock_calls );
		$this->assertSame( array(), $this->products->saved );
		$this->assertSame( array(), $this->built );
	}

	public function test_one_above_the_reserve_still_runs(): void {
		$this->left = GuardedCatalog::RESERVE + 1;

		$answer = $this->call( 'create-products-from-detected-links', array() );

		$this->assertSame( array( 'created' => 0, 'quota_left_today' => GuardedCatalog::RESERVE + 1 ), $answer );
	}

	public function test_the_thirty_first_call_in_a_minute_is_429_rate_limited(): void {
		for ( $i = 0; $i < RateGuard::LIMIT; ++$i ) {
			$this->assertIsArray( $this->call( 'create-products-from-detected-links', array() ) );
		}

		$answer = $this->call( 'create-products-from-detected-links', array() );

		$error = $this->assertRefused( $answer, 'affibloom_rate_limited', 429 );
		$this->assertIsInt( $error->get_error_data()['retry_after'] );
	}

	public function test_the_other_two_abilities_are_not_metered(): void {
		$row = $this->link();
		for ( $i = 0; $i < RateGuard::LIMIT + 5; ++$i ) {
			$this->assertIsArray( $this->call( 'set-opportunity-dismissed', array( 'row' => $row, 'dismissed' => true ) ) );
		}
		$this->left = GuardedCatalog::RESERVE;
		$this->slots_full = true;

		$this->assertIsArray( $this->call( 'set-opportunity-dismissed', array( 'row' => $row, 'dismissed' => false ) ), 'Not open-world: no quota, no slots' );
	}
}
