<?php
namespace Affibloom\Tests\Unit\Application\Logs;

use Affibloom\Application\Logs\Redactor;
use PHPUnit\Framework\TestCase;

/**
 * Batch A.7 fix round 1: the one place secret-looking text is masked, for the logs an agent reads and for Amazon's
 * words about a refusal. Lines are the shapes the log writers produce (TableRepair, LogHooks, LoggedCatalog, AgentLog).
 */
final class RedactorTest extends TestCase {

	/** @return array<string, array{string, string}> */
	public static function hashes(): array {
		return array(
			'phpass P'  => array( 'user_pass is $P$B' . 'x7Qm2LkVn9RtYw4ZpCaEb3HfJd6Gs1 here', 'x7Qm2LkVn9RtYw4' ),
			'phpass H'  => array( 'hash $H$9' . 'abcdefGHIJKLmnopqrSTUVwxyz01234 end', 'abcdefGHIJKL' ),
			'bcrypt 2y' => array( 'x $2y$10$' . 'N9qo8uLOickgx2ZMRZoMyeIjZAgcfl7p92ldGxad68LJZdL17lhWy y', 'N9qo8uLOickgx2ZM' ),
			'bcrypt 2a' => array( 'x $2a$12$' . 'abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234 y', 'abcdefghijklmnop' ),
			'bcrypt 2b' => array( 'x $2b$10$' . 'abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234 y', 'abcdefghijklmnop' ),
			'wp 2y'     => array( 'x $wp$2y$10$' . 'N9qo8uLOickgx2ZMRZoMyeIjZAgcfl7p92ldGxad68LJZdL17lhWy y', 'N9qo8uLOickgx2ZM' ),
			'argon2id'  => array( 'x $argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHQ$RdescudvJCsgt3ub+b+dWRWJTmaaJObG y', 'c29tZXNhbHQ' ),
			'argon2i'   => array( 'x $argon2i$v=19$m=65536,t=4,p=1$c29tZXNhbHQ$RdescudvJCsgt3ub+b+dWRWJTmaaJObG y', 'RdescudvJCsgt3ub' ),
			'generic'   => array( 'x $generic$AbCdEf123456GhIjKl y', 'AbCdEf123456' ),
		);
	}

	/** @dataProvider hashes */
	public function test_a_password_hash_goes_wherever_it_stands( string $line, string $secret ): void {
		$out = Redactor::redact( $line );

		self::assertStringNotContainsString( $secret, $out );
		self::assertStringContainsString( '[redacted]', $out );
	}

	/** @return array<string, array{string, string}> */
	public static function named(): array {
		$cases = array();
		foreach ( array( 'pass', 'nonce', '_wpnonce', 'sid', 'session', 'sig', 'hash', 'code', 'otp', 'cookie' ) as $name ) {
			$cases[ "$name=v" ]     = array( "Request failed $name=ZXCV1234 ok", 'ZXCV1234' );
			$cases[ "$name: v" ]    = array( "Request failed $name: ZXCV1234 ok", 'ZXCV1234' );
			$cases[ "$name = 'v'" ] = array( "set $name = 'ZXCV 1234' now", 'ZXCV 1234' );
			$cases[ "json $name" ]  = array( "{\"$name\":\"ZXCV1234\"}", 'ZXCV1234' );
			$cases[ "query $name" ] = array( "Product 3, https://shop.example.com/p?a=1&$name=ZXCV1234&b=2: 403", 'ZXCV1234' );
		}

		return $cases;
	}

	/** @dataProvider named */
	public function test_more_secret_names_are_masked_in_every_shape( string $line, string $secret ): void {
		$out = Redactor::redact( $line );

		self::assertStringNotContainsString( $secret, $out );
		self::assertStringContainsString( '[redacted]', $out );
	}

	public function test_ordinary_words_are_not_eaten(): void {
		$line = '[18/Dec/2026:09:00:00] The code was fine, a hash of the file passed, the session ended; compass bypass design 3 hashes Error::class.';

		self::assertSame( $line, Redactor::redact( $line ) );
	}

	public function test_a_name_inside_a_longer_one_is_masked_only_when_it_is_a_part_of_it(): void {
		self::assertStringNotContainsString( 'ZXCV1234', Redactor::redact( 'auth_code=ZXCV1234' ) );
		self::assertStringNotContainsString( 'ZXCV1234', Redactor::redact( 'session_id=ZXCV1234' ) );
		self::assertStringContainsString( 'ZXCV1234', Redactor::redact( 'decode=ZXCV1234' ) );
	}

	public function test_every_quoted_value_of_a_sql_line_is_masked_and_names_and_numbers_stay(): void {
		$line = "Duplicate entry 'jane' for key 'user_login'; query: INSERT INTO `wp_users` (`user_login`, `ID`) VALUES ('jane smith', 42) WHERE nick = \"jsmith\" AND n = 'it\\'s' AND m = 'it''s'";
		$out  = Redactor::redact( $line );

		foreach ( array( 'jane', 'jsmith', 'it\\', 'smith' ) as $gone ) {
			self::assertStringNotContainsString( $gone, $out, $gone );
		}
		foreach ( array( '`wp_users`', '`user_login`', '`ID`', '42', 'INSERT INTO', 'nick =' ) as $kept ) {
			self::assertStringContainsString( $kept, $out, $kept );
		}
	}

	public function test_a_quote_the_cut_line_never_closed_hides_the_rest(): void {
		self::assertStringNotContainsString( 'secretvalue', Redactor::redact( "query: UPDATE wp_users SET user_email = 'secretvalue", true ) );
	}

	public function test_an_apostrophe_inside_a_word_does_not_start_a_literal(): void {
		self::assertStringContainsString( 'exist', Redactor::redact( "Table 'db.wp_x' doesn't exist", true ) );
	}

	public function test_quotes_in_a_line_that_is_not_sql_stay(): void {
		$line = 'Amazon said "rate limited" for \'B000TEST\'';

		self::assertSame( $line, Redactor::redact( $line ) );
	}

	public function test_a_line_that_looks_like_sql_is_treated_as_sql_without_being_told(): void {
		self::assertStringNotContainsString( 'Jane', Redactor::redact( "oops SELECT * FROM wp_users WHERE display_name = 'Jane Q'" ) );
	}

	public function test_a_serialized_secret_has_its_value_masked(): void {
		$line = 'meta a:2:{s:8:"password";s:9:"hunter2xx";s:5:"title";s:6:"public";}';
		$out  = Redactor::redact( $line );

		self::assertStringNotContainsString( 'hunter2xx', $out );
		self::assertStringContainsString( 'public', $out );
	}

	public function test_a_serialized_secret_inside_an_escaped_sql_literal_is_masked(): void {
		self::assertStringNotContainsString( 'hunter2xx', Redactor::redact( 'x s:5:\"token\";s:9:\"hunter2xx\"; y' ) );
	}

	public function test_a_bare_bearer_token_is_masked_anywhere(): void {
		$out = Redactor::redact( 'upstream said Bearer abc.DEF-123_x short' );

		self::assertStringNotContainsString( 'abc.DEF', $out );
		self::assertStringContainsString( 'short', $out );
	}

	public function test_ip_addresses_are_masked_and_a_time_is_not(): void {
		foreach ( array( '203.0.113.7', '2001:db8:85a3:0:0:8a2e:370:7334', '2001:db8::1', 'fe80::1ff:fe23:4567:890a', '::1', '::ffff:192.0.2.1' ) as $ip ) {
			$out = Redactor::redact( "client $ip denied" );
			self::assertStringNotContainsString( $ip, $out, $ip );
			self::assertStringContainsString( 'denied', $out );
		}
		$line = '[18/Dec/2026:09:00:00] job 12:30 done v1.2.3';
		self::assertSame( $line, Redactor::redact( $line ) );
	}

	public function test_the_earlier_rules_still_hold(): void {
		$out = Redactor::redact( 'a bob@example.org AKIAIOSFODNN7EXAMPLE https://u:pw9@h.example/x Authorization: AWS4 xyz X-Amz-Signature=abc123 ' . str_repeat( 'a1', 20 ) );

		foreach ( array( 'bob@', 'AKIAIOSFODNN7', 'pw9', 'AWS4', 'abc123', 'a1a1a1a1' ) as $gone ) {
			self::assertStringNotContainsString( $gone, $out, $gone );
		}
	}

	/** @return array<string, array{string, list<string>}> */
	public static function round_two(): array {
		return array(
			'encoded equals'     => array( 'sent token%3Dabcdef123 ok', array( 'abcdef123' ) ),
			'encoded url'        => array( 'x=https%3A%2F%2Fh%2F%3Fapi_key%3DSECRET', array( 'SECRET' ) ),
			'encoded at sign'    => array( 'mail user%40example.com failed', array( 'user', 'example.com' ) ),
			'escaped json'       => array( '{\"password\":\"hunter2x\"}', array( 'hunter2x' ) ),
			'national literal'   => array( "query: UPDATE wp_users SET a = N'natsecret'", array( 'natsecret' ) ),
			'charset literal'    => array( "query: UPDATE wp_users SET a = _utf8mb4'charsecret'", array( 'charsecret' ) ),
			'lowercase select'   => array( "select * from wp_users where display_name = 'lowsecret'", array( 'lowsecret' ) ),
			'a comma in a value' => array( 'login pass=ab,cd123 done', array( 'cd123', 'ab,' ) ),
			'a semicolon value'  => array( 'login pass=ab;cd123 done', array( 'cd123' ) ),
		);
	}

	/**
	 * @dataProvider round_two
	 * @param list<string> $gone What must not survive.
	 */
	public function test_round_two_shapes_are_masked( string $line, array $gone ): void {
		$out = Redactor::redact( $line );

		foreach ( $gone as $text ) {
			self::assertStringNotContainsString( $text, $out, $text );
		}
		self::assertStringContainsString( '[redacted]', $out );
	}

	public function test_a_value_that_is_already_the_mask_is_not_masked_again(): void {
		self::assertSame( 'a Authorization: [redacted]', Redactor::redact( 'a Authorization: Bearer x' ) );
		self::assertSame( 'Cookie: [redacted]', Redactor::redact( 'Cookie: sid=abc' ) );
		self::assertSame( 'X-Api-Key: [redacted]', Redactor::redact( 'X-Api-Key: k' ) );
	}

	public function test_a_class_call_is_not_an_ipv6_address(): void {
		$line = 'Error in Affibloom\\Db::add() and Affibloom\\Db::add( $x )';

		self::assertSame( $line, Redactor::redact( $line ) );
		self::assertStringNotContainsString( '2001:db8::1', Redactor::redact( 'a 2001:db8::1 b' ) );
	}

	/**
	 * Runs alone: a pattern already compiled with JIT would ignore the limit.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_failing_pattern_withholds_the_whole_line(): void {
		ini_set( 'pcre.jit', '0' );
		$limit = (string) ini_get( 'pcre.backtrack_limit' );
		ini_set( 'pcre.backtrack_limit', '20' );
		try {
			$out = Redactor::redact( "INSERT INTO wp_users VALUES ('jane', 'Hunter2plain', '" . str_repeat( 'lorem ipsum ', 300 ) . "')", true );
		} finally {
			ini_set( 'pcre.backtrack_limit', $limit );
		}

		self::assertSame( '[line withheld]', $out );
	}

	/** @return array<string, array{string}> */
	public static function huge(): array {
		return array(
			'a'              => array( str_repeat( 'a', 1048576 ) ),
			'a-b-c'          => array( str_repeat( 'a-', 524288 ) ),
			'a.a.a@'         => array( str_repeat( 'a.', 524288 ) . '@' ),
			'a quoted value' => array( "x; query: INSERT INTO t VALUES ('jane', 'Hunter2plain', '" . str_repeat( 'lorem ipsum ', 2000 ) . "')" ),
		);
	}

	/** @dataProvider huge */
	public function test_a_huge_line_is_bounded_fast_and_never_fails_open( string $line ): void {
		$start = microtime( true );
		$out   = Redactor::redact( $line );
		$spent = microtime( true ) - $start;

		self::assertSame( PREG_NO_ERROR, preg_last_error() );
		self::assertLessThan( 1.0, $spent );
		self::assertLessThanOrEqual( 8100, strlen( $out ) );
		self::assertStringNotContainsString( 'Hunter2plain', $out );
		self::assertNotSame( $line, $out );
	}
}
