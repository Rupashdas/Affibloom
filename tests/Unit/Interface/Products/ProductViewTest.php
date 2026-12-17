<?php
namespace Affibloom\Tests\Unit\Interface\Products;

use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Group\Group;
use Affibloom\Domain\LinkHealth\LinkIssue;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Domain\Variant\Variant;
use Affibloom\Domain\Variant\VariantKind;
use Affibloom\Interface\Rest\ProductResource;
use Affibloom\Tests\Unit\Fakes\ProductViewKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use DateTimeImmutable;

/**
 * Phase A, Task AG7: the product as an agent reads it.
 */
final class ProductViewTest extends TestCase {

	private const NOW = 1797588000; // 2026-12-18 10:00:00 UTC.

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
	}

	private function save( ProductViewKit $kit, array $changes = array() ): Product {
		return $kit->products->save( Product::draft( 'Boots', AffiliateUrl::from_string( 'https://www.example.com/boots' ), Settings::from_array( array() ) )->with( $changes ) );
	}

	public function test_it_starts_with_the_rest_fields_unchanged(): void {
		$kit                     = new ProductViewKit();
		$product                 = $this->save( $kit );
		$kit->groups->groups[3]  = new Group( 3, 'Shoes', 'shoes', '', 1 );
		$kit->groups->members[3] = array( (int) $product->id );

		$view = $kit->view()->of( $product, self::NOW );

		$expected = ( new ProductResource( new \Affibloom\Interface\PublicLinks( $kit->settings ) ) )->full( $product, array( $kit->groups->groups[3] ) );
		$this->assertSame( $expected, array_slice( $view, 0, count( $expected ) ) );
		$this->assertSame(
			array( 'domain', 'old_slugs', 'field_rows', 'variants', 'issue', 'amazon', 'clicks_30d', 'locations_count', 'tracking_offer', 'shortcodes' ),
			array_slice( array_keys( $view ), count( $expected ) )
		);
		$this->assertSame(
			array(
				'shortcode' => '[affibloom id="' . $product->id . '"]',
				'block'     => '<!-- wp:affibloom/product-box {"type":"single","productId":' . $product->id . '} /-->',
			),
			$view['shortcodes']
		);
	}

	public function test_variants_clicks_places_and_issue_bars(): void {
		$kit     = new ProductViewKit();
		$product = $this->save( $kit );
		$id      = (int) $product->id;
		$kit->variants->replace( $id, array( new Variant( 0, $id, 'Red', 'red', VariantKind::Permalink ) ) );
		$kit->clicks = array( $id => 12 );
		$kit->issues->save( new LinkIssue( $id, '404', 'https://www.example.com/boots', new DateTimeImmutable( '2026-12-01' ), false, null, new DateTimeImmutable( '2026-12-17' ) ) );
		$kit->closed = array( "$id:out-of-stock" => self::NOW + 100 );

		$view = $kit->view()->of( $product, self::NOW );

		$this->assertSame( array( 'Red' ), array_column( $view['variants'], 'name' ) );
		$this->assertStringStartsWith( 'https://site.test', $view['variants'][0]['url'] );
		$this->assertSame( 12, $view['clicks_30d'] );
		$this->assertSame( 0, $view['locations_count'] );
		$this->assertTrue( $view['issue']['broken'] );
		$this->assertFalse( $view['issue']['amazon_unchecked'] );
		$this->assertSame( array( '404', 'https://www.example.com/boots', '2026-12-01 00:00:00', false, '', '2026-12-17 00:00:00' ), array_values( $view['issue']['record'] ) );
		$this->assertSame(
			array(
				'broken'       => 0,
				'out_of_stock' => self::NOW + 100,
			),
			$view['issue']['dismissed_until']
		);
		$this->assertNull( $view['amazon'] );
		$this->assertNull( $view['tracking_offer'] );
	}

	public function test_an_amazon_product_carries_its_stored_row_and_its_tag_offer(): void {
		$kit                                     = new ProductViewKit();
		$product                                 = $this->save(
			$kit,
			array(
				'type'           => ProductType::Amazon,
				'asin'           => 'B0TEST0001',
				'amazon_country' => 'us',
				'url'            => AffiliateUrl::from_string( 'https://www.amazon.com/dp/B0TEST0001?tag=vault-20' ),
			)
		);
		$kit->amazon_rows->rows['B0TEST0001|us'] = new AmazonProduct( 'B0TEST0001', 'us', 'Boots by Amazon', '$20', 'USD', 'https://www.amazon.com/dp/B0TEST0001', 'https://www.amazon.com/dp/B0TEST0001?tag=vault-20', 'https://img.test/b.jpg', false, '', 0, '', array( 'Warm' ), 'api', '2026-12-17 00:00:00', true );

		$view = $kit->view()->of( $product, self::NOW );

		$this->assertSame( 'Boots by Amazon', $view['amazon']['name'] );
		$this->assertSame( array( 'Warm' ), $view['amazon']['features'] );
		$this->assertArrayNotHasKey( 'monetized_url', $view['amazon'] );
		$this->assertSame(
			array(
				'tag'          => 'vault-20',
				'settings_tab' => 'amazon',
			),
			$view['tracking_offer']
		);
		$this->assertTrue( $view['issue']['amazon_unchecked'] );
		$this->assertSame( array(), $kit->touched, 'Amazon was not asked.' );
	}

	public function test_a_site_with_a_tracking_id_gets_no_offer(): void {
		$kit     = new ProductViewKit( array( 'tracking_id' => 'site-20' ) );
		$product = $this->save(
			$kit,
			array(
				'type'           => ProductType::Amazon,
				'asin'           => 'B0TEST0001',
				'amazon_country' => 'us',
			)
		);

		$this->assertNull( $kit->view()->of( $product, self::NOW )['tracking_offer'] );
	}

	public function test_a_product_with_no_clicks_or_places_answers_zero(): void {
		$kit     = new ProductViewKit();
		$product = $this->save( $kit );

		$view = $kit->view()->of( $product, self::NOW );

		$this->assertSame( 0, $view['clicks_30d'] );
		$this->assertSame( 0, $view['locations_count'] );
		$this->assertSame( array(), $view['field_rows'] );
		$this->assertSame( array(), $view['variants'] );
		$this->assertSame( array(), $view['groups'] );
	}
}
