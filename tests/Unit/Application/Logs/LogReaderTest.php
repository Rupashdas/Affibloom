<?php
namespace Affibloom\Tests\Unit\Application\Logs;

use Affibloom\Application\Logs\LogReader;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Infrastructure\Logs\FileLog;
use PHPUnit\Framework\TestCase;

/**
 * Task AG24: the agent's view of a log. Newest first, capped, bounded in memory, and cleaned of anything that looks like
 * a secret (design section 8: logs hold URLs with query strings, API answers, error text and email addresses).
 */
final class LogReaderTest extends TestCase {

	private string $dir;

	protected function setUp(): void {
		parent::setUp();
		$this->dir = sys_get_temp_dir() . '/affibloom-logreader-' . uniqid();
	}

	protected function tearDown(): void {
		foreach ( (array) glob( $this->dir . '/{,.}*', GLOB_BRACE ) as $file ) {
			if ( is_file( (string) $file ) ) {
				unlink( (string) $file );
			}
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir );
		}
		parent::tearDown();
	}

	private function log(): FileLog {
		return new FileLog( $this->dir, static fn(): bool => true, static fn(): int => gmmktime( 9, 0, 0, 12, 18, 2026 ) );
	}

	private function reader(): LogReader {
		return new LogReader( $this->log() );
	}

	public function test_no_log_answers_nothing(): void {
		self::assertSame(
			array(
				'lines'    => array(),
				'total'    => 0,
				'has_more' => false,
			),
			$this->reader()->tail( LogType::Amazon, 50, 0 )
		);
	}

	public function test_the_newest_line_comes_first_and_the_guard_line_never_shows(): void {
		$this->log()->write( LogType::Amazon, 'first' );
		$this->log()->write( LogType::Amazon, 'second' );
		$this->log()->write( LogType::SqlErrors, 'elsewhere' );

		$answer = $this->reader()->tail( LogType::Amazon, 50, 0 );

		self::assertSame( array( '[18/Dec/2026:09:00:00] second', '[18/Dec/2026:09:00:00] first' ), $answer['lines'] );
		self::assertSame( 2, $answer['total'] );
		self::assertFalse( $answer['has_more'] );
	}

	public function test_a_tail_is_capped(): void {
		foreach ( range( 1, 450 ) as $n ) {
			$this->log()->write( LogType::Amazon, "line $n" );
		}

		$first = $this->reader()->tail( LogType::Amazon, 5000, 0 );
		self::assertCount( 200, $first['lines'] );
		self::assertStringEndsWith( 'line 450', $first['lines'][0] );
		self::assertTrue( $first['has_more'] );
		self::assertSame( 450, $first['total'] );

		$last = $this->reader()->tail( LogType::Amazon, 200, 400 );
		self::assertCount( 50, $last['lines'] );
		self::assertStringEndsWith( 'line 50', $last['lines'][0] );
		self::assertFalse( $last['has_more'] );

		self::assertCount( 1, $this->reader()->tail( LogType::Amazon, 0, 0 )['lines'] );
		self::assertCount( 3, $this->reader()->tail( LogType::Amazon, 3, -7 )['lines'] );
		self::assertSame( array(), $this->reader()->tail( LogType::Amazon, 10, 9999 )['lines'] );
	}

	public function test_a_long_line_is_cut_with_a_marker_and_whitespace_is_collapsed(): void {
		$this->log()->write( LogType::SqlErrors, 'SELECT   *' . str_repeat( ' x', 5000 ) );

		$line = $this->reader()->tail( LogType::SqlErrors, 1, 0 )['lines'][0];

		self::assertLessThanOrEqual( 2100, mb_strlen( $line ) );
		self::assertStringEndsWith( '[line cut]', $line );
		self::assertStringContainsString( 'SELECT * x x', $line );
		self::assertStringNotContainsString( '  ', $line );
	}

	/**
	 * @return array<string, array{string, list<string>, list<string>}> The line, what must be gone, what must stay.
	 */
	public static function secrets(): array {
		$aws = 'AKIA' . 'ABCDEFGHIJKLMNOP';
		return array(
			'secret in a query'     => array( 'GET https://shop.example.com/a?secret=s3cr3tvalue&tag=shop-20 failed', array( 's3cr3tvalue' ), array( 'tag=shop-20', 'GET https://shop.example.com/a' ) ),
			'token'                 => array( 'refresh failed token=tok_9f8e7d6c', array( 'tok_9f8e7d6c' ), array( 'refresh failed' ) ),
			'a token with a prefix' => array( 'url?access_token=zz11yy22&x=1', array( 'zz11yy22' ), array( 'x=1' ) ),
			'key'                   => array( 'call ?key=KEYVALUE123 ok', array( 'KEYVALUE123' ), array( 'ok' ) ),
			'password'              => array( 'login password=hunter2 user', array( 'hunter2' ), array( 'user' ) ),
			'a quoted password'     => array( 'row {"password":"hunter2 with space"} end', array( 'hunter2' ), array( 'end' ) ),
			'signature'             => array( 'sent signature=abcd1234 now', array( 'abcd1234' ), array( 'now' ) ),
			'credential'            => array( 'credential_id=cid-777 stored', array( 'cid-777' ), array( 'stored' ) ),
			'amz parameters'        => array( 'https://x/y?X-Amz-Signature=sig9988&X-Amz-Date=20261218T000000Z&a=b', array( 'sig9988', '20261218T000000Z' ), array( 'a=b' ) ),
			'authorization header'  => array( 'Request failed. Authorization: Bearer abc.def.ghi next', array( 'abc.def.ghi', 'Bearer' ), array( 'Request failed.', 'Authorization' ) ),
			'api key header'        => array( 'X-Api-Key: plainvalue1 and more', array( 'plainvalue1' ), array( 'X-Api-Key' ) ),
			'an access key id'      => array( "Denied for $aws in us-east-1", array( $aws ), array( 'Denied for', 'us-east-1' ) ),
			'a base64 blob'         => array( 'body Zm9vYmFyMTIzNDU2Nzg5MGFiY2RlZkdISUpLTE1OTw== end', array( 'Zm9vYmFyMTIzNDU2Nzg5MGFiY2RlZkdISUpLTE1OTw' ), array( 'body', 'end' ) ),
			'a hex blob'            => array( 'hash 9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08 done', array( '9f86d081884c7d659a2feaa0c55ad015' ), array( 'done' ) ),
			'an email address'      => array( 'Mail to jane.doe+tips@example.co.uk failed', array( 'jane.doe', 'example.co.uk' ), array( 'Mail to', 'failed' ) ),
			'a password in a url'   => array( 'fetch https://admin:pa55w0rd@feed.example.com/x', array( 'pa55w0rd', 'admin' ), array( 'feed.example.com/x' ) ),
		);
	}

	/**
	 * @dataProvider secrets
	 * @param string       $line   What a writer logged.
	 * @param list<string> $gone   Text that must not reach an agent.
	 * @param list<string> $stays  Text that is not secret and must stay readable.
	 */
	public function test_secret_looking_text_is_redacted( string $line, array $gone, array $stays ): void {
		$this->log()->write( LogType::AmazonApiError, $line );

		$answer = $this->reader()->tail( LogType::AmazonApiError, 10, 0 )['lines'][0];

		foreach ( $gone as $text ) {
			self::assertStringNotContainsString( $text, $answer );
		}
		foreach ( $stays as $text ) {
			self::assertStringContainsString( $text, $answer );
		}
		self::assertStringContainsString( '[redacted]', $answer );
	}

	public function test_ordinary_log_text_is_left_alone(): void {
		$line = 'Product 41, https://www.example.com/best-air-fryer-for-small-kitchens-2026/: 404';
		$this->log()->write( LogType::UrlIssueCheck, $line );

		self::assertSame( '[18/Dec/2026:09:00:00] ' . $line, $this->reader()->tail( LogType::UrlIssueCheck, 1, 0 )['lines'][0] );
	}

	public function test_a_big_log_is_read_from_its_end_in_bounded_memory(): void {
		mkdir( $this->dir );
		$file = $this->dir . '/2026_12_18_amazon.log.php';
		file_put_contents( $file, "<?php exit; ?>\n" );
		$row = '[18/Dec/2026:09:00:00] ' . str_repeat( 'padding ', 12 ) . ' line ';
		for ( $block = 0; $block < 100; $block++ ) {
			$chunk = '';
			for ( $n = 1; $n <= 1000; $n++ ) {
				$chunk .= $row . ( $block * 1000 + $n ) . "\n";
			}
			file_put_contents( $file, $chunk, FILE_APPEND );
		}
		self::assertGreaterThan( 10 * 1024 * 1024, filesize( $file ) );

		memory_reset_peak_usage();
		$before = memory_get_usage();
		$answer = $this->reader()->tail( LogType::Amazon, 3, 0 );
		$spent  = memory_get_peak_usage() - $before;

		self::assertStringEndsWith( ' line 100000', $answer['lines'][0] );
		self::assertStringEndsWith( ' line 99998', $answer['lines'][2] );
		self::assertTrue( $answer['has_more'] );
		self::assertLessThan( 6 * 1024 * 1024, $spent );
	}
}
