<?php
namespace Affibloom\Tests\Unit\Infrastructure\WordPress;

use Affibloom\Infrastructure\WordPress\NonPublicHosts;
use Affibloom\Infrastructure\WordPress\TableLinkLocationRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, fix round 1: the posts in the link index whose status is not a public one.
 */
final class NonPublicHostsTest extends TestCase {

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

	public function test_it_asks_the_index_for_hosts_whose_status_is_not_public(): void {
		Functions\expect( 'get_post_stati' )->once()->with( array( 'public' => true ) )->andReturn( array( 'publish' => 'publish', 'future-public' => 'future-public' ) );
		$wpdb            = new class() {
			public string $prefix = 'wp_';
			public string $posts  = 'wp_posts';
			/** @var list<string> */
			public array $ran = array();
			public function prepare( string $query, ...$args ): string {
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
			public function get_col( string $query ): array {
				$this->ran[] = $query;
				return array( '9', '4' );
			}
		};
		$GLOBALS['wpdb'] = $wpdb;

		$this->assertSame( array( 9, 4 ), ( new NonPublicHosts() )->ids( 50 ) );
		$this->assertStringContainsString( "h.post_status NOT IN ('publish','future-public')", $wpdb->ran[0] );
		$this->assertStringContainsString( 'LIMIT 50', $wpdb->ran[0] );
		$this->assertStringContainsString( '`wp_' . TableLinkLocationRepository::TABLE . '`', $wpdb->ran[0] );
	}
}
