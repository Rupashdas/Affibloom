<?php
/**
 * The Dashboard list's own SQL: every sort and filter variant.
 *
 * @package Affibloom
 */

namespace Affibloom\Tests\Unit\Infrastructure\WordPress;

use Affibloom\Domain\LinkHealth\AlertListing;
use Affibloom\Domain\Product\ListOrder;
use Affibloom\Domain\Product\Placement;
use Affibloom\Domain\Product\SearchTerm;
use Affibloom\Infrastructure\WordPress\PostTypeProductRepository;
use Affibloom\Infrastructure\WordPress\TableAmazonProductRepository;
use Affibloom\Infrastructure\WordPress\TableOpportunityRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use DateTimeImmutable;
use Mockery;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The ORDER BY, WHERE and JOIN the Dashboard list adds to WordPress's query: each is one prepare() call with every
 * identifier and value bound, and the sorts and filters ask for what they did before.
 */
final class PostTypeProductRepositoryQueriesTest extends TestCase {

	/** @var mixed */
	private $saved_wpdb;

	/** @var object */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();
		$this->saved_wpdb = $GLOBALS['wpdb'] ?? null;
		if ( ! defined( 'ARRAY_A' ) ) {
			define( 'ARRAY_A', 'ARRAY_A' );
		}
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		self::forget_opportunities();
		$this->wpdb      = new class() {
			public string $prefix = 'wp_';
			public string $posts = 'wp_posts';
			public string $postmeta = 'wp_postmeta';
			public string $term_relationships = 'wp_term_relationships';
			public string $term_taxonomy = 'wp_term_taxonomy';
			/** @var list<string> */
			public array $ran = array();
			/** @var list<string> */
			public array $col = array();
			public function esc_like( string $text ): string {
				return addcslashes( $text, '_%\\' );
			}
			public function prepare( string $query, mixed ...$args ): string {
				if ( 1 === count( $args ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				$sql = (string) preg_replace_callback(
					'/%[isd]/',
					static function ( array $m ) use ( &$args ): string {
						if ( array() === $args ) {
							throw new \LogicException( 'Fewer values than placeholders.' );
						}
						$value = array_shift( $args );
						return match ( $m[0] ) {
							'%i'    => '`' . $value . '`',
							'%d'    => (string) (int) $value,
							default => "'" . $value . "'",
						};
					},
					$query
				);
				if ( array() !== $args ) {
					throw new \LogicException( 'More values than placeholders.' );
				}
				return $sql;
			}
			public function get_col( string $query ): array {
				$this->ran[] = $query;
				return $this->col;
			}
			public function get_results( string $query, $output = null ): array {
				$this->ran[] = $query;
				return array();
			}
		};
		$GLOBALS['wpdb'] = $this->wpdb;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->saved_wpdb;
		self::forget_opportunities();
		parent::tearDown();
	}

	private static function forget_opportunities(): void {
		( new ReflectionProperty( TableOpportunityRepository::class, 'with_opportunities' ) )->setValue( null, null );
	}

	/** @param array<string, mixed> $vars */
	private static function query( array $vars ): \WP_Query {
		$query = Mockery::mock( 'WP_Query' );
		$query->shouldReceive( 'get' )->andReturnUsing( static fn( string $name ) => $vars[ $name ] ?? '' );

		return $query;
	}

	private static function squash( string $sql ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', $sql ) );
	}

	/** @return array<string, array{string, string, string, list<string>}> */
	public static function sorts(): array {
		$locations     = array( '( ( SELECT COUNT(*) FROM `wp_affibloom_link_locations` AS afc_t', 'afc_g.display_ref = CONCAT(\'group:\', afc_tt.term_id)', 'afc_tt.taxonomy = \'affibloom_group\'' );
		$clicks        = array( 'COALESCE(SUM(afk.clicks), 0) FROM `wp_affibloom_clicks` AS afk WHERE afk.product_id = `wp_posts`.ID AND afk.day >= \'' );
		$opportunities = array( 'COALESCE( ( SELECT afo.posts FROM', 'l.domain NOT IN (\'site.test\',', 'WHERE afo.product = `wp_posts`.ID ), 0 )' );

		return array(
			'locations ascending'      => array( ListOrder::LOCATIONS, ListOrder::ASC, '1 * ', $locations ),
			'locations descending'     => array( ListOrder::LOCATIONS, ListOrder::DESC, '-1 * ', $locations ),
			'clicks ascending'         => array( ListOrder::CLICKS, ListOrder::ASC, '1 * ', $clicks ),
			'clicks descending'        => array( ListOrder::CLICKS, ListOrder::DESC, '-1 * ', $clicks ),
			'opportunities ascending'  => array( ListOrder::OPPORTUNITY_COUNT, ListOrder::ASC, '1 * ', $opportunities ),
			'opportunities descending' => array( ListOrder::OPPORTUNITY_COUNT, ListOrder::DESC, '-1 * ', $opportunities ),
		);
	}

	/**
	 * @dataProvider sorts
	 *
	 * @param list<string> $parts
	 */
	public function test_each_header_sort_orders_by_its_value_in_its_direction_then_the_highest_id( string $column, string $direction, string $sign, array $parts ): void {
		$sql = self::squash( PostTypeProductRepository::column_orderby( 'default', self::query( array( 'affibloom_order' => new ListOrder( $column, $direction ) ) ) ) );

		$this->assertStringStartsWith( $sign, $sql );
		$this->assertStringEndsWith( ' ASC, `wp_posts`.ID DESC', $sql );
		foreach ( $parts as $part ) {
			$this->assertStringContainsString( $part, $sql );
		}
	}

	public function test_the_count_query_and_the_default_order_are_left_alone(): void {
		$count = self::query(
			array(
				'affibloom_order'      => new ListOrder( ListOrder::CLICKS, ListOrder::ASC ),
				'affibloom_count_only' => true,
			)
		);

		$this->assertSame( 'default', PostTypeProductRepository::column_orderby( 'default', $count ) );
		$this->assertSame( 'default', PostTypeProductRepository::column_orderby( 'default', self::query( array() ) ) );
	}

	/** @return array<string, array{Placement, string}> */
	public static function placements(): array {
		return array(
			'used'     => array( Placement::InContent, ') ) = 1' ),
			'not used' => array( Placement::NotInContent, ') ) = 0' ),
		);
	}

	/**
	 * @dataProvider placements
	 */
	public function test_the_placements_filter_asks_whether_the_product_is_used( Placement $placement, string $end ): void {
		$sql = self::squash( PostTypeProductRepository::placement_where( ' AND 1=1', self::query( array( 'affibloom_placement' => $placement ) ) ) );

		$this->assertStringStartsWith( 'AND 1=1 AND ( EXISTS ( SELECT 1 FROM `wp_affibloom_link_locations` AS afl_t WHERE afl_t.assigned_product_id = `wp_posts`.ID )', $sql );
		$this->assertStringContainsString( 'afl_u.product_id = `wp_posts`.ID AND afl_u.assigned_product_id = 0', $sql );
		$this->assertStringContainsString( 'afl_tr.object_id = `wp_posts`.ID', $sql );
		$this->assertStringEndsWith( $end, $sql );
	}

	public function test_no_placement_filter_leaves_the_where(): void {
		$this->assertSame( ' AND 1=1', PostTypeProductRepository::placement_where( ' AND 1=1', self::query( array( 'affibloom_placement' => Placement::Any ) ) ) );
	}

	/** @return array<string, string> */
	private function alerts( string $order, string $tab, bool $count = false ): array {
		$method = new ReflectionMethod( PostTypeProductRepository::class, 'alert_clauses' );
		$filter = $method->invoke( null, new AlertListing( $order, $tab, new DateTimeImmutable( '2026-01-02 03:04:05 UTC' ) ) );

		return array_map(
			array( self::class, 'squash' ),
			$filter(
				array(
					'join'    => '',
					'where'   => '',
					'orderby' => 'default',
				),
				self::query(
					array(
						'affibloom_alerts'     => true,
						'affibloom_count_only' => $count,
					)
				)
			)
		);
	}

	public function test_the_alert_tabs_narrow_the_list(): void {
		$join = 'LEFT JOIN `wp_affibloom_link_issues` afi ON afi.product_id = `wp_posts`.ID';

		$all = $this->alerts( '', '' );
		$this->assertSame( array( $join, '', 'default' ), array_values( $all ) );
		$this->assertSame( "AND afi.resolved = 0 AND afi.issue_type NOT IN ('', '000')", $this->alerts( '', AlertListing::BROKEN )['where'] );
		$this->assertSame( "AND afi.resolved = 0 AND afi.issue_type = '000' AND afi.detection_date <= '2026-01-02 03:04:05'", $this->alerts( '', AlertListing::OUT_OF_STOCK )['where'] );
	}

	public function test_the_opportunities_tab_lists_the_products_with_one(): void {
		$this->wpdb->col = array( '7', '9' );
		$this->assertSame( 'AND `wp_posts`.ID IN (7,9)', $this->alerts( '', AlertListing::OPPORTUNITIES )['where'] );
	}

	public function test_the_opportunities_tab_with_no_opportunity_lists_nothing(): void {
		$this->assertSame( 'AND 1 = 0', $this->alerts( '', AlertListing::OPPORTUNITIES )['where'] );
	}

	/** @return array<string, array{string, string}> */
	public static function directions(): array {
		return array(
			'ascending'  => array( AlertListing::ASC, 'asc' ),
			'descending' => array( AlertListing::DESC, 'desc' ),
		);
	}

	/**
	 * @dataProvider directions
	 */
	public function test_the_alert_sort_puts_no_date_last_then_the_date_in_the_direction_asked( string $order, string $token ): void {
		$sql = $this->alerts( $order, '' )['orderby'];

		$this->assertStringStartsWith( '( CASE WHEN afi.resolved = 0', $sql );
		$this->assertStringContainsString( 'END ) IS NULL ASC, CASE WHEN \'' . $token . '\' = \'asc\' THEN CASE', $sql );
		$this->assertStringContainsString( 'END END ASC, CASE WHEN \'' . $token . '\' = \'desc\' THEN CASE', $sql );
		$this->assertStringEndsWith( 'END END DESC, `wp_posts`.post_modified DESC, `wp_posts`.ID DESC', $sql );
		$this->assertSame( 'default', $this->alerts( $order, '', true )['orderby'], 'The count query keeps its order.' );
	}

	private function search( string $input ): string {
		$method = new ReflectionMethod( PostTypeProductRepository::class, 'search_filter' );
		$filter = $method->invoke( new PostTypeProductRepository() );

		return self::squash( $filter( '', self::query( array( 'affibloom_search' => SearchTerm::from_input( $input ) ) ) ) );
	}

	public function test_a_text_search_switches_the_number_and_asin_arms_off(): void {
		$sql = $this->search( 'red shoe' );

		$this->assertStringStartsWith( 'AND ( `wp_posts`.post_title LIKE \'%red%shoe%\' OR EXISTS', $sql );
		$this->assertStringContainsString( "affibloom_m.meta_value LIKE '%red%shoe%'", $sql );
		$this->assertStringContainsString( "affibloom_v.variant_key LIKE '%red%shoe%'", $sql );
		$this->assertStringContainsString( 'OR ( 0 > 0 AND `wp_posts`.ID = 0 ) OR ( 0 > 0 AND EXISTS', $sql );
		$this->assertStringContainsString( "OR ( '' <> '' AND EXISTS", $sql );
	}

	public function test_a_number_search_matches_the_product_and_the_variant_number(): void {
		$sql = $this->search( '42' );

		$this->assertStringContainsString( 'OR ( 42 > 0 AND `wp_posts`.ID = 42 )', $sql );
		$this->assertStringContainsString( 'affibloom_vid.id = 42', $sql );
		$this->assertStringContainsString( "OR ( '' <> '' AND EXISTS", $sql );
	}

	public function test_an_asin_search_matches_the_asin_exactly(): void {
		$sql = $this->search( 'b0abcd1234' );

		$this->assertStringContainsString( "OR ( 'B0ABCD1234' <> '' AND EXISTS", $sql );
		$this->assertStringContainsString( "affibloom_asin.meta_value = 'B0ABCD1234'", $sql );
		$this->assertStringContainsString( 'OR ( 0 > 0 AND `wp_posts`.ID = 0 )', $sql );
	}

	public function test_priming_amazon_rows_reads_the_asins_and_stores_in_two_flat_lists(): void {
		( new TableAmazonProductRepository() )->prime( array( array( 'B0PRIME0001', 'us' ), array( 'B0PRIME0002', 'uk' ), array( 'B0PRIME0001', 'uk' ) ) );

		$this->assertSame( array( "SELECT * FROM `wp_affibloom_amazon_products` WHERE asin IN ('B0PRIME0001','B0PRIME0002') AND country IN ('us','uk')" ), $this->wpdb->ran );
	}
}
