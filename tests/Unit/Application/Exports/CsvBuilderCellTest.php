<?php
namespace Affibloom\Tests\Unit\Application\Exports;

use Affibloom\Application\Exports\CsvBuilder;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG18: how one field becomes a CSV cell, and how cells become a row.
 */
final class CsvBuilderCellTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_json_encode' )->alias( static fn( $value ): string => (string) json_encode( $value ) );
	}

	public function test_a_switch_is_one_or_zero_and_nothing_is_empty(): void {
		$this->assertSame( '1', CsvBuilder::cell( true ) );
		$this->assertSame( '0', CsvBuilder::cell( false ) );
		$this->assertSame( '', CsvBuilder::cell( null ) );
		$this->assertSame( '0', CsvBuilder::cell( 0 ) );
		$this->assertSame( '12', CsvBuilder::cell( 12 ) );
	}

	public function test_a_list_is_json(): void {
		$this->assertSame( '[]', CsvBuilder::cell( array() ) );
		$this->assertSame(
			'[{"id":1,"name":"A"}]',
			CsvBuilder::cell(
				array(
					array(
						'id'   => 1,
						'name' => 'A',
					),
				)
			)
		);
	}

	public function test_a_cell_a_spreadsheet_would_run_is_guarded(): void {
		$this->assertSame( "\t=SUM(A1)", CsvBuilder::cell( '=SUM(A1)' ) );
	}

	public function test_a_row_quotes_what_needs_it_and_ends_in_a_newline(): void {
		$this->assertSame( "plain,\"a,b\",\"say \"\"hi\"\"\",\"two words\",\"line\nbreak\",\n", CsvBuilder::row( array( 'plain', 'a,b', 'say "hi"', 'two words', "line\nbreak", '' ) ) );
		$this->assertSame( "\"a;=b\"\n", CsvBuilder::row( array( 'a;=b' ) ) );
		$this->assertSame( "h1,h2\nx,y\n", CsvBuilder::csv( array( array( 'h1', 'h2' ), array( 'x', 'y' ) ) ) );
		$this->assertSame( '', CsvBuilder::csv( array() ) );
	}
}
