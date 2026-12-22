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

	/** Registers post, page, an odd read-cap type and a type without meta caps. */
	private function post_types(): void {
		$type = static fn( string $read, bool $meta ): object => (object) array(
			'cap'          => (object) array( 'read' => $read ),
			'map_meta_cap' => $meta,
		);
		Functions\when( 'get_post_types' )->justReturn(
			array(
				'post'       => $type( 'read', true ),
				'page'       => $type( 'read', true ),
				'members'    => $type( 'read_members', true ),
				'no_meta'    => $type( 'read', false ),
			)
		);
	}

	private function db( array $col = array(), array $types = array() ): object {
		return new class( $col, $types ) {
			public string $prefix = 'wp_';
			public string $posts  = 'wp_posts';
			/** @var list<string> */
			public array $ran = array();
			public function __construct( private array $col, private array $types ) {}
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
			public function get_col( string $query ): array {
				$this->ran[] = $query;
				return str_contains( $query, 'SELECT DISTINCT h.post_type' ) ? $this->types : $this->col;
			}
		};
	}

	public function test_a_published_host_of_a_type_without_plain_read_rules_is_a_candidate_too(): void {
		Functions\when( 'get_post_stati' )->justReturn( array( 'publish' => 'publish' ) );
		$this->post_types();
		$GLOBALS['wpdb'] = $wpdb = $this->db( array( '5' ) );

		$this->assertSame( array( 5 ), ( new NonPublicHosts() )->ids( 10 ) );
		$this->assertStringContainsString( "( h.post_status NOT IN ('publish') OR 0 = 1 OR h.post_type NOT IN ('post','page') )", $wpdb->ran[0] );
		$this->assertStringContainsString( "AND ( 0 = 0 OR h.post_status = 'publish' )", $wpdb->ran[0] );
	}

	public function test_when_no_type_is_plain_every_host_is_a_candidate(): void {
		Functions\when( 'get_post_stati' )->justReturn( array( 'publish' => 'publish' ) );
		Functions\when( 'get_post_types' )->justReturn( array() );
		$GLOBALS['wpdb'] = $wpdb = $this->db();

		( new NonPublicHosts() )->ids( 10 );

		$this->assertStringContainsString( "( h.post_status NOT IN ('publish') OR 1 = 1 OR h.post_type NOT IN ('') )", $wpdb->ran[0] );
	}

	public function test_only_the_published_candidates_can_be_asked_for(): void {
		Functions\when( 'get_post_stati' )->justReturn( array( 'publish' => 'publish' ) );
		$this->post_types();
		$GLOBALS['wpdb'] = $wpdb = $this->db();

		( new NonPublicHosts() )->ids( 10, true );

		$this->assertStringContainsString( "AND ( 1 = 0 OR h.post_status = 'publish' )", $wpdb->ran[0] );
	}

	public function test_the_candidates_types_say_which_are_plain(): void {
		Functions\when( 'get_post_stati' )->justReturn( array( 'publish' => 'publish' ) );
		$this->post_types();
		$GLOBALS['wpdb'] = $wpdb = $this->db( array(), array( 'post', 'wprm_recipe', 'members' ) );

		$this->assertSame( array( 'post' => true, 'wprm_recipe' => false, 'members' => false ), ( new NonPublicHosts() )->types( true ) );
		$this->assertStringContainsString( "AND ( 1 = 0 OR h.post_status = 'publish' )", $wpdb->ran[0] );
		$this->assertStringContainsString( "h.post_type NOT IN ('post','page')", $wpdb->ran[0] );
	}

	public function test_it_asks_the_index_for_hosts_whose_status_is_not_public(): void {
		Functions\expect( 'get_post_stati' )->once()->with( array( 'public' => true ) )->andReturn( array( 'publish' => 'publish', 'future-public' => 'future-public' ) );
		$this->post_types();
		$wpdb            = new class() {
			public string $prefix = 'wp_';
			public string $posts  = 'wp_posts';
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
