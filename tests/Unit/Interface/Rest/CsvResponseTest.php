<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Interface\Rest\CsvResponse;
use Affibloom\Tests\Unit\TestCase;
use WP_REST_Response;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG18: how a CSV answer is written and sent, pinned before the row writer moved into CsvBuilder.
 */
final class CsvResponseTest extends TestCase {

	public function test_quoting(): void {
		$rows = array(
			array( 'plain', 'a,b', 'say "hi"', 'two words', "tab\there", "line\nbreak", '' ),
		);

		$body = (string) CsvResponse::of( $rows, 'x.csv' )->get_data();

		$this->assertSame( "plain,\"a,b\",\"say \"\"hi\"\"\",\"two words\",\"tab\there\",\"line\nbreak\",\n", $body );
		$this->assertSame( array( array( 'plain', 'a,b', 'say "hi"', 'two words', "tab\there", "line\nbreak", '' ) ), array( str_getcsv( rtrim( $body, "\n" ), ',', '"', '\\' ) ) );
	}

	public function test_every_row_ends_in_a_newline_and_none_is_added_for_no_rows(): void {
		$this->assertSame( "a\nb\n", CsvResponse::of( array( array( 'a' ), array( 'b' ) ), 'x.csv' )->get_data() );
		$this->assertSame( '', CsvResponse::of( array(), 'x.csv' )->get_data() );
	}

	public function test_the_exported_count_header(): void {
		$response = CsvResponse::of( array( array( 'h' ), array( 'a' ), array( 'b' ) ), 'file.csv' );

		$this->assertSame( '2', $response->get_headers()[ CsvResponse::COUNT_HEADER ] );
		$this->assertSame( 'text/csv; charset=utf-8', $response->get_headers()['Content-Type'] );
		$this->assertSame( 'attachment; filename="file.csv"', $response->get_headers()['Content-Disposition'] );
		$this->assertSame( CsvResponse::COUNT_HEADER, $response->get_headers()['Access-Control-Expose-Headers'] );
		$this->assertSame( '0', CsvResponse::of( array(), 'x.csv' )->get_headers()[ CsvResponse::COUNT_HEADER ] );
		$this->assertSame( '0', CsvResponse::of( array( array( 'h' ) ), 'x.csv' )->get_headers()[ CsvResponse::COUNT_HEADER ] );
	}

	public function test_a_csv_answer_is_sent_as_it_is_and_any_other_is_left_alone(): void {
		$csv = CsvResponse::of( array( array( 'a,b' ) ), 'x.csv' );
		ob_start();
		$served = CsvResponse::serve( false, $csv, null, null );
		$out    = (string) ob_get_clean();

		$this->assertTrue( $served );
		$this->assertSame( "\"a,b\"\n", $out );

		$json = new WP_REST_Response( array( 'a' => 1 ) );
		$this->assertFalse( CsvResponse::serve( false, $json, null, null ) );
		$this->assertTrue( CsvResponse::serve( true, $csv, null, null ) );
	}
}
