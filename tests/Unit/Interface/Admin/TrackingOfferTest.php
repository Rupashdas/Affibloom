<?php
namespace Affibloom\Tests\Unit\Interface\Admin;

use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Admin\ProductScreen;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use ReflectionClass;

/**
 * Phase A, Task AG7: the product page's tracking-ID offer, pinned through the screen's own method.
 */
final class TrackingOfferTest extends TestCase {

	private function offer( Product $product, string $site_tag ): ?array {
		$class  = new ReflectionClass( ProductScreen::class );
		$screen = $class->newInstanceWithoutConstructor();
		$class->getProperty( 'product' )->setValue( $screen, $product );

		return $class->getMethod( 'tracking_offer' )->invoke( $screen, $site_tag );
	}

	private function product( string $url, ProductType $type ): Product {
		return Product::draft( 'Item', AffiliateUrl::from_string( $url ), Settings::from_array( array() ) )->with( array( 'type' => $type ) );
	}

	public function test_an_amazon_product_is_offered_its_tag_only_when_the_site_has_none(): void {
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		$tagged = $this->product( 'https://www.amazon.com/dp/B0TEST0001?tag=vault-20', ProductType::Amazon );
		$bare   = $this->product( 'https://www.amazon.com/dp/B0TEST0001', ProductType::Amazon );
		$other  = $this->product( 'https://www.example.com/x?tag=vault-20', ProductType::Other );
		$tab    = 'https://site.test/wp-admin/admin.php?page=affibloom-settings&tab=amazon';

		$this->assertSame(
			array(
				'tag'      => 'vault-20',
				'settings' => $tab,
			),
			$this->offer( $tagged, '' )
		);
		$this->assertSame(
			array(
				'tag'      => '',
				'settings' => $tab,
			),
			$this->offer( $bare, '' )
		);
		$this->assertNull( $this->offer( $tagged, 'site-20' ) );
		$this->assertNull( $this->offer( $other, '' ) );
	}
}
