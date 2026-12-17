<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\OfflinePages;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG9 fix: the preview-product ability reads, so it must never reach the network.
 */
final class OfflinePagesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
	}

	private function preview_with( object $pages, InMemoryProductRepository $repo, int $id ): Product {
		$settings = new InMemorySettingsRepository( array( 'keep_genius_formatting' => false ) );
		$resolver = new LinkResolver( $pages );
		$links    = new LinkNormaliser( $resolver, $settings );
		$service  = new ProductService( $repo, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );

		return $service->preview( $id, array( 'buttons' => array( array( 'url' => 'https://geni.us/abc' ) ) ) );
	}

	public function test_it_answers_no_page_for_any_link(): void {
		$this->assertNull( ( new OfflinePages() )->fetch( 'https://geni.us/abc' ) );
	}

	public function test_a_preview_over_it_keeps_a_geni_us_button_as_typed_and_asks_nothing(): void {
		Functions\when( 'wp_remote_get' )->alias( static fn() => self::fail( 'No request may go out.' ) );
		Functions\when( 'wp_safe_remote_get' )->alias( static fn() => self::fail( 'No request may go out.' ) );
		$repo    = new InMemoryProductRepository();
		$product = $repo->save( Product::draft( 'Boots', AffiliateUrl::from_string( 'https://www.example.com/boots' ), Settings::from_array( array() ) ) );

		$drawn = $this->preview_with( new OfflinePages(), $repo, (int) $product->id );

		$this->assertSame( 'https://geni.us/abc', $drawn->buttons->to_array()[0]['url'] );
	}

	public function test_the_rest_preview_still_resolves_through_its_fetcher(): void {
		$repo    = new InMemoryProductRepository();
		$product = $repo->save( Product::draft( 'Boots', AffiliateUrl::from_string( 'https://www.example.com/boots' ), Settings::from_array( array() ) ) );
		$fetcher = new FakePageFetcher();

		$this->preview_with( $fetcher, $repo, (int) $product->id );

		$this->assertSame( array( 'https://geni.us/abc' ), $fetcher->asked );
	}
}
