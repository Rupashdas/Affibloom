<?php
namespace Affibloom\Tests\Unit\Interface\Cli;

use Affibloom\Application\LinkIndex\LinkIndexRebuild;
use Affibloom\Domain\LinkIndex\LinkLocationRepository;
use Affibloom\Domain\LinkIndex\RebuildStateRepository;
use Affibloom\Domain\Monetize\NetworkRegistry;
use Affibloom\Interface\Cli\LinksCommand;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/Fakes/WpCliRecorder.php';

/**
 * Phase A, Task AG19: what `wp affibloom links detect` prints (pinned before NetworkDetection takes the logic).
 */
final class LinksCommandTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::$lines = array();
	}

	private function printed( string $url ): string {
		\WP_CLI::$lines = array();
		$registry = NetworkRegistry::from_array( require dirname( __DIR__, 4 ) . '/resources/networks.php' );
		$command  = new LinksCommand( ( new \ReflectionClass( LinkIndexRebuild::class ) )->newInstanceWithoutConstructor(), $this->createStub( LinkLocationRepository::class ), $this->createStub( RebuildStateRepository::class ), $registry );
		$command->detect( array( $url ), array() );

		return implode( "\n", \WP_CLI::$lines );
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
