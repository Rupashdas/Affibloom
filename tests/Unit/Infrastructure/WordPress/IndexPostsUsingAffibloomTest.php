<?php
namespace Affibloom\Tests\Unit\Infrastructure\WordPress;

use Affibloom\Infrastructure\WordPress\IndexPostsUsingAffibloom;
use Affibloom\Tests\Unit\TestCase;

/**
 * Phase A, Task AG19: the posts that use Affibloom, read from the link index.
 */
final class IndexPostsUsingAffibloomTest extends TestCase {

	/** @var mixed */
	private $saved_wpdb;

	protected function setUp(): void {
		parent::setUp();
		$this->saved_wpdb = $GLOBALS['wpdb'] ?? null;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->saved_wpdb;
		parent::tearDown();
	}

	/**
	 * Installs a fake $wpdb that answers the given host IDs and total, and records every prepared query.
	 *
	 * @param list<string> $ids   What the SELECT DISTINCT answers.
	 * @param int          $total What the COUNT answers.
	 */
	private static function wpdb( array $ids, int $total ): object {
		$wpdb            = new class( $ids, $total ) {
			public string $prefix = 'wp_';
			/** @var list<array{string, list<mixed>}> */
			public array $prepared = array();
			/** @var list<string> */
			public array $ran = array();
			public function __construct( public array $ids, public int $total ) {}
			public function esc_like( string $text ): string {
				return addcslashes( $text, '_%\\' );
			}
			public function prepare( string $query, ...$args ): string {
				// As wpdb does: one array argument holds all the values.
				$args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
				$this->prepared[] = array( $query, $args );
				$left             = $args;

				return (string) preg_replace_callback(
					'/%[isd]/',
					static function ( array $m ) use ( &$left ): string {
						$value = array_shift( $left );
						return match ( $m[0] ) {
							'%i'    => '`' . $value . '`',
							'%d'    => (string) (int) $value,
							default => "'" . $value . "'",
						};
					},
					$query
				);
			}
			public function get_col( string $query ): array {
				$this->ran[] = $query;
				return $this->ids;
			}
			public function get_var( string $query ): string {
				$this->ran[] = $query;
				return (string) $this->total;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;

		return $wpdb;
	}

	public function test_first_asks_for_the_newest_hosts(): void {
		$wpdb = self::wpdb( array( '9', '7', '3' ), 12 );

		$found = ( new IndexPostsUsingAffibloom() )->first( 3 );

		$this->assertSame(
			array(
				'ids'   => array( 9, 7, 3 ),
				'total' => 12,
			),
			$found
		);
		$this->assertStringContainsString( 'SELECT DISTINCT host_id FROM `wp_', $wpdb->ran[0] );
		$this->assertStringContainsString( 'ORDER BY host_id DESC LIMIT 3', $wpdb->ran[0] );
		$this->assertStringContainsString( "display_ref LIKE 'group:%'", $wpdb->ran[0] );
		$this->assertStringContainsString( "display_ref LIKE 'table:%'", $wpdb->ran[0] );
		$this->assertStringContainsString( 'SELECT COUNT(DISTINCT host_id)', $wpdb->ran[1] );
	}

	public function test_a_page_skips_the_posts_before_it_with_prepared_numbers(): void {
		$wpdb = self::wpdb( array( '5' ), 7 );

		$found = ( new IndexPostsUsingAffibloom() )->page( 10, 5 );

		$this->assertSame(
			array(
				'ids'   => array( 5 ),
				'total' => 7,
			),
			$found
		);
		$this->assertStringContainsString( 'ORDER BY host_id DESC LIMIT %d OFFSET %d', $wpdb->prepared[0][0] );
		$this->assertSame( array( 5, 10 ), array_slice( $wpdb->prepared[0][1], -2 ) );
		$this->assertStringContainsString( 'LIMIT 5 OFFSET 10', $wpdb->ran[0] );
	}

	public function test_a_negative_offset_and_a_zero_limit_are_clamped(): void {
		$wpdb = self::wpdb( array(), 0 );

		( new IndexPostsUsingAffibloom() )->page( -4, 0 );

		$this->assertStringContainsString( 'LIMIT 1 OFFSET 0', $wpdb->ran[0] );
	}

	public function test_hosts_the_user_may_not_read_are_left_out_of_the_list_and_the_total(): void {
		$wpdb = self::wpdb( array( '7' ), 1 );

		$found = ( new IndexPostsUsingAffibloom() )->page( 0, 5, array( 8, 9 ) );

		$this->assertSame( array( 7 ), $found['ids'] );
		foreach ( $wpdb->ran as $sql ) {
			$this->assertStringContainsString( "OR display_ref LIKE 'table:%' ) AND host_id NOT IN (8,9)", $sql );
		}
		$this->assertStringContainsString( 'LIMIT 5 OFFSET 0', $wpdb->ran[0] );
	}

	public function test_with_no_hidden_hosts_only_the_id_no_post_has_is_left_out(): void {
		$wpdb = self::wpdb( array(), 0 );

		( new IndexPostsUsingAffibloom() )->page( 0, 5 );

		foreach ( $wpdb->ran as $sql ) {
			$this->assertStringContainsString( 'AND host_id NOT IN (0)', $sql );
		}
	}
}
