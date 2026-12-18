<?php
/**
 * Masks secret-looking text.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Application\Logs;

/**
 * The one place that masks what looks like a secret in text an AI agent is shown: a log line (LogReader) or Amazon's own
 * words about a refusal (AmazonStatus). Pure: text in, text out. Logs hold what the plugin saw, so the rules are wide
 * and they err toward hiding: password hashes anywhere, the value after a secret-looking name (as `name=value`,
 * `name: value`, `name = 'value'`, JSON and URL query parameters), every quoted value of a SQL line, a serialized
 * secret, a bearer token, an address in a URL, an email address, an access key id, a long key or hash, and an IP address.
 * What it keeps is the line's words, its table and column names, its numbers and its times.
 */
final class Redactor {

	/** What replaces a secret. */
	public const MASK = '[redacted]';

	/** Names that hold a secret wherever they sit in a longer one (access_token, client_secret, api-key, _wpnonce, session_id). */
	private const LOOSE = 'secret|token|key|passw(?:or)?d|pwd|signature|credential|auth|nonce|session|cookie';

	/** Short names that are also words: matched only as a whole name or a part set off by _ . or - (auth_code, user_pass, but not decode or bypass). */
	private const SHORT = 'pass|sid|sig|hash|code|otp';

	/** A header whose whole value is a secret (a scheme and a token, so the rest of the line goes). */
	private const HEADER = '/\b((?:Proxy-)?Authorization|X-Api-Key|Cookie|Set-Cookie)(\s*:\s*)[^\r\n]*/i';

	/** A password hash in any of the formats WordPress and PHP write: phpass, bcrypt, WordPress 6.8's $wp$2y$, argon2, generic. */
	private const HASH = '/\$(?:P|H|2[abxy]|wp\$2y|argon2(?:id|i|d)|generic)\$[A-Za-z0-9.\/$+=,-]{6,}/';

	/** A serialized PHP value after the name of a secret: s:8:"password";s:5:"value"; (also with the quotes escaped). */
	private const SERIALIZED = '/(s:\d+:\\\\*"[^"\\\\]*(?:secret|token|key|pass|pwd|nonce|session|cookie|sig|hash|otp|credential|auth)[^"\\\\]*\\\\*";)s:\d+:\\\\*"(?:[^"\\\\]|\\\\(?!"))*\\\\*";/i';

	/** A bearer token wherever it stands. */
	private const BEARER = '/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i';

	/** A line that reads like SQL. */
	private const SQL = '/\b(?:INSERT|UPDATE|SELECT|DELETE|VALUES|WHERE|SET)\b/';

	/** A quoted string in SQL: backslash or doubled-quote escapes allowed; a quote the cut line never closed runs to the end. An apostrophe inside a word opens nothing. */
	private const LITERAL = '/(?<!\w)(?:\'(?:[^\'\\\\]|\\\\.|\'\')*(?:\'|$)|"(?:[^"\\\\]|\\\\.|"")*(?:"|$))/s';

	/** IPv4. */
	private const IPV4 = '/(?<![\w.])(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)(?![\w.])/';

	/** IPv6: eight groups, or a `::` form. A time (09:00:00) has neither. */
	private const IPV6 = '/(?<![\w:.])(?:(?:[0-9a-f]{1,4}:){7}[0-9a-f]{1,4}|(?:[0-9a-f]{1,4}:){1,7}:(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4}){0,6})?|::(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4}){0,6}))(?![\w:])/i';

	/**
	 * The text with secrets replaced by [redacted].
	 *
	 * @param string $text The text.
	 * @param bool   $sql  Whether it is a SQL error line (its quoted values are masked); a line that reads like SQL is treated so anyway.
	 */
	public static function redact( string $text, bool $sql = false ): string {
		$text = self::replace( self::HEADER, '$1$2' . self::MASK, $text );
		$text = self::replace( self::HASH, self::MASK, $text );
		$text = self::replace( self::SERIALIZED, '${1}s:10:"' . self::MASK . '";', $text );
		$text = self::replace( self::BEARER, 'Bearer ' . self::MASK, $text );
		$text = self::replace( self::named(), '$1$2' . self::MASK, $text );
		if ( $sql || 1 === preg_match( self::SQL, $text ) ) {
			$text = self::replace( self::LITERAL, self::MASK, $text );
		}
		// A password in an address: https://user:pass@host.
		$text = self::replace( '#(\b[a-z][a-z0-9+.-]*://)[^/\s:@]*:[^/\s@]*@#i', '$1' . self::MASK . '@', $text );
		$text = self::replace( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', self::MASK, $text );
		$text = self::replace( '/\b(?:AKIA|ASIA|AGPA|AIDA|AROA)[0-9A-Z]{16}\b/', self::MASK, $text );
		$text = (string) preg_replace_callback( '/[A-Za-z0-9+\/_=-]{32,}/', static fn( array $m ): string => self::blob( $m[0] ) ? self::MASK : $m[0], $text );
		$text = self::replace( self::IPV4, self::MASK, $text );

		return self::replace( self::IPV6, self::MASK, $text );
	}

	/**
	 * A name that holds a secret, then = or :, then its value (also as JSON: "password":"x"). The value runs to a space, &,
	 * ; , quote or bracket, or to the closing quote of a quoted one.
	 */
	private static function named(): string {
		$name = '[\w.-]*(?:' . self::LOOSE . ')[\w.-]*'
			. '|(?<![A-Za-z0-9])(?:[A-Za-z0-9]+[_.-])*(?:' . self::SHORT . ')(?:[_.-][A-Za-z0-9]+)*'
			. '|X-Amz-[\w-]+';

		return '/(' . $name . ')(["\']?\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s&;,"\')\]}]+)/i';
	}

	/**
	 * Replaces, keeping the text when the pattern fails.
	 *
	 * @param string $pattern     The pattern.
	 * @param string $replacement The replacement.
	 * @param string $text        The text.
	 */
	private static function replace( string $pattern, string $replacement, string $text ): string {
		return preg_replace( $pattern, $replacement, $text ) ?? $text;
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
}
