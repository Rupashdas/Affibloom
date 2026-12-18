<?php
namespace Affibloom\Tests\Unit\Application\Monetize;

use Affibloom\Application\Monetize\NetworkDetection;
use Affibloom\Domain\Monetize\NetworkRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG19: which affiliate network a link belongs to, and what it carries (no request, no write).
 */
final class NetworkDetectionTest extends TestCase {

	private static function detect( string $url ): ?array {
		$registry = NetworkRegistry::from_array( require dirname( __DIR__, 4 ) . '/resources/networks.php' );

		return ( new NetworkDetection( $registry ) )->detect( $url );
	}

	public function test_a_detected_network_answers_its_ids_and_deep_link(): void {
		$this->assertSame(
			array(
				'network'       => array(
					'slug' => 'impact',
					'name' => 'Impact',
				),
				'is_amazon'     => false,
				'auto_detected' => true,
				'affiliate_id'  => '3512787',
				'advertiser_id' => '9383',
				'deep_link'     => 'https://www.walmart.com/ip/1',
				'domain'        => 'walmart.com',
			),
			self::detect( 'https://goto.walmart.com/c/3512787/565706/9383?u=https%3A%2F%2Fwww.walmart.com%2Fip%2F1' )
		);
	}

	public function test_amazon_is_named_but_not_read(): void {
		$found = self::detect( 'https://www.amazon.com/dp/B0TEST0001?tag=me-20' );

		$this->assertSame( 'amazon_associates', $found['network']['slug'] );
		$this->assertTrue( $found['is_amazon'] );
		$this->assertFalse( $found['auto_detected'] );
		$this->assertSame( array( '', '', '', '' ), array( $found['affiliate_id'], $found['advertiser_id'], $found['deep_link'], $found['domain'] ) );
	}

	public function test_a_network_lasso_never_detects_is_named_without_ids(): void {
		$found = self::detect( 'https://everflow.io/abc' );

		$this->assertSame( 'everflow', $found['network']['slug'] );
		$this->assertFalse( $found['is_amazon'] );
		$this->assertFalse( $found['auto_detected'] );
		$this->assertSame( '', $found['affiliate_id'] );
	}

	public function test_an_ordinary_link_is_no_network(): void {
		$this->assertNull( self::detect( 'https://example.com/page' ) );
		$this->assertNull( self::detect( '' ) );
	}
}
