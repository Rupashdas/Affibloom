<?php
namespace Affibloom\Tests\Unit\Application\Dashboard;

use Affibloom\Application\Dashboard\DashboardFilters;
use Affibloom\Application\Shell\JobStatus;
use Affibloom\Domain\Group\Group;
use Affibloom\Domain\LinkHealth\AlertListing;
use Affibloom\Domain\Opportunity\OpportunityRepository;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductPage;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Domain\Shell\JobProgress;
use Affibloom\Tests\Unit\Fakes\DashboardKit;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG10: the Dashboard's list and summary, read for the screen, the route and the abilities.
 */
final class DashboardQueryTest extends TestCase {

	/** @var list<array<int, mixed>> Every page() call. */
	private array $asked = array();

	private DashboardKit $kit;

	private Product $product;

	protected function setUp(): void {
		parent::setUp();
		$store         = new InMemoryProductRepository();
		$this->product = $store->save( Product::draft( 'Boots', AffiliateUrl::from_string( 'https://www.example.com/boots' ), Settings::from_array( array() ) )->with( array( 'slug' => 'boots' ) ) );
		$products      = $this->createMock( ProductRepository::class );
		$products->method( 'page' )->willReturnCallback(
			function ( ...$args ): ProductPage {
				$this->asked[] = $args;
				return new ProductPage( array( $this->product ), 31, $args[2], $args[3] );
			}
		);
		$products->method( 'count' )->willReturn( 77 );
		$opportunities = $this->createMock( OpportunityRepository::class );
		$opportunities->method( 'counts_for' )->willReturnCallback( static fn( array $ids ): array => array_fill_keys( $ids, 2 ) );
		$this->kit                     = new DashboardKit( $products, $opportunities );
		$this->kit->groups->groups[5]  = new Group( 5, 'Shoes', 'shoes', '', 1 );
		$this->kit->groups->members[5] = array( (int) $this->product->id );
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
	}

	private function filters( array $raw = array() ): DashboardFilters {
		return $this->kit->query()->filters( $raw + array( 'per_page' => 10 ) );
	}

	public function test_filters_type_each_value_and_fall_back_for_anything_unknown(): void {
		$f = $this->filters(
			array(
				's'                => ' boots ',
				'link_type'        => 'sideways',
				'group'            => '4242',
				'post_id'          => '-7',
				'filter'           => 'broken-links',
				'orderby'          => 'clicks',
				'order'            => 'desc',
				'placements'       => 'nowhere',
				'comparison_table' => 'in_table',
				'paged'            => '0',
				'per_page'         => '25',
			)
		);

		$this->assertSame( 'boots', $f->term->text() );
		$this->assertSame( '', $f->link_kind->value );
		$this->assertSame( 0, $f->group, 'A group that is gone is all groups.' );
		$this->assertSame( 7, $f->post_id );
		$this->assertSame( 'broken-links', $f->tab );
		$this->assertSame( array( 'clicks', 'desc' ), array( $f->order->column, $f->order->direction ) );
		$this->assertSame( '', $f->placement->value );
		$this->assertSame( 'in_table', $f->tables->value );
		$this->assertSame( 1, $f->page );
		$this->assertSame( 25, $f->per_page );
	}

	public function test_a_missing_or_zero_page_size_is_the_default_one(): void {
		$this->assertSame( 10, $this->kit->query()->filters( array() )->per_page );
		$this->assertSame( 10, $this->filters( array( 'per_page' => 0 ) )->per_page );
		$this->assertSame( 25, $this->filters( array( 'per_page' => 25 ) )->per_page );
	}

	public function test_a_group_is_kept_while_it_exists_and_minus_one_means_none(): void {
		$this->assertSame( 5, $this->filters( array( 'group' => 5 ) )->group );
		$this->assertSame( -1, $this->filters( array( 'group' => -1 ) )->group );
		$this->assertSame( 0, $this->filters()->group );
	}

	public function test_the_opportunity_count_sort_is_downgraded_outside_its_tab(): void {
		$other = $this->filters(
			array(
				'orderby' => 'opportunity_count',
				'order'   => 'desc',
			)
		);
		$tab   = $this->filters(
			array(
				'orderby' => 'opportunity_count',
				'order'   => 'desc',
				'filter'  => 'opportunities',
			)
		);

		$this->assertTrue( $other->order->is_default() );
		$this->assertSame( 'opportunity_count', $other->asked->column );
		$this->assertSame( 'opportunity_count', $tab->order->column );
		$this->assertSame( $tab->asked, $tab->order );
		$this->assertTrue( $this->kit->query()->rows( $other, 1797588000 )->sort_downgraded );
		$this->assertFalse( $this->kit->query()->rows( $tab, 1797588000 )->sort_downgraded );
	}

	public function test_rows_carry_each_products_columns_and_the_lists_size(): void {
		$id                = (int) $this->product->id;
		$this->kit->clicks = array( $id => 4 );
		$f                 = $this->filters(
			array(
				'filter' => 'opportunities',
				'paged'  => 2,
			)
		);

		$rows = $this->kit->query()->rows( $f, 1797588000 );

		$this->assertSame( array( $id ), $rows->ids );
		$this->assertSame( 31, $rows->page->total );
		$this->assertSame( 'none', $rows->alerts_of[ $id ]->kind );
		$this->assertSame( array( 'Shoes' ), array_map( static fn( $group ): string => $group->name, $rows->groups_of[ $id ] ) );
		$this->assertSame( array( $id => 'https://site.test/boots/' ), $rows->links_of );
		$this->assertSame( array( $id => 0 ), $rows->locations );
		$this->assertTrue( $rows->known );
		$this->assertSame( array( $id => 4 ), $rows->clicks );
		$this->assertSame( array( $id => 2 ), $rows->opportunities );
		$this->assertSame( AlertListing::OPPORTUNITIES, $rows->listing->tab );
		$this->assertSame( 77, $rows->library );
		$this->assertSame( array( 'broken', 'out_of_stock', 'opportunities', 'warm_up', 'amazon_api' ), array_keys( $rows->counts ) );
		$list = $this->asked[0];
		$this->assertSame( array( 2, 10 ), array( $list[2], $list[3] ), 'The page and the size are the caller\'s, taken as given.' );
	}

	public function test_rows_write_no_per_page_choice(): void {
		foreach ( array( 'update_user_meta', 'get_user_meta', 'get_current_user_id' ) as $touched ) {
			Functions\expect( $touched )->never();
		}

		$this->kit->query()->rows( $this->filters( array( 'per_page' => 3 ) ), 1797588000 );

		$this->assertSame( 3, $this->asked[0][3] );
	}

	public function test_the_summary_counts_the_whole_library_unfiltered(): void {
		$this->kit->clicks_total = 41;

		$summary = $this->kit->query()->summary( 1797588000 );

		$this->assertSame( array( 'library', 'counts', 'clicks_30d', 'jobs' ), array_keys( $summary ) );
		$this->assertSame( 77, $summary['library'] );
		$this->assertSame( 41, $summary['clicks_30d'] );
		$this->assertSame( array(), $summary['jobs'] );
		$counts = array_values( array_filter( $this->asked, static fn( array $call ): bool => 0 === $call[3] ) );
		$this->assertSame( array( 'broken-links', 'out-of-stock', 'opportunities' ), array_map( static fn( array $call ): string => $call[6]->tab, $counts ) );
		foreach ( $counts as $call ) {
			$this->assertSame( '', $call[0]->text() );
			$this->assertSame( array( '', 0, 0, '', '' ), array( $call[1]->value, $call[4], $call[5], $call[7]->value, $call[9]->value ) );
		}
	}

	public function test_the_summary_reads_the_jobs_stored_state_and_nothing_else(): void {
		foreach ( array( 'update_option', 'set_transient', 'wp_schedule_single_event', 'spawn_cron', 'wp_remote_get' ) as $writer ) {
			Functions\expect( $writer )->never();
		}
		$this->kit->running[] = new class() implements JobStatus {
			public function progress(): ?JobProgress {
				return new JobProgress( 'Scan all links', 2, 8 );
			}
		};
		$this->kit->running[] = new class() implements JobStatus {
			public function progress(): ?JobProgress {
				return null;
			}
		};

		$summary = $this->kit->query()->summary( 1797588000 );

		$this->assertSame(
			array(
				array(
					'name'  => 'Scan all links',
					'done'  => 2,
					'total' => 8,
					'line'  => 'Scan all links (2/8)',
				),
			),
			$summary['jobs']
		);
		$this->assertSame( array(), $this->kit->query( false )->summary( 1797588000 )['jobs'], 'No job board, no jobs.' );
	}

	public function test_rows_hand_every_filter_to_the_list_and_to_the_tabs_counts(): void {
		$f = $this->filters(
			array(
				's'                => 'boots',
				'link_type'        => 'amazon',
				'group'            => 5,
				'post_id'          => 9,
				'placements'       => 'has_placements',
				'comparison_table' => 'in_table',
			)
		);

		$this->kit->query()->rows( $f, 1797588000 );

		$list = $this->asked[0];
		$this->assertSame( array( 'boots', 'amazon', 5, 9, 'has_placements', 'in_table' ), array( $list[0]->text(), $list[1]->value, $list[4], $list[5], $list[7]->value, $list[9]->value ), 'The list is filtered by all of them.' );
		$counts = array_values( array_filter( $this->asked, static fn( array $call ): bool => 0 === $call[3] ) );
		$this->assertNotSame( array(), $counts, 'The tabs\' counts were read.' );
		foreach ( $counts as $call ) {
			$this->assertSame( array( 'boots', 'amazon', 5, 9, 'has_placements', 'in_table' ), array( $call[0]->text(), $call[1]->value, $call[4], $call[5], $call[7]->value, $call[9]->value ), 'The counts follow the search and the filters.' );
		}
	}
}
