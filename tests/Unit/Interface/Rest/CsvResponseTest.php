<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Interface\Rest\CsvResponse;
use Affibloom\Tests\Unit\TestCase;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG18: how a CSV answer is written, pinned before the row writer moved into CsvBuilder. The answer is
 * JSON `{filename, csv}`; the browser makes the file.
 */
final class CsvResponseTest extends TestCase {

	public function test_quoting(): void {
		$rows = array(
			array( 'plain', 'a,b', 'say "hi"', 'two words', "tab\there", "line\nbreak", '' ),
		);

		$body = CsvResponse::of( $rows, 'x.csv' )->get_data()['csv'];

		$this->assertSame( "plain,\"a,b\",\"say \"\"hi\"\"\",\"two words\",\"tab\there\",\"line\nbreak\",\n", $body );
		$this->assertSame( array( array( 'plain', 'a,b', 'say "hi"', 'two words', "tab\there", "line\nbreak", '' ) ), array( str_getcsv( rtrim( $body, "\n" ), ',', '"', '\\' ) ) );
	}

	public function test_every_row_ends_in_a_newline_and_none_is_added_for_no_rows(): void {
		$this->assertSame( "a\nb\n", CsvResponse::of( array( array( 'a' ), array( 'b' ) ), 'x.csv' )->get_data()['csv'] );
		$this->assertSame( '', CsvResponse::of( array(), 'x.csv' )->get_data()['csv'] );
	}

	public function test_the_exported_count_header(): void {
		$response = CsvResponse::of( array( array( 'h' ), array( 'a' ), array( 'b' ) ), 'file.csv' );

		$this->assertSame( '2', $response->get_headers()[ CsvResponse::COUNT_HEADER ] );
		$this->assertArrayNotHasKey( 'Content-Type', $response->get_headers() );
		$this->assertSame( 'file.csv', $response->get_data()['filename'] );
		$this->assertSame( CsvResponse::COUNT_HEADER, $response->get_headers()['Access-Control-Expose-Headers'] );
		$this->assertSame( '0', CsvResponse::of( array(), 'x.csv' )->get_headers()[ CsvResponse::COUNT_HEADER ] );
		$this->assertSame( '0', CsvResponse::of( array( array( 'h' ) ), 'x.csv' )->get_headers()[ CsvResponse::COUNT_HEADER ] );
	}
}
