<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Products\TrackingOffer;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG7: the offer to save a link's tracking ID, as the service answers it.
 */
final class TrackingOfferTest extends TestCase {

	private function product( string $url, ProductType $type ): Product {
		return Product::draft( 'Item', AffiliateUrl::from_string( $url ), Settings::from_array( array() ) )->with( array( 'type' => $type ) );
	}

	public function test_an_amazon_product_is_offered_its_tag_only_when_the_site_has_none(): void {
		$tagged = $this->product( 'https://www.amazon.com/dp/B0TEST0001?tag=vault-20', ProductType::Amazon );
		$bare   = $this->product( 'https://www.amazon.com/dp/B0TEST0001', ProductType::Amazon );

		$this->assertSame(
			array(
				'tag'          => 'vault-20',
				'settings_tab' => 'amazon',
			),
			TrackingOffer::for( $tagged, '' )
		);
		$this->assertSame( '', TrackingOffer::for( $bare, '' )['tag'] );
		$this->assertNull( TrackingOffer::for( $tagged, 'site-20' ) );
		$this->assertNull( TrackingOffer::for( $this->product( 'https://www.example.com/x?tag=a-20', ProductType::Other ), '' ) );
	}
}
