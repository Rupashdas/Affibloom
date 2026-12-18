<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Interface\Abilities\Errors;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG51: Errors::safe_reason(), the cleaner every database error goes through before an agent is handed it:
 * secrets, quoted values, SQL and paths (spaces in them too) are taken out, and the useful words are kept.
 */
final class ErrorsSafeReasonTest extends TestCase {

	/** @return array<string, array{string, string}> The message, and exactly what is answered. */
	public static function cleaned(): array {
		return array(
			// Secrets: a word boundary is not enough beside an underscore, and a quoted value is masked whole.
			'access_token'                   => array( 'Refused: access_token=abc123XYZ', 'Refused: access_token=[hidden]' ),
			'client_secret'                  => array( 'client_secret=abc123XYZ was refused', 'client_secret=[hidden] was refused' ),
			'AWS secret key'                 => array( 'AWS_SECRET_ACCESS_KEY=wJalrXUtnFEMI/K7MDENG was set', 'AWS_SECRET_ACCESS_KEY=[hidden] was set' ),
			'a quoted password with a space' => array( "password='abc def' was refused", 'password=[hidden] was refused' ),
			'a double-quoted password'       => array( 'passwd = "abc def" was refused', 'passwd=[hidden] was refused' ),
			'a bearer token'                 => array( 'Authorization: Bearer eyJhbGciOi.abc.def failed', 'Authorization: Bearer [hidden] failed' ),
			'a secret and a password'        => array( 'secret=abc123XYZ and password: hunter2', 'secret=[hidden] and password=[hidden]' ),
			'an api key'                     => array( 'api_key=AKIA-LEAK-1234 was refused', 'api_key=[hidden] was refused' ),
			// Paths: the whole path goes, spaces and all, up to a quote, comma, semicolon, bracket or the line's end.
			'a unix path'                    => array( 'Could not write /var/www/html/wp-content/uploads/affibloom/secret.log', 'Could not write [path]' ),
			'a unix path with spaces'        => array( 'Could not write /home/john/My Sites/wp-content/uploads/x.log', 'Could not write [path]' ),
			'a unix path in brackets'        => array( 'Cannot open (/home/john/My Sites/x.php) now', 'Cannot open ([path]) now' ),
			'a unix path before a comma'     => array( 'Cannot open /home/john/My Sites/x.php, giving up', 'Cannot open [path], giving up' ),
			'a unix path with an apostrophe' => array( "Cannot open /home/john/John's Files/x.php", 'Cannot open [path]' ),
			'a windows path'                 => array( 'called in C:\\xampp\\htdocs\\wp-content\\plugins\\affibloom\\src\\X.php on line 12', 'called in [path]' ),
			'a windows path with spaces'     => array( 'Failed in C:\\Users\\John Smith\\My Sites\\x.php on line 3', 'Failed in [path]' ),
			'a windows path with a slash'    => array( 'Failed in C:/Users/John Smith/x.php', 'Failed in [path]' ),
			'a network path'                 => array( 'Failed in \\\\server\\share\\My Sites\\x.php', 'Failed in [path]' ),
			'a quoted path with spaces'      => array( "Failed in '/home/john/My Sites/x.php' today", "Failed in '...' today" ),
			'a url is kept'                  => array( 'Request to https://example.com/a/b failed', 'Request to https://example.com/a/b failed' ),
			// Quotes: only a quote that is not inside a word starts or ends a quoted value.
			'apostrophes in words'           => array( "The table doesn't exist and can't be made", "The table doesn't exist and can't be made" ),
			'apostrophes then a quote'       => array( "It doesn't finish: value 'abc' was bad", "It doesn't finish: value '...' was bad" ),
			'a quote with an apostrophe'     => array( "Bad value 'it's here' in column", "Bad value '...' in column" ),
			'a duplicate value'              => array( "Duplicate entry 'jane@example.com' for key 'email'", "Duplicate entry '...' for key '...'" ),
			'a denied user'                  => array( "Access denied for user 'wp'@'localhost' to database 'shop'", "Access denied for user '...'@'...' to database '...'" ),
			'a double-quoted value'          => array( 'Bad value "my-private-note" in column', 'Bad value "..." in column' ),
			'a backtick name'                => array( 'Unknown column `secret_col` here', 'Unknown column `...` here' ),
			'the storage engine reason'      => array( 'Got error 150 "Foreign key constraint is incorrectly formed" from storage engine', 'Got error 150 "Foreign key constraint is incorrectly formed" from storage engine' ),
			'a value next to the engine one' => array( 'Bad "private" value: Got error 150 "Foreign key constraint is incorrectly formed" from storage engine', 'Bad "..." value: Got error 150 "Foreign key constraint is incorrectly formed" from storage engine' ),
			// SQL: after "query:" and after WordPress's "for query" (no colon).
			'a query with its data'          => array( "WordPress database error Data too long; query: INSERT INTO wp_x (a) VALUES ('hunter2')", 'WordPress database error Data too long;' ),
			'for query ... made by'          => array( "WordPress database error Unknown column 'x' in 'field list' for query INSERT INTO wp_t VALUES ('hunter2') made by require_once('/a/b.php')", "WordPress database error Unknown column '...' in '...'" ),
			// The rest: plain text is kept, a long or empty one is cut or replaced, lines are joined.
			'plain'                          => array( 'The table wp_affibloom_issues could not be created: Disk full', 'The table wp_affibloom_issues could not be created: Disk full' ),
			'lines'                          => array( "first line\nsecond   line", 'first line second line' ),
			'empty'                          => array( '', 'The step failed.' ),
			'only a path'                    => array( '/var/www/html', '[path]' ),
		);
	}

	/** @dataProvider cleaned */
	public function test_it_cleans_the_message_and_keeps_the_useful_words( string $message, string $expected ): void {
		$this->assertSame( $expected, Errors::safe_reason( $message ) );
	}

	public function test_an_empty_message_is_the_given_fallback(): void {
		$this->assertSame( 'The table could not be made.', Errors::safe_reason( '  ', 'The table could not be made.' ) );
	}

	public function test_a_long_message_is_cut_at_200_characters_and_never_inside_a_character(): void {
		$long = Errors::safe_reason( str_repeat( 'a long reason ', 60 ) );
		$this->assertLessThanOrEqual( 200, strlen( $long ) );
		$this->assertStringEndsWith( '...', $long );

		$accents = Errors::safe_reason( str_repeat( 'é', 300 ) );
		$this->assertSame( 200, mb_strlen( $accents ) );
		$this->assertTrue( mb_check_encoding( $accents, 'UTF-8' ) );
	}

	public function test_the_failure_sentence_has_no_double_full_stop_when_the_message_ends_in_one(): void {
		Functions\when( '__' )->returnArg();
		$this->assertStringContainsString( 'Step 4 failed: Table full. Steps before it', Errors::upgrade_failed( 4, 'Table full.' )->getMessage() );
		$this->assertStringContainsString( 'Step 4 failed: The step failed. Steps before it', Errors::upgrade_failed( 4, '...' )->getMessage() );
		$this->assertSame( 'Table full.', Errors::upgrade_failed( 4, 'Table full.' )->data['message'] );
	}
}
