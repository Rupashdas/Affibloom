<?php
/**
 * Reads the end of a log for an AI agent.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Logs;

use Affibloom\Domain\Logs\LogType;

// phpcs:disable WordPress.WP.AlternativeFunctions -- reading the tail of a log file by offset: WP_Filesystem cannot seek.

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

	/** The most characters of one line. */
	public const LINE_LIMIT = 2000;

	/** What replaces a secret. */
	private const MASK = '[redacted]';

	/** The first line of every log file (see FileLog). */
	private const GUARD = '<?php exit; ?>';

	/**
	 * A name that holds a secret, then = or :, then its value (also as JSON: "password":"x"). Names are matched inside
	 * longer ones (access_token, client_secret, api-key, credential_id) and the X-Amz-* query parameters; the value runs to
	 * a space, &, ; , quote or bracket, or to the closing quote of a quoted one.
	 */
	private const NAMED = '/((?:[\w.-]*(?:secret|token|key|passw(?:or)?d|pwd|signature|credential|auth)[\w.-]*|X-Amz-[\w-]+))(["\']?\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s&;,"\')\]}]+)/i';

	/** A header whose whole value is a secret (a scheme and a token, so the rest of the line goes). */
	private const HEADER = '/\b((?:Proxy-)?Authorization|X-Api-Key|Cookie|Set-Cookie)(\s*:\s*)[^\r\n]*/i';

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

		return array(
			'lines'    => array_map( array( self::class, 'clean' ), array_slice( $all, $skip, $lines ) ),
			'total'    => $total,
			'has_more' => $skip + $lines < $total,
		);
	}

	/**
	 * One line, safe to show an agent: whitespace collapsed (as AgentLog does), secrets masked, length capped.
	 *
	 * @param string $line A log line.
	 */
	public static function clean( string $line ): string {
		$line = trim( (string) preg_replace( '/\s+/', ' ', $line ) );
		$line = (string) preg_replace( self::HEADER, '$1$2' . self::MASK, $line );
		$line = (string) preg_replace( self::NAMED, '$1$2' . self::MASK, $line );
		// A password in an address: https://user:pass@host.
		$line = (string) preg_replace( '#(\b[a-z][a-z0-9+.-]*://)[^/\s:@]*:[^/\s@]*@#i', '$1' . self::MASK . '@', $line );
		$line = (string) preg_replace( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', self::MASK, $line );
		$line = (string) preg_replace( '/\b(?:AKIA|ASIA|AGPA|AIDA|AROA)[0-9A-Z]{16}\b/', self::MASK, $line );
		$line = (string) preg_replace_callback( '/[A-Za-z0-9+\/_=-]{32,}/', static fn( array $m ): string => self::blob( $m[0] ) ? self::MASK : $m[0], $line );
		if ( mb_strlen( $line ) > self::LINE_LIMIT ) {
			$line = mb_substr( $line, 0, self::LINE_LIMIT ) . '…[line cut]';
		}

		return $line;
	}

	/**
	 * Whether a long run of characters is a key or a hash rather than words: hex only; or letters of both cases and a
	 * digit; or letters and digits with no dash (a slug has dashes and no capitals, a path has slashes of its own).
	 *
	 * @param string $run The run, 32 characters or more.
	 */
	private static function blob( string $run ): bool {
		$core = rtrim( $run, '=' );
		if ( 1 === preg_match( '/^[0-9a-f]+$/i', $core ) ) {
			return true;
		}
		$digit = 1 === preg_match( '/\d/', $core );
		$upper = 1 === preg_match( '/[A-Z]/', $core );
		$lower = 1 === preg_match( '/[a-z]/', $core );

		return $digit && ( ( $upper && $lower ) || ( ctype_alnum( $core ) && ( $upper || $lower ) ) );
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
		$handle = fopen( $file, 'rb' );
		if ( false === $handle ) {
			return array();
		}
		$size  = (int) filesize( $file );
		$start = max( 0, $size - self::WINDOW );
		fseek( $handle, $start );
		$text = (string) stream_get_contents( $handle, self::WINDOW );
		fclose( $handle );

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
