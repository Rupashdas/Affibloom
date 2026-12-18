<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Products\DuplicateLink;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductNotFound;
use Affibloom\Application\Products\ProductSave;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Products\ValidationFailed;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG30: Save Changes as one use case, and its read-only check.
 */
final class ProductSaveTest extends TestCase {

	private InMemoryProductRepository $products;

	private InMemoryGroupRepository $groups;

	private InMemoryAmazonProducts $amazon;

	/** @var array{type: string, edit: string}|null Whoever uses the slug. */
	private ?array $conflict = null;

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$this->groups   = new InMemoryGroupRepository();
		$this->amazon   = new InMemoryAmazonProducts();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( $text ) );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $title ), '-' ) ) );
	}

	private function save(): ProductSave {
		$service  = $this->service();

		return new ProductSave( $service, new GroupService( $this->groups, $this->products ), fn( string $slug ): ?array => $this->conflict );
	}

	private function service(): ProductService {
		$settings = new InMemorySettingsRepository();
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );

		return new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, new AmazonDataService( new InMemoryCredentials(), new FakeAmazonCatalog(), $this->amazon, $this->products ) );
	}

	private function product( string $name = 'Boots', string $url = 'https://www.example.com/boots', array $changes = array() ): Product {
		return $this->products->save( Product::draft( $name, AffiliateUrl::from_string( $url ), Settings::from_array( array() ) )->with( $changes + array( 'slug' => sanitize_title( $name ) ) ) );
	}

	public function test_save_stores_the_fields_then_the_groups_and_answers_both(): void {
		$product = $this->product();
		$this->groups->create( 'Shoes', '' );

		$saved = $this->save()->save( (int) $product->id, array( 'name' => 'Better boots' ), array( 1, ' Winter ', 4.5, null ) );

		$this->assertSame( 'Better boots', $saved['product']->name );
		$this->assertSame( 'Better boots', $this->products->get( (int) $product->id )->name );
		$this->assertSame( array( 'Shoes', 'Winter' ), array_map( static fn( $group ): string => $group->name, $saved['groups'] ), 'Names are cleaned; what is not an id or a name is dropped' );
		$this->assertSame( array(), $saved['warnings'] );
	}

	public function test_groups_left_out_are_kept(): void {
		$product = $this->product();
		$this->groups->create( 'Shoes', '' );
		$this->groups->set_groups( (int) $product->id, array( 1 ) );

		$saved = $this->save()->save( (int) $product->id, array( 'badge' => 'Top' ), null );

		$this->assertSame( array( 1 ), array_map( static fn( $group ): int => $group->id, $saved['groups'] ) );
	}

	public function test_a_refused_save_stores_no_groups(): void {
		$product = $this->product();
		$this->groups->create( 'Shoes', '' );

		try {
			$this->save()->save( (int) $product->id, array( 'name' => '' ), array( 1 ) );
			$this->fail( 'ValidationFailed expected' );
		} catch ( ValidationFailed $refused ) {
			$this->assertSame( array( 'name' => 'required' ), $refused->errors );
		}

		$this->assertSame( array(), $this->groups->groups_of( array( (int) $product->id ) )[ (int) $product->id ] ?? array() );
	}

	public function test_a_duplicate_link_is_thrown_and_nothing_is_saved(): void {
		$product = $this->product();
		$other   = $this->product( 'Sandals', 'https://www.example.com/sandals' );

		try {
			$this->save()->save( (int) $product->id, array( 'url' => 'https://www.example.com/sandals' ), array( 1 ) );
			$this->fail( 'DuplicateLink expected' );
		} catch ( DuplicateLink $duplicate ) {
			$this->assertSame( $other->id, $duplicate->other->id );
		}

		$this->assertSame( 'https://www.example.com/boots', $this->products->get( (int) $product->id )->url->value() );
	}

	public function test_a_missing_product_is_not_found(): void {
		$this->expectException( ProductNotFound::class );

		$this->save()->save( 999, array( 'name' => 'x' ), null );
	}

	public function test_a_slug_conflict_fires_the_hook_and_is_a_warning(): void {
		$product        = $this->product();
		$this->conflict = array(
			'type' => 'Page',
			'edit' => 'https://site.test/wp-admin/post.php?post=9&action=edit',
		);
		Actions\expectDone( 'affibloom_slug_conflict' )->once()->with( (int) $product->id, 'boots', 'Page' );

		$saved = $this->save()->save( (int) $product->id, array( 'badge' => 'Top' ), null );

		$this->assertSame(
			array(
				array(
					'slug' => 'boots',
					'type' => 'Page',
					'edit' => 'https://site.test/wp-admin/post.php?post=9&action=edit',
				),
			),
			$saved['warnings']
		);
		$this->assertSame( 'Top', $this->products->get( (int) $product->id )->badge, 'The save stands' );
	}

	public function test_an_amazon_product_is_not_checked_for_a_slug_conflict(): void {
		$product        = $this->product( 'Amazon thing', 'https://www.amazon.com/dp/B000000000', array( 'type' => ProductType::Amazon ) );
		$this->conflict = array(
			'type' => 'Page',
			'edit' => '',
		);
		Actions\expectDone( 'affibloom_slug_conflict' )->never();

		$saved = $this->save()->save( (int) $product->id, array( 'badge' => 'Top' ), null );

		$this->assertSame( array(), $saved['warnings'] );
	}

	public function test_check_answers_the_refusals_by_field(): void {
		$product = $this->product();

		$this->assertSame( array(), $this->save()->check( (int) $product->id, array( 'name' => 'Fine' ) ) );
		$this->assertSame(
			array(
				'name' => 'required',
				'url'  => 'invalid_url',
			),
			$this->save()->check(
				(int) $product->id,
				array(
					'name' => '',
					'url'  => 'not a link at all',
				)
			)
		);
	}

	public function test_check_writes_nothing(): void {
		// A product named "Amazon" with an ASIN whose real name is stored: reading it with get() would rename it.
		$product = $this->product(
			'Amazon',
			'https://www.amazon.com/dp/B0STUBITEM',
			array(
				'type'           => ProductType::Amazon,
				'asin'           => 'B0STUBITEM',
				'amazon_country' => 'us',
			)
		);
		$this->amazon->save( new AmazonProduct( 'B0STUBITEM', 'us', 'Real Amazon name', '$5.00', 'USD', 'b', 'm', '', false, '', 0, '', array(), 'imported', '2026-11-09 00:11:00' ) );
		$this->conflict = array(
			'type' => 'Page',
			'edit' => '',
		);
		$this->groups->create( 'Shoes', '' );
		$products_before = $this->products->saved;
		$groups_before   = array( $this->groups->groups, $this->groups->members, $this->groups->orders );
		Actions\expectDone( 'affibloom_slug_conflict' )->never();

		$refused = $this->save()->check(
			(int) $product->id,
			array(
				'name'   => 'Changed',
				'url'    => 'https://www.example.com/other',
				'groups' => array( 1 ),
			)
		);

		$this->assertSame( array(), $refused );
		$this->assertEquals( $products_before, $this->products->saved, 'No product is stored, renamed or changed' );
		$this->assertSame( 'Amazon', $this->products->get( (int) $product->id )->name, 'check() did not rename it' );
		$this->assertSame( array( $this->groups->groups, $this->groups->members, $this->groups->orders ), $groups_before, 'No group is stored' );

		// Control: the fixture is one that get() renames, so the assertions above can fail.
		$this->assertSame( 'Real Amazon name', $this->service()->get( (int) $product->id )?->name );
	}

	public function test_check_of_a_missing_product_is_not_found(): void {
		foreach ( array( 0, -3, 999 ) as $id ) {
			try {
				$this->save()->check( $id, array( 'name' => 'x' ) );
				$this->fail( "ProductNotFound expected for $id" );
			} catch ( ProductNotFound $missing ) {
				$this->assertSame( (string) $id, $missing->getMessage() );
			}
		}
	}
}
