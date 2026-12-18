<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Clicks\ClickReport;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Jobs\JobSlots;
use Affibloom\Application\Locations\LocationService;
use Affibloom\Application\Upgrade\UpgradeLock;
use Affibloom\Application\Products\BackgroundJob;
use Affibloom\Application\Products\BulkAddService;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductLookup;
use Affibloom\Application\Products\ProductSave;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Amazon\RequestLog;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\BulkRun;
use Affibloom\Domain\Product\BulkRunRepository;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\ProductAbilities;
use Affibloom\Interface\Abilities\HiddenHosts;
use Affibloom\Interface\Abilities\RateGuard;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\HostAccess;
use Affibloom\Tests\Unit\Fakes\DashboardKit;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\FixedLocationClicks;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryRequestLedger;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\Fakes\ProductPreviewKit;
use Affibloom\Tests\Unit\Fakes\ProductViewKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG30: the update-product ability, over the real ProductSave and in-memory storage.
 */
final class ProductWriteAbilitiesTest extends TestCase {

	private const NOW = 1797588000;

	private ProductViewKit $kit;

	/** @var list<object>|null The posts get_posts() answers: someone else uses the slug. */
	private ?array $posts = null;

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_products' );

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new ProductViewKit();
		ProductPreviewKit::stub();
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
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
	}

	private function service(): ProductService {
		$settings = new InMemorySettingsRepository();
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );

		return new ProductService( $this->kit->products, $resolver, $settings, new ProductInput( $links ), $links, new AmazonDataService( new InMemoryCredentials(), new FakeAmazonCatalog(), $this->kit->amazon_rows, $this->kit->products ) );
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$service  = $this->service();
		$lookup   = new ProductLookup( $service, $this->kit->products );
		$save     = new ProductSave( $service, new GroupService( $this->kit->groups, $this->kit->products ), fn( string $slug ): ?array => null === $this->posts ? null : array(
			'type' => 'Page',
			'edit' => 'https://site.test/wp-admin/post.php?post=9&action=edit',
		) );
		$quota    = new GuardedCatalog( new FakeAmazonCatalog(), new InMemoryRequestLedger(), static fn(): float => (float) self::NOW );
		$view     = $this->kit->view();
		$never    = static function (): never {
			throw new LogicException( 'Not used by update-product.' );
		};

		return ( new ProductAbilities( static fn() => $lookup, static fn() => $view, static fn(): int => self::NOW, $never, $never, $never, $never, $never, static fn() => $save, static fn() => $quota, $never, $never, $never ) )->abilities();
	}

	private function ability(): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( 'affibloom/update-product' === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( 'update-product is not defined' );
	}

	private function call( array $input ): mixed {
		// update-product spends quota, so it needs a guard; this one has the whole day's quota and free slots.
		$free  = new class() implements UpgradeLock {
			public function acquire(): bool {
				return true;
			}
			public function release(): void {}
			public function is_held(): bool {
				return false;
			}
		};
		$guard = new RateGuard(
			new GuardedCatalog( new FakeAmazonCatalog(), new InMemoryRequestLedger( new RequestLog( gmdate( 'Y-m-d', 1797588000 ), 0, 0.0, 0 ) ), static fn(): float => 1797588000.0 ),
			new JobSlots( array( $free, $free ), new InMemorySettingsRepository( array( 'process_limit' => true ) ) )
		);

		return ( new Runner( AgentLogTest::silent(), static fn(): RateGuard => $guard ) )->execute( $this->ability() )( $input );
	}

	private function product( string $name = 'Boots', string $url = 'https://www.example.com/boots', array $changes = array() ): Product {
		return $this->kit->products->save( Product::draft( $name, AffiliateUrl::from_string( $url ), Settings::from_array( array() ) )->with( $changes + array( 'slug' => sanitize_title( $name ) ) ) );
	}

	/**
	 * A small JSON Schema check: the keywords this input schema uses.
	 *
	 * @param array<string, mixed> $schema The schema.
	 * @param mixed                $value  The value.
	 * @return list<string> What is wrong; empty when the value is accepted.
	 */
	public static function problems( array $schema, mixed $value, string $at = '$' ): array {
		$out   = array();
		$types = (array) ( $schema['type'] ?? array() );
		if ( array() !== $types ) {
			$ok = false;
			foreach ( $types as $type ) {
				$ok = $ok || match ( $type ) {
					'integer' => is_int( $value ),
					'string'  => is_string( $value ),
					'boolean' => is_bool( $value ),
					'array'   => is_array( $value ) && array_is_list( $value ),
					'object'  => is_array( $value ),
					'null'    => null === $value,
					default   => false,
				};
			}
			if ( ! $ok ) {
				return array( "$at: wrong type" );
			}
		}
		if ( is_int( $value ) && isset( $schema['minimum'] ) && $value < $schema['minimum'] ) {
			$out[] = "$at: below minimum";
		}
		if ( is_string( $value ) && isset( $schema['minLength'] ) && strlen( $value ) < $schema['minLength'] ) {
			$out[] = "$at: too short";
		}
		if ( is_array( $value ) && array_is_list( $value ) && ! in_array( 'object', $types, true ) ) {
			if ( isset( $schema['maxItems'] ) && count( $value ) > $schema['maxItems'] ) {
				$out[] = "$at: too many items";
			}
			if ( ! empty( $schema['uniqueItems'] ) && count( array_unique( $value, SORT_REGULAR ) ) !== count( $value ) ) {
				$out[] = "$at: duplicates";
			}
			foreach ( $value as $i => $item ) {
				$out = array_merge( $out, self::problems( $schema['items'] ?? array(), $item, "{$at}[{$i}]" ) );
			}
		} elseif ( is_array( $value ) ) {
			foreach ( $schema['required'] ?? array() as $name ) {
				if ( ! array_key_exists( $name, $value ) ) {
					$out[] = "$at.$name: required";
				}
			}
			foreach ( $value as $name => $item ) {
				if ( isset( $schema['properties'][ $name ] ) ) {
					$out = array_merge( $out, self::problems( $schema['properties'][ $name ], $item, "$at.$name" ) );
				} elseif ( false === ( $schema['additionalProperties'] ?? true ) ) {
					$out[] = "$at.$name: unknown key";
				}
			}
		}

		return $out;
	}

	private function accepts( array $input ): bool {
		return array() === self::problems( $this->ability()->input_schema, $input );
	}

	public function test_the_ability_and_what_it_covers(): void {
		$ability = $this->ability();

		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );
		$this->assertFalse( $ability->annotations->readonly );
		$this->assertFalse( $ability->annotations->destructive );
		$this->assertTrue( $ability->annotations->idempotent );
		$this->assertTrue( $ability->annotations->open_world );
		$this->assertTrue( $ability->spends_quota );
		$this->assertSame( Confirm::Never, $ability->confirm );
		$this->assertNotNull( $ability->preview );
		$this->assertArrayNotHasKey( 'confirm', $ability->input_schema['properties'] );
		$this->assertArrayHasKey( 'dry_run', $ability->input_schema['properties'] );
		$this->assertSame( array( 'id' ), $ability->input_schema['required'] );
		$this->assertSame(
			array( 'rest:POST /products/(?P<id>\d+)', 'rest:PUT /products/(?P<id>\d+)', 'rest:PATCH /products/(?P<id>\d+)', 'ext:Api::check_product', 'ext:Api::update_product' ),
			$ability->covers
		);
		foreach ( array( 'Amazon', 'repoint-product', 'dry_run', 'replace' ) as $word ) {
			$this->assertStringContainsString( $word, $ability->description );
		}
	}

	public function test_every_field_the_page_saves_is_typed_one_by_one(): void {
		$properties = $this->ability()->input_schema['properties'];

		foreach ( array( 'name', 'url', 'button_text', 'theme', 'image_url', 'badge', 'price', 'description', 'disclosure', 'permalink' ) as $field ) {
			$this->assertSame( 'string', $properties[ $field ]['type'], $field );
		}
		foreach ( array( 'new_tab', 'nofollow', 'sponsored', 'show_disclosure', 'prime', 'show_price', 'show_features', 'link_cloaking', 'is_opportunity' ) as $field ) {
			$this->assertSame( 'boolean', $properties[ $field ]['type'], $field );
		}
		$this->assertSame( 'integer', $properties['image_id']['type'] );
		$this->assertSame( 'integer', $properties['primary_position']['type'] );
		$this->assertSame( 'array', $properties['features']['type'] );
		$this->assertSame( 'array', $properties['buttons']['type'] );
		$this->assertFalse( $properties['buttons']['items']['additionalProperties'] );
		$this->assertSame( array( 'ids', 'names' ), array_keys( $properties['groups']['properties'] ) );
		$this->assertFalse( $properties['groups']['additionalProperties'] );
	}

	public function test_the_schema_accepts_valid_input(): void {
		$this->assertTrue( $this->accepts( array( 'id' => 5 ) ) );
		$this->assertTrue(
			$this->accepts(
				array(
					'id'          => 5,
					'name'        => 'Boots',
					'new_tab'     => false,
					'image_id'    => 0,
					'features'    => array( 'Warm' ),
					'buttons'     => array(
						array(
							'url'  => 'https://example.com',
							'text' => 'Buy',
						),
					),
					'groups'      => array(
						'ids'   => array( 1, 2 ),
						'names' => array( 'Winter' ),
					),
					'dry_run'     => true,
				)
			)
		);
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function bad_inputs(): array {
		return array(
			'no id'               => array( array( 'name' => 'x' ) ),
			'id zero'             => array( array( 'id' => 0 ) ),
			'unknown key'         => array(
				array(
					'id'    => 5,
					'color' => 'red',
				),
			),
			'name not a string'   => array(
				array(
					'id'   => 5,
					'name' => 12,
				),
			),
			'flag not a boolean'  => array(
				array(
					'id'      => 5,
					'new_tab' => 'yes',
				),
			),
			'negative image'      => array(
				array(
					'id'       => 5,
					'image_id' => -1,
				),
			),
			'button unknown key'  => array(
				array(
					'id'      => 5,
					'buttons' => array( array( 'colour' => 'red' ) ),
				),
			),
			'groups not an object' => array(
				array(
					'id'     => 5,
					'groups' => array( 1, 2 ),
				),
			),
			'groups unknown key'  => array(
				array(
					'id'     => 5,
					'groups' => array( 'slugs' => array( 'a' ) ),
				),
			),
			'group id not an int' => array(
				array(
					'id'     => 5,
					'groups' => array( 'ids' => array( 'a' ) ),
				),
			),
			'group id duplicated' => array(
				array(
					'id'     => 5,
					'groups' => array( 'ids' => array( 3, 3 ) ),
				),
			),
			'confirm is unknown'  => array(
				array(
					'id'      => 5,
					'confirm' => true,
				),
			),
		);
	}

	/**
	 * @dataProvider bad_inputs
	 *
	 * @param array<string, mixed> $input What the agent sent.
	 */
	public function test_the_schema_rejects_bad_input( array $input ): void {
		$this->assertFalse( $this->accepts( $input ) );
	}

	public function test_a_products_user_is_let_in_and_anyone_else_refused(): void {
		$permit = ( new Runner( AgentLogTest::silent() ) )->permit( $this->ability() );

		$this->caps = array( 'affibloom_products' );
		$this->assertTrue( $permit( array( 'id' => 5 ) ) );
		$this->caps = array( 'edit_posts', 'affibloom_insert_boxes', 'affibloom_settings' );
		$this->assertFalse( $permit( array( 'id' => 5 ) ) );
		$this->caps = array();
		$this->assertFalse( $permit( array( 'id' => 5 ) ) );
	}

	public function test_the_service_is_called_with_the_cleaned_input(): void {
		$product = $this->product( 'Boots', 'https://www.example.com/boots', array( 'badge' => 'Top' ) );
		$this->kit->groups->create( 'Shoes', '' );

		$answer = $this->call(
			array(
				'id'     => (int) $product->id,
				'name'   => 'Better boots',
				'price'  => '$25',
				'groups' => array(
					'ids'   => array( 1 ),
					'names' => array( 'Winter' ),
				),
			)
		);

		$stored = $this->kit->products->get( (int) $product->id );
		$this->assertSame( 'Better boots', $stored->name );
		$this->assertSame( '$25', $stored->price );
		$this->assertSame( 'Top', $stored->badge, 'A field not sent is not changed' );
		$this->assertSame( 'https://www.example.com/boots', $stored->url->value() );
		$this->assertSame( array( 1, 2 ), array_map( static fn( $group ): int => $group->id, $this->kit->groups->groups_of( array( (int) $product->id ) )[ (int) $product->id ] ) );
		$this->assertSame( array( 'Shoes', 'Winter' ), array_column( $answer['product']['groups'], 'name' ) );
	}

	public function test_a_call_without_groups_keeps_them(): void {
		$product = $this->product();
		$this->kit->groups->create( 'Shoes', '' );
		$this->kit->groups->set_groups( (int) $product->id, array( 1 ) );

		$answer = $this->call(
			array(
				'id'   => (int) $product->id,
				'name' => 'Renamed',
			)
		);

		$this->assertSame( array( 'Shoes' ), array_column( $answer['product']['groups'], 'name' ) );
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function empty_groups(): array {
		return array(
			'empty lists'  => array(
				array(
					'ids'   => array(),
					'names' => array(),
				),
			),
			'empty object' => array( array() ),
		);
	}

	/**
	 * @dataProvider empty_groups
	 *
	 * @param array<string, mixed> $groups What the agent sent as groups.
	 */
	public function test_groups_with_empty_lists_take_the_product_out_of_all( array $groups ): void {
		$product = $this->product();
		$this->kit->groups->create( 'Shoes', '' );
		$this->kit->groups->set_groups( (int) $product->id, array( 1 ) );

		$answer = $this->call(
			array(
				'id'     => (int) $product->id,
				'groups' => $groups,
			)
		);

		$this->assertSame( array(), $answer['product']['groups'] );
	}

	public function test_a_group_name_of_digits_is_a_name_never_a_group_id(): void {
		$product = $this->product();
		$this->kit->groups->create( 'Shoes', '' );

		$answer = $this->call(
			array(
				'id'     => (int) $product->id,
				'groups' => array( 'names' => array( '1' ) ),
			)
		);

		$this->assertSame( array( 'Shoes', '1' ), array_column( $this->kit->groups->groups, 'name' ) );
		$this->assertSame( array( 2 ), array_column( $answer['product']['groups'], 'id' ), 'The product joins the new group "1", not group 1' );
		$this->assertSame( array( '1' ), array_column( $answer['product']['groups'], 'name' ) );
	}

	public function test_the_output_passes_the_output_schema(): void {
		$product = $this->product();

		$answer = $this->call(
			array(
				'id'    => (int) $product->id,
				'price' => '$25',
			)
		);

		$this->assertIsArray( $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
		$this->assertFalse( $answer['dry_run'] );
		$this->assertSame( (int) $product->id, $answer['product']['id'] );
		$this->assertSame( '$25', $answer['product']['price'] );
		$this->assertSame( array(), $answer['warnings'] );
		$this->assertSame( GuardedCatalog::DAILY_LIMIT, $answer['quota_left_today'] );
		$this->assertArrayNotHasKey( 'html', $answer );
	}

	public function test_a_slug_conflict_is_a_warning_in_words_with_no_link(): void {
		$product     = $this->product();
		$this->posts = array();
		Actions\expectDone( 'affibloom_slug_conflict' )->once()->with( (int) $product->id, 'boots', 'Page' );

		$answer = $this->call(
			array(
				'id'    => (int) $product->id,
				'badge' => 'Best',
			)
		);

		$this->assertSame( array( 'Permalink boots is being used by Page. This product\'s link will not open until you change it.' ), $answer['warnings'] );
		$this->assertStringNotContainsString( 'wp-admin', (string) json_encode( $answer['warnings'] ) );
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
	}

	public function test_a_missing_product_is_a_404(): void {
		$result = $this->call(
			array(
				'id'   => 999,
				'name' => 'x',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_not_found', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}

	public function test_invalid_fields_are_a_422_with_a_message_for_each(): void {
		$product = $this->product();

		$result = $this->call(
			array(
				'id'   => (int) $product->id,
				'name' => '',
				'url'  => 'not a link at all',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_invalid', $result->get_error_code() );
		$data = $result->get_error_data();
		$this->assertSame( 422, $data['status'] );
		$this->assertSame( array( 'name', 'url' ), array_keys( $data['fields'] ) );
		$this->assertSame( 'Boots', $this->kit->products->get( (int) $product->id )->name );
	}

	public function test_a_duplicate_link_is_a_409_with_from_and_to_and_saves_nothing(): void {
		$product = $this->product();
		$other   = $this->product( 'Sandals', 'https://www.example.com/sandals' );

		$result = $this->call(
			array(
				'id'   => (int) $product->id,
				'name' => 'Changed',
				'url'  => 'https://www.example.com/sandals',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_duplicate', $result->get_error_code() );
		$this->assertStringContainsString( 'repoint-product', $result->get_error_message() );
		$data = $result->get_error_data();
		$this->assertSame( 409, $data['status'] );
		$this->assertSame( (int) $product->id, $data['from']['id'] );
		$this->assertSame( 'Boots', $data['from']['name'] );
		$this->assertSame( 'https://www.example.com/boots', $data['from']['url'] );
		$this->assertSame( (int) $other->id, $data['to']['id'] );
		$this->assertSame( 'https://www.example.com/sandals', $data['to']['url'] );
		$this->assertSame( array( 'id', 'name', 'url' ), array_keys( $data['from'] ) );
		$this->assertSame( array( 'id', 'name', 'url' ), array_keys( $data['to'] ) );
		$this->assertArrayNotHasKey( 'page', $data['from'] );
		$this->assertArrayNotHasKey( 'page', $data['to'] );
		$this->assertSame( 'Boots', $this->kit->products->get( (int) $product->id )->name );
	}

	public function test_a_dry_run_answers_dry_run_true_and_calls_check_only(): void {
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
		$this->kit->amazon_rows->save( new AmazonProduct( 'B0STUBITEM', 'us', 'Real Amazon name', '$5.00', 'USD', 'b', 'm', '', false, '', 0, '', array(), 'imported', '2026-11-09 00:11:00' ) );
		$this->kit->groups->create( 'Shoes', '' );
		$before = $this->kit->products->saved;
		Actions\expectDone( 'affibloom_slug_conflict' )->never();
		$this->posts = array();

		$answer = $this->call(
			array(
				'id'      => (int) $product->id,
				'name'    => 'Changed',
				'groups'  => array( 'ids' => array( 1 ) ),
				'dry_run' => true,
			)
		);

		$this->assertTrue( $answer['dry_run'] );
		$this->assertTrue( $answer['valid'] );
		$this->assertInstanceOf( \stdClass::class, $answer['fields'] );
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
		$this->assertSame( $before, $this->kit->products->saved, 'Nothing is stored' );
		$this->assertSame( 'Amazon', $this->kit->products->get( (int) $product->id )->name, 'A dry run does not rename the product' );
		$this->assertSame( array(), $this->kit->groups->groups_of( array( (int) $product->id ) )[ (int) $product->id ] ?? array(), 'No group is stored' );
		$this->assertArrayNotHasKey( 'product', $answer );
		$this->assertArrayNotHasKey( 'quota_left_today', $answer );

		// Control: the fixture is one that reading the product renames, so the assertions above can fail.
		$service = $this->service();
		$this->assertSame( 'Real Amazon name', $service->get( (int) $product->id )?->name );
	}

	public function test_a_dry_run_names_the_fields_a_save_would_refuse(): void {
		$product = $this->product();

		$answer = $this->call(
			array(
				'id'      => (int) $product->id,
				'name'    => '',
				'dry_run' => true,
			)
		);

		$this->assertTrue( $answer['dry_run'] );
		$this->assertFalse( $answer['valid'] );
		$this->assertSame( array( 'name' => 'Name and Primary Destination URL are required.' ), $answer['fields'] );
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
	}

	public function test_a_dry_run_on_a_missing_product_is_a_404(): void {
		$result = $this->call(
			array(
				'id'      => 999,
				'dry_run' => true,
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_not_found', $result->get_error_code() );
	}

	public function test_an_amazon_product_gets_no_slug_warning(): void {
		$product     = $this->product( 'Amazon thing', 'https://www.amazon.com/dp/B000000000', array( 'type' => ProductType::Amazon ) );
		$this->posts = array();
		Actions\expectDone( 'affibloom_slug_conflict' )->never();

		$answer = $this->call(
			array(
				'id'    => (int) $product->id,
				'badge' => 'x',
			)
		);

		$this->assertSame( array(), $answer['warnings'] );
	}
}
