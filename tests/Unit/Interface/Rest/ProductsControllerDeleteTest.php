<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Variants\VariantService;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Domain\Table\TableStyle;
use Affibloom\Domain\Variant\SlugTaken;
use Affibloom\Domain\Variant\Variant;
use Affibloom\Domain\Variant\VariantKind;
use Affibloom\Infrastructure\WordPress\ProductPostType;
use Affibloom\Infrastructure\WordPress\WpSlugConflicts;
use Affibloom\Interface\Hooks\TableProductHooks;
use Affibloom\Interface\Rest\ProductResource;
use Affibloom\Interface\Rest\ProductsController;
use Affibloom\Interface\Rest\VariantsController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryVariantRepository;
use Affibloom\Tests\Unit\Fakes\TableKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use ReflectionClass;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';
require_once dirname( __DIR__ ) . '/../Stubs/WP_Post.php';

/**
 * Phase A, Task AG32: what DELETE /products, DELETE /products/{id} and POST /products/{id}/repoint answer, pinned before
 * trash-products, delete-product and repoint-product were built on the same services. The same tests pass before and after.
 */
final class ProductsControllerDeleteTest extends TestCase {

	private InMemoryProductRepository $products;

	private InMemoryLinkLocations $locations;

	protected function setUp(): void {
		parent::setUp();
		$this->products  = new InMemoryProductRepository();
		$this->locations = new InMemoryLinkLocations();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( mixed ...$args ): string => is_array( $args[0] ) ? $args[1] . '?' . urldecode( http_build_query( $args[0] ) ) : $args[2] . '&' . $args[0] . '=' . $args[1] );
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $title ), '-' ) ) );
	}

	private function service(): ProductService {
		$settings = new InMemorySettingsRepository( array() );
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );

		return new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon(), $this->locations );
	}

	private function controller(): ProductsController {
		$service = $this->service();
		$search  = ( new ReflectionClass( \Affibloom\Application\Amazon\AmazonSearchService::class ) )->newInstanceWithoutConstructor();

		return new ProductsController( $service, new ProductResource(), new GroupService( new InMemoryGroupRepository(), $this->products ), $search, new WpSlugConflicts() );
	}

	private function product( string $name ): int {
		return (int) $this->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://www.example.com/' . $name ), Settings::from_array( array() ) ) )->id;
	}

	/** A post uses the product, as the link index records it. */
	private function use_in_a_post( int $product_id ): void {
		$this->locations->replace_host(
			50,
			array(
				new LinkLocation(
					host_id: 50,
					host_url: 'https://example.test/?p=50',
					source: 'content',
					occurrence: 1,
					product_id: $product_id,
					link_type: 'product',
					display_type: 'Single',
					url: '[affibloom id="' . $product_id . '"]',
					url_md5: md5( (string) $product_id ),
				),
			)
		);
	}

	/** @param list<int> $ids */
	private function trash( array $ids ): WP_REST_Response|WP_Error {
		return $this->controller()->delete_many( new WP_REST_Request( array( 'ids' => $ids ) ) );
	}

	public function test_in_use_refuses_all_or_nothing(): void {
		$free = $this->product( 'free' );
		$used = $this->product( 'used' );
		$this->use_in_a_post( $used );

		$response = $this->trash( array( $free, $used ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'affibloom_in_use', $response->get_error_code() );
		$this->assertSame( 409, $response->get_error_data()['status'] );
		$this->assertSame( array( $used ), $response->get_error_data()['ids'] );
		$this->assertSame( array(), $this->products->trashed );
		$this->assertNotNull( $this->products->get( $free ) );

		$one = $this->controller()->delete( new WP_REST_Request( array( 'id' => $used ) ) );
		$this->assertSame( 'affibloom_in_use', $one->get_error_code() );
		$this->assertSame( array(), $this->products->deleted );
	}

	public function test_unpublished_ids_are_skipped(): void {
		$one   = $this->product( 'one' );
		$twice = $this->product( 'twice' );
		$this->trash( array( $twice ) );

		$response = $this->trash( array( $one, $twice, 999 ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( array( 'deleted' => array( $one ) ), $response->get_data()['data'] );
		$this->assertSame( array( $twice, $one ), $this->products->trashed );

		$gone = $this->controller()->delete( new WP_REST_Request( array( 'id' => $twice ) ) );
		$this->assertSame( 'affibloom_not_found', $gone->get_error_code(), 'A trashed product is not found by DELETE /products/{id}.' );
		$this->assertSame( 404, $gone->get_error_data()['status'] );
	}

	/** A product deleted for good leaves every table and loses its variants, through WordPress's `deleted_post` hooks. */
	public function test_delete_removes_the_product_from_tables_and_variants(): void {
		$kit     = new TableKit();
		$kit->products = $this->products;
		$tables  = $kit->service();
		$keep    = $this->product( 'keep' );
		$gone    = $this->product( 'gone' );
		$table   = $tables->create( 'Compare', TableStyle::Column );
		$table   = $tables->add_product( (int) $table->id, $table->revision, $keep );
		$tables->add_product( (int) $table->id, $table->revision, $gone );

		$taken    = new class() implements SlugTaken {
			public function by_other_variant( string $key, int $product_id ): bool {
				return false;
			}
			public function by_post( string $key ): bool {
				return false;
			}
			public function by_other_product( string $key, int $product_id ): bool {
				return false;
			}
		};
		$variants = new InMemoryVariantRepository();
		$variants->replace( $gone, array( new Variant( 1, $gone, 'Gone variant', 'gone-variant', VariantKind::Permalink ) ) );
		$variants->replace( $keep, array( new Variant( 2, $keep, 'Keep variant', 'keep-variant', VariantKind::Permalink ) ) );
		$template = ( new ReflectionClass( Template::class ) )->newInstanceWithoutConstructor();
		$cascade  = new VariantsController( $this->service(), new VariantService( $variants, $taken ), $template );
		$hook     = new TableProductHooks( $tables );

		// WordPress fires `deleted_post` with the post as it was, once wp_delete_post() has removed it.
		$this->products->on_delete = static function ( int $id ) use ( $cascade, $hook ): void {
			$post            = new WP_Post( (object) array( 'ID' => $id, 'post_type' => ProductPostType::NAME ) );
			$hook->deleted( $id, $post );
			$cascade->deleted( $id, $post );
		};

		$response = $this->controller()->delete( new WP_REST_Request( array( 'id' => $gone ) ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( array( 'id' => $gone, 'deleted' => true ), $response->get_data()['data'] );
		$this->assertSame( array( $gone ), $this->products->deleted );
		$saved = $tables->get( (int) $table->id );
		$this->assertSame( array( $keep ), $saved?->product_ids() );
		$this->assertSame( array(), $variants->for_parent( $gone ) );
		$this->assertCount( 1, $variants->for_parent( $keep ) );
	}

	public function test_repoint_checks_the_owner(): void {
		$mine  = $this->product( 'mine' );
		$other = $this->product( 'other' );
		$third = $this->product( 'third' );

		// The link typed belongs to the third product, not to the one the call names.
		$refused = $this->controller()->repoint( new WP_REST_Request( array( 'id' => $mine, 'to' => $other, 'url' => 'https://www.example.com/third' ) ) );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'affibloom_repoint_refused', $refused->get_error_code() );
		$this->assertSame( 400, $refused->get_error_data()['status'] );
		$this->assertSame( array(), $this->products->retired );
		$this->assertNotNull( $this->products->get( $mine ) );

		$done = $this->controller()->repoint( new WP_REST_Request( array( 'id' => $mine, 'to' => $other, 'url' => 'https://www.example.com/other' ) ) );

		$this->assertInstanceOf( WP_REST_Response::class, $done );
		$this->assertStringContainsString( 'id=' . $other, $done->get_data()['data']['redirect_to'] );
		$this->assertSame( array( $mine => $other ), $this->products->retired );
		$this->assertNotNull( $this->products->get( $third ) );
	}
}
