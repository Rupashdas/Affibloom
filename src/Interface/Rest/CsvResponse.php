<?php
/**
 * A REST answer that is a CSV file.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Rest;

use Affibloom\Application\Exports\CsvBuilder;
use WP_REST_Response;

/**
 * A CSV download through the REST API (F11 D18, F22 D19): a JSON answer `{filename, csv}`, the text written by
 * CsvBuilder::row(), and the number of rows below the header in `X-Affibloom-Exported` (for "Exported N …"). The browser
 * makes the file from it (admin.js, affibloomCsvDownload), so PHP never prints the CSV itself. Taken out of the
 * Dashboard's export on its second use (Task O9).
 */
final class CsvResponse {

	/** The header that carries the number of rows. */
	public const COUNT_HEADER = 'X-Affibloom-Exported';

	/**
	 * The answer for these rows.
	 *
	 * @param iterable<list<string>> $rows     The header row first, then the data.
	 * @param string                 $filename The file's name.
	 */
	public static function of( iterable $rows, string $filename ): WP_REST_Response {
		$count = -1;
		$csv   = '';
		foreach ( $rows as $row ) {
			$csv .= CsvBuilder::row( $row );
			++$count;
		}

		$response = new WP_REST_Response(
			array(
				'filename' => $filename,
				'csv'      => $csv,
			)
		);
		$response->header( 'Cache-Control', 'no-cache, no-store, must-revalidate' );
		$response->header( self::COUNT_HEADER, (string) max( 0, $count ) );
		$response->header( 'Access-Control-Expose-Headers', self::COUNT_HEADER );

		return $response;
	}
}
