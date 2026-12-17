<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Shortcode\ShortcodeCodec;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Amazon\AmazonProductRepository;
use Affibloom\Domain\Fields\ProductFields;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Interface\Rest\EditorController;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use WP_Error;
use WP_REST_Request;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';
require_once dirname( __DIR__ ) . '/../Stubs/WP_Block_Type_Registry.php';

/**
 * Phase A, Task AG14: what POST /editor/shortcode answers, and how the block's display is written as text, pinned before
 * both moved into the shortcode codec.
 */
final class EditorControllerTest extends TestCase {

	private GroupService $groups;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		// WordPress's parser keeps quoted values and bare words; enough for these texts.
		Functions\when( 'shortcode_parse_atts' )->alias(
			static function ( string $text ): array {
				preg_match_all( '/(\w+)="([^"]*)"/', $text, $pairs, PREG_SET_ORDER );
				return array_column( $pairs, 2, 1 );
			}
		);
		$products     = new InMemoryProductRepository();
		$this->groups = new GroupService( new InMemoryGroupRepository(), $products );
	}

	protected function tearDown(): void {
		\WP_Block_Type_Registry::get_instance()->reset();
		parent::tearDown();
	}

	/** Registers a fake Product box block that prints the attributes it is given, defaults added as WordPress adds them. */
	private function block(): void {
		\WP_Block_Type_Registry::get_instance()->register_fake(
			'affibloom/product-box',
			new class() {
				public function prepare_attributes_for_render( array $attributes ): array {
					return $attributes + array( 'productId' => 0 );
				}

				public function render( array $attributes ): string {
					return 'BOX ' . json_encode( $attributes );
				}
			}
		);
	}

	/** @param list<string> $can What the current user may do. */
	private function user_can( array $can ): void {
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => in_array( $cap, $can, true ) );
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ): string => $url . '?' . http_build_query( $args ) );
	}

	private function preview( array $attributes ): mixed {
		return $this->controller()->preview( new WP_REST_Request( array( 'attributes' => $attributes ) ) );
	}

	private function controller(): EditorController {
		$products = new InMemoryProductRepository();

		return new EditorController(
			$products,
			$this->createStub( AmazonProductRepository::class ),
			new FieldsService( new InMemoryFieldRepository(), $products, new InMemoryFieldUsage( $products ) ),
			$this->groups
		);
	}

	private function read( string $text ): mixed {
		return $this->controller()->shortcode( new WP_REST_Request( array( 'text' => $text ) ) );
	}

	public function test_shortcode_text_reads_as_the_block(): void {
		$answer = $this->read( '  [affibloom id="7" badge="Best" rating="hide" title_type="h3"]  ' );

		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame( array( 'type', 'productId', 'groupId', 'tableId', 'overrides' ), array_keys( $answer->get_data()['data'] ) );
		$this->assertSame( 'single', $answer->get_data()['data']['type'] );
		$this->assertSame( 7, $answer->get_data()['data']['productId'] );
		$this->assertSame( 0, $answer->get_data()['data']['groupId'] );
		$this->assertSame( 0, $answer->get_data()['data']['tableId'] );
		$this->assertEquals(
			(object) array(
				'title_type' => 'h3',
				'badge'      => 'Best',
				'rating'     => 'hide',
			),
			$answer->get_data()['data']['overrides']
		);
		$this->assertIsObject( $answer->get_data()['data']['overrides'] );

		$table = $this->read( '[affibloom type="table" id="9"]' )->get_data()['data'];
		$this->assertSame( array( 'table', 0, 0, 9 ), array( $table['type'], $table['productId'], $table['groupId'], $table['tableId'] ) );

		$group = $this->groups->create( 'Best shoes', '' );
		$grid  = $this->read( '[affibloom type="list" group="' . $group->slug . '" bullets="square"]' )->get_data()['data'];
		$this->assertSame( array( 'list', 0, $group->id ), array( $grid['type'], $grid['productId'], $grid['groupId'] ) );
		$this->assertEquals( (object) array( 'bullets' => 'square' ), $grid['overrides'] );
	}

	public function test_bad_text_is_400(): void {
		foreach ( array( '', 'just words', '[other id="7"]', '[affibloom id="7"] and more', '[affibloom badge="x"]', '[affibloom type="link" id="7"]', '[affibloom id="x"]' ) as $text ) {
			$answer = $this->read( $text );

			$this->assertInstanceOf( WP_Error::class, $answer, $text );
			$this->assertSame( 'affibloom_invalid_display', $answer->get_error_code() );
			$this->assertSame( array( 'status' => 400 ), $answer->get_error_data() );
		}
	}

	public function test_an_unknown_group_slug_is_400(): void {
		$answer = $this->read( '[affibloom type="grid" group="no-such-group"]' );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_invalid_display', $answer->get_error_code() );
		$this->assertSame( 400, $answer->get_error_data()['status'] );
	}

	public function test_a_block_is_written_as_shortcode_text(): void {
		$group = $this->groups->create( 'Best shoes', '' );
		// The writing moved into the codec (Task AG15 removed the controller's private pass-through); the assertions are unchanged.
		$codec = new ShortcodeCodec( $this->groups );
		$text  = fn( array $attributes ): string => $codec->text( $attributes );

		$this->assertSame( '[affibloom id="7"]', $text( array( 'productId' => 7 ) ) );
		$this->assertSame(
			'[affibloom id="7" type="button" theme="Lab"]',
			$text(
				array(
					'type'      => 'button',
					'productId' => 7,
					'overrides' => array(
						'theme' => 'Lab',
						'title' => 'ignored',
					),
				)
			)
		);
		$this->assertSame(
			'[affibloom type="grid" group="' . $group->slug . '" columns="3"]',
			$text(
				array(
					'type'      => 'grid',
					'groupId'   => $group->id,
					'overrides' => array( 'columns' => '3' ),
				)
			)
		);
		$this->assertSame(
			'[affibloom type="table" id="9"]',
			$text(
				array(
					'type'      => 'table',
					'tableId'   => 9,
					'overrides' => array( 'anchor_id' => 'x' ),
				)
			)
		);
		$this->assertSame(
			'',
			$text(
				array(
					'type'    => 'grid',
					'groupId' => 999,
				)
			)
		);
		$this->assertSame( '', $text( array() ) );
	}

	public function test_preview_answers_html_shortcode_and_edit_url(): void {
		$this->block();
		$this->user_can( array( 'affibloom_products' ) );

		$answer = $this->preview(
			array(
				'type'      => 'button',
				'productId' => 7,
				'overrides' => array( 'theme' => 'Lab' ),
			)
		);

		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame( array( 'data' ), array_keys( $answer->get_data() ) );
		$this->assertSame( array( 'html', 'shortcode', 'edit_url' ), array_keys( $answer->get_data()['data'] ) );
		$this->assertSame( 'BOX {"type":"button","productId":7,"overrides":{"theme":"Lab"}}', $answer->get_data()['data']['html'] );
		$this->assertSame( '[affibloom id="7" type="button" theme="Lab"]', $answer->get_data()['data']['shortcode'] );
		$this->assertSame( 'https://site.test/wp-admin/admin.php?page=affibloom-product&id=7', $answer->get_data()['data']['edit_url'] );

		$table = $this->preview(
			array(
				'type'    => 'table',
				'tableId' => 9,
			)
		)->get_data()['data'];
		$this->assertSame( '[affibloom type="table" id="9"]', $table['shortcode'] );
		$this->assertSame( 'https://site.test/wp-admin/admin.php?page=affibloom-table&id=9', $table['edit_url'] );

		$group = $this->groups->create( 'Best shoes', '' );
		$grid  = $this->preview(
			array(
				'type'    => 'grid',
				'groupId' => $group->id,
			)
		)->get_data()['data'];
		$this->assertSame( '', $grid['edit_url'] );
	}

	public function test_edit_url_is_empty_without_products_permission(): void {
		$this->block();
		$this->user_can( array( 'edit_posts' ) );

		$data = $this->preview( array( 'productId' => 7 ) )->get_data()['data'];

		$this->assertSame( array( 'html', 'shortcode', 'edit_url' ), array_keys( $data ) );
		$this->assertSame( '', $data['edit_url'] );
		$this->assertSame(
			'',
			$this->preview(
				array(
					'type'    => 'table',
					'tableId' => 9,
				)
			)->get_data()['data']['edit_url']
		);
	}

	public function test_an_unnamed_display_is_400(): void {
		$this->block();
		$this->user_can( array( 'affibloom_products' ) );

		foreach ( array(
			array(),
			array( 'type' => 'grid' ),
			array(
				'type'      => 'link',
				'productId' => 7,
			),
			array( 'type' => 'table' ),
			array( 'productId' => 0 ),
		) as $attributes ) {
			$answer = $this->preview( $attributes );

			$this->assertInstanceOf( WP_Error::class, $answer, json_encode( $attributes ) );
			$this->assertSame( 'affibloom_invalid_display', $answer->get_error_code() );
			$this->assertSame( array( 'status' => 400 ), $answer->get_error_data() );
		}
	}

	/** @param array<string, mixed> $changes */
	private function schema_product( InMemoryProductRepository $products, array $changes ): int {
		$product = new Product( null, 'Molten V5', AffiliateUrl::from_string( 'https://www.example.com/v5' ), ProductType::Other, true, true, false, true );

		return (int) $products->save( $product->with( $changes ) )->id;
	}

	private function schema( InMemoryProductRepository $products, InMemoryAmazonProducts $amazon, int $product, int $post = 0 ): mixed {
		$controller = new EditorController( $products, $amazon, new FieldsService( new InMemoryFieldRepository(), $products, new InMemoryFieldUsage( $products ) ), $this->groups );

		return $controller->schema(
			new WP_REST_Request(
				array(
					'product' => $product,
					'post'    => $post,
				)
			)
		);
	}

	public function test_schema_price_currency_and_the_usd_fallback(): void {
		Functions\when( 'get_post' )->alias( static fn( int $id ): ?object => 9 === $id ? (object) array( 'post_author' => 5 ) : null );
		Functions\when( 'get_the_author_meta' )->alias( static fn( string $field, int $user ): string => 'display_name' === $field && 5 === $user ? 'Ann' : '' );
		$products = new InMemoryProductRepository();
		$amazon   = new InMemoryAmazonProducts();

		// A product that is not Amazon's: its own price without tags, thousands separators dropped, two decimals; USD.
		$plain = $this->schema_product( $products, array( 'price' => '<b>$1,299.5</b>' ) );
		$products->save_fields(
			$plain,
			ProductFields::from_array(
				array(
					array( 'field' => ProductFields::RATING_ID, 'value' => '4.5' ),
					array( 'field' => ProductFields::PROS_ID, 'value' => "Light\n\n  Quiet \r\n" ),
					array( 'field' => ProductFields::CONS_ID, 'value' => 'Loud' ),
				)
			)
		);
		$answer = $this->schema( $products, $amazon, $plain, 9 );
		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame(
			array(
				'data' => array(
					'author'   => 'Ann',
					'price'    => '1299.50',
					'currency' => 'USD',
					'rating'   => '4.5',
					'pros'     => array( 'Light', 'Quiet' ),
					'cons'     => array( 'Loud' ),
				),
			),
			$answer->get_data()
		);

		// A product with no number in its price, no fields and no post.
		$bare   = $this->schema_product( $products, array( 'price' => 'Free' ) );
		$answer = $this->schema( $products, $amazon, $bare );
		$this->assertSame(
			array(
				'author'   => '',
				'price'    => '',
				'currency' => 'USD',
				'rating'   => '',
				'pros'     => array(),
				'cons'     => array(),
			),
			$answer->get_data()['data']
		);

		// An Amazon product with fresh API data: Amazon's price and currency; the product's own price is not read.
		$amazon_product = $this->schema_product(
			$products,
			array(
				'type'           => ProductType::Amazon,
				'asin'           => 'B0TESTASIN',
				'amazon_country' => 'gb',
				'price'          => '$1',
			)
		);
		$amazon->save( new AmazonProduct( 'B0TESTASIN', 'gb', 'Ball', '£12.5', 'GBP', 'b', 'm', 'i', false, '', 0, '', array(), 'creators', gmdate( 'Y-m-d H:i:s' ) ) );
		$data = $this->schema( $products, $amazon, $amazon_product )->get_data()['data'];
		$this->assertSame( array( '12.50', 'GBP' ), array( $data['price'], $data['currency'] ) );

		// Old or migrated data shows no price, and no currency is claimed.
		$amazon->save( new AmazonProduct( 'B0TESTASIN', 'gb', 'Ball', '£12.5', 'GBP', 'b', 'm', 'i', false, '', 0, '', array(), 'creators', '2020-01-01 00:00:00' ) );
		$data = $this->schema( $products, $amazon, $amazon_product )->get_data()['data'];
		$this->assertSame( array( '', 'GBP' ), array( $data['price'], $data['currency'] ) );

		$gone = $this->schema( $products, $amazon, 4040 );
		$this->assertInstanceOf( WP_Error::class, $gone );
		$this->assertSame( 'affibloom_not_found', $gone->get_error_code() );
		$this->assertSame( array( 'status' => 404 ), $gone->get_error_data() );
	}

	public function test_a_post_needs_edit_post(): void {
		$routes = array();
		Functions\when( 'register_rest_route' )->alias(
			static function ( string $namespace, string $route, array $args ) use ( &$routes ): void {
				$routes[ $route ] = $args;
			}
		);
		Functions\when( 'current_user_can' )->alias(
			static fn( string $cap, mixed ...$args ): bool => in_array( $cap . ':' . ( $args[0] ?? '' ), array( 'edit_posts:', 'edit_post:3' ), true )
		);
		$this->controller()->routes();
		$permission = $routes['/editor/schema']['permission_callback'];

		$this->assertTrue( $permission( new WP_REST_Request( array( 'product' => 7 ) ) ) );
		$this->assertTrue( $permission( new WP_REST_Request( array( 'product' => 7, 'post' => 0 ) ) ) );
		$this->assertTrue( $permission( new WP_REST_Request( array( 'product' => 7, 'post' => 3 ) ) ) );
		$this->assertFalse( $permission( new WP_REST_Request( array( 'product' => 7, 'post' => 4 ) ) ) );
		$this->assertSame( 0, $routes['/editor/schema']['args']['post']['minimum'] );
		$this->assertSame( 1, $routes['/editor/schema']['args']['product']['minimum'] );
	}
}
