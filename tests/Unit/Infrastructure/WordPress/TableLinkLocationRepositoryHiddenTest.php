<?php
namespace Affibloom\Tests\Unit\Infrastructure\WordPress;

use Affibloom\Domain\Table\TableRepository;
use Affibloom\Infrastructure\WordPress\TableLinkLocationRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, part 2 final fix: list-product-locations leaves the hosts the acting user may not read out of the query, so
 * the search, the sort and the total never see them; the admin and REST path passes none, so only the ID 0 is left out.
 */
final class TableLinkLocationRepositoryHiddenTest extends TestCase {

	/** SHA-256 of the three queries joined by "\n--\n", captured before the exclusion was added. */
	private const GOLDEN = '4eeff496a44f8c8aee8769f59ef75afa00cb2b75f378d4fbf0fafdbf6db1f79b';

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
		Functions\when( 'wp_get_object_terms' )->justReturn( array( 3 ) );
		$this->wpdb      = new class() {
			public string $prefix = 'wp_';
			public string $posts = 'wp_posts';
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
				return str_contains( $query, 'GROUP BY' ) ? array( array( 'host_id' => 7, 'post_title' => 'Boots', 'post_status' => 'publish', 'host_url' => 'https://site.test/boots/' ) ) : array();
			}
		};
		$GLOBALS['wpdb'] = $this->wpdb;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->saved_wpdb;
		parent::tearDown();
	}

	/**
	 * @param list<int>|null $hidden The hosts to leave out; null calls the method as the admin and REST path always did.
	 * @return list<string> The queries it ran.
	 */
	private function run_queries( ?array $hidden ): array {
		$tables = $this->createMock( TableRepository::class );
		$tables->method( 'containing' )->willReturn( array() );
		$repository = new TableLinkLocationRepository( $tables );
		if ( null === $hidden ) {
			$repository->product_locations( 5, 'boots', 'asc', 2, 10 );
		} else {
			$repository->product_locations( 5, 'boots', 'asc', 2, 10, $hidden );
		}

		return $this->wpdb->ran;
	}

	public function test_no_exclusion_runs_exactly_the_sql_the_admin_screen_always_ran(): void {
		$before = $this->run_queries( null );
		$this->wpdb->ran = array();
		$none   = $this->run_queries( array() );

		$this->assertCount( 3, $before );
		$this->assertSame( $before, $none );
		foreach ( $none as $sql ) {
			$this->assertStringContainsString( ' AND l.host_id NOT IN (0)', $sql );
		}
		// Without that test, which leaves nothing out, the SQL is as it ran before the exclusion existed: byte for byte.
		$this->assertSame( self::GOLDEN, hash( 'sha256', str_replace( ' AND l.host_id NOT IN (0)', '', implode( "\n--\n", $none ) ) ) );
	}

	public function test_hidden_hosts_are_left_out_of_the_total_the_page_and_the_rows(): void {
		$ran = $this->run_queries( array( 8, 9 ) );

		$this->assertCount( 3, $ran );
		foreach ( $ran as $sql ) {
			$this->assertStringContainsString( 'AND l.host_id NOT IN (8,9)', $sql );
		}
	}
}
