<?php
namespace Affibloom\Tests\Unit\Interface\Admin;

use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Domain\Variant\Variant;
use Affibloom\Domain\Variant\VariantKind;
use Affibloom\Interface\Admin\VariantRows;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG7: the Variants tab's rows, pinned before VariantUrls took them over.
 */
final class VariantRowsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
	}

	public function test_each_variant_gets_its_url(): void {
		$product  = Product::draft( 'Item', AffiliateUrl::from_string( 'https://www.example.com/x' ), Settings::from_array( array() ) );
		$variants = array(
			new Variant( 7, 1, 'Red', 'red', VariantKind::Permalink ),
			new Variant( 8, 1, 'Blue', 'blue', VariantKind::Permalink ),
		);

		$rows = VariantRows::of( $product, $variants );

		$this->assertSame( array( 7, 8 ), array_column( $rows, 'id' ) );
		$this->assertSame( array( 'id', 'name', 'key', 'url' ), array_keys( $rows[0] ) );
		$this->assertSame( array( 'Red', 'red' ), array( $rows[0]['name'], $rows[0]['key'] ) );
		$this->assertStringStartsWith( 'https://', $rows[0]['url'] );
		$this->assertNotSame( $rows[0]['url'], $rows[1]['url'] );
		$this->assertSame( array(), VariantRows::of( $product, array() ) );
	}

	public function test_an_amazon_product_gives_tagged_urls(): void {
		$product = Product::draft( 'Item', AffiliateUrl::from_string( 'https://www.amazon.com/dp/B0TEST0001' ), Settings::from_array( array() ) )->with( array( 'type' => ProductType::Amazon ) );

		$rows = VariantRows::of( $product, array( new Variant( 9, 1, 'Site', 'site-20', VariantKind::AmazonTag ) ) );

		$this->assertStringContainsString( 'tag=site-20', $rows[0]['url'] );
	}
}
