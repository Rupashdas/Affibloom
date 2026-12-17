<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductLookup;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG7: finding a product by id, link, slug or ASIN.
 */
final class ProductLookupTest extends TestCase {

	private InMemoryProductRepository $products;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $title ), '-' ) ) );
		$this->products = new InMemoryProductRepository();
	}

	private function lookup( string $default = '' ): ProductLookup {
		$settings = new InMemorySettingsRepository();
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );
		$service  = new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );

		return new ProductLookup( $service, $this->products, '' === $default ? null : static fn(): string => $default );
	}

	private function save( string $name, string $url, array $changes = array() ): Product {
		return $this->products->save( Product::draft( $name, AffiliateUrl::from_string( $url ), Settings::from_array( array() ) )->with( $changes ) );
	}

	public function test_each_way_of_naming_finds_the_same_product(): void {
		$saved  = $this->save(
			'Boots',
			'https://www.example.com/boots',
			array(
				'slug'      => 'boots',
				'old_slugs' => array( 'old-boots' ),
			)
		);
		$lookup = $this->lookup();

		foreach ( array( array( 'id' => $saved->id ), array( 'url' => 'https://WWW.example.com/boots/' ), array( 'slug' => 'boots' ), array( 'slug' => 'Old-Boots' ) ) as $key ) {
			$this->assertSame( $saved->id, $lookup->find( $key )?->id, json_encode( $key ) );
		}
	}

	public function test_a_retired_product_is_not_found_by_any_key(): void {
		$saved = $this->save(
			'Boots',
			'https://www.example.com/boots',
			array(
				'slug'      => 'boots',
				'old_slugs' => array( 'old-boots' ),
			)
		);
		$this->products->retire( $saved, 99 );
		$lookup = $this->lookup();

		foreach ( array( array( 'id' => $saved->id ), array( 'slug' => 'boots' ), array( 'slug' => 'old-boots' ) ) as $key ) {
			$this->assertNull( $lookup->find( $key ), json_encode( $key ) );
		}
	}

	public function test_nothing_found_is_null(): void {
		$this->save( 'Boots', 'https://www.example.com/boots', array( 'slug' => 'boots' ) );
		$lookup = $this->lookup();

		foreach ( array( array(), array( 'id' => 0 ), array( 'id' => 99 ), array( 'url' => 'not a link' ), array( 'url' => 'https://www.example.com/other' ), array( 'slug' => '' ), array( 'slug' => 'nobody' ), array( 'asin' => 'B0NOTHERE1' ) ) as $key ) {
			$this->assertNull( $lookup->find( $key ), json_encode( $key ) );
		}
	}

	public function test_an_asin_uses_the_given_store_or_the_sites_default(): void {
		$us = $this->save(
			'US',
			'https://www.amazon.com/dp/B0TEST0001',
			array(
				'type'           => ProductType::Amazon,
				'asin'           => 'B0TEST0001',
				'amazon_country' => 'us',
			)
		);
		$gb = $this->save(
			'GB',
			'https://www.amazon.co.uk/dp/B0TEST0001',
			array(
				'type'           => ProductType::Amazon,
				'asin'           => 'B0TEST0001',
				'amazon_country' => 'gb',
			)
		);

		$this->assertSame( $us->id, $this->lookup()->find( array( 'asin' => 'b0test0001' ) )?->id, 'No store and no setting: us.' );
		$this->assertSame( $gb->id, $this->lookup( 'gb' )->find( array( 'asin' => 'B0TEST0001' ) )?->id, "The site's default store." );
		$this->assertSame(
			$gb->id,
			$this->lookup()->find(
				array(
					'asin'    => 'B0TEST0001',
					'country' => 'GB',
				)
			)?->id
		);
		$this->assertNull(
			$this->lookup()->find(
				array(
					'asin'    => 'B0TEST0001',
					'country' => 'zz',
				)
			)
		);
		$this->assertSame( $us->id, $this->lookup( 'zz' )->find( array( 'asin' => 'B0TEST0001' ) )?->id, 'A default that is no store falls back to us.' );
	}
}
