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
}
