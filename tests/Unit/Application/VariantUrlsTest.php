<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Variants\VariantUrls;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Domain\Variant\Variant;
use Affibloom\Domain\Variant\VariantKind;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG7: each variant's address under the product's kind.
 */
final class VariantUrlsTest extends TestCase {

	public function test_rows_carry_id_name_key_and_the_address_under_the_given_home(): void {
		$product = Product::draft( 'Item', AffiliateUrl::from_string( 'https://www.example.com/x' ), Settings::from_array( array() ) );

		$rows = VariantUrls::rows( $product, array( new Variant( 7, 1, 'Red', 'red', VariantKind::Permalink ) ), 'https://site.test' );

		$this->assertSame( array( 'id', 'name', 'key', 'url' ), array_keys( $rows[0] ) );
		$this->assertStringStartsWith( 'https://site.test', $rows[0]['url'] );
		$this->assertSame( array(), VariantUrls::rows( $product, array(), 'https://site.test' ) );
	}

	public function test_an_amazon_product_gives_its_link_with_the_variant_s_tag(): void {
		$product = Product::draft( 'Item', AffiliateUrl::from_string( 'https://www.amazon.com/dp/B0TEST0001' ), Settings::from_array( array() ) )->with( array( 'type' => ProductType::Amazon ) );

		$rows = VariantUrls::rows( $product, array( new Variant( 9, 1, 'Site', 'site-20', VariantKind::AmazonTag ) ), 'https://site.test' );

		$this->assertStringContainsString( 'tag=site-20', $rows[0]['url'] );
	}
}
