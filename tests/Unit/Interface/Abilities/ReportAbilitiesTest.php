<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Shell\JobStatus;
use Affibloom\Domain\Opportunity\OpportunityRepository;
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
 * Phase A, Task AG10: get-dashboard-summary.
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

	private function ability(): Ability {
		$query = $this->kit->query();
		foreach ( ( new ReportAbilities( static fn() => $query, static fn(): int => 1797588000 ) )->abilities() as $ability ) {
			if ( 'affibloom/get-dashboard-summary' === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( 'get-dashboard-summary' );
	}

	private function run_ability( ?array $input = array() ): mixed {
		$agents = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};

		return ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $this->ability() )( $input );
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
		$this->assertSame( array(), CatalogRules::problems( array( $ability ) ) );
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

		$abilities = ( new ReportAbilities( $fail, $fail ) )->abilities();

		$this->assertCount( 1, $abilities );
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
}
