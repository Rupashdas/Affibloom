<?php
namespace Affibloom\Tests\Unit\Interface\Preview;

use Affibloom\Application\Products\ProductNotFound;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Tests\Unit\Fakes\ProductPreviewKit;
use Affibloom\Tests\Unit\TestCase;

/**
 * Phase A, Task AG9: the product preview's builder, the second caller of what the REST route drew.
 */
final class ProductPreviewBuilderTest extends TestCase {

	private ProductPreviewKit $kit;

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new ProductPreviewKit();
		ProductPreviewKit::stub();
	}

	public function test_it_answers_html_styles_script_and_root(): void {
		$product = $this->kit->product();

		$answer = $this->kit->builder()->preview(
			(int) $product->id,
			array(
				'name'  => 'Changed name',
				'price' => '$19.00',
			)
		);

		$this->assertSame( array( 'html', 'styles', 'script', 'root' ), array_keys( $answer ) );
		$this->assertSame( 'BOX Changed name | $19.00', $answer['html'] );
		$this->assertNotSame( array(), $answer['styles'] );
		$this->assertMatchesRegularExpression( '#^https://site\.test/assets/front/box\.css\?ver=\d+$#', $answer['styles'][0] );
		$this->assertStringContainsString( 'box-layout.js', $answer['script'] );
		$this->assertStringContainsString( ':root', $answer['root'] );
	}

	public function test_nothing_is_saved(): void {
		$product = $this->kit->product();

		$this->kit->builder()->preview(
			(int) $product->id,
			array(
				'name'  => 'Changed name',
				'price' => '$19.00',
			)
		);

		$stored = $this->kit->products->get( (int) $product->id );
		$this->assertSame( 'Boots', $stored->name );
		$this->assertSame( '', $stored->price );
	}

	public function test_url_and_groups_are_ignored(): void {
		$product = $this->kit->product();

		$answer = $this->kit->builder()->preview(
			(int) $product->id,
			array(
				'url'    => 'https://www.other.test/elsewhere',
				'groups' => array( 3 ),
				'name'   => 'Renamed',
			)
		);

		$this->assertSame( 'BOX Renamed | ', $answer['html'] );
	}

	public function test_invalid_changes_fall_back_to_the_stored_product(): void {
		$product = $this->kit->product();

		$answer = $this->kit->builder()->preview(
			(int) $product->id,
			array(
				'name'  => '',
				'price' => '$5.00',
			)
		);

		$this->assertSame( 'BOX Boots | ', $answer['html'] );
	}

	public function test_an_amazon_product_brings_its_stored_data(): void {
		$product                                  = $this->kit->product(
			array(
				'type'           => ProductType::Amazon,
				'asin'           => 'B0PREVIEW1',
				'amazon_country' => 'us',
			)
		);
		$this->kit->amazon->rows['B0PREVIEW1|us'] = new AmazonProduct( 'B0PREVIEW1', 'us', 'Boots', '$42.00', 'USD', 'https://www.amazon.com/dp/B0PREVIEW1', 'https://www.amazon.com/dp/B0PREVIEW1?tag=t-20', '', false, '', 0, '', array(), 'creators', gmdate( 'Y-m-d H:i:s' ), false, 42.0 );

		$this->assertSame( 'BOX Boots | $42.00', $this->kit->builder()->preview( (int) $product->id, array() )['html'] );
	}

	public function test_a_missing_product_throws(): void {
		$this->expectException( ProductNotFound::class );

		$this->kit->builder()->preview( 4242, array() );
	}
}
