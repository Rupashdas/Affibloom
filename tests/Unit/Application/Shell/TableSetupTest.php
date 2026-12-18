<?php
namespace Affibloom\Tests\Unit\Application\Shell;

use Affibloom\Application\Shell\TableSetup;
use Affibloom\Domain\Schema\Tables;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG51: what the table repair answers for each table, over a fake of the Tables port.
 */
final class TableSetupTest extends TestCase {

	/**
	 * A port that answers these rows and counts how often it was asked.
	 *
	 * @param list<array{table: string, changes: list<string>, error: string}> $rows What each table's repair did.
	 */
	private static function tables( array $rows, int &$asked = 0 ): Tables {
		return new class( $rows, $asked ) implements Tables {
			/** @param list<array{table: string, changes: list<string>, error: string}> $rows */
			public function __construct( private array $rows, private int &$asked ) {}
			public function repair(): array {
				++$this->asked;

				return $this->rows;
			}
		};
	}

	public function test_a_table_that_needed_nothing_is_unchanged_with_no_lines(): void {
		$rows = ( new TableSetup( self::tables( array( array( 'table' => 'wp_affibloom_clicks', 'changes' => array(), 'error' => '' ) ) ) ) )->repair();

		$this->assertSame( array( array( 'table' => 'wp_affibloom_clicks', 'result' => 'unchanged', 'lines' => array() ) ), $rows );
	}

	public function test_a_table_dbdelta_changed_is_changed_with_its_lines(): void {
		$rows = ( new TableSetup( self::tables( array( array( 'table' => 'wp_affibloom_variants', 'changes' => array( 'Created table wp_affibloom_variants' ), 'error' => '' ) ) ) ) )->repair();

		$this->assertSame( array( array( 'table' => 'wp_affibloom_variants', 'result' => 'changed', 'lines' => array( 'Created table wp_affibloom_variants' ) ) ), $rows );
	}

	public function test_a_table_that_could_not_be_made_is_failed_with_the_reason_as_its_one_line(): void {
		$rows = ( new TableSetup( self::tables( array( array( 'table' => 'wp_affibloom_x', 'changes' => array(), 'error' => 'The table wp_affibloom_x could not be created: Disk full' ) ) ) ) )->repair();

		$this->assertSame( array( array( 'table' => 'wp_affibloom_x', 'result' => 'failed', 'lines' => array( 'The table wp_affibloom_x could not be created: Disk full' ) ) ), $rows );
	}

	public function test_there_is_one_row_per_table_in_the_ports_order_and_the_port_is_asked_once(): void {
		$asked = 0;
		$rows  = ( new TableSetup(
			self::tables(
				array(
					array( 'table' => 'wp_b', 'changes' => array(), 'error' => '' ),
					array( 'table' => 'wp_a', 'changes' => array( 'x' ), 'error' => '' ),
					array( 'table' => 'wp_c', 'changes' => array(), 'error' => 'boom' ),
				),
				$asked
			)
		) )->repair();

		$this->assertSame( array( 'wp_b', 'wp_a', 'wp_c' ), array_column( $rows, 'table' ) );
		$this->assertSame( array( 'unchanged', 'changed', 'failed' ), array_column( $rows, 'result' ) );
		$this->assertSame( 1, $asked );
	}

	public function test_a_site_with_no_tables_answers_no_rows(): void {
		$this->assertSame( array(), ( new TableSetup( self::tables( array() ) ) )->repair() );
	}
}
