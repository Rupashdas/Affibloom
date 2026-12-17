<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Domain\Group\Group;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\PublicLinks;
use Affibloom\Interface\Rest\ProductResource;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG7: the product as REST answers it, pinned before ProductView took the shaping over.
 */
final class ProductResourceTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
	}

	private function saved( string $name = 'Boots', array $changes = array() ): Product {
		$repo    = new InMemoryProductRepository();
		$product = Product::draft( $name, AffiliateUrl::from_string( 'https://www.example.com/boots' ), Settings::from_array( array() ) );

		return $repo->save( $product->with( $changes ) );
	}

	public function test_full_keys_and_order(): void {
		$product = $this->saved();

		$full = ( new ProductResource() )->full( $product, array( new Group( 4, 'Shoes', 'shoes', '', 2 ) ) );

		$this->assertSame(
			array(
				'id',
				'name',
				'url',
				'type',
				'asin',
				'button_text',
				'new_tab',
				'nofollow',
				'buttons',
				'primary_position',
				'theme',
				'image_url',
				'image_id',
				'badge',
				'price',
				'show_price',
				'show_features',
				'description',
				'disclosure',
				'sponsored',
				'show_disclosure',
				'prime',
				'slug',
				'cloak',
				'detect_opportunities',
				'public_link',
				'groups',
			),
			array_keys( $full )
		);
		$this->assertSame( (int) $product->id, $full['id'] );
		$this->assertSame( 'https://www.example.com/boots', $full['url'] );
		$this->assertSame( 'other', $full['type'] );
		$this->assertSame( '', $full['theme'] );
		$this->assertSame(
			array(
				array(
					'id'   => 4,
					'name' => 'Shoes',
				),
			),
			$full['groups']
		);
		$this->assertSame( array(), ( new ProductResource() )->full( $product )['groups'] );
	}

	public function test_public_link_with_and_without_links(): void {
		$product = $this->saved(
			'Boots',
			array(
				'cloak' => true,
				'slug'  => 'boots',
			)
		);
		$links   = new PublicLinks( new InMemorySettingsRepository( array( 'link_prefix' => 'go' ) ) );

		$this->assertSame( 'https://www.example.com/boots', ( new ProductResource() )->full( $product )['public_link'] );
		$this->assertSame( 'https://site.test/go/boots/', ( new ProductResource( $links ) )->full( $product )['public_link'] );
	}

	public function test_the_name_keeps_its_entities(): void {
		$product = $this->saved( 'Tom &amp; Jerry' );

		$this->assertSame( 'Tom &amp; Jerry', ( new ProductResource() )->full( $product )['name'] );
		$this->assertSame( 'Tom &amp; Jerry', ( new ProductResource() )->summary( $product )['name'] );
	}
}
