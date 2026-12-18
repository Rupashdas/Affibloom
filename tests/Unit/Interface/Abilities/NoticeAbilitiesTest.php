<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\BannerDismissals;
use Affibloom\Application\Amazon\BulkSyncService;
use Affibloom\Application\Monetize\AmazonImportStatusService;
use Affibloom\Application\Opportunities\IntroBoxes;
use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Shell\SetupFlag;
use Affibloom\Application\Shell\SetupState;
use Affibloom\Application\Shell\SiteStripeNotice;
use Affibloom\Application\Shell\TourState;
use Affibloom\Domain\Amazon\BulkSyncRun;
use Affibloom\Domain\Amazon\BulkSyncRunRepository;
use Affibloom\Domain\Amazon\PendingAmazonSync;
use Affibloom\Domain\LinkIndex\LinkIndexStats;
use Affibloom\Domain\LinkIndex\LinkLocationRepository;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\Definitions\NoticeAbilities;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Phase A, Task AG52: dismiss-notice. Each notice calls the one service the screen's route calls, behind the right that
 * route needs; a refused call builds and runs nothing; the per-user notices hide for the caller only and the rest for
 * the whole site.
 */
final class NoticeAbilitiesTest extends TestCase {

	private const NOTICES = array( 'amazon_bulk_sync', 'amazon_import', 'sitestripe', 'intro_links', 'intro_domains', 'intro_content', 'dashboard_tour', 'setup_wizard' );

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array();

	/** @var list<string> The services the definitions were asked to build. */
	private array $built = array();

	/** @var array<int, string> The bulk sync banner's dismissals, by user. */
	public array $bulk_dismissed = array();

	/** @var array<int, string> The Amazon import notice's dismissals, by user. */
	public array $import_dismissed = array();

	/** @var list<string> Every write the services made, in order. */
	public array $writes = array();

	/** @var array<string, mixed> */
	private array $options = array();

	private InMemorySettingsRepository $settings;

	private string $setup = '';

	private int $tour_finishes = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->caps             = array();
		$this->built            = array();
		$this->bulk_dismissed   = array();
		$this->import_dismissed = array();
		$this->writes           = array();
		$this->options          = array();
		$this->setup            = '';
		$this->tour_finishes    = 0;
		$this->settings         = new InMemorySettingsRepository( array( 'auto_monetize_amazon' => true ) );
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
		Functions\when( 'get_option' )->alias( fn( string $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;
				$this->writes[]         = 'option:' . $name;

				return true;
			}
		);
	}

	private function ability(): Ability {
		$test = $this;

		return ( new NoticeAbilities(
			function () use ( $test ): BulkSyncService {
				$this->built[] = 'bulk_sync';
				$settings      = $this->settings;
				$library       = new InMemoryProductRepository();
				$data          = new AmazonDataService( new InMemoryCredentials(), new FakeAmazonCatalog(), new InMemoryAmazonProducts(), $library );
				$pending       = new class() implements PendingAmazonSync {
					public function ids( int $limit = 0 ): array {
						return array( 4, 9 );
					}
				};
				$runs          = new class() implements BulkSyncRunRepository {
					public function get(): ?BulkSyncRun {
						return null;
					}
					public function save( BulkSyncRun $run ): void {}
				};
				$banner        = new class( $test, false ) implements BannerDismissals {
					public function __construct( private NoticeAbilitiesTest $test, private bool $import ) {}
					public function get( int $user ): string {
						return $this->test->bulk_dismissed[ $user ] ?? '';
					}
					public function set( int $user, string $fingerprint ): void {
						$this->test->bulk_dismissed[ $user ] = $fingerprint;
						$this->test->writes[]                = 'bulk_sync:' . $user;
					}
				};
				$job           = new class() implements BackgroundJob {
					public function dispatch( int $delay = 0 ): void {}
				};

				return new BulkSyncService( $pending, $runs, $banner, $job, $data, $library, new LinkNormaliser( new LinkResolver( new FakePageFetcher( array() ) ), $settings ), $settings );
			},
			function () use ( $test ): AmazonImportStatusService {
				$this->built[] = 'amazon_import';
				$rows          = Mockery::mock( LinkLocationRepository::class );
				$rows->shouldReceive( 'amazon_queue_size' )->andReturn( 3 );
				$rows->shouldReceive( 'stats' )->andReturn( new LinkIndexStats( 2, 5 ) );
				$banner = new class( $test ) implements BannerDismissals {
					public function __construct( private NoticeAbilitiesTest $test ) {}
					public function get( int $user ): string {
						return $this->test->import_dismissed[ $user ] ?? '';
					}
					public function set( int $user, string $fingerprint ): void {
						$this->test->import_dismissed[ $user ] = $fingerprint;
						$this->test->writes[]                  = 'amazon_import:' . $user;
					}
				};

				return new AmazonImportStatusService( $rows, new InMemoryProductRepository(), $this->settings, $banner, static fn(): array => array() );
			},
			function (): SiteStripeNotice {
				$this->built[] = 'sitestripe';

				return new SiteStripeNotice();
			},
			function (): IntroBoxes {
				$this->built[] = 'intro_boxes';

				return new IntroBoxes( $this->settings );
			},
			function () use ( $test ): TourState {
				$this->built[] = 'tour';

				return new class( $test ) implements TourState {
					public function __construct( private NoticeAbilitiesTest $test ) {}
					public function done(): bool {
						return false;
					}
					public function finish(): void {
						$this->test->writes[] = 'tour';
					}
				};
			},
			function () use ( $test ): SetupState {
				$this->built[] = 'setup';

				return new SetupState(
					new class( $test ) implements SetupFlag {
						public function __construct( private NoticeAbilitiesTest $test ) {}
						public function get(): string {
							return $this->test->setup_state();
						}
						public function set( string $state ): void {
							$this->test->set_setup_state( $state );
							$this->test->writes[] = 'setup:' . $state;
						}
					}
				);
			}
		) )->abilities()[0];
	}

	public function setup_state(): string {
		return $this->setup;
	}

	public function set_setup_state( string $state ): void {
		$this->setup = $state;
	}

	/** @return array<string, array{string, string, string}> */
	public static function notices(): array {
		$rows = array();
		foreach ( array( 'amazon_bulk_sync', 'amazon_import', 'intro_links', 'intro_domains', 'intro_content', 'dashboard_tour' ) as $notice ) {
			$rows[ $notice ] = array( $notice, 'affibloom_products', 'affibloom_settings' );
		}
		foreach ( array( 'sitestripe', 'setup_wizard' ) as $notice ) {
			$rows[ $notice ] = array( $notice, 'affibloom_settings', 'affibloom_products' );
		}

		return $rows;
	}

	public function test_the_ability_is_a_write_that_is_idempotent_and_not_destructive_or_open_world(): void {
		$ability = $this->ability();

		$this->assertSame( 'affibloom/dismiss-notice', $ability->name );
		$this->assertSame( array( false, false, true, false ), array( $ability->annotations->readonly, $ability->annotations->destructive, $ability->annotations->idempotent, $ability->annotations->open_world ) );
		$this->assertSame( self::NOTICES, $ability->input_schema['properties']['notice']['enum'] );
		$this->assertSame( array( 'notice' ), $ability->input_schema['required'] );
	}

	public function test_the_schema_accepts_each_notice_and_rejects_a_missing_or_unknown_one(): void {
		$schema = $this->ability()->input_schema;

		foreach ( self::NOTICES as $notice ) {
			$this->assertSame( array(), ProductWriteAbilitiesTest::problems( $schema, array( 'notice' => $notice ) ), $notice );
		}
		$this->assertNotSame( array(), ProductWriteAbilitiesTest::problems( $schema, array() ), 'no notice' );
		$this->assertNotContains( 'intro_box', $schema['properties']['notice']['enum'], 'an unknown notice is outside the enum core checks' );
		$this->assertNotSame( array(), ProductWriteAbilitiesTest::problems( $schema, array( 'notice' => 'sitestripe', 'extra' => 1 ) ), 'an unknown key' );
		$this->assertNotSame( array(), ProductWriteAbilitiesTest::problems( $schema, array( 'notice' => 7 ) ), 'a number' );
	}

	/**
	 * @dataProvider notices
	 */
	public function test_each_notice_is_allowed_to_its_own_right_only( string $notice, string $holds, string $other ): void {
		$ability = $this->ability();

		$this->caps = array( $holds );
		$this->assertTrue( ( $ability->permission )( array( 'notice' => $notice ) ), "$notice with $holds" );
		$this->caps = array( $other, 'affibloom_insert_boxes' );
		$this->assertFalse( ( $ability->permission )( array( 'notice' => $notice ) ), "$notice with $other" );
		$this->caps = array();
		$this->assertFalse( ( $ability->permission )( array( 'notice' => $notice ) ), "$notice with no right" );
	}

	public function test_a_missing_or_unknown_notice_is_refused_to_everyone_even_an_administrator(): void {
		$this->caps = array( 'affibloom_products', 'affibloom_settings', 'manage_options' );
		$ability    = $this->ability();

		$this->assertFalse( ( $ability->permission )( array() ) );
		$this->assertFalse( ( $ability->permission )( array( 'notice' => 'intro_box' ) ) );
		$this->assertFalse( ( $ability->permission )( array( 'notice' => array( 'sitestripe' ) ) ) );
		$this->assertFalse( ( $ability->permission )( array( 'notice' => 7 ) ) );
	}

	/**
	 * @dataProvider notices
	 */
	public function test_a_refused_call_builds_and_runs_nothing( string $notice, string $holds, string $other ): void {
		unset( $holds );
		$ability    = $this->ability();
		$this->caps = array( $other );

		$this->assertFalse( ( $ability->permission )( array( 'notice' => $notice ) ) );
		$this->assertSame( array(), $this->built );
		$this->assertSame( array(), $this->writes );
	}

	/**
	 * @dataProvider notices
	 */
	public function test_each_notice_builds_and_calls_one_service_once( string $notice, string $holds, string $other ): void {
		unset( $other );
		$this->caps = array( $holds );
		$ability    = $this->ability();

		$answer = ( $ability->execute )( array( 'notice' => $notice ) );

		$service = array(
			'amazon_bulk_sync' => 'bulk_sync',
			'amazon_import'    => 'amazon_import',
			'sitestripe'       => 'sitestripe',
			'intro_links'      => 'intro_boxes',
			'intro_domains'    => 'intro_boxes',
			'intro_content'    => 'intro_boxes',
			'dashboard_tour'   => 'tour',
			'setup_wizard'     => 'setup',
		)[ $notice ];
		$this->assertSame( array( $service ), $this->built );
		if ( str_starts_with( $notice, 'intro_' ) ) {
			$this->assertSame( array( substr( $notice, 6 ) ), $this->settings->get()->list( 'education_hidden' ), 'each intro notice hides its own box' );
		} else {
			$this->assertCount( 1, $this->writes, 'one write' );
		}
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( array( 'notice', 'dismissed', 'scope' ), array_keys( $answer ) );
		$this->assertTrue( $answer['dismissed'] );
		$this->assertSame( $notice, $answer['notice'] );
		$this->assertSame( in_array( $notice, array( 'amazon_bulk_sync', 'amazon_import' ), true ) ? 'user' : 'site', $answer['scope'] );
	}

	public function test_the_per_user_notices_hide_for_the_calling_user_only(): void {
		$ability = $this->ability();

		( $ability->execute )( array( 'notice' => 'amazon_bulk_sync' ) );
		( $ability->execute )( array( 'notice' => 'amazon_import' ) );

		$this->assertSame( array( 7 ), array_keys( $this->bulk_dismissed ) );
		$this->assertSame( array( 7 ), array_keys( $this->import_dismissed ) );
		$this->assertNotSame( '', $this->bulk_dismissed[7] );
		$this->assertNotSame( '', $this->import_dismissed[7] );
	}

	public function test_the_site_notices_store_what_the_screens_routes_store(): void {
		$ability = $this->ability();

		( $ability->execute )( array( 'notice' => 'sitestripe' ) );
		$this->assertSame( '0', $this->options['affibloom_sitestripe_notice'] );

		( $ability->execute )( array( 'notice' => 'intro_domains' ) );
		( $ability->execute )( array( 'notice' => 'intro_links' ) );
		$this->assertSame( array( 'domains', 'links' ), $this->settings->get()->list( 'education_hidden' ) );

		( $ability->execute )( array( 'notice' => 'setup_wizard' ) );
		$this->assertSame( SetupState::DONE, $this->setup );
	}

	public function test_repeating_a_call_changes_nothing_more(): void {
		$ability = $this->ability();
		foreach ( array( 'amazon_bulk_sync', 'amazon_import', 'sitestripe', 'intro_content', 'setup_wizard' ) as $notice ) {
			( $ability->execute )( array( 'notice' => $notice ) );
			$before = array( $this->bulk_dismissed, $this->import_dismissed, $this->options, $this->settings->get()->to_array(), $this->setup );

			( $ability->execute )( array( 'notice' => $notice ) );

			$this->assertSame( $before, array( $this->bulk_dismissed, $this->import_dismissed, $this->options, $this->settings->get()->to_array(), $this->setup ), $notice );
		}
	}

	public function test_a_notice_the_schema_does_not_list_is_a_400_if_it_ever_reaches_the_ability(): void {
		try {
			( $this->ability()->execute )( array( 'notice' => 'intro_box' ) );
			$this->fail( 'expected a refusal' );
		} catch ( AbilityFailure $failure ) {
			$this->assertSame( 400, $failure->status );
		}
		$this->assertSame( array(), $this->writes );
	}

	public function test_the_description_says_who_a_dismissal_hides_for_and_what_each_notice_needs(): void {
		$text = $this->ability()->description;

		foreach ( array( 'calling user only', 'everyone', 'products right', 'settings right', 'ability_invalid_input', 'amazon_bulk_sync', 'setup_wizard', 'Repeating a call changes nothing more' ) as $words ) {
			$this->assertStringContainsString( $words, $text, $words );
		}
	}

	public function test_it_covers_the_dismiss_entry_points(): void {
		$this->assertEqualsCanonicalizing(
			array(
				'rest:POST /amazon/bulk-sync/dismiss',
				'rest:POST /amazon-import/dismiss',
				'rest:POST /notices/sitestripe/dismiss',
				'rest:POST /opportunities/intros/(?P<box>[a-z]+)',
				'rest:POST /tour/done',
				'rest:POST /setup/done',
				'ext:Api::dismiss_bulk_sync',
				'ext:Api::dismiss_sitestripe_notice',
				'ext:Api::finish_tour',
			),
			$this->ability()->covers
		);
	}
}
