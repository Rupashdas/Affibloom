<?php
namespace Affibloom\Tests\Unit\Infrastructure\WordPress;

use Affibloom\Infrastructure\WordPress\PostTypeProductRepository;
use Affibloom\Tests\Unit\TestCase;
use InvalidArgumentException;

/**
 * Phase A, Task AG47: count_flag_differing(), the read that apply-link-default-to-all's dry run and refusal answer with.
 * It counts the products set_flag_for_all would change, in one SELECT, and writes nothing.
 */
final class PostTypeProductRepositoryFlagCountTest extends TestCase {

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

	private static function wpdb( int $count ): object {
		$wpdb = new class( $count ) {
			public string $prefix   = 'wp_';
			public string $posts    = 'wp_posts';
			public string $postmeta = 'wp_postmeta';
			/** @var list<string> */
			public array $selected = array();
			/** @var list<string> */
			public array $written = array();
			public function __construct( private int $count ) {}
			public function prepare( string $query, ...$args ): string {
				$left = $args;

				return (string) preg_replace_callback( '/%s/', static function () use ( &$left ): string {
					return "'" . (string) array_shift( $left ) . "'";
				}, $query );
			}
			public function get_var( string $query ): string {
				$this->selected[] = $query;

				return (string) $this->count;
			}
			public function query( string $query ): int {
				$this->written[] = $query;

				return 0;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;

		return $wpdb;
	}

	public function test_it_counts_the_products_that_lack_the_value_in_one_select_and_writes_nothing(): void {
		$wpdb = self::wpdb( 7 );

		$count = ( new PostTypeProductRepository() )->count_flag_differing( 'nofollow', false );

		$this->assertSame( 7, $count );
		$this->assertSame( array(), $wpdb->written, 'No UPDATE or INSERT' );
		$this->assertCount( 1, $wpdb->selected );
		$sql = $wpdb->selected[0];
		$this->assertStringStartsWith( 'SELECT COUNT(*) FROM wp_posts AS p WHERE p.post_type = \'affibloom_product\'', $sql );
		// A product with no row for the key counts (set_flag_for_all inserts it), and so does one whose row holds the other value.
		$this->assertStringContainsString( 'NOT EXISTS', $sql );
		$this->assertStringContainsString( "m.meta_key = '_affibloom_nofollow' AND m.meta_value = '0'", $sql );
		$this->assertStringNotContainsString( 'post_status', $sql, 'Every status, as the write' );
	}

	public function test_the_value_asked_for_is_stored_as_one_or_zero(): void {
		$wpdb = self::wpdb( 0 );

		( new PostTypeProductRepository() )->count_flag_differing( 'cloak', true );

		$this->assertStringContainsString( "m.meta_key = '_affibloom_cloak' AND m.meta_value = '1'", $wpdb->selected[0] );
	}

	public function test_a_field_that_is_not_a_link_switch_is_refused_before_any_query(): void {
		$wpdb = self::wpdb( 3 );

		try {
			( new PostTypeProductRepository() )->count_flag_differing( 'name', true );
			$this->fail( 'Expected an InvalidArgumentException' );
		} catch ( InvalidArgumentException $e ) {
			$this->assertSame( 'Not a link switch.', $e->getMessage() );
		}
		$this->assertSame( array(), $wpdb->selected );
	}
}
