<?php
namespace Affibloom\Tests\Unit\Interface\Cli;

use Affibloom\Application\LinkIndex\LinkIndexRebuild;
use Affibloom\Domain\LinkIndex\LinkLocationRepository;
use Affibloom\Domain\LinkIndex\RebuildStateRepository;
use Affibloom\Domain\Monetize\NetworkRegistry;
use Affibloom\Interface\Cli\LinksCommand;
use Affibloom\Tests\Unit\Fakes\LinkIndexKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

require_once dirname( __DIR__, 2 ) . '/Fakes/WpCliRecorder.php';

/**
 * Phase A, Task AG19: what `wp affibloom links detect` prints (pinned before NetworkDetection takes the logic).
 */
final class LinksCommandTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::$lines = array();
		Functions\when( 'number_format_i18n' )->alias( static fn( $number ): string => number_format( (float) $number ) );
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
	}

	private function printed( string $url ): string {
		\WP_CLI::$lines = array();
		$registry = NetworkRegistry::from_array( require dirname( __DIR__, 4 ) . '/resources/networks.php' );
		$command  = new LinksCommand( ( new \ReflectionClass( LinkIndexRebuild::class ) )->newInstanceWithoutConstructor(), $this->createStub( LinkLocationRepository::class ), $this->createStub( RebuildStateRepository::class ), $registry );
		$command->detect( array( $url ), array() );

		return implode( "\n", \WP_CLI::$lines );
	}

	/**
	 * What `wp affibloom links rebuild` prints, over the kit's posts (7 and 9 are indexed, each with three links; 8 is not).
	 *
	 * @param LinkIndexKit          $kit        The index and what was written to it.
	 * @param array<string, string> $assoc_args The command's options.
	 */
	private function rebuilt( LinkIndexKit $kit, array $assoc_args ): string {
		\WP_CLI::$lines = array();
		$command        = new LinksCommand( $kit->rebuild(), $this->createStub( LinkLocationRepository::class ), $this->createStub( RebuildStateRepository::class ) );
		$command->rebuild( array(), $assoc_args );

		return implode( "\n", \WP_CLI::$lines );
	}

	public function test_rebuild_indexes_every_post_and_says_so(): void {
		$kit = new LinkIndexKit();

		$this->assertSame( 'Success: Indexed 2 posts: 6 links (0 tied to 0 products).', $this->rebuilt( $kit, array() ) );
		$this->assertSame( array( 'replace 7', 'replace 9' ), $kit->rows->calls );
		$this->assertSame( array( 7, 9 ), $kit->indexed, 'The indexed action is told of each post' );
	}

	public function test_rebuild_of_one_post_indexes_only_that_post(): void {
		$kit = new LinkIndexKit();

		$this->assertSame( 'Success: Indexed 1 post: 3 links (0 tied to 0 products).', $this->rebuilt( $kit, array( 'post' => '9' ) ) );
		$this->assertSame( array( 'replace 9' ), $kit->rows->calls );
	}

	public function test_rebuild_of_a_post_that_is_not_indexed_removes_its_rows(): void {
		$kit = new LinkIndexKit();

		$this->assertSame( 'Success: Indexed 0 posts: 0 links (0 tied to 0 products).', $this->rebuilt( $kit, array( 'post' => '8' ) ) );
		$this->assertSame( array( 'delete 8' ), $kit->rows->calls );
	}

	public function test_a_dry_run_prints_the_types_and_would_index_and_writes_nothing(): void {
		$kit = new LinkIndexKit();

		$this->assertSame(
			"Product: 0 · Internal: 0 · External: 3 · SiteStripe: 0 · WpRecipeMaker: 0 · MvCreate: 0\nSuccess: Would index 1 post: 3 links (0 tied to 0 products).",
			$this->rebuilt( $kit, array( 'post' => '7', 'dry-run' => '1' ) )
		);
		$this->assertSame( array(), $kit->rows->calls, 'No write and no delete' );
		$this->assertSame( array(), $kit->indexed, 'No indexed action' );

		$this->rebuilt( $kit, array( 'dry-run' => '1', 'post' => '8' ) );
		$this->assertSame( array(), $kit->rows->calls, 'A post that is not indexed keeps its rows in a dry run' );
	}

	public function test_detect_prints_the_network_and_ids(): void {
		$this->assertSame( 'Impact (impact): affiliate 3512787, advertiser 9383, deep link https://www.walmart.com/ip/1, domain walmart.com', $this->printed( 'https://goto.walmart.com/c/3512787/565706/9383?u=https%3A%2F%2Fwww.walmart.com%2Fip%2F1' ) );
		$this->assertSame( 'ShareASale (shareasale): affiliate 2, advertiser 3, deep link shop.example, domain shop.example', $this->printed( 'https://shareasale.com/r.cfm?b=1&u=2&m=3&urllink=shop.example' ) );
		$this->assertSame( 'No known network.', $this->printed( 'https://example.com/page' ) );
	}

	public function test_amazon_is_ruled_out(): void {
		$this->assertSame( "Amazon Associates: not detected (Amazon is the Amazon import's)", $this->printed( 'https://www.amazon.com/dp/B0TEST0001' ) );
	}
}
