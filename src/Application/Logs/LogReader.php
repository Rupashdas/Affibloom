<?php
/**
 * Reads the end of a log for an AI agent.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Logs;

use Affibloom\Domain\Logs\LogType;

/**
 * The newest log of a type, from its end, for the get-logs ability (Phase A design 5.8; Task AG24). Logs hold what the
 * plugin saw: URLs with query strings, Amazon's error text, SQL, login names. So every line is cleaned before it leaves:
 * whitespace collapsed as the agent log does, secret-looking text replaced by [redacted], and a long line cut. Only the
 * newest file of the type is read, found by `LogFiles` (no path comes from the caller), and only its last WINDOW bytes,
 * so a huge log costs one megabyte of memory, not its size.
 */
final class LogReader {

	/** The most lines one call answers. */
	public const MAX_LINES = 200;

	/** The most bytes read from the end of a file; `total` counts the lines inside it. */
	public const WINDOW = 1048576;

	/** The most lines a caller can skip: the paging ceiling, so has_more is true only while the next page can be asked for. */
	public const MAX_OFFSET = 10000;

	/** The most characters of one line. */
	public const LINE_LIMIT = 2000;

	/** The first line of every log file (see FileLog). */
	private const GUARD = '<?php exit; ?>';

	/**
	 * Builds the reader.
	 *
	 * @param LogFiles $files The stored logs.
	 */
	public function __construct( private LogFiles $files ) {}

	/**
	 * A page of lines, newest first.
	 *
	 * @param LogType $type   Which log.
	 * @param int     $lines  How many lines, 1 to MAX_LINES.
	 * @param int     $offset How many of the newest lines to skip.
	 * @return array{lines: list<string>, total: int, has_more: bool}
	 */
	public function tail( LogType $type, int $lines, int $offset ): array {
		$lines = max( 1, min( self::MAX_LINES, $lines ) );
		$skip  = max( 0, $offset );
		$all   = $this->window( $this->files->newest_file( $type ) );
		$total = count( $all );
		$sql   = LogType::SqlErrors === $type;

		return array(
			'lines'    => array_map( static fn( string $line ): string => self::clean( $line, $sql ), array_slice( $all, $skip, $lines ) ),
			'total'    => $total,
			'has_more' => $skip + $lines < $total && $skip + $lines <= self::MAX_OFFSET,
		);
	}

	/**
	 * One line, safe to show an agent: whitespace collapsed (as AgentLog does), secrets masked by Redactor, length capped.
	 *
	 * @param string $line A log line.
	 * @param bool   $sql  Whether it is a SQL error line.
	 */
	public static function clean( string $line, bool $sql = false ): string {
		$flat = preg_replace( '/\s+/', ' ', $line );
		if ( null === $flat ) {
			return Redactor::WITHHELD;
		}
		$line = Redactor::redact( trim( $flat ), $sql );
		if ( mb_strlen( $line ) > self::LINE_LIMIT ) {
			$line = mb_substr( $line, 0, self::LINE_LIMIT ) . '…[line cut]';
		}

		return $line;
	}

	/**
	 * The lines in the last WINDOW bytes of a file, newest first, without the guard line and without a first line the
	 * window cut in half.
	 *
	 * @param string $file The log file, or '' for none.
	 * @return list<string>
	 */
	private function window( string $file ): array {
		if ( '' === $file || ! is_file( $file ) ) {
			return array();
		}
		$size  = (int) filesize( $file );
		$start = max( 0, $size - self::WINDOW );
		// Only the last WINDOW bytes, from the offset: a file smaller than the window is read whole.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local log file read by offset; WP_Filesystem cannot seek.
		$text = file_get_contents( $file, false, null, $start, self::WINDOW );
		if ( false === $text ) {
			return array();
		}

		$rows = explode( "\n", $text );
		if ( $start > 0 ) {
			array_shift( $rows );
		}
		$rows = array_values(
			array_filter(
				$rows,
				static fn( string $row ): bool => '' !== trim( $row ) && self::GUARD !== trim( $row )
			)
		);

		return array_reverse( $rows );
	}
}
