<?php
namespace Affibloom\Tests\Unit\Application\Schema;

use Affibloom\Application\Box\RepointResolver;
use Affibloom\Application\Schema\EditorSchema;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Fields\ProductFields;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Phase A, Task AG16: the schema panel's numbers and the head's JSON-LD, from one service that reads no global post and
 * takes its clock from its caller.
 */
final class EditorSchemaTest extends TestCase {

	private InMemoryProductRepository $products;
	private InMemoryAmazonProducts $amazon;

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$this->amazon   = new InMemoryAmazonProducts();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_post' )->alias( static fn( int $id ): ?object => 9 === $id ? (object) array( 'post_author' => 5 ) : null );
		Functions\when( 'get_the_author_meta' )->alias( static fn( string $field, int $user ): string => 'display_name' === $field && 5 === $user ? 'Ann' : '' );
	}

	private function schema(): EditorSchema {
		return new EditorSchema( $this->products, $this->amazon, new RepointResolver( $this->products ), static fn( Product $product ): string => 'https://img.test/' . $product->id . '.jpg' );
	}

	private static function moment( string $moment ): DateTimeImmutable {
		return new DateTimeImmutable( $moment, new DateTimeZone( 'UTC' ) );
	}

	/** @param array<string, mixed> $changes */
	private function product( array $changes = array() ): int {
		$product = new Product( null, 'Molten V5', AffiliateUrl::from_string( 'https://www.example.com/v5' ), ProductType::Other, true, true, false, true );

		return (int) $this->products->save( $product->with( $changes ) )->id;
	}

	private function amazon_product(): int {
		return $this->product(
			array(
				'type'           => ProductType::Amazon,
				'asin'           => 'B0TESTASIN',
				'amazon_country' => 'gb',
				'price'          => '$1',
			)
		);
	}

	public function test_a_product_that_is_not_there_has_no_fields_and_no_json_ld(): void {
		$flags = array(
			'review'    => true,
			'pros_cons' => true,
			'price'     => '',
			'currency'  => '',
		);

		$this->assertNull( $this->schema()->fields( 4040, 0, self::moment( '2026-12-18 10:00:00' ) ) );
		$this->assertNull( $this->schema()->jsonld( 4040, 0, $flags, self::moment( '2026-12-18 10:00:00' ) ) );
	}

	public function test_amazon_s_price_is_shown_only_when_fresh_at_the_given_moment(): void {
		$id = $this->amazon_product();
		$this->amazon->save( new AmazonProduct( 'B0TESTASIN', 'gb', 'Ball', '£12.5', 'GBP', 'b', 'm', 'i', false, '', 0, '', array(), 'creators', '2026-12-18 09:00:00' ) );

		$fresh = $this->schema()->fields( $id, 0, self::moment( '2026-12-18 10:00:00' ) );
		$old   = $this->schema()->fields( $id, 0, self::moment( '2026-12-20 10:00:00' ) );

		$this->assertSame( array( '12.50', 'GBP' ), array( $fresh['price'], $fresh['currency'] ) );
		$this->assertSame( array( '', 'GBP' ), array( $old['price'], $old['currency'] ) );
	}

	public function test_the_author_is_the_posts_and_no_post_is_looked_up_for_zero(): void {
		$id = $this->product();
		Functions\expect( 'get_post' )->never()->with( 0 );

		$this->assertSame( '', $this->schema()->fields( $id, 0, self::moment( '2026-12-18 10:00:00' ) )['author'] );
		$this->assertSame( 'Ann', $this->schema()->fields( $id, 9, self::moment( '2026-12-18 10:00:00' ) )['author'] );
		$this->assertSame( '', $this->schema()->fields( $id, 10, self::moment( '2026-12-18 10:00:00' ) )['author'] );
	}

	public function test_the_json_ld_reads_the_box_s_price_and_currency_the_stored_currency_and_the_post_s_author(): void {
		$id = $this->amazon_product();
		$this->amazon->save( new AmazonProduct( 'B0TESTASIN', 'gb', 'Ball', '£12.5', 'GBP', 'b', 'm', 'i', false, '', 0, '', array(), 'creators', '2026-12-18 09:00:00' ) );
		$this->products->save_fields(
			$id,
			ProductFields::from_array(
				array(
					array(
						'field' => ProductFields::RATING_ID,
						'value' => '4',
					),
				)
			)
		);
		$flags = array(
			'review'    => true,
			'pros_cons' => false,
			'price'     => '',
			'currency'  => '',
		);

		$own = json_decode( (string) $this->schema()->jsonld( $id, 9, $flags, self::moment( '2026-12-18 10:00:00' ) ), true );
		$box = json_decode(
			(string) $this->schema()->jsonld(
				$id,
				0,
				array(
					'price'    => '$25',
					'currency' => 'EUR',
				) + $flags,
				self::moment( '2026-12-18 10:00:00' )
			),
			true
		);

		$this->assertSame( array( '1.00', 'GBP', 'Ann', '4.0', 'https://img.test/' . $id . '.jpg' ), array( $own['offers']['price'], $own['offers']['priceCurrency'], $own['review']['author']['name'], $own['review']['reviewRating']['ratingValue'], $own['image']['url'] ) );
		$this->assertSame( array( '25.00', 'EUR', '' ), array( $box['offers']['price'], $box['offers']['priceCurrency'], $box['review']['author']['name'] ) );
	}

	public function test_it_reads_no_global_post_and_writes_nothing(): void {
		foreach ( array( 'update_option', 'update_post_meta', 'wp_update_post', 'wp_remote_get', 'wp_remote_post', 'do_action', 'is_singular' ) as $function ) {
			Functions\expect( $function )->never();
		}
		unset( $GLOBALS['post'] );
		$id = $this->product();

		$this->assertIsArray( $this->schema()->fields( $id, 0, self::moment( '2026-12-18 10:00:00' ) ) );
		$this->assertIsString(
			$this->schema()->jsonld(
				$id,
				0,
				array(
					'review'    => true,
					'pros_cons' => true,
					'price'     => '',
					'currency'  => '',
				),
				self::moment( '2026-12-18 10:00:00' )
			)
		);
		$this->assertArrayNotHasKey( 'post', $GLOBALS );
	}

	public function test_the_currency_is_usd_without_stored_amazon_data_and_blank_note_lines_are_left_out(): void {
		$plain  = $this->product( array( 'price' => '$9' ) );
		$amazon = $this->amazon_product();
		$this->products->save_fields(
			$plain,
			ProductFields::from_array(
				array(
					array(
						'field' => ProductFields::PROS_ID,
						'value' => "Light\n\n   \n Fast \n",
					),
					array(
						'field' => ProductFields::CONS_ID,
						'value' => "\n\n",
					),
				)
			)
		);

		$one = $this->schema()->fields( $plain, 0, self::moment( '2026-12-18 10:00:00' ) );
		$two = $this->schema()->fields( $amazon, 0, self::moment( '2026-12-18 10:00:00' ) );

		$this->assertSame( array( 'USD', '9.00', array( 'Light', 'Fast' ), array() ), array( $one['currency'], $one['price'], $one['pros'], $one['cons'] ) );
		$this->assertSame( array( 'USD', '1.00' ), array( $two['currency'], $two['price'] ) );
	}

	public function test_the_json_ld_cannot_close_its_script_tag_whatever_the_product_holds(): void {
		$id = $this->product( array( 'name' => 'Ball "Pro" it\'s </script><b> & co' ) );
		$ld = (string) $this->schema()->jsonld(
			$id,
			0,
			array(
				'review'    => true,
				'pros_cons' => true,
				'price'     => '',
				'currency'  => '',
			),
			self::moment( '2026-12-18 10:00:00' )
		);

		foreach ( array( '<', '>', '&', "'", '\\"' ) as $raw ) {
			$this->assertStringNotContainsString( $raw, $ld );
		}
		$this->assertStringContainsString( '\u003C\/script\u003E', $ld );
		$this->assertSame( 'Ball "Pro" it\'s </script><b> & co', json_decode( $ld, true )['name'] );
	}
}
