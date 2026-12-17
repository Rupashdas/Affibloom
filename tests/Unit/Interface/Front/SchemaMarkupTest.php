<?php
namespace Affibloom\Tests\Unit\Interface\Front;

use Affibloom\Application\Box\BoxBuilder;
use Affibloom\Application\Box\RepointResolver;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Fields\ProductFields;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Interface\Front\SchemaMarkup;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/../Stubs/WP_Post.php';

/**
 * Phase A, Task AG16: the JSON-LD the front end prints in the head, pinned before its body moved into the editor schema
 * service: the same bytes, the escaping flags included.
 */
final class SchemaMarkupTest extends TestCase {

	private InMemoryProductRepository $products;
	private InMemoryAmazonProducts $amazon;
	/** @var list<array{string, array<string, string>}> What was printed. */
	private array $printed = array();

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$this->amazon   = new InMemoryAmazonProducts();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_the_author_meta' )->alias( static fn( string $field, int $user ): string => 'display_name' === $field && 5 === $user ? 'Ann' : '' );
		Functions\when( 'wp_print_inline_script_tag' )->alias(
			function ( string $json, array $attributes ): void {
				$this->printed[] = array( $json, $attributes );
			}
		);
	}

	private function markup(): SchemaMarkup {
		return new SchemaMarkup(
			new RepointResolver( $this->products ),
			$this->products,
			$this->amazon,
			new InMemorySettingsRepository(),
			new BoxBuilder( 'https://site.test/none.webp' )
		);
	}

	/** @param array<string, mixed> $changes */
	private function product( array $changes = array() ): int {
		$product = new Product( null, 'Molten <V5> & "Pro\'s"', AffiliateUrl::from_string( 'https://www.example.com/v5' ), ProductType::Other, true, true, false, true );

		return (int) $this->products->save( $product->with( $changes + array( 'price' => '$49.5', 'image_url' => 'https://img.test/v5.jpg' ) ) )->id;
	}

	/** @param array<string, mixed> $attributes */
	private function post_with_box( int $id, array $attributes ): void {
		$post = new \WP_Post( (object) array( 'ID' => 3, 'post_author' => 5, 'post_content' => 'content' ) );
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'parse_blocks' )->justReturn(
			array(
				array(
					'blockName'   => 'affibloom/product-box',
					'attrs'       => array( 'productId' => $id ) + $attributes,
					'innerHTML'   => '',
					'innerBlocks' => array(),
				),
			)
		);
	}

	public function test_the_printed_json_ld(): void {
		$id = $this->product();
		$this->products->save_fields(
			$id,
			ProductFields::from_array(
				array(
					array( 'field' => ProductFields::RATING_ID, 'value' => '4.5' ),
					array( 'field' => ProductFields::PROS_ID, 'value' => "Light\n" ),
					array( 'field' => ProductFields::CONS_ID, 'value' => 'Loud' ),
				)
			)
		);
		$this->post_with_box( $id, array( 'schemaReview' => true, 'schemaProsCons' => true ) );

		$this->markup()->print();

		$this->assertSame(
			'{"@context":"http:\/\/schema.org\/","@type":"Product","name":"Molten \u003CV5\u003E \u0026 \u0022Pro\u0027s\u0022","image":{"@context":"https:\/\/schema.org","@type":"ImageObject","url":"https:\/\/img.test\/v5.jpg"},"offers":{"@type":"Offer","price":"49.50","priceCurrency":"USD","availability":"https:\/\/schema.org\/InStock"},"review":{"@context":"https:\/\/schema.org","@type":"Review","author":{"@type":"Person","name":"Ann"},"reviewRating":{"@context":"https:\/\/schema.org","@type":"Rating","ratingValue":"4.5"},"positiveNotes":{"@context":"https:\/\/schema.org","@type":"ItemList","numberOfItems":1,"itemListElement":[{"@context":"https:\/\/schema.org","@type":"ListItem","position":1,"name":"Light"}]},"negativeNotes":{"@context":"https:\/\/schema.org","@type":"ItemList","numberOfItems":1,"itemListElement":[{"@context":"https:\/\/schema.org","@type":"ListItem","position":1,"name":"Loud"}]}}}',
			$this->printed[0][0]
		);
		$this->assertSame(
			array(
				'type'  => 'application/ld+json',
				'class' => 'affibloom-schema-markup-output',
			),
			$this->printed[0][1]
		);
		$this->assertCount( 1, $this->printed );
	}

	public function test_the_boxs_price_and_currency_replace_the_products_and_a_stored_currency_is_read(): void {
		$id = $this->product(
			array(
				'name'  => 'Plain',
				'type'  => ProductType::Amazon,
				'asin'  => 'B0TESTASIN',
				'price' => '$10',
			) + array( 'amazon_country' => 'gb' )
		);
		$this->amazon->save( new AmazonProduct( 'B0TESTASIN', 'gb', 'Plain', '£9.00', 'GBP', 'b', 'm', 'i', false, '', 0, '', array(), 'creators', '2026-12-18 10:00:00' ) );
		$this->post_with_box( $id, array( 'schemaReview' => true ) );

		$this->markup()->print();
		$this->assertStringContainsString( '"price":"10.00","priceCurrency":"GBP"', $this->printed[0][0] );

		$this->printed = array();
		$this->post_with_box( $id, array( 'schemaReview' => true, 'schemaPrice' => '$25', 'schemaPriceCurrency' => 'EUR' ) );
		$this->markup()->print();
		$this->assertStringContainsString( '"price":"25.00","priceCurrency":"EUR"', $this->printed[0][0] );
		$this->assertStringNotContainsString( 'positiveNotes', $this->printed[0][0] );
	}

	public function test_nothing_is_printed_without_a_post_a_box_that_asks_or_a_product_that_draws(): void {
		Functions\when( 'get_post' )->justReturn( null );
		$this->markup()->print();

		$id = $this->product();
		$this->post_with_box( $id, array() );
		$this->markup()->print();

		$this->post_with_box( 9999, array( 'schemaReview' => true ) );
		$this->markup()->print();

		$this->assertSame( array(), $this->printed );
	}
}
