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

	/** What replaces a whole line when a pattern could not run to its end: nothing partly masked is ever shown. */
	public const WITHHELD = '[line withheld]';

	/** The most bytes looked at; the rest of a longer text is dropped before any pattern runs. */
	public const MAX_BYTES = 8000;

	/** Names that hold a secret wherever they sit in a longer one (access_token, client_secret, api-key, _wpnonce, session_id). */
	private const LOOSE = 'secret|token|key|passw(?:or)?d|pwd|signature|credential|auth|nonce|session|cookie';

	/** Short names that are also words: matched only as a whole name or a part set off by _ . or - (auth_code, user_pass, but not decode or bypass). */
	private const SHORT = 'pass|sid|sig|hash|code|otp';

	/** A header whose whole value is a secret (a scheme and a token, so the rest of the line goes). */
	private const HEADER = '/\b((?:Proxy-)?Authorization|X-Api-Key|Cookie|Set-Cookie)(\s{0,16}:\s{0,16})[^\r\n]*+/i';

	/** A password hash in any of the formats WordPress and PHP write: phpass, bcrypt, WordPress 6.8's $wp$2y$, argon2, generic. */
	private const HASH = '/\$(?:P|H|2[abxy]|wp\$2y|argon2(?:id|i|d)|generic)\$[A-Za-z0-9.\/$+=,-]{6,}+/';

	/** A serialized PHP value after the name of a secret: s:8:"password";s:5:"value"; (also with the quotes escaped). */
	private const SERIALIZED = '/(s:\d{1,9}:\\\\{0,2}"[^"\\\\]{0,200}(?:secret|token|key|pass|pwd|nonce|session|cookie|sig|hash|otp|credential|auth)[^"\\\\]{0,200}+\\\\{0,2}";)s:\d{1,9}:\\\\{0,2}"(?:[^"\\\\]++|\\\\(?!"))*+\\\\{0,2}";/i';

	/** A bearer token wherever it stands. */
	private const BEARER = '/\bBearer\s{1,16}[A-Za-z0-9._~+\/=-]++/i';

	/** A line that reads like SQL: an upper-case keyword, or lower-case ones in a shape of their own (so prose with "set" or "where" stays). */
	private const SQL = '/\b(?:INSERT|UPDATE|SELECT|DELETE|VALUES|WHERE|SET)\b|(?i:\bselect\b[^\n]{0,500}?\b(?:from|where)\b|\binsert\s+into\b|\bdelete\s+from\b|\bupdate\s+[\w`.]{1,64}\s+set\b|\bvalues\s*\()/';

	/** A quoted string in SQL, with its N or _charset prefix: backslash or doubled-quote escapes allowed; a quote the cut line never closed runs to the end. An apostrophe inside a word opens nothing. */
	private const LITERAL = '/(?<!\w)(?:[Nn]|_[A-Za-z][A-Za-z0-9]{1,31})?(?:\'(?:[^\'\\\\]++|\\\\.|\'\')*+(?:\'|$)|"(?:[^"\\\\]++|\\\\.|"")*+(?:"|$))/s';

	/** IPv4. */
	private const IPV4 = '/(?<![\w.])(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)(?![\w.])/';

	/** IPv6 candidates: eight groups, or a `::` form, not followed by ( (a call). ipv6() then checks the shape. A time (09:00:00) has neither. */
	private const IPV6 = '/(?<![\w:.])(?:(?:[0-9a-f]{1,4}:){7}[0-9a-f]{1,4}|(?:[0-9a-f]{1,4}:){1,7}:(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4}){0,6})?|::(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4}){0,6}))(?![\w:(])/i';

	/** An email address, with the @ as typed or as %40. */
	private const EMAIL = '/(?<![A-Z0-9._%+-])[A-Z0-9._%+-]{1,64}(?:@|%40)(?:[A-Z0-9-]{1,63}\.){1,10}[A-Z]{2,24}/i';

	/**
	 * The text with secrets replaced by [redacted]. Only the first MAX_BYTES bytes are looked at, and if any pattern fails
	 * (a backtrack or JIT limit) the answer is WITHHELD, never a partly masked line.
	 *
	 * @param string $text The text.
	 * @param bool   $sql  Whether it is a SQL error line (its quoted values are masked); a line that reads like SQL is treated so anyway.
	 */
	public static function redact( string $text, bool $sql = false ): string {
		try {
			return self::apply( mb_strcut( $text, 0, self::MAX_BYTES, 'UTF-8' ), $sql );
		} catch ( \RuntimeException ) {
			return self::WITHHELD;
		}
	}

	/**
	 * Every rule, in order. Throws when a pattern fails.
	 *
	 * @param string $text The text, already cut to MAX_BYTES.
	 * @param bool   $sql  Whether it is a SQL error line.
	 * @throws \RuntimeException When a pattern could not run to its end.
	 */
	private static function apply( string $text, bool $sql ): string {
		$text = self::replace( self::HEADER, '$1$2' . self::MASK, $text );
		$text = self::replace( self::HASH, self::MASK, $text );
		$text = self::replace( self::SERIALIZED, '${1}s:10:"' . self::MASK . '";', $text );
		$text = self::replace( self::BEARER, 'Bearer ' . self::MASK, $text );
		$text = self::replace( self::named(), '$1$2' . self::MASK, $text );
		if ( $sql || 1 === self::match( self::SQL, $text ) ) {
			$text = self::replace( self::LITERAL, self::MASK, $text );
		}
		// A password in an address: https://user:pass@host.
		$text = self::replace( '#(\b[a-z][a-z0-9+.-]{0,31}://)[^/\s:@]{0,256}+:[^/\s@]{0,256}+@#i', '$1' . self::MASK . '@', $text );
		$text = self::replace( self::EMAIL, self::MASK, $text );
		$text = self::replace( '/\b(?:AKIA|ASIA|AGPA|AIDA|AROA)[0-9A-Z]{16}\b/', self::MASK, $text );
		$text = self::callback( '/[A-Za-z0-9+\/_=-]{32,}+/', static fn( array $m ): string => self::blob( $m[0] ) ? self::MASK : $m[0], $text );
		$text = self::replace( self::IPV4, self::MASK, $text );

		return self::callback( self::IPV6, static fn( array $m ): string => self::ipv6( $m[0] ) ? self::MASK : $m[0], $text );
	}

	/**
	 * A name that holds a secret, then = or : (or %3D, %3A), then its value (also as JSON, escaped or not: "password":"x").
	 * An unquoted value runs to a space, & (or %26), quote or bracket, so a comma or semicolon inside it does not end it;
	 * a quoted one to its closing quote, or the end of the line when the quote is never closed. A value that is already
	 * the mask is left alone.
	 */
	private static function named(): string {
		$name  = '[\w.-]{0,64}(?:' . self::LOOSE . ')[\w.-]{0,64}+'
			. '|(?<![A-Za-z0-9])(?:[A-Za-z0-9]{1,32}[_.-]){0,8}(?:' . self::SHORT . ')(?:[_.-][A-Za-z0-9]{1,32}){0,8}+'
			. '|X-Amz-[\w-]{1,64}+';
		$value = '\\\\"(?:[^\\\\]++|\\\\(?!"))*+(?:\\\\")?+|"[^"]*+"?+|\'[^\']*+\'?+|(?:(?!%26)[^\s&"\')\]}])++';

		return '/(' . $name . ')(\\\\{0,2}["\']?\s{0,16}(?:=|:|%3[DA])\s{0,16})(?!\[redacted\])(' . $value . ')/i';
	}

	/**
	 * Replaces; throws when the pattern fails, so the caller never goes on with half-masked text.
	 *
	 * @param string $pattern     The pattern.
	 * @param string $replacement The replacement.
	 * @param string $text        The text.
	 * @throws \RuntimeException When the pattern failed.
	 */
	private static function replace( string $pattern, string $replacement, string $text ): string {
		$out = preg_replace( $pattern, $replacement, $text );
		if ( null === $out ) {
			throw new \RuntimeException( 'pattern failed' );
		}

		return $out;
	}

	/**
	 * Replaces through a callback; throws when the pattern fails.
	 *
	 * @param string                              $pattern  The pattern.
	 * @param callable(array<int, string>):string $callback The replacer.
	 * @param string                              $text     The text.
	 * @throws \RuntimeException When the pattern failed.
	 */
	private static function callback( string $pattern, callable $callback, string $text ): string {
		$out = preg_replace_callback( $pattern, $callback, $text );
		if ( null === $out ) {
			throw new \RuntimeException( 'pattern failed' );
		}

		return $out;
	}

	/**
	 * Matches; throws when the pattern fails.
	 *
	 * @param string $pattern The pattern.
	 * @param string $text    The text.
	 * @throws \RuntimeException When the pattern failed.
	 */
	private static function match( string $pattern, string $text ): int {
		$found = preg_match( $pattern, $text );
		if ( false === $found ) {
			throw new \RuntimeException( 'pattern failed' );
		}

		return $found;
	}

	/**
	 * Whether an IPv6 candidate has a real address shape: a digit, or three groups, or a `::` form with a group of three
	 * hex characters. Words such as Db::add are none of these.
	 *
	 * @param string $candidate What IPV6 matched.
	 */
	private static function ipv6( string $candidate ): bool {
		return 1 === self::match( '/\d/', $candidate )
			|| self::match( '/^(?:[0-9a-f]+:){2,}[0-9a-f]*$/i', $candidate ) > 0
			|| ( str_contains( $candidate, '::' ) && 1 === self::match( '/[0-9a-f]{3}/i', $candidate ) );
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
