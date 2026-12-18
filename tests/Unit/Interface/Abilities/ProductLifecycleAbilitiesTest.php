<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductRestore;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\ProductAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG32: trash-products, restore-products, delete-product and repoint-product, over the real ProductService
 * and ProductRestore on in-memory storage. No preview is built for the three destructive abilities (see the plan's
 * decision): a refusal without `confirm` changes nothing, and a `dry_run` is not accepted.
 */
final class ProductLifecycleAbilitiesTest extends TestCase {

	private InMemoryProductRepository $products;

	private InMemoryLinkLocations $locations;

	/** What Amazon data the service has; none unless a test stores some. */
	private ?InMemoryAmazonProducts $amazon_rows = null;

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_products' );

	protected function setUp(): void {
		parent::setUp();
		$this->products  = new InMemoryProductRepository();
		$this->locations = new InMemoryLinkLocations();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $title ), '-' ) ) );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$settings = new InMemorySettingsRepository();
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );
		$amazon   = null === $this->amazon_rows ? InMemoryAmazonProducts::without_amazon() : new AmazonDataService( new InMemoryCredentials(), new FakeAmazonCatalog(), $this->amazon_rows, $this->products );
		$service  = new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, $amazon, $this->locations );
		$restore  = new ProductRestore( $this->products );
		$never    = static function (): never {
			throw new LogicException( 'Not used by the lifecycle abilities.' );
		};

		return ( new ProductAbilities( $never, $never, static fn(): int => 0, $never, $never, $never, $never, $never, $never, $never, $never, static fn() => $service, static fn() => $restore ) )->abilities();
	}

	private function ability( string $name ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( 'affibloom/' . $name === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( "$name is not defined" );
	}

	private function call( string $name, array $input ): mixed {
		return ( new Runner( AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	private function product( string $name = 'Boots' ): int {
		return (int) $this->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://www.example.com/' . strtolower( $name ) ), Settings::from_array( array() ) )->with( array( 'slug' => strtolower( $name ) ) ) )->id;
	}

	private function use_in_a_post( int $product_id ): void {
		$this->locations->replace_host(
			50,
			array(
				new LinkLocation(
					host_id: 50,
					host_url: 'https://example.test/?p=50',
					source: 'content',
					occurrence: 1,
					product_id: $product_id,
					link_type: 'product',
					display_type: 'Single',
					url: '[affibloom id="' . $product_id . '"]',
					url_md5: md5( (string) $product_id ),
				),
			)
		);
	}

	/** What the store holds, to see that a refused call changed nothing. */
	private function store(): array {
		return array(
			'saved'   => array_map( static fn( Product $product ): int => (int) $product->id, $this->products->saved ),
			'trashed' => $this->products->trashed,
			'deleted' => $this->products->deleted,
			'retired' => $this->products->retired,
		);
	}

	private static function accepts( Ability $ability, array $input ): bool {
		return array() === ProductWriteAbilitiesTest::problems( $ability->input_schema, $input );
	}

	public function test_the_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$trash = $this->ability( 'trash-products' );
		$this->assertTrue( $trash->annotations->destructive );
		$this->assertFalse( $trash->annotations->readonly );
		$this->assertSame( Confirm::Always, $trash->confirm );
		$this->assertSame( array( 'rest:DELETE /products', 'ext:Api::trash_product' ), $trash->covers );
		$this->assertStringContainsString( 'restore-products', $trash->description );

		$restore = $this->ability( 'restore-products' );
		$this->assertFalse( $restore->annotations->destructive );
		$this->assertTrue( $restore->annotations->idempotent );
		$this->assertSame( Confirm::Never, $restore->confirm );
		$this->assertSame( array( 'new:restore-products' ), $restore->covers );
		$this->assertArrayNotHasKey( 'confirm', $restore->input_schema['properties'] );

		$delete = $this->ability( 'delete-product' );
		$this->assertTrue( $delete->annotations->destructive );
		$this->assertSame( Confirm::Always, $delete->confirm );
		$this->assertSame( array( 'rest:DELETE /products/(?P<id>\d+)' ), $delete->covers );
		foreach ( array( 'permanent', 'every comparison table', 'variants' ) as $words ) {
			$this->assertStringContainsString( $words, $delete->description );
		}

		$repoint = $this->ability( 'repoint-product' );
		$this->assertTrue( $repoint->annotations->destructive );
		$this->assertSame( Confirm::Always, $repoint->confirm );
		$this->assertSame( array( 'rest:POST /products/(?P<id>\d+)/repoint' ), $repoint->covers );

		foreach ( array( $trash, $delete, $repoint ) as $ability ) {
			$this->assertNull( $ability->preview, 'No preview, so no dry_run in the schema.' );
			$this->assertArrayHasKey( 'confirm', $ability->input_schema['properties'] );
			$this->assertArrayNotHasKey( 'dry_run', $ability->input_schema['properties'] );
			$this->assertNotContains( 'confirm', $ability->input_schema['required'] );
		}
	}

	public function test_the_schemas_accept_valid_input(): void {
		$this->assertTrue( self::accepts( $this->ability( 'trash-products' ), array( 'ids' => array( 3, 4 ), 'confirm' => true ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'trash-products' ), array( 'ids' => range( 1, 50 ) ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'restore-products' ), array( 'ids' => array( 3 ) ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'delete-product' ), array( 'id' => 3, 'confirm' => true ) ) );
		$this->assertTrue( self::accepts( $this->ability( 'repoint-product' ), array( 'id' => 3, 'to' => 4, 'confirm' => true ) ) );
	}

	public function test_the_ids_take_one_to_fifty_whole_numbers_each_once(): void {
		foreach ( array( 'trash-products', 'restore-products' ) as $name ) {
			$ids = $this->ability( $name )->input_schema['properties']['ids'];

			$this->assertSame( 1, $ids['minItems'], $name );
			$this->assertSame( 50, $ids['maxItems'], $name );
			$this->assertTrue( $ids['uniqueItems'], $name );
			$this->assertSame( 1, $ids['items']['minimum'], $name );
		}
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function bad_inputs(): array {
		return array(
			'trash: no ids'            => array( 'trash-products', array( 'confirm' => true ) ),
			'trash: 51 ids'            => array( 'trash-products', array( 'ids' => range( 1, 51 ) ) ),
			'trash: duplicate ids'     => array( 'trash-products', array( 'ids' => array( 3, 3 ) ) ),
			'trash: id zero'           => array( 'trash-products', array( 'ids' => array( 0 ) ) ),
			'trash: confirm a string'  => array( 'trash-products', array( 'ids' => array( 3 ), 'confirm' => 'yes' ) ),
			'trash: dry_run'           => array( 'trash-products', array( 'ids' => array( 3 ), 'dry_run' => true ) ),
			'restore: no ids'          => array( 'restore-products', array() ),
			'restore: 51 ids'          => array( 'restore-products', array( 'ids' => range( 1, 51 ) ) ),
			'restore: confirm'         => array( 'restore-products', array( 'ids' => array( 3 ), 'confirm' => true ) ),
			'delete: no id'            => array( 'delete-product', array( 'confirm' => true ) ),
			'delete: id zero'          => array( 'delete-product', array( 'id' => 0 ) ),
			'delete: ids not id'       => array( 'delete-product', array( 'ids' => array( 3 ) ) ),
			'delete: dry_run'          => array( 'delete-product', array( 'id' => 3, 'dry_run' => true ) ),
			'repoint: no to'           => array( 'repoint-product', array( 'id' => 3 ) ),
			'repoint: to zero'         => array( 'repoint-product', array( 'id' => 3, 'to' => 0 ) ),
			'repoint: a url'           => array( 'repoint-product', array( 'id' => 3, 'to' => 4, 'url' => 'https://a.example/' ) ),
		);
	}

	/**
	 * @dataProvider bad_inputs
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_the_schemas_reject_bad_input( string $name, array $input ): void {
		$this->assertFalse( self::accepts( $this->ability( $name ), $input ) );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function every_ability(): array {
		return array(
			'trash'   => array( 'trash-products', array( 'ids' => array( 1 ) ) ),
			'restore' => array( 'restore-products', array( 'ids' => array( 1 ) ) ),
			'delete'  => array( 'delete-product', array( 'id' => 1 ) ),
			'repoint' => array( 'repoint-product', array( 'id' => 1, 'to' => 2 ) ),
		);
	}

	/**
	 * @dataProvider every_ability
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_a_products_user_is_let_in_and_anyone_else_refused( string $name, array $input ): void {
		$permit = ( new Runner( AgentLogTest::silent() ) )->permit( $this->ability( $name ) );

		$this->caps = array( 'affibloom_products' );
		$this->assertTrue( $permit( $input ) );
		$this->caps = array( 'edit_posts', 'affibloom_insert_boxes', 'affibloom_settings', 'manage_options' );
		$this->assertFalse( $permit( $input ), 'Administrators hold affibloom_products through their role, not through manage_options.' );
		$this->caps = array();
		$this->assertFalse( $permit( $input ) );
	}

	/**
	 * @dataProvider every_ability
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_no_service_is_built_before_the_permission_check( string $name, array $input ): void {
		$built   = 0;
		$count   = static function () use ( &$built ): never {
			++$built;
			throw new LogicException( 'built' );
		};
		$ability = null;
		foreach ( ( new ProductAbilities( $count, $count, static fn(): int => 0, $count, $count, $count, $count, $count, $count, $count, $count, $count, $count ) )->abilities() as $candidate ) {
			if ( 'affibloom/' . $name === $candidate->name ) {
				$ability = $candidate;
			}
		}
		$this->caps = array();

		$this->assertFalse( ( new Runner( AgentLogTest::silent() ) )->permit( $ability )( $input ) );
		$this->assertSame( 0, $built );
	}

	public function test_trash_moves_the_products_and_answers_the_ids(): void {
		$one   = $this->product( 'One' );
		$two   = $this->product( 'Two' );
		$kept  = $this->product( 'Kept' );

		$answer = $this->call( 'trash-products', array( 'ids' => array( $two, $one, 999 ), 'confirm' => true ) );

		$this->assertSame( array( 'trashed' => array( $two, $one ) ), $answer );
		$this->assertSame( array( $two, $one ), $this->products->trashed );
		$this->assertNull( $this->products->get( $one ) );
		$this->assertNotNull( $this->products->get( $kept ) );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'trash-products' )->output_schema, $answer ) );
	}

	public function test_trash_in_use_is_409_with_the_ids_and_trashes_nothing(): void {
		$free = $this->product( 'Free' );
		$used = $this->product( 'Used' );
		$this->use_in_a_post( $used );

		$answer = $this->call( 'trash-products', array( 'ids' => array( $free, $used ), 'confirm' => true ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_in_use', $answer->get_error_code() );
		$this->assertSame( 409, $answer->get_error_data()['status'] );
		$this->assertSame( array( $used ), $answer->get_error_data()['ids'] );
		$this->assertSame( array(), $this->products->trashed );
		$this->assertNotNull( $this->products->get( $free ) );
	}

	public function test_restore_brings_trashed_products_back_and_skips_the_rest(): void {
		$trashed   = $this->product( 'Trashed' );
		$published = $this->product( 'Published' );
		$retired   = $this->product( 'Retired' );
		$target    = $this->product( 'Target' );
		$this->call( 'trash-products', array( 'ids' => array( $trashed ), 'confirm' => true ) );
		$this->products->retire( $this->products->get( $retired ), $target );

		$answer = $this->call( 'restore-products', array( 'ids' => array( $trashed, $published, $retired, 999 ) ) );

		$this->assertSame( array( $trashed ), $answer['restored'] );
		$this->assertSame(
			array(
				array( 'id' => $published, 'reason' => 'not_trashed' ),
				array( 'id' => $retired, 'reason' => 'not_trashed' ),
				array( 'id' => 999, 'reason' => 'not_a_product' ),
			),
			$answer['skipped']
		);
		$this->assertNotNull( $this->products->get( $trashed ) );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'restore-products' )->output_schema, $answer ) );
	}

	public function test_restore_asks_for_no_confirmation_and_a_repeat_changes_nothing(): void {
		$id = $this->product();
		$this->call( 'trash-products', array( 'ids' => array( $id ), 'confirm' => true ) );

		$first  = $this->call( 'restore-products', array( 'ids' => array( $id ) ) );
		$second = $this->call( 'restore-products', array( 'ids' => array( $id ) ) );

		$this->assertSame( array( $id ), $first['restored'] );
		$this->assertSame( array(), $second['restored'] );
		$this->assertSame( array( array( 'id' => $id, 'reason' => 'not_trashed' ) ), $second['skipped'] );
		$this->assertCount( 1, $this->products->saved );
	}

	public function test_delete_removes_one_product_for_good(): void {
		$gone = $this->product( 'Gone' );
		$kept = $this->product( 'Kept' );

		$answer = $this->call( 'delete-product', array( 'id' => $gone, 'confirm' => true ) );

		$this->assertSame( array( 'id' => $gone, 'deleted' => true ), $answer );
		$this->assertSame( array( $gone ), $this->products->deleted );
		$this->assertNotNull( $this->products->get( $kept ) );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'delete-product' )->output_schema, $answer ) );
	}

	public function test_delete_of_an_unknown_or_trashed_product_is_404_like_the_screen(): void {
		$trashed = $this->product( 'Trashed' );
		$this->call( 'trash-products', array( 'ids' => array( $trashed ), 'confirm' => true ) );

		foreach ( array( 999, $trashed ) as $id ) {
			$answer = $this->call( 'delete-product', array( 'id' => $id, 'confirm' => true ) );

			$this->assertInstanceOf( WP_Error::class, $answer );
			$this->assertSame( 'affibloom_not_found', $answer->get_error_code() );
			$this->assertSame( 404, $answer->get_error_data()['status'] );
		}
		$this->assertSame( array(), $this->products->deleted );
	}

	public function test_delete_of_a_product_in_use_is_409_and_deletes_nothing(): void {
		$used = $this->product( 'Used' );
		$this->use_in_a_post( $used );

		$answer = $this->call( 'delete-product', array( 'id' => $used, 'confirm' => true ) );

		$this->assertSame( 'affibloom_in_use', $answer->get_error_code() );
		$this->assertSame( 409, $answer->get_error_data()['status'] );
		$this->assertSame( array( $used ), $answer->get_error_data()['ids'] );
		$this->assertSame( array(), $this->products->deleted );
	}

	public function test_repoint_retires_the_product_in_favour_of_the_other(): void {
		$mine  = $this->product( 'Mine' );
		$other = $this->product( 'Other' );

		$answer = $this->call( 'repoint-product', array( 'id' => $mine, 'to' => $other, 'confirm' => true ) );

		$this->assertSame( array( 'retired' => $mine, 'to' => $other ), $answer );
		$this->assertSame( array( $mine => $other ), $this->products->retired );
		$this->assertNull( $this->products->get( $mine ) );
		$this->assertNotNull( $this->products->get( $other ) );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'repoint-product' )->output_schema, $answer ) );
	}

	public function test_delete_answers_rests_500_when_the_storage_refuses(): void {
		$id                     = $this->product( 'Stuck' );
		$this->products->deletes = false;

		$answer = $this->call( 'delete-product', array( 'id' => $id, 'confirm' => true ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_not_deleted', $answer->get_error_code() );
		$this->assertSame( 'Could not delete. Please try again.', $answer->get_error_message() );
		$this->assertSame( 500, $answer->get_error_data()['status'] );
		$this->assertSame( array(), $this->products->deleted );
	}

	public function test_a_refused_repoint_does_not_rename_the_target_it_read(): void {
		$this->amazon_rows = new InMemoryAmazonProducts();
		$this->amazon_rows->save( new AmazonProduct( 'B0STUBITEM', 'us', 'Mikasa V200W', '', 'USD', 'b', 'm', 'https://m.media-amazon.com/x.jpg', false, '', 0, '', array(), 'lasso', '2026-11-09 00:11:00' ) );
		$target = (int) $this->products->save(
			Product::draft( 'Amazon', AffiliateUrl::from_string( 'https://www.amazon.com/dp/B0STUBITEM' ), Settings::from_array( array() ) )->with(
				array(
					'type'           => ProductType::Amazon,
					'asin'           => 'B0STUBITEM',
					'amazon_country' => 'us',
				)
			)
		)->id;

		$answer = $this->call( 'repoint-product', array( 'id' => 999, 'to' => $target, 'confirm' => true ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_repoint_refused', $answer->get_error_code() );
		$this->assertSame( 'Amazon', $this->products->get( $target )?->name, 'Reading the target for a refused repoint renames nothing.' );
	}

	public function test_repoint_toward_the_higher_of_two_products_sharing_a_link_is_refused_in_plain_words(): void {
		$first  = $this->product( 'First' );
		$second = (int) $this->products->save( Product::draft( 'Second', AffiliateUrl::from_string( 'https://www.example.com/first' ), Settings::from_array( array() ) )->with( array( 'slug' => 'second' ) ) )->id;
		$third  = $this->product( 'Third' );
		$before = $this->store();

		$answer = $this->call( 'repoint-product', array( 'id' => $third, 'to' => $second, 'confirm' => true ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_repoint_refused', $answer->get_error_code() );
		$this->assertSame( 400, $answer->get_error_data()['status'] );
		$this->assertStringContainsString( 'Another product owns the target', $answer->get_error_message() );
		$this->assertStringNotContainsString( 'URL', $answer->get_error_message() );
		$this->assertSame( $before, $this->store() );

		$kept = $this->call( 'repoint-product', array( 'id' => $third, 'to' => $first, 'confirm' => true ) );
		$this->assertSame( array( 'retired' => $third, 'to' => $first ), $kept );
		$this->assertStringContainsString( 'share a link', $this->ability( 'repoint-product' )->description );
	}

	/** @return array<string, array{int, int}> A product that is missing is 999; "mine" and "other" are filled in by the test. */
	public static function refused_repoints(): array {
		return array(
			'the same product twice'      => array( 0, 0 ),
			'this product is not there'   => array( 999, 1 ),
			'the other is not there'      => array( 0, 999 ),
		);
	}

	/**
	 * @dataProvider refused_repoints
	 */
	public function test_repoint_that_does_not_fit_is_400_and_changes_nothing( int $from, int $to ): void {
		$this->product( 'Mine' );
		$this->product( 'Other' );
		$before = $this->store();
		// 0 means the first product, 1 the second, anything else an ID that is not there.
		$ids = array( 0 => 100, 1 => 101 );

		$answer = $this->call( 'repoint-product', array( 'id' => $ids[ $from ] ?? $from, 'to' => $ids[ $to ] ?? $to, 'confirm' => true ) );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_repoint_refused', $answer->get_error_code() );
		$this->assertSame( 400, $answer->get_error_data()['status'] );
		$this->assertSame( $before, $this->store() );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function destructive_calls(): array {
		return array(
			'trash'   => array( 'trash-products', array( 'ids' => array( 100, 101 ) ) ),
			'delete'  => array( 'delete-product', array( 'id' => 100 ) ),
			'repoint' => array( 'repoint-product', array( 'id' => 100, 'to' => 101 ) ),
		);
	}

	/**
	 * @dataProvider destructive_calls
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_without_confirm_true_the_answer_is_400_and_nothing_changes( string $name, array $input ): void {
		$this->product( 'One' );
		$this->product( 'Two' );
		$before = $this->store();

		foreach ( array( $input, $input + array( 'confirm' => false ) ) as $sent ) {
			$answer = $this->call( $name, $sent );

			$this->assertInstanceOf( WP_Error::class, $answer, $name );
			$this->assertSame( 'affibloom_confirm_required', $answer->get_error_code() );
			$this->assertSame( 400, $answer->get_error_data()['status'] );
			$this->assertSame( $before, $this->store(), "$name changed something without confirm" );
		}
		$this->assertCount( 2, $this->products->saved );
	}

	/**
	 * @dataProvider destructive_calls
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_confirm_true_runs_the_write( string $name, array $input ): void {
		$this->product( 'One' );
		$this->product( 'Two' );

		$answer = $this->call( $name, $input + array( 'confirm' => true ) );

		$this->assertNotInstanceOf( WP_Error::class, $answer );
		$this->assertNotSame( $this->store(), array( 'saved' => array( 100, 101 ), 'trashed' => array(), 'deleted' => array(), 'retired' => array() ) );
	}
}
