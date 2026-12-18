<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Variants\VariantService;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Domain\Variant\SlugTaken;
use Affibloom\Interface\Rest\VariantsController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryVariantRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use ReflectionClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG33: what PUT /products/{id}/variants answers, pinned before set-product-variants was built on the same
 * cleaning (VariantInput). The same tests pass before and after.
 */
final class VariantsControllerTest extends TestCase {

	private InMemoryProductRepository $products;

	private InMemoryVariantRepository $variants;

	/** @var string The folder of the tiny row template the response draws. */
	private string $dir;

	/** @var string A key a post already uses. */
	private string $post_key = '';

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$this->variants = new InMemoryVariantRepository();
		$this->dir      = sys_get_temp_dir() . '/affibloom-variants-' . uniqid();
		mkdir( $this->dir . '/admin/partials', 0777, true );
		file_put_contents( $this->dir . '/admin/partials/variant-rows.php', '<?php echo "rows:" . count( $view["rows"] );' );
		Functions\when( '__' )->returnArg();
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		Functions\when( 'wp_kses_post' )->alias( static fn( string $text ): string => strip_tags( $text, '<b><i>' ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $title ), '-' ) ) );
	}

	protected function tearDown(): void {
		@unlink( $this->dir . '/admin/partials/variant-rows.php' );
		@rmdir( $this->dir . '/admin/partials' );
		@rmdir( $this->dir . '/admin' );
		@rmdir( $this->dir );
		parent::tearDown();
	}

	private function controller(): VariantsController {
		$settings = new InMemorySettingsRepository( array() );
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );
		$service  = new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$post_key = $this->post_key;
		$taken    = new class( $post_key ) implements SlugTaken {
			public function __construct( private string $post_key ) {}
			public function by_other_variant( string $key, int $product_id ): bool {
				return false;
			}
			public function by_post( string $key ): bool {
				return '' !== $this->post_key && $key === $this->post_key;
			}
			public function by_other_product( string $key, int $product_id ): bool {
				return false;
			}
		};
		$template = ( new ReflectionClass( Template::class ) )->newInstanceWithoutConstructor();
		$property = new \ReflectionProperty( Template::class, 'dir' );
		$property->setValue( $template, $this->dir );

		return new VariantsController( $service, new VariantService( $this->variants, $taken ), $template );
	}

	private function product( string $name = 'boots', ProductType $type = ProductType::Other ): int {
		return (int) $this->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://www.example.com/' . $name ), Settings::from_array( array() ) )->with( array( 'type' => $type, 'slug' => $name ) ) )->id;
	}

	private function replace( int $id, mixed $variants ): WP_REST_Response|WP_Error {
		return $this->controller()->replace( new WP_REST_Request( array( 'id' => $id, 'variants' => $variants ) ) );
	}

	public function test_a_permalink_list_is_cleaned_stored_and_answered_with_its_rows(): void {
		$id = $this->product();

		$empty = $this->replace( $id, array( array( 'name' => 'Red' ) ) );
		$this->assertSame( array( 'variants.0.key' ), array_keys( $empty->get_error_data()['fields'] ) );

		$response = $this->replace( $id, array( array( 'name' => '  <b>Blue</b><script>x</script> ', 'key' => ' Ball Blue! ' ), array( 'name' => 'Red', 'key' => 'Red' ) ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$data = $response->get_data()['data'];
		$this->assertSame( 2, $data['count'] );
		$this->assertSame( 'rows:2', $data['html'] );
		$this->assertSame(
			array(
				array( 'id' => 0, 'name' => '<b>Blue</b>x', 'key' => 'ball-blue', 'url' => 'https://site.test/ball-blue/' ),
				array( 'id' => 0, 'name' => 'Red', 'key' => 'red', 'url' => 'https://site.test/red/' ),
			),
			$data['variants']
		);
		$this->assertSame( array( 'ball-blue', 'red' ), array_map( static fn( $variant ): string => $variant->key, $this->variants->saved ) );
	}

	public function test_an_amazon_products_keys_are_tracking_ids_kept_as_text(): void {
		$id = $this->product( 'amazonboots', ProductType::Amazon );

		$response = $this->replace( $id, array( array( 'name' => 'Mine', 'key' => ' My-Tag-20 ' ) ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 'My-Tag-20', $response->get_data()['data']['variants'][0]['key'] );
		$this->assertSame( 'amazon_tag', $this->variants->saved[0]->kind->value );
	}

	public function test_an_empty_list_removes_every_variant(): void {
		$id = $this->product();
		$this->replace( $id, array( array( 'name' => 'Blue', 'key' => 'blue' ) ) );

		$response = $this->replace( $id, array() );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 0, $response->get_data()['data']['count'] );
		$this->assertSame( array(), $this->variants->saved );
	}

	public function test_a_refused_row_is_422_with_the_words_under_its_key_and_nothing_changes(): void {
		$id = $this->product();
		$this->replace( $id, array( array( 'name' => 'Blue', 'key' => 'blue' ) ) );
		$this->post_key = 'about';

		$response = $this->replace( $id, array( array( 'name' => 'About', 'key' => 'About' ) ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'affibloom_invalid_field', $response->get_error_code() );
		$this->assertSame( 422, $response->get_error_data()['status'] );
		$this->assertSame( array( 'variants.0.key' ), array_keys( $response->get_error_data()['fields'] ) );
		$this->assertSame( array( 'blue' ), array_map( static fn( $variant ): string => $variant->key, $this->variants->saved ) );

		$twice = $this->replace( $id, array( array( 'name' => 'A', 'key' => 'same' ), array( 'name' => 'B', 'key' => 'Same' ) ) );
		$this->assertSame( array( 'variants.1.key' ), array_keys( $twice->get_error_data()['fields'] ) );
	}

	public function test_a_product_that_does_not_exist_is_404(): void {
		$response = $this->replace( 999, array() );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'affibloom_product_not_found', $response->get_error_code() );
		$this->assertSame( 404, $response->get_error_data()['status'] );
	}
}
