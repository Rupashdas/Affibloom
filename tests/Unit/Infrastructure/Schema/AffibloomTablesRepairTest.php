<?php
namespace Affibloom\Tests\Unit\Infrastructure\Schema;

use Affibloom\Domain\Schema\Tables;
use Affibloom\Infrastructure\Schema\AffibloomTables;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG51: AffibloomTables as the Tables port: dbDelta for every table in order, a table that cannot be made
 * reported as an error while the rest still run, and a table is never dropped.
 */
final class AffibloomTablesRepairTest extends TestCase {

	/** @var mixed */
	private $saved_wpdb;

	/** @var list<string> Every statement dbDelta was given. */
	private array $statements = array();

	/** @var list<string> Tables missing from the fake database even after dbDelta. */
	public array $missing = array();

	protected function setUp(): void {
		parent::setUp();
		$this->saved_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->statements = array();
		$this->missing    = array();
		Functions\when( 'dbDelta' )->alias(
			function ( string $sql ): array {
				$this->statements[] = $sql;
				// What a failing dbDelta leaves in wpdb; the next query clears it, as real wpdb::query() does.
				$GLOBALS['wpdb']->last_error = 'Disk full';

				return array();
			}
		);
		$GLOBALS['wpdb'] = new class( $this ) {
			public string $prefix     = 'wp_';
			public string $posts      = 'wp_posts';
			public string $last_error = '';
			/** @var list<string> */
			public array $queries = array();
			public function __construct( private AffibloomTablesRepairTest $test ) {}
			public function esc_like( string $text ): string {
				return addcslashes( $text, '_%\\' );
			}
			public function prepare( string $query, string ...$args ): string {
				return str_replace( '%s', "'" . str_replace( '\\', '', $args[0] ?? '' ) . "'", $query );
			}
			public function get_var( string $query ): ?string {
				$this->queries[] = $query;
				$this->last_error = '';
				if ( str_contains( $query, 'TABLE_COLLATION' ) ) {
					return 'utf8mb4_unicode_520_ci';
				}
				preg_match( "/SHOW TABLES LIKE '(.*)'/", $query, $match );

				return in_array( $match[1], $this->test->missing, true ) ? null : $match[1];
			}
		};
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->saved_wpdb;
		parent::tearDown();
	}

	public function test_it_is_the_tables_port(): void {
		$this->assertInstanceOf( Tables::class, new AffibloomTables() );
	}

	public function test_it_repairs_every_table_in_order_with_the_site_prefix(): void {
		$rows = ( new AffibloomTables() )->repair();

		$expected = array_map( static fn( $table ): string => 'wp_' . $table->name(), AffibloomTables::all() );
		$this->assertCount( 7, $rows );
		$this->assertSame( $expected, array_column( $rows, 'table' ) );
		$this->assertCount( 7, $this->statements );
		foreach ( $rows as $row ) {
			$this->assertSame( array(), $row['changes'] );
			$this->assertSame( '', $row['error'] );
		}
	}

	/** What this checks is the statement handed to dbDelta; what dbDelta itself runs from it is WordPress's. */
	public function test_it_only_creates_or_adds_and_never_drops(): void {
		( new AffibloomTables() )->repair();

		foreach ( $this->statements as $statement ) {
			$this->assertStringStartsWith( 'CREATE TABLE wp_affibloom_', $statement );
			$this->assertDoesNotMatchRegularExpression( '/\b(DROP|TRUNCATE|DELETE|ALTER)\b/i', $statement );
		}
	}

	public function test_a_table_that_cannot_be_made_is_an_error_and_the_others_still_run(): void {
		$second        = 'wp_' . AffibloomTables::all()[1]->name();
		$this->missing = array( $second );

		$rows = ( new AffibloomTables() )->repair();

		$this->assertCount( 7, $rows );
		$this->assertSame( "The table {$second} could not be created: Disk full", $rows[1]['error'] );
		$this->assertSame( array(), $rows[1]['changes'] );
		$this->assertSame( '', $rows[0]['error'] );
		$this->assertSame( '', $rows[6]['error'] );
		$this->assertCount( 7, $this->statements );
	}

	public function test_a_table_that_cannot_be_made_without_a_database_reason_still_says_so(): void {
		$first         = 'wp_' . AffibloomTables::all()[0]->name();
		$this->missing = array( $first );
		Functions\when( 'dbDelta' )->justReturn( array() );

		$rows = ( new AffibloomTables() )->repair();

		$this->assertSame( "The table {$first} could not be created.", $rows[0]['error'] );
	}
}
