<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Dashboard\SavedViewService;
use Affibloom\Domain\Clicks\Button;
use Affibloom\Domain\Clicks\ClickStore;
use Affibloom\Domain\Clicks\ImportedClicks;
use Affibloom\Domain\Dashboard\SavedView;
use Affibloom\Domain\Dashboard\SavedViewRepository;
use Affibloom\Domain\Dashboard\SavedViews;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\LinkKind;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Definitions\ProductAbilities;
use Affibloom\Interface\Abilities\Definitions\ReportAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\DashboardKit;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;

/**
 * Phase A, batch A.4 (AG10 and AG11): what the five Dashboard reads share. Who may call each, which inputs the schemas let
 * through, that none of them writes or wakes a job, and that an empty click report answers its schema.
 */
final class DashboardReadAbilitiesGuardTest extends TestCase {

	private const NOW = 1797588000;

	private const NAMES = array( 'affibloom/list-products', 'affibloom/get-dashboard-summary', 'affibloom/get-click-report', 'affibloom/list-saved-views', 'affibloom/list-jobs' );

	private DashboardKit $kit;

	/** @var list<int> Every user the saved views were read for. */
	private array $views_read_for = array();

	/** @var array<int, SavedViews> The saved views by user. */
	private array $views = array();

	/** @var list<list<int>> The ids the click store was asked about. */
	private array $asked = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		$opportunities = $this->createMock( OpportunityRepository::class );
		$opportunities->method( 'counts_for' )->willReturn( array() );
		$this->kit = new DashboardKit( new InMemoryProductRepository(), $opportunities );
	}

	/**
	 * The five abilities, by name.
	 *
	 * @return array<string, Ability>
	 */
	private function all(): array {
		$test  = $this;
		$query = $this->kit->query();
		$store = new class( $test ) implements ClickStore {
			public function __construct( private DashboardReadAbilitiesGuardTest $test ) {}
			public function add( string $day, int $product_id, int $post_id, int $location, Button $button ): void {}
			public function total_since( string $day ): int {
				return 0;
			}
			public function by_location( string $day, array $location_ids ): array {
				$this->test->asked( $location_ids );
				return array();
			}
			public function delete_before( string $day ): void {}
			public function totals_since( string $day, array $product_ids ): array {
				$this->test->asked( $product_ids );
				return array();
			}
		};
		$old   = new class() implements ImportedClicks {
			public function imported( int $product_id ): int {
				return 0;
			}
			public function import( int $product_id, int $clicks, string $day ): void {}
		};
		$repo  = new class( $test ) implements SavedViewRepository {
			public function __construct( private DashboardReadAbilitiesGuardTest $test ) {}
			public function for_user( int $user ): SavedViews {
				return $this->test->views_of( $user );
			}
			public function save( int $user, SavedViews $views ): void {}
		};
		$never = static function () {
			throw new LogicException( 'Not used by list-products.' );
		};

		$abilities = array_merge(
			( new ProductAbilities( $never, $never, static fn(): int => self::NOW, $never, $never, $never, static fn() => $query, $never ) )->abilities(),
			( new ReportAbilities(
				static fn() => $query,
				static fn(): int => self::NOW,
				static fn(): ClickReport => new ClickReport( $store ),
				static fn(): ImportedClicks => $old,
				static fn(): SavedViewService => new SavedViewService( $repo ),
				fn() => $this->kit->job_board(),
				$never,
				$never,
				$never,
				$never
			) )->abilities()
		);
		$named     = array();
		foreach ( $abilities as $ability ) {
			if ( in_array( $ability->name, self::NAMES, true ) ) {
				$named[ $ability->name ] = $ability;
			}
		}

		return $named;
	}

	/** @param list<int> $ids */
	public function asked( array $ids ): void {
		$this->asked[] = $ids;
	}

	public function views_of( int $user ): SavedViews {
		$this->views_read_for[] = $user;
		return $this->views[ $user ] ?? new SavedViews();
	}

	private function ability( string $name ): Ability {
		return $this->all()[ $name ];
	}

	private function agents(): AgentSwitch {
		return new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};
	}

	private function run_ability( string $name, ?array $input = array() ): mixed {
		return ( new Runner( $this->agents(), AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	/**
	 * Every function that would store something or wake a job: none may be called by a read.
	 */
	private function expect_no_writes(): void {
		foreach ( array( 'update_option', 'add_option', 'delete_option', 'set_transient', 'update_user_meta', 'add_user_meta', 'delete_user_meta', 'update_post_meta', 'wp_insert_post', 'wp_update_post', 'wp_schedule_single_event', 'wp_schedule_event', 'wp_unschedule_event', 'wp_clear_scheduled_hook', 'spawn_cron', 'wp_remote_get', 'wp_remote_post', 'do_action' ) as $writer ) {
			Functions\expect( $writer )->never();
		}
	}

	/**
	 * A small JSON Schema check for the keywords these input schemas use.
	 *
	 * @param array<string, mixed> $schema The schema.
	 * @param mixed                $value  The value.
	 * @return list<string> What is wrong; empty when the value is accepted.
	 */
	private static function problems( array $schema, mixed $value, string $at = '$' ): array {
		$out = array();
		$ok  = match ( $schema['type'] ?? null ) {
			'integer' => is_int( $value ),
			'string'  => is_string( $value ),
			'boolean' => is_bool( $value ),
			'array'   => is_array( $value ) && array_is_list( $value ),
			'object'  => is_array( $value ),
			default   => true,
		};
		if ( ! $ok ) {
			return array( "$at: wrong type" );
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
		if ( is_string( $value ) && isset( $schema['maxLength'] ) && strlen( $value ) > $schema['maxLength'] ) {
			$out[] = "$at: too long";
		}
		if ( is_array( $value ) && array_is_list( $value ) && isset( $schema['maxItems'] ) && count( $value ) > $schema['maxItems'] ) {
			$out[] = "$at: too many items";
		}
		if ( is_array( $value ) && array_is_list( $value ) && isset( $schema['items'] ) ) {
			foreach ( $value as $i => $item ) {
				$out = array_merge( $out, self::problems( $schema['items'], $item, "{$at}[{$i}]" ) );
			}
		}
		if ( is_array( $value ) && ! array_is_list( $value ) && 'object' === ( $schema['type'] ?? null ) ) {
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

	public function test_the_five_reads_are_the_five_the_batch_adds(): void {
		$this->assertEqualsCanonicalizing( self::NAMES, array_keys( $this->all() ) );
		foreach ( $this->all() as $name => $ability ) {
			$this->assertTrue( $ability->annotations->readonly, $name );
			$this->assertFalse( $ability->input_schema['additionalProperties'], $name );
			$this->assertFalse( $this->accepts( $name, array( 'nonsense' => 1 ) ), "$name takes an unknown key." );
			$this->assertTrue( $this->accepts( $name, array() ), "$name refuses no input." );
		}
	}

	public function test_an_author_is_refused_all_five_and_whoever_manages_products_is_not(): void {
		$can = array( 'read', 'edit_posts', 'publish_posts', 'upload_files', 'edit_published_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);
		foreach ( $this->all() as $name => $ability ) {
			$permit = ( new Runner( $this->agents(), AgentLogTest::silent() ) )->permit( $ability );

			$can = array( 'read', 'edit_posts', 'publish_posts', 'upload_files', 'edit_published_posts' );
			$this->assertFalse( $permit( array() ), "$name: an Author." );
			$can = array( 'read' );
			$this->assertFalse( $permit( array() ), "$name: a Subscriber." );
			$can = array( 'affibloom_settings', 'manage_options' );
			$this->assertFalse( $permit( array() ), "$name: settings alone are not products." );
			$can = array( 'affibloom_products' );
			$this->assertTrue( $permit( array() ), "$name: whoever manages products." );
		}
	}

	public function test_list_products_per_page_is_one_to_fifty(): void {
		foreach ( array( 1, 10, 50 ) as $size ) {
			$this->assertTrue( $this->accepts( 'affibloom/list-products', array( 'per_page' => $size ) ), "per_page $size" );
		}
		foreach ( array( 0, -1, 51, 1000 ) as $size ) {
			$this->assertFalse( $this->accepts( 'affibloom/list-products', array( 'per_page' => $size ) ), "per_page $size" );
		}
		$this->assertFalse( $this->accepts( 'affibloom/list-products', array( 'per_page' => '10' ) ), 'per_page as text' );
		$this->assertFalse( $this->accepts( 'affibloom/list-products', array( 'page' => 0 ) ), 'page 0' );
	}

	public function test_list_products_group_is_minus_one_or_more(): void {
		foreach ( array( -1, 0, 5 ) as $group ) {
			$this->assertTrue( $this->accepts( 'affibloom/list-products', array( 'group' => $group ) ), "group $group" );
		}
		foreach ( array( -2, -100 ) as $group ) {
			$this->assertFalse( $this->accepts( 'affibloom/list-products', array( 'group' => $group ) ), "group $group" );
		}
		$this->assertFalse( $this->accepts( 'affibloom/list-products', array( 'post_id' => 0 ) ), 'post_id 0' );
	}

	public function test_list_products_enums_and_search_length_are_enforced(): void {
		$name = 'affibloom/list-products';

		foreach ( array( 'link_type', 'placements', 'comparison_table', 'orderby', 'order', 'filter' ) as $key ) {
			$this->assertFalse( $this->accepts( $name, array( $key => 'sideways' ) ), "$key outside its list" );
			$this->assertTrue( $this->accepts( $name, array( $key => '' ) ), "$key empty" );
		}
		$this->assertTrue( $this->accepts( $name, array( 'link_type' => 'amazon' ) ) );
		$this->assertTrue( $this->accepts( $name, array( 'placements' => 'no_placements' ) ) );
		$this->assertTrue( $this->accepts( $name, array( 'comparison_table' => 'not_in_table' ) ) );
		$this->assertTrue( $this->accepts( $name, array( 'filter' => 'out-of-stock' ) ) );
		$this->assertTrue( $this->accepts( $name, array( 'search' => str_repeat( 'a', 200 ) ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'search' => str_repeat( 'a', 201 ) ) ), 'search over 200' );
		$this->assertFalse( $this->accepts( $name, array( 'search' => array( 'a' ) ) ), 'search as a list' );
	}

	public function test_list_products_never_writes_whatever_it_is_asked(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->expect_no_writes();
		$this->kit->products->save( Product::draft( 'Boots', AffiliateUrl::from_string( 'https://www.example.com/boots' ), Settings::from_array( array() ) )->with( array( 'slug' => 'boots' ) ) );

		$inputs = array(
			array(),
			array( 'per_page' => 50 ),
			array( 'per_page' => 3 ),
			array(
				'search'  => 'boots',
				'group'   => -1,
				'filter'  => 'opportunities',
				'orderby' => 'opportunity_count',
				'order'   => 'desc',
			),
			array(
				'link_type'  => LinkKind::Amazon->value,
				'placements' => 'has_placements',
				'page'       => 2,
			),
		);
		foreach ( $inputs as $input ) {
			$answer = $this->run_ability( 'affibloom/list-products', $input );
			$this->assertIsArray( $answer );
			$this->assertSame( array(), OutputSchema::violations( $this->ability( 'affibloom/list-products' )->output_schema, $answer ) );
		}
	}

	public function test_the_summary_and_the_job_list_never_write_or_wake_a_job(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->expect_no_writes();

		foreach ( array( 'affibloom/get-dashboard-summary', 'affibloom/list-jobs' ) as $name ) {
			$this->assertIsArray( $this->run_ability( $name ), $name );
		}
	}

	public function test_the_click_report_takes_at_most_fifty_ids_of_one_or_more(): void {
		$name = 'affibloom/get-click-report';
		foreach ( array( 'product_ids', 'location_ids' ) as $key ) {
			$this->assertTrue( $this->accepts( $name, array( $key => range( 1, 50 ) ) ), "$key: 50" );
			$this->assertFalse( $this->accepts( $name, array( $key => range( 1, 51 ) ) ), "$key: 51" );
			$this->assertFalse( $this->accepts( $name, array( $key => array( 0 ) ) ), "$key: 0" );
			$this->assertFalse( $this->accepts( $name, array( $key => array( -4 ) ) ), "$key: -4" );
			$this->assertFalse( $this->accepts( $name, array( $key => array( '7' ) ) ), "$key: text" );
			$this->assertFalse( $this->accepts( $name, array( $key => 7 ) ), "$key: not a list" );
		}
	}

	public function test_an_empty_click_report_answers_its_schema_and_asks_the_store_nothing(): void {
		$answer = $this->run_ability(
			'affibloom/get-click-report',
			array(
				'product_ids'  => array(),
				'location_ids' => array(),
			)
		); // phpcs:ignore Universal.Arrays.MultiLineArrayItem

		$this->assertSame( array(), $this->asked );
		$this->assertEquals( new \stdClass(), $answer['products'] );
		$this->assertEquals( new \stdClass(), $answer['locations'] );
		// The MCP Adapter answers json_decode( wp_json_encode( $answer ) ): an empty map must be {} for type: object.
		$this->assertStringContainsString( '"products":{},"locations":{}', (string) json_encode( $answer ) );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'affibloom/get-click-report' )->output_schema, $answer ) );
		// The schema calls both an object. Core's rest_validate_value_from_schema() takes an empty PHP array as one
		// (rest_is_object), and its run controller turns it into {} for the client, so the answer stays a map by id.
		$this->assertSame( 'object', $this->ability( 'affibloom/get-click-report' )->output_schema['properties']['products']['type'] );
		$this->assertSame( 'object', $this->ability( 'affibloom/get-click-report' )->output_schema['properties']['locations']['type'] );
	}

	public function test_saved_views_follow_the_acting_user_and_never_another(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->expect_no_writes();
		$this->views = array(
			4 => new SavedViews( array( new SavedView( 'v1', 'Mine', 'boots', LinkKind::All, 20 ) ) ),
			5 => new SavedViews( array( new SavedView( 'v2', 'Theirs', '', LinkKind::All, 10 ) ) ),
		);

		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$five = $this->run_ability( 'affibloom/list-saved-views' );
		Functions\when( 'get_current_user_id' )->justReturn( 9 );
		$nine = $this->run_ability( 'affibloom/list-saved-views', array() );

		$this->assertSame( array( 'v2' ), array_column( $five['views'], 'id' ) );
		$this->assertSame( array(), $nine['views'], 'A user with no views gets none, not another\'s.' );
		$this->assertSame( array( 5, 9 ), $this->views_read_for );
	}
}
