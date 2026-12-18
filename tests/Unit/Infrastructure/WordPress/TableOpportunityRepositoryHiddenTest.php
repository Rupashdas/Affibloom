<?php
namespace Affibloom\Tests\Unit\Infrastructure\WordPress;

use Affibloom\Domain\Opportunity\ContentFilter;
use Affibloom\Domain\Opportunity\OpportunityQuery;
use Affibloom\Infrastructure\WordPress\TableOpportunityRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, fix round 1: the agent lists leave out the posts the acting user may not read, in the query itself, so the
 * rows, the totals, the search, the sort and the domain counts never see them.
 */
final class TableOpportunityRepositoryHiddenTest extends TestCase {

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
		$this->wpdb      = new class() {
			public string $prefix = 'wp_';
			public string $posts = 'wp_posts';
			public string $postmeta = 'wp_postmeta';
			public string $term_relationships = 'wp_term_relationships';
			public string $term_taxonomy = 'wp_term_taxonomy';
			/** @var list<string> */
			public array $ran = array();
			public function esc_like( string $text ): string {
				return addcslashes( $text, '_%\\' );
			}
			public function prepare( string $query, ...$args ): string {
				if ( 1 === count( $args ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				return (string) preg_replace_callback(
					'/%[isd]/',
					static function ( array $m ) use ( &$args ): string {
						$value = array_shift( $args );
						return match ( $m[0] ) {
							'%i'    => '`' . $value . '`',
							'%d'    => (string) (int) $value,
							default => "'" . $value . "'",
						};
					},
					$query
				);
			}
			public function get_var( string $query ): string {
				$this->ran[] = $query;
				return '1';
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
		parent::tearDown();
	}

	/** @return array<string, array{string, string}> The list, and the kind it is read for. */
	public static function lists(): array {
		return array(
			'links'        => array( 'links', OpportunityQuery::LINKS ),
			'domains'      => array( 'domains', OpportunityQuery::DOMAINS ),
			'domain_links' => array( 'domain_links', OpportunityQuery::DOMAIN_LINKS ),
			'post_links'   => array( 'post_links', OpportunityQuery::POST_LINKS ),
			'content'      => array( 'content', OpportunityQuery::CONTENT ),
		);
	}

	private function read( string $method, string $kind, array $hidden ): void {
		$repository = new TableOpportunityRepository();
		$query      = new OpportunityQuery( 'secret', '', '', 1, 0, $kind, $hidden );
		match ( $method ) {
			'domain_links' => $repository->domain_links( 'shop.test', $query ),
			'post_links'   => $repository->post_links( 0, $query ),
			'content'      => $repository->content( $query, new ContentFilter(), '2026-01-01' ),
			default        => $repository->$method( $query ),
		};
	}

	/**
	 * @dataProvider lists
	 */
	public function test_hidden_hosts_are_left_out_of_the_total_and_of_the_rows( string $method, string $kind ): void {
		$this->read( $method, $kind, array( 8, 9 ) );

		$this->assertGreaterThanOrEqual( 2, count( $this->wpdb->ran ), 'The total and the rows are both read.' );
		foreach ( $this->wpdb->ran as $sql ) {
			$this->assertStringContainsString( 'l.host_id NOT IN (8,9)', $sql, $method );
		}
	}

	/**
	 * @dataProvider lists
	 */
	public function test_with_nothing_hidden_the_queries_are_the_ones_the_screen_always_ran( string $method, string $kind ): void {
		$this->read( $method, $kind, array() );

		$this->assertNotEmpty( $this->wpdb->ran );
		foreach ( $this->wpdb->ran as $sql ) {
			$this->assertStringNotContainsString( 'host_id NOT IN', $sql, $method );
		}
	}

	/** @return array<string, array{string}> */
	public static function exports(): array {
		return array(
			'the count' => array( 'export_count' ),
			'the posts' => array( 'export_posts' ),
		);
	}

	/**
	 * @dataProvider exports
	 */
	public function test_the_export_leaves_hidden_hosts_out_too( string $method ): void {
		$query = new OpportunityQuery( 'secret', '', '', 1, 0, OpportunityQuery::CONTENT, array( 8, 9 ) );
		( new TableOpportunityRepository() )->$method( $query, new ContentFilter(), '2026-01-01' );

		$this->assertCount( 1, $this->wpdb->ran );
		$this->assertStringContainsString( "h.post_status = 'publish' AND l.host_id NOT IN (8,9)", $this->wpdb->ran[0] );
	}

	/**
	 * @dataProvider exports
	 */
	public function test_the_admin_export_with_nothing_hidden_runs_the_query_it_always_ran( string $method ): void {
		( new TableOpportunityRepository() )->$method( new OpportunityQuery( 'secret', '', '', 1, 0, OpportunityQuery::CONTENT ), new ContentFilter(), '2026-01-01' );

		$this->assertStringNotContainsString( 'host_id NOT IN', $this->wpdb->ran[0] );
		$this->assertStringContainsString( "WHERE h.post_status = 'publish'\n", $this->wpdb->ran[0] );
	}
}
