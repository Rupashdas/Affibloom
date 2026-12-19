<?php
namespace Affibloom\Tests\Unit\Extension;

use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Extension\ProductAccess;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use InvalidArgumentException;

/**
 * Tasks 26A, 26B: a helper imports a product as given (no request, no merge, its dates), reads its fields back, and
 * retires or trashes it; a refused field comes out as an InvalidArgumentException naming it.
 */
final class ProductAccessTest extends TestCase {

	private InMemoryProductRepository $products;

	/** Dates written, by product. @var array<int, array{0: string, 1: string}> */
	private array $dates = array();

	/** The dates WordPress holds for a product, as read back. @var array<int, array{0: string, 1: string}> */
	private array $stored = array();

	private ProductAccess $access;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		$this->products = new InMemoryProductRepository();
		$fetcher        = new FakePageFetcher();
		$resolver       = new LinkResolver( $fetcher );
		$settings       = new InMemorySettingsRepository();
		$links          = new LinkNormaliser( $resolver, $settings );
		$service        = new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$this->access   = new ProductAccess(
			$service,
			$this->products,
			function ( int $id, string $created, string $modified ): void {
				$this->dates[ $id ] = array( $created, $modified );
			},
			fn ( int $id ): ?array => $this->stored[ $id ] ?? null
		);
	}

	public function test_an_import_is_a_new_product_each_time_with_its_dates_and_amazon_s_type_from_the_link(): void {
		$first  = $this->access->import( array( 'name' => 'Shoe', 'url' => 'https://www.amazon.com/dp/B0TEST0001?tag=vbvault-20', 'badge' => 'Best' ), '2025-01-02 03:04:05', '2025-02-03 04:05:06' );
		$second = $this->access->import( array( 'name' => 'Shoe', 'url' => 'https://www.amazon.com/dp/B0TEST0001?tag=vbvault-20' ), '', '' );

		self::assertNotSame( $first, $second, 'Each record is its own product (F10 D1).' );
		$product = $this->products->get( $first );
		self::assertSame( ProductType::Amazon, $product->type );
		self::assertSame( 'B0TEST0001', $product->asin );
		self::assertSame( 'https://www.amazon.com/dp/B0TEST0001?tag=vbvault-20', $product->url->value() );
		self::assertSame( array( '2025-01-02 03:04:05', '2025-02-03 04:05:06' ), $this->dates[ $first ] );
		self::assertArrayNotHasKey( $second, $this->dates, 'No dates given: WordPress keeps its own.' );
		self::assertSame( 'Best', $this->access->fields( $first )['badge'] );
		self::assertArrayNotHasKey( 'id', $this->access->fields( $first ) );
	}

	/**
	 * Live's Lasso, 2026-12-01: 10 Mizuno products with `mizunousa.sjv.io` links have Lasso's base_domain
	 * `usa.mizuno.com`, where the links end, so its Link Opportunities matches them; the migrator copies it over.
	 */
	public function test_a_product_s_domain_is_set_in_lasso_s_form_and_an_empty_or_unknown_one_changes_nothing(): void {
		$id = $this->access->import( array( 'name' => 'Neo 2', 'url' => 'https://mizunousa.sjv.io/3k03Oy' ), '', '' );

		$this->access->set_domain( $id, ' WWW.usa.mizuno.com ' );
		$this->access->set_domain( $id, '' );
		$this->access->set_domain( 9999, 'example.com' );

		self::assertSame( array( $id => 'usa.mizuno.com' ), $this->products->domains );
		self::assertSame( 'usa.mizuno.com', $this->access->domain( $id ) );
		self::assertSame( '', $this->access->domain( 9999 ) );
	}

	/**
	 * Staging 2026-11-30, issue A: the migrator finds a product Affibloom made from a record's link, by the add flow's
	 * key (case and a trailing slash aside); 0 for no such product or for what is not a link.
	 */
	public function test_the_product_with_a_link_is_found_by_its_key(): void {
		$id = $this->access->import( array( 'name' => 'Neo 2', 'url' => 'https://mizunousa.sjv.io/3k03Oy' ), '', '' );

		self::assertSame( $id, $this->access->with_link( 'https://MIZUNOUSA.sjv.io/3k03Oy/' ) );
		self::assertSame( 0, $this->access->with_link( 'https://mizunousa.sjv.io/jR4ZQP' ) );
		self::assertSame( 0, $this->access->with_link( 'not a link' ) );
	}

	/**
	 * Staging 2026-11-30, second run: a link is imported as given (Lasso's carry their tag), but a bare ASIN is no link
	 * as given: it becomes the default store's product link tagged with the site's Tracking ID, as the add flow makes it;
	 * the 9 records made from an ASIN had answered at an untagged Amazon link.
	 */
	public function test_a_bare_asin_is_imported_as_the_store_link_with_the_site_s_tracking_id(): void {
		$settings = new InMemorySettingsRepository( array( 'tracking_id' => 'vbvault-20' ) );
		$links    = new LinkNormaliser( new LinkResolver( new FakePageFetcher() ), $settings );
		$access   = new ProductAccess( new ProductService( $this->products, new LinkResolver( new FakePageFetcher() ), $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() ), $this->products, static function (): void {} );

		$made  = $access->import( array( 'name' => 'ASICS Gel-Rocket 12', 'url' => 'b0f9hzl44v' ), '', '' );
		$given = $access->import( array( 'name' => 'Untagged', 'url' => 'https://www.amazon.com/dp/B0TEST0001' ), '', '' );

		self::assertSame( 'https://www.amazon.com/dp/B0F9HZL44V?tag=vbvault-20', $this->products->get( $made )->url->value() );
		self::assertSame( 'B0F9HZL44V', $this->products->get( $made )->asin );
		self::assertSame( 'https://www.amazon.com/dp/B0TEST0001', $this->products->get( $given )->url->value(), 'A link is imported as given.' );
	}

	public function test_a_refused_field_names_itself(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'url: invalid_url' );
		$this->access->import( array( 'name' => 'Shoe', 'url' => 'not a link' ), '', '' );
	}

	public function test_an_address_is_set_and_one_another_product_answers_at_is_refused(): void {
		Functions\when( 'sanitize_title' )->alias( static fn ( string $title ): string => trim( (string) preg_replace( '/[^a-z0-9_]+/', '-', strtolower( $title ) ), '-' ) );
		$one = $this->access->import( array( 'name' => 'One', 'url' => 'https://a.example/' ), '', '' );
		$two = $this->access->import( array( 'name' => 'Two', 'url' => 'https://b.example/' ), '', '' );

		$this->access->set_address( $one, 'amzn-one-long', array( 'one', 'Old One', 'amzn-one-long' ), false );

		self::assertSame(
			array(
				'slug'      => 'amzn-one-long',
				'old_slugs' => array( 'one', 'old-one' ),
				'cloak'     => false,
				'retired'   => false,
			),
			$this->access->address( $one )
		);
		self::assertNull( $this->access->address( 999 ) );
		self::assertSame( $one, $this->access->holder( 'old-one' ) );
		self::assertSame( 0, $this->access->holder( 'nobody' ) );

		$this->expectException( InvalidArgumentException::class );
		$this->access->set_address( $two, 'two', array( 'old-one' ), true );
	}

	/**
	 * Staging audit 2026-11-30: setting the address is no edit of the product, so it keeps its dates; on staging the
	 * slugs family had stamped 242 products with the migration's time, and the Dashboard, which lists by date changed as
	 * Lasso's does, lost Lasso's order.
	 */
	public function test_setting_an_address_keeps_the_product_s_dates(): void {
		Functions\when( 'sanitize_title' )->alias( static fn ( string $title ): string => trim( (string) preg_replace( '/[^a-z0-9_]+/', '-', strtolower( $title ) ), '-' ) );
		$one                  = $this->access->import( array( 'name' => 'One', 'url' => 'https://a.example/' ), '', '' );
		$this->stored[ $one ] = array( '2024-01-02 03:04:05', '2025-06-07 08:09:10' );

		$this->access->set_address( $one, 'amzn-one', array(), true );

		self::assertSame( array( '2024-01-02 03:04:05', '2025-06-07 08:09:10' ), $this->dates[ $one ] );
		self::assertSame( 'amzn-one', $this->access->address( $one )['slug'] );
	}

	/**
	 * Staging audit 2026-11-30: a change of fields through the API keeps the product's dates too (on Local the
	 * opportunities family's Detect Opportunities switch put two products at the Dashboard's top); a migration that
	 * means a date sets it itself.
	 */
	public function test_changing_fields_keeps_the_product_s_dates(): void {
		$one                  = $this->access->import( array( 'name' => 'One', 'url' => 'https://a.example/' ), '', '' );
		$this->stored[ $one ] = array( '2024-01-02 03:04:05', '2025-06-07 08:09:10' );

		$this->access->update( $one, array( 'is_opportunity' => false ) );

		self::assertSame( array( '2024-01-02 03:04:05', '2025-06-07 08:09:10' ), $this->dates[ $one ] );
		self::assertFalse( $this->access->fields( $one )['detect_opportunities'] );
	}

	/**
	 * The cutover rehearsal's F2: a retired product's address still answers, so a helper reads and moves it like a
	 * published one's, and the product stays retired.
	 */
	public function test_a_retired_product_s_address_is_read_and_moved_and_it_stays_retired(): void {
		Functions\when( 'sanitize_title' )->alias( static fn ( string $title ): string => trim( (string) preg_replace( '/[^a-z0-9_]+/', '-', strtolower( $title ) ), '-' ) );
		$live = $this->access->import( array( 'name' => 'Neo Jump', 'url' => 'https://a.example/' ), '', '' );
		$old  = $this->access->import( array( 'name' => 'Neo Jump old', 'url' => 'https://b.example/' ), '', '' );
		$this->access->set_address( $old, 'neo-jump-2', array(), true );
		$this->access->retire( $old, $live );

		self::assertSame( $old, $this->access->holder( 'neo-jump-2' ), 'A retired product answers at its slug.' );
		self::assertTrue( $this->access->address( $old )['retired'] );

		$this->access->set_address( $old, 'neo-jump-gone', array( 'neo-jump-old' ), true );

		self::assertSame( 'neo-jump-gone', $this->access->address( $old )['slug'] );
		self::assertSame( array( 'neo-jump-old' ), $this->access->address( $old )['old_slugs'] );
		self::assertSame( $live, $this->products->repointed_to( $old ), 'Still retired, pointing at the live product.' );
		self::assertNull( $this->products->get( $old ), 'Not published again.' );
		self::assertSame( 0, $this->access->holder( 'neo-jump-2' ), 'Its old address is free for the live record.' );
	}

	public function test_a_product_is_retired_pointing_at_another_or_trashed(): void {
		$target = $this->access->import( array( 'name' => 'Target', 'url' => 'https://a.example/' ), '', '' );
		$old    = $this->access->import( array( 'name' => 'Old', 'url' => 'https://b.example/' ), '', '' );
		$gone   = $this->access->import( array( 'name' => 'Gone', 'url' => 'https://c.example/' ), '', '' );

		$this->access->retire( $old, $target );
		$this->access->trash( $gone );
		$this->access->date( $gone, '2024-05-06 07:08:09', '2024-06-07 08:09:10' );

		self::assertSame( $target, $this->products->repointed_to( $old ) );
		self::assertNull( $this->access->fields( 999 ) );
		self::assertSame( array( '2024-05-06 07:08:09', '2024-06-07 08:09:10' ), $this->dates[ $gone ] );
	}

	/** Task AG32: the Extension API refuses an ID that is no Affibloom product, with the message it always had. */
	public function test_trash_refuses_a_post_that_is_not_a_product(): void {
		$product = $this->access->import( array( 'name' => 'Real', 'url' => 'https://a.example/' ), '', '' );

		try {
			$this->access->trash( 555 );
			self::fail( 'An ID that is not a product must be refused.' );
		} catch ( InvalidArgumentException $refused ) {
			self::assertSame( 'Could not trash product 555.', $refused->getMessage() );
		}
		self::assertSame( array(), $this->products->trashed, 'Nothing was trashed.' );

		$this->access->trash( $product );
		self::assertSame( array( $product ), $this->products->trashed );
	}

	/** Task AG53: a plain retire with no pointer (the Migrator's rows whose Lasso target has no product) still works. */
	public function test_retire_accepts_no_pointer(): void {
		$old = $this->access->import( array( 'name' => 'Old', 'url' => 'https://a.example/' ), '', '' );

		$this->access->retire( $old, 0 );

		self::assertSame( 0, $this->products->repointed_to( $old ) );
		self::assertNull( $this->products->get( $old ), 'Retired.' );
	}

	/** Task AG53: a pointer to something that is no Affibloom product is refused and the product stays as it was. */
	public function test_retire_refuses_a_dangling_pointer(): void {
		$old = $this->access->import( array( 'name' => 'Old', 'url' => 'https://a.example/' ), '', '' );

		try {
			$this->access->retire( $old, 987654 );
			self::fail( 'A pointer to a post that is no product must be refused.' );
		} catch ( InvalidArgumentException $refused ) {
			self::assertSame( 'to: not_a_product', $refused->getMessage() );
		}
		self::assertSame( array(), $this->products->retired, 'Nothing was retired.' );
		self::assertNotNull( $this->products->get( $old ) );
	}

	/** Task AG53: a product cannot be retired into itself. */
	public function test_retire_refuses_itself(): void {
		$old = $this->access->import( array( 'name' => 'Old', 'url' => 'https://a.example/' ), '', '' );

		try {
			$this->access->retire( $old, $old );
			self::fail( 'A product cannot point at itself.' );
		} catch ( InvalidArgumentException $refused ) {
			self::assertSame( 'to: same_product', $refused->getMessage() );
		}
		self::assertSame( array(), $this->products->retired );
		self::assertNotNull( $this->products->get( $old ) );
	}

	/** Task AG53: a trashed product (any status but auto-draft) is dated, as the Migrator dates trashed and retired ones. */
	public function test_date_accepts_a_trashed_product(): void {
		$gone = $this->access->import( array( 'name' => 'Gone', 'url' => 'https://c.example/' ), '', '' );
		$this->access->trash( $gone );

		$this->access->date( $gone, '2024-05-06 07:08:09', '2024-06-07 08:09:10' );

		self::assertSame( array( '2024-05-06 07:08:09', '2024-06-07 08:09:10' ), $this->dates[ $gone ] );
	}

	/** Task AG53: a page (or any post that is no product) is never dated through the API. */
	public function test_date_refuses_a_page(): void {
		try {
			$this->access->date( 555, '2024-05-06 07:08:09', '2024-06-07 08:09:10' );
			self::fail( 'A post that is no product must be refused.' );
		} catch ( InvalidArgumentException $refused ) {
			self::assertSame( 'No product 555.', $refused->getMessage() );
		}
		self::assertSame( array(), $this->dates, 'No date was written.' );
	}
}
