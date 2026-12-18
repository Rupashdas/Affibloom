<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Dashboard\SavedViewService;
use Affibloom\Application\Shell\JobStatus;
use Affibloom\Domain\Clicks\Button;
use Affibloom\Domain\Clicks\ClickStore;
use Affibloom\Domain\Clicks\ImportedClicks;
use Affibloom\Domain\Dashboard\SavedView;
use Affibloom\Domain\Dashboard\SavedViewRepository;
use Affibloom\Domain\Dashboard\SavedViews;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Domain\Shell\JobProgress;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\ReportAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Tests\Unit\Fakes\DashboardKit;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;

/**
 * Phase A, Tasks AG10 and AG11: get-dashboard-summary, get-click-report, list-saved-views and list-jobs.
 */
final class ReportAbilitiesTest extends TestCase {

	private DashboardKit $kit;

	/** @var int How many times a job's state was read. */
	private int $reads = 0;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		$opportunities = $this->createMock( OpportunityRepository::class );
		$opportunities->method( 'counts_for' )->willReturn( array() );
		$this->kit = new DashboardKit( new InMemoryProductRepository(), $opportunities );
	}

	/** @var list<array{string, array<int>}> Every by_location() and totals_since() call the click store answered. */
	private array $store_calls = array();

	/** @var array<int, int> Clicks of the last 30 days by location. */
	private array $by_location = array();

	/** @var array<int, int> Imported clicks by product. */
	private array $imported = array();

	/** @var array<int, SavedViews> The saved views by user. */
	private array $views = array();

	/** @var list<int> Every user the saved views were read for. */
	private array $views_read_for = array();

	private function definitions(): ReportAbilities {
		$test  = $this;
		$query = $this->kit->query();
		$store = new class( $test ) implements ClickStore {
			public function __construct( private ReportAbilitiesTest $test ) {}
			public function add( string $day, int $product_id, int $post_id, int $location, Button $button ): void {}
			public function total_since( string $day ): int {
				return 41;
			}
			public function by_location( string $day, array $location_ids ): array {
				$this->test->asked( 'locations', $location_ids );
				return array_intersect_key( $this->test->by_location(), array_flip( $location_ids ) );
			}
			public function delete_before( string $day ): void {}
			public function totals_since( string $day, array $product_ids ): array {
				$this->test->asked( 'products', $product_ids );
				return array( 7 => 12 );
			}
		};
		$old   = new class( $test ) implements ImportedClicks {
			public function __construct( private ReportAbilitiesTest $test ) {}
			public function imported( int $product_id ): int {
				return $this->test->imported()[ $product_id ] ?? 0;
			}
			public function import( int $product_id, int $clicks, string $day ): void {}
		};
		$repo  = new class( $test ) implements SavedViewRepository {
			public function __construct( private ReportAbilitiesTest $test ) {}
			public function for_user( int $user ): SavedViews {
				return $this->test->views_of( $user );
			}
			public function save( int $user, SavedViews $views ): void {}
		};

		return new ReportAbilities(
			static fn() => $query,
			static fn(): int => 1797588000,
			static fn(): ClickReport => new ClickReport( $store ),
			static fn(): ImportedClicks => $old,
			static fn(): SavedViewService => new SavedViewService( $repo ),
			fn() => $this->kit->job_board(),
			static fn() => throw new LogicException( 'Not used by these abilities.' ),
			static fn() => throw new LogicException( 'Not used by these abilities.' ),
			static fn() => throw new LogicException( 'Not used by these abilities.' ),
			static fn() => throw new LogicException( 'Not used by these abilities.' )
		);
	}

	/** @param array<int> $ids */
	public function asked( string $what, array $ids ): void {
		$this->store_calls[] = array( $what, $ids );
	}

	/** @return array<int, int> */
	public function by_location(): array {
		return $this->by_location;
	}

	/** @return array<int, int> */
	public function imported(): array {
		return $this->imported;
	}

	public function views_of( int $user ): SavedViews {
		$this->views_read_for[] = $user;
		return $this->views[ $user ] ?? new SavedViews();
	}

	private function ability( string $name = 'get-dashboard-summary' ): Ability {
		foreach ( $this->definitions()->abilities() as $ability ) {
			if ( 'affibloom/' . $name === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( $name );
	}

	private function run_ability( ?array $input = array(), string $name = 'get-dashboard-summary' ): mixed {
		$agents = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};

		return ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	private function running_job( string $name, int $done, int $total ): void {
		$this->kit->running[] = new class( $this, $name, $done, $total ) implements JobStatus {
			public function __construct( private ReportAbilitiesTest $test, private string $name, private int $done, private int $total ) {}
			public function progress(): ?JobProgress {
				$this->test->read();
				return new JobProgress( $this->name, $this->done, $this->total );
			}
		};
	}

	public function read(): void {
		++$this->reads;
	}

	public function test_the_ability_and_what_it_covers(): void {
		$ability = $this->ability();

		$this->assertSame( Category::Reports, $ability->category );
		$this->assertSame( Toolset::Main, $ability->toolset );
		$this->assertTrue( $ability->annotations->readonly );
		$this->assertSame( array(), $ability->covers );
		$this->assertSame( array(), CatalogRules::problems( $this->definitions()->abilities() ) );
		$this->assertFalse( $ability->input_schema['additionalProperties'] );
		$this->assertSame( array(), $ability->input_schema['default'] );
		$this->assertArrayNotHasKey( 'properties', $ability->input_schema );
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

	public function test_the_services_are_built_only_when_called(): void {
		$built = 0;
		$fail  = static function () use ( &$built ) {
			++$built;
			throw new LogicException( 'built' );
		};

		$abilities = ( new ReportAbilities( $fail, $fail, $fail, $fail, $fail, $fail, $fail, $fail, $fail, $fail ) )->abilities();

		$this->assertCount( 6, $abilities );
		$this->assertSame( 0, $built );
	}

	public function test_it_answers_the_library_the_counts_the_clicks_and_the_jobs(): void {
		$this->kit->products->save( \Affibloom\Domain\Product\Product::draft( 'Boots', \Affibloom\Domain\Product\AffiliateUrl::from_string( 'https://www.example.com/boots' ), \Affibloom\Domain\Settings\Settings::from_array( array() ) ) );
		$this->kit->clicks_total = 41;
		$this->running_job( 'Bulk Add Links', 3, 10 );

		$answer = $this->run_ability();

		$this->assertSame( array( 'library', 'counts', 'clicks_30d', 'jobs' ), array_keys( $answer ) );
		$this->assertSame( 1, $answer['library'] );
		$this->assertSame( array( 'broken', 'out_of_stock', 'opportunities', 'warm_up', 'amazon_api' ), array_keys( $answer['counts'] ) );
		$this->assertSame( 41, $answer['clicks_30d'] );
		$this->assertSame(
			array(
				array(
					'name'  => 'Bulk Add Links',
					'done'  => 3,
					'total' => 10,
					'line'  => 'Bulk Add Links (3/10)',
				),
			),
			$answer['jobs']
		);
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
	}

	public function test_no_jobs_running_is_an_empty_list_and_the_answer_matches_its_schema(): void {
		$answer = $this->run_ability( null );

		$this->assertSame( array(), $answer['jobs'] );
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
	}

	public function test_it_only_reads_job_state_and_writes_nothing(): void {
		foreach ( array( 'update_option', 'add_option', 'delete_option', 'set_transient', 'update_user_meta', 'update_post_meta', 'wp_schedule_single_event', 'wp_schedule_event', 'spawn_cron', 'wp_remote_get', 'wp_remote_post' ) as $writer ) {
			Functions\expect( $writer )->never();
		}
		$this->running_job( 'Scan all links', 1, 4 );

		$this->run_ability();

		$this->assertSame( 1, $this->reads, 'Each job was asked for its stored progress once, and nothing else.' );
	}

	public function test_the_three_reads_and_what_they_cover(): void {
		$expected = array(
			'get-click-report' => array( 'ext:Api::imported_clicks' ),
			'list-saved-views' => array( 'ext:Api::views' ),
			'list-jobs'        => array( 'rest:GET /jobs' ),
		);
		foreach ( $expected as $name => $covers ) {
			$ability = $this->ability( $name );

			$this->assertSame( Category::Reports, $ability->category, $name );
			$this->assertSame( Toolset::Main, $ability->toolset, $name );
			$this->assertTrue( $ability->annotations->readonly, $name );
			$this->assertSame( $covers, $ability->covers, $name );
			$this->assertFalse( $ability->input_schema['additionalProperties'], $name );
		}
	}

	public function test_the_three_reads_need_the_products_capability(): void {
		$can = array( 'edit_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);
		foreach ( array( 'get-click-report', 'list-saved-views', 'list-jobs' ) as $name ) {
			$this->assertFalse( ( $this->ability( $name )->permission )( array() ), $name );
		}

		$can = array( 'affibloom_products' );
		foreach ( array( 'get-click-report', 'list-saved-views', 'list-jobs' ) as $name ) {
			$this->assertTrue( ( $this->ability( $name )->permission )( array() ), $name );
		}
	}

	public function test_the_click_report_says_imported_is_part_of_clicks(): void {
		$ability = $this->ability( 'get-click-report' );
		$product = $ability->output_schema['properties']['products']['additionalProperties']['properties'];

		$this->assertStringContainsString( 'imported ones included', $ability->description );
		$this->assertStringContainsString( 'never add it to clicks', $ability->description );
		$this->assertStringContainsString( 'imported ones included', $product['clicks']['description'] );
		$this->assertStringContainsString( 'already counted in clicks', $product['imported']['description'] );
	}

	public function test_the_click_report_input_has_ceilings(): void {
		$props = $this->ability( 'get-click-report' )->input_schema['properties'];

		$this->assertSame( array( 'product_ids', 'location_ids' ), array_keys( $props ) );
		foreach ( $props as $name => $schema ) {
			$this->assertSame( 'array', $schema['type'], $name );
			$this->assertSame( 50, $schema['maxItems'], $name );
			$this->assertSame( 'integer', $schema['items']['type'], $name );
			$this->assertSame( 1, $schema['items']['minimum'], $name );
		}
	}

	public function test_the_click_report_answers_clicks_and_imported_clicks_by_product_and_clicks_by_location(): void {
		$this->imported    = array( 7 => 5 );
		$this->by_location = array( 31 => 4 );

		$answer = $this->run_ability(
			array(
				'product_ids'  => array( 7, 9 ),
				'location_ids' => array( 31, 32 ),
			),
			'get-click-report'
		);

		$this->assertSame(
			array(
				'days'      => 30,
				'total'     => 41,
				'products'  => array(
					7 => array(
						'clicks'   => 12,
						'imported' => 5,
					),
					9 => array(
						'clicks'   => 0,
						'imported' => 0,
					),
				),
				'locations' => array(
					31 => 4,
					32 => 0,
				),
			),
			$answer
		);
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'get-click-report' )->output_schema, $answer ) );
	}

	public function test_the_click_report_without_ids_answers_only_the_total_and_asks_the_store_nothing(): void {
		$answer = $this->run_ability( null, 'get-click-report' );

		$this->assertSame( 41, $answer['total'] );
		$this->assertEquals( new \stdClass(), $answer['products'] );
		$this->assertEquals( new \stdClass(), $answer['locations'] );
		$this->assertStringContainsString( '"products":{},"locations":{}', (string) json_encode( $answer ) );
		$this->assertSame( array(), $this->store_calls );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'get-click-report' )->output_schema, $answer ) );
	}

	public function test_the_click_report_cleans_the_ids(): void {
		$this->run_ability(
			array(
				'product_ids'  => array( 7, '7', 0, -3, 9 ),
				'location_ids' => array( 31, 31 ),
			),
			'get-click-report'
		);

		$this->assertSame( array( array( 'products', array( 7, 9 ) ), array( 'locations', array( 31 ) ) ), $this->store_calls );
	}

	public function test_the_click_report_names_no_post_and_no_title(): void {
		$answer = $this->run_ability( array( 'location_ids' => array( 31 ) ), 'get-click-report' );

		$this->assertSame( array( 'days', 'total', 'products', 'locations' ), array_keys( $answer ) );
		$this->assertSame( array( 31 => 0 ), $answer['locations'] );
	}

	public function test_list_saved_views_answers_only_the_acting_users_views(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 4 );
		$mine        = new SavedView( 'v1', 'Broken boots', 'boots', LinkKind::All, 20, -1, 'broken-links' );
		$theirs      = new SavedView( 'v2', 'Not mine', '', LinkKind::All, 10 );
		$this->views = array(
			4 => new SavedViews( array( $mine ) ),
			5 => new SavedViews( array( $theirs ) ),
		);

		$answer = $this->run_ability( null, 'list-saved-views' );

		$this->assertSame( array( 4 ), $this->views_read_for );
		$this->assertSame( array( 'views' => array( $mine->to_stored() ) ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'list-saved-views' )->output_schema, $answer ) );
	}

	public function test_list_saved_views_with_none_is_an_empty_list(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 4 );

		$answer = $this->run_ability( array(), 'list-saved-views' );

		$this->assertSame( array( 'views' => array() ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'list-saved-views' )->output_schema, $answer ) );
	}

	public function test_list_jobs_answers_count_and_jobs_as_the_route_does_and_wakes_nothing(): void {
		foreach ( array( 'update_option', 'add_option', 'set_transient', 'wp_schedule_single_event', 'wp_schedule_event', 'spawn_cron', 'wp_remote_get' ) as $writer ) {
			Functions\expect( $writer )->never();
		}
		$this->running_job( 'Bulk Add Links', 3, 10 );

		$answer = $this->run_ability( null, 'list-jobs' );

		$this->assertSame(
			array(
				'count' => 1,
				'jobs'  => array(
					array(
						'name'  => 'Bulk Add Links',
						'done'  => 3,
						'total' => 10,
						'line'  => 'Bulk Add Links (3/10)',
					),
				),
			),
			$answer
		);
		$this->assertSame( 1, $this->reads );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'list-jobs' )->output_schema, $answer ) );
	}

	public function test_list_jobs_with_none_running_is_zero(): void {
		$answer = $this->run_ability( array(), 'list-jobs' );

		$this->assertSame(
			array(
				'count' => 0,
				'jobs'  => array(),
			),
			$answer
		);
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'list-jobs' )->output_schema, $answer ) );
	}
}
