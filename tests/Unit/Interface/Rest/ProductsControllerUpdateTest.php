<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Amazon\AmazonSearchService;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Infrastructure\WordPress\WpSlugConflicts;
use Affibloom\Interface\Rest\ProductResource;
use Affibloom\Interface\Rest\ProductsController;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use ReflectionClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG30: what PATCH /products/{id} answers, pinned before the update logic moved out of the controller into
 * ProductSave. The same tests pass before and after the move.
 */
final class ProductsControllerUpdateTest extends TestCase {

	private InMemoryProductRepository $products;

	private InMemoryGroupRepository $groups;

	/** @var list<object>|null The posts get_posts() answers: someone else uses the slug. */
	private ?array $posts = null;

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$this->groups   = new InMemoryGroupRepository();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ): string => $url . '?' . urldecode( http_build_query( $args ) ) );
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $title ), '-' ) ) );
		Functions\when( 'get_posts' )->alias( fn(): array => $this->posts ?? array() );
		Functions\when( 'get_post_type_object' )->justReturn( (object) array( 'labels' => (object) array( 'singular_name' => 'Page' ) ) );
		Functions\when( 'get_edit_post_link' )->justReturn( 'https://site.test/wp-admin/post.php?post=9&action=edit' );
	}

	private function controller(): ProductsController {
		$settings = new InMemorySettingsRepository();
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );
		$service  = new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$search   = ( new ReflectionClass( AmazonSearchService::class ) )->newInstanceWithoutConstructor();

		return new ProductsController( $service, new ProductResource(), new GroupService( $this->groups, $this->products ), $search, new WpSlugConflicts() );
	}

	private function product( string $name = 'Boots', string $url = 'https://www.example.com/boots', array $changes = array() ): Product {
		return $this->products->save( Product::draft( $name, AffiliateUrl::from_string( $url ), Settings::from_array( array() ) )->with( $changes + array( 'slug' => sanitize_title( $name ) ) ) );
	}

	private function patch( int $id, array $params ): WP_REST_Response|WP_Error {
		return $this->controller()->update( new WP_REST_Request( array( 'id' => $id ) + $params ) );
	}

	public function test_groups_are_saved_after_the_product(): void {
		$product = $this->product();
		$this->groups->create( 'Shoes', '' );

		$response = $this->patch( (int) $product->id, array( 'name' => 'Better boots', 'groups' => array( 1, 'Winter', 4.5, null ) ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$data = $response->get_data()['data'];
		$this->assertSame( 'Better boots', $this->products->get( (int) $product->id )->name );
		$this->assertSame( 'Better boots', $data['name'] );
		$this->assertSame(
			array(
				array(
					'id'   => 1,
					'name' => 'Shoes',
				),
				array(
					'id'   => 2,
					'name' => 'Winter',
				),
			),
			$data['groups']
		);
		$this->assertSame( array( 1, 2 ), array_map( static fn( $group ): int => $group->id, $this->groups->groups_of( array( (int) $product->id ) )[ (int) $product->id ] ) );
		$this->assertArrayNotHasKey( 'warnings', $response->get_data() );
	}

	public function test_a_refused_save_stores_no_groups_either(): void {
		$product = $this->product();
		$this->groups->create( 'Shoes', '' );

		$response = $this->patch( (int) $product->id, array( 'name' => '', 'groups' => array( 1 ) ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( array(), $this->groups->groups_of( array( (int) $product->id ) )[ (int) $product->id ] ?? array() );
	}

	public function test_a_slug_conflict_warns_and_fires_the_hook(): void {
		$product     = $this->product();
		$this->posts = array(
			(object) array(
				'ID'        => 9,
				'post_type' => 'page',
			),
		);
		Actions\expectDone( 'affibloom_slug_conflict' )->once()->with( (int) $product->id, 'boots', 'Page' );

		$response = $this->patch( (int) $product->id, array( 'badge' => 'Best' ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 'Best', $response->get_data()['data']['badge'] );
		$this->assertSame(
			array(
				array(
					'text' => 'Permalink boots is being used by Page. This product\'s link will not open until you change it.',
					'link' => 'https://site.test/wp-admin/post.php?post=9&action=edit',
				),
			),
			$response->get_data()['warnings']
		);
	}

	public function test_a_duplicate_link_answers_the_offer(): void {
		$product = $this->product();
		$other   = $this->product( 'Sandals', 'https://www.example.com/sandals' );

		$response = $this->patch( (int) $product->id, array( 'name' => 'Changed', 'url' => 'https://www.example.com/sandals' ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'affibloom_duplicate', $response->get_error_code() );
		$this->assertSame( 'This Product Already Exists', $response->get_error_message() );
		$data = $response->get_error_data();
		$this->assertSame( 409, $data['status'] );
		$this->assertSame( (int) $product->id, $data['from']['id'] );
		$this->assertSame( 'Boots', $data['from']['name'] );
		$this->assertSame( 'https://www.example.com/boots', $data['from']['url'] );
		$this->assertSame( (int) $other->id, $data['to']['id'] );
		$this->assertSame( 'https://www.example.com/sandals', $data['to']['url'] );
		$this->assertSame( array( 'id', 'name', 'url', 'page' ), array_keys( $data['to'] ) );
		$this->assertSame( 'Boots', $this->products->get( (int) $product->id )->name, 'Nothing is saved' );
	}

	public function test_unsent_fields_are_kept(): void {
		$product = $this->product( 'Boots', 'https://www.example.com/boots', array( 'badge' => 'Top', 'price' => '$20', 'new_tab' => false ) );

		$response = $this->patch( (int) $product->id, array( 'price' => '$25' ) );

		$data = $response->get_data()['data'];
		$this->assertSame( '$25', $data['price'] );
		$this->assertSame( 'Boots', $data['name'] );
		$this->assertSame( 'Top', $data['badge'] );
		$this->assertFalse( $data['new_tab'] );
		$this->assertSame( 'https://www.example.com/boots', $data['url'] );
		$this->assertSame( 'Top', $this->products->get( (int) $product->id )->badge );
	}

	public function test_invalid_fields_answer_422_with_fields(): void {
		$product = $this->product();

		$response = $this->patch( (int) $product->id, array( 'name' => '', 'url' => 'not a link at all' ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'affibloom_invalid', $response->get_error_code() );
		$data = $response->get_error_data();
		$this->assertSame( 422, $data['status'] );
		$this->assertSame( array( 'status', 'fields' ), array_keys( $data ), 'The answer keeps its key order: status, then fields' );
		$this->assertSame( array( 'name', 'url' ), array_keys( $data['fields'] ) );
		$this->assertSame( reset( $data['fields'] ), $response->get_error_message() );
		$this->assertSame( 'Boots', $this->products->get( (int) $product->id )->name );
	}

	public function test_a_missing_product_answers_404(): void {
		$response = $this->patch( 999, array( 'name' => 'x' ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'affibloom_not_found', $response->get_error_code() );
		$this->assertSame( 404, $response->get_error_data()['status'] );
	}
}
