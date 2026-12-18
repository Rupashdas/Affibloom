<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Settings\LinkDefaultsService;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use PHPUnit\Framework\TestCase;

final class LinkDefaultsServiceTest extends TestCase {
	public function test_a_switch_is_set_on_every_product(): void {
		$repo = new InMemoryProductRepository();
		$repo->save( Product::draft( 'One', AffiliateUrl::from_string( 'https://a.example/1' ), Settings::from_array( array() ) ) );
		$repo->save( Product::draft( 'Two', AffiliateUrl::from_string( 'https://a.example/2' ), Settings::from_array( array() ) ) );

		$count = ( new LinkDefaultsService( $repo ) )->apply_to_all( 'new_tab', false );

		self::assertSame( 2, $count );
		foreach ( $repo->saved as $product ) {
			self::assertFalse( $product->new_tab );
			self::assertTrue( $product->nofollow );
		}
	}

	public function test_an_unknown_key_is_refused(): void {
		$this->expectException( \InvalidArgumentException::class );
		( new LinkDefaultsService( new InMemoryProductRepository() ) )->apply_to_all( 'allow_duplicates', true );
	}

	public function test_detect_opportunities_is_pushed_to_every_product(): void {
		$repo = new InMemoryProductRepository();
		$repo->save( Product::draft( 'One', AffiliateUrl::from_string( 'https://a.example/1' ), Settings::from_array( array() ) ) );
		$repo->save( Product::draft( 'Two', AffiliateUrl::from_string( 'https://a.example/2' ), Settings::from_array( array() ) ) );

		$count = ( new LinkDefaultsService( $repo ) )->apply_to_all( 'detect_opportunities', false );

		self::assertSame( 2, $count );
		self::assertSame( array( 'detect_opportunities' => false ), $repo->flags_set );
		foreach ( $repo->saved as $product ) {
			self::assertFalse( $product->detect_opportunities );
		}
	}

	public function test_a_new_product_takes_detect_opportunities_off_once_saved_off(): void {
		$product = Product::draft( 'One', AffiliateUrl::from_string( 'https://a.example/1' ), Settings::from_array( array( 'detect_opportunities' => false ) ) );

		self::assertFalse( $product->detect_opportunities );
	}

	public function test_link_cloaking_is_pushed_to_the_products_cloak_flag(): void {
		$repo = new InMemoryProductRepository();
		$repo->save( Product::draft( 'One', AffiliateUrl::from_string( 'https://a.example/1' ), Settings::from_array( array() ) ) );

		( new LinkDefaultsService( $repo ) )->apply_to_all( 'link_cloaking', false );

		self::assertSame( array( 'cloak' => false ), $repo->flags_set );
		self::assertFalse( $repo->saved[ array_key_first( $repo->saved ) ]->cloak );
	}

	public function test_count_affected_counts_the_products_whose_flag_differs_and_writes_nothing(): void {
		$repo = new InMemoryProductRepository();
		$repo->save( Product::draft( 'One', AffiliateUrl::from_string( 'https://a.example/1' ), Settings::from_array( array() ) ) );
		$repo->save( Product::draft( 'Two', AffiliateUrl::from_string( 'https://a.example/2' ), Settings::from_array( array( 'new_tab' => false ) ) ) );
		$before = $repo->saved;

		$service = new LinkDefaultsService( $repo );

		self::assertSame( 1, $service->count_affected( 'new_tab', false ), 'Only the first product is on' );
		self::assertSame( 1, $service->count_affected( 'new_tab', true ), 'Only the second is off' );
		self::assertSame( 0, $service->count_affected( 'nofollow', true ), 'Both already hold it' );
		self::assertSame( array(), $repo->flags_set, 'set_flag_for_all was never called' );
		self::assertEquals( $before, $repo->saved );
	}

	public function test_count_affected_asks_about_the_cloak_field_for_link_cloaking(): void {
		$repo = new InMemoryProductRepository();
		$repo->save( Product::draft( 'One', AffiliateUrl::from_string( 'https://a.example/1' ), Settings::from_array( array( 'link_cloaking' => false ) ) ) );

		self::assertSame( 1, ( new LinkDefaultsService( $repo ) )->count_affected( 'link_cloaking', true ) );
		self::assertSame( 0, ( new LinkDefaultsService( $repo ) )->count_affected( 'link_cloaking', false ) );
	}

	public function test_count_affected_refuses_a_key_that_is_not_a_link_default(): void {
		$this->expectException( \InvalidArgumentException::class );
		( new LinkDefaultsService( new InMemoryProductRepository() ) )->count_affected( 'allow_duplicates', true );
	}
}
