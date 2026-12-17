<?php
namespace Affibloom\Tests\Unit\Infrastructure\Schema;

use Affibloom\Infrastructure\Schema\AffibloomTables;
use Affibloom\Infrastructure\Schema\Table;
use Affibloom\Tests\Unit\TestCase;

/**
 * Phase A, Task AG2: Table::exists() and AffibloomTables::exists() ask SHOW TABLES LIKE with the name escaped.
 */
final class TableExistsTest extends TestCase {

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
	 * Installs a fake $wpdb whose tables are the given names, matching LIKE as MySQL does (_ is one character).
	 *
	 * @param list<string> $tables The tables in the database.
	 * @return object The fake, with `queries` and `prepared`.
	 */
	private static function wpdb( array $tables ): object {
		$wpdb            = new class( $tables ) {
			public string $prefix = 'wp_';
			/** @var list<string> */
			public array $queries = array();
			/** @var list<string> */
			public array $escaped = array();
			public function __construct( public array $tables ) {}
			public function esc_like( string $text ): string {
				$this->escaped[] = $text;
				return addcslashes( $text, '_%\\' );
			}
			public function prepare( string $query, string $arg ): string {
				return str_replace( '%s', "'" . $arg . "'", $query );
			}
			public function get_var( string $query ): ?string {
				$this->queries[] = $query;
				if ( ! preg_match( "/^SHOW TABLES LIKE '(.*)'$/", $query, $m ) ) {
					return null;
				}
				$regex = '';
				$chars = str_split( $m[1] );
				for ( $i = 0; $i < count( $chars ); ++$i ) {
					if ( '\\' === $chars[ $i ] && isset( $chars[ $i + 1 ] ) ) {
						$regex .= preg_quote( $chars[ ++$i ], '/' );
					} elseif ( '_' === $chars[ $i ] ) {
						$regex .= '.';
					} elseif ( '%' === $chars[ $i ] ) {
						$regex .= '.*';
					} else {
						$regex .= preg_quote( $chars[ $i ], '/' );
					}
				}
				foreach ( $this->tables as $table ) {
					if ( preg_match( '/^' . $regex . '$/i', $table ) ) {
						return $table;
					}
				}
				return null;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;

		return $wpdb;
	}

	public function test_a_table_that_is_there_exists(): void {
		$wpdb = self::wpdb( array( 'wp_affibloom_x' ) );

		$this->assertTrue( ( new Table( 'affibloom_x', '' ) )->exists() );
		$this->assertStringStartsWith( 'SHOW TABLES LIKE', $wpdb->queries[0] );
	}

	public function test_the_underscore_wildcard_is_escaped(): void {
		$wpdb = self::wpdb( array( 'wp_affibloomXx' ) );

		$this->assertFalse( ( new Table( 'affibloom_x', '' ) )->exists() );
		$this->assertSame( array( 'wp_affibloom_x' ), $wpdb->escaped );
		$this->assertStringContainsString( 'wp\_affibloom\_x', $wpdb->queries[0] );
	}

	public function test_a_missing_table_does_not_exist(): void {
		self::wpdb( array() );

		$this->assertFalse( ( new Table( 'affibloom_x', '' ) )->exists() );
	}

	public function test_the_sites_prefix_is_used(): void {
		$wpdb         = self::wpdb( array( 'site2_affibloom_x' ) );
		$wpdb->prefix = 'site2_';

		$this->assertTrue( ( new Table( 'affibloom_x', '' ) )->exists() );
	}

	public function test_affibloom_tables_reports_each_table_by_name(): void {
		self::wpdb( array( 'wp_affibloom_clicks' ) );

		$exists = ( new AffibloomTables() )->exists();

		$this->assertSame( array_map( static fn( Table $t ): string => $t->name(), AffibloomTables::all() ), array_keys( $exists ) );
		$this->assertContainsOnly( 'bool', $exists );
		$this->assertSame( array( 'affibloom_clicks' ), array_keys( array_filter( $exists ) ) );
		$this->assertCount( count( AffibloomTables::all() ), $exists );
	}
}
