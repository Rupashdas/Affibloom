<?php
namespace Affibloom\Tests\Unit\Infrastructure\WordPress;

use Affibloom\Infrastructure\WordPress\TableDetectedLinkRepository;
use Affibloom\Tests\Unit\TestCase;

/**
 * The rows still without a product: one fixed query, its optional limits switched off by their values.
 */
final class TableDetectedLinkRepositoryTest extends TestCase {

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
		$this->wpdb      = new class() {
			public string $prefix     = 'wp_';
			public string $posts      = 'wp_posts';
			public string $last_error = '';
			/** @var list<string> */
			public array $ran = array();
			public function prepare( string $query, ...$args ): string {
				// As wpdb does: one array argument holds all the values.
				$args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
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

	public function test_with_nothing_skipped_and_no_upper_bound_neither_limits_the_rows(): void {
		( new TableDetectedLinkRepository() )->without_product( 10 );

		$this->assertStringContainsString( 'AND d.id NOT IN (0) AND d.id > 0 AND ( 0 = 0 OR d.id <= 0 ) ORDER BY d.id LIMIT 10', $this->wpdb->ran[0] );
	}

	public function test_skipped_rows_and_both_bounds_are_bound_in_order(): void {
		( new TableDetectedLinkRepository() )->without_product( 5, array( 7, 7, 9 ), 3, 40 );

		$this->assertStringContainsString( 'AND d.id NOT IN (7,9) AND d.id > 3 AND ( 40 = 0 OR d.id <= 40 ) ORDER BY d.id LIMIT 5', $this->wpdb->ran[0] );
	}
}
