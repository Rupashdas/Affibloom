<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductLookup;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\ProductAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\Fakes\ProductViewKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG7: get-product.
 */
final class ProductAbilitiesTest extends TestCase {

	private ProductViewKit $kit;

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new ProductViewKit();
		Functions\when( '__' )->returnArg();
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $title ), '-' ) ) );
	}

	private function abilities(): array {
		$settings = new InMemorySettingsRepository();
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );
		$service  = new ProductService( $this->kit->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$lookup   = new ProductLookup( $service, $this->kit->products );
		$view     = $this->kit->view();

		return ( new ProductAbilities( static fn() => $lookup, static fn() => $view, static fn(): int => 1797588000 ) )->abilities();
	}

	private function ability(): Ability {
		return $this->abilities()[0];
	}

	private static function agents(): AgentSwitch {
		return new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};
	}

	private function run_ability( ?array $input ): mixed {
		return ( new Runner( self::agents(), AgentLogTest::silent() ) )->execute( $this->ability() )( $input );
	}

	private function product( array $changes = array() ): Product {
		return $this->kit->products->save( Product::draft( 'Boots', AffiliateUrl::from_string( 'https://www.example.com/boots' ), Settings::from_array( array() ) )->with( array( 'slug' => 'boots' ) + $changes ) );
	}

	public function test_the_ability_and_what_it_covers(): void {
		$ability = $this->ability();

		$this->assertCount( 1, $this->abilities() );
		$this->assertSame( 'affibloom/get-product', $ability->name );
		$this->assertSame( Category::Products, $ability->category );
		$this->assertSame( Toolset::Main, $ability->toolset );
		$this->assertTrue( $ability->annotations->readonly );
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );
		$this->assertStringContainsString( 'Amazon', $ability->description );
		$this->assertContains( 'ext:Api::product_with_link', $ability->covers );
		$this->assertContains( 'ext:Api::product_at_slug', $ability->covers );
	}

	public function test_the_input_schema_takes_each_key_and_requires_none(): void {
		$schema = $this->ability()->input_schema;

		$this->assertSame( array(), $schema['default'] );
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertArrayNotHasKey( 'required', $schema );
		$this->assertArrayNotHasKey( 'oneOf', $schema );
		$this->assertSame( array( 'id', 'url', 'slug', 'asin', 'country' ), array_keys( $schema['properties'] ) );
		$this->assertSame( 1, $schema['properties']['id']['minimum'] );
		$this->assertSame( array( 2, 2 ), array( $schema['properties']['country']['minLength'], $schema['properties']['country']['maxLength'] ) );
	}

	public function test_it_needs_the_products_capability(): void {
		$can = array( 'edit_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);
		$this->assertFalse( ( $this->ability()->permission )( array() ) );

		$can = array( 'affibloom_products' );
		$this->assertTrue( ( $this->ability()->permission )( array() ) );
	}

	public function test_each_way_of_naming_finds_the_same_product(): void {
		$product = $this->product( array( 'old_slugs' => array( 'old-boots' ) ) );

		foreach ( array( array( 'id' => $product->id ), array( 'url' => 'https://www.example.com/boots/' ), array( 'slug' => 'boots' ), array( 'slug' => 'old-boots' ) ) as $input ) {
			$answer = $this->run_ability( $input );
			$this->assertSame( $product->id, $answer['id'], json_encode( $input ) );
			$this->assertSame( 'Boots', $answer['name'] );
		}
	}

	public function test_an_amazon_product_is_found_by_asin_and_store(): void {
		$us = $this->product(
			array(
				'type'           => ProductType::Amazon,
				'asin'           => 'B0TEST0001',
				'amazon_country' => 'us',
				'slug'           => 'us',
			)
		);
		$gb = $this->product(
			array(
				'type'           => ProductType::Amazon,
				'asin'           => 'B0TEST0001',
				'amazon_country' => 'gb',
				'slug'           => 'gb',
				'url'            => AffiliateUrl::from_string( 'https://www.amazon.co.uk/dp/B0TEST0001' ),
			)
		);

		$this->assertSame( $us->id, $this->run_ability( array( 'asin' => 'B0TEST0001' ) )['id'] );
		$this->assertSame(
			$gb->id,
			$this->run_ability(
				array(
					'asin'    => 'B0TEST0001',
					'country' => 'gb',
				)
			)['id']
		);
	}

	public function test_two_keys_are_refused(): void {
		$product = $this->product();

		$result = $this->run_ability(
			array(
				'id'   => $product->id,
				'slug' => 'boots',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_invalid_input', $result->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
	}

	public function test_no_key_and_a_country_without_an_asin_are_refused(): void {
		foreach ( array(
			array(),
			null,
			array( 'country' => 'us' ),
			array(
				'id'      => 1,
				'country' => 'us',
			),
		) as $input ) {
			$result = $this->run_ability( $input );

			$this->assertInstanceOf( WP_Error::class, $result, json_encode( $input ) );
			$this->assertSame( 'affibloom_invalid_input', $result->get_error_code() );
			$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
		}
	}

	public function test_an_unknown_product_is_a_404(): void {
		foreach ( array( array( 'id' => 4242 ), array( 'slug' => 'nobody' ), array( 'url' => 'https://www.example.com/none' ), array( 'asin' => 'B0NOTHERE1' ) ) as $input ) {
			$result = $this->run_ability( $input );

			$this->assertInstanceOf( WP_Error::class, $result, json_encode( $input ) );
			$this->assertSame( 'affibloom_product_not_found', $result->get_error_code() );
			$this->assertSame( 'This product does not exist.', $result->get_error_message() );
			$this->assertSame( array( 'status' => 404 ), $result->get_error_data() );
		}
	}

	public function test_the_answer_matches_its_output_schema(): void {
		$plain  = $this->product();
		$amazon = $this->product(
			array(
				'type'           => ProductType::Amazon,
				'asin'           => 'B0TEST0001',
				'amazon_country' => 'us',
				'slug'           => 'a',
				'url'            => AffiliateUrl::from_string( 'https://www.amazon.com/dp/B0TEST0001?tag=v-20' ),
			)
		);
		$schema = $this->ability()->output_schema;

		foreach ( array( $plain->id, $amazon->id ) as $id ) {
			$answer = $this->run_ability( array( 'id' => $id ) );
			$this->assertSame( array(), OutputSchema::violations( $schema, $answer ) );
		}
		$this->assertEqualsCanonicalizing( array_keys( $schema['properties'] ), $schema['required'] );
	}

	public function test_the_services_are_built_only_when_called(): void {
		$built     = 0;
		$fail      = static function () use ( &$built ) {
			++$built;
			throw new LogicException( 'built' );
		};
		$abilities = ( new ProductAbilities( $fail, $fail, static fn(): int => 0 ) )->abilities();

		$this->assertCount( 1, $abilities );
		$this->assertSame( 0, $built );
	}
}
