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
use Affibloom\Application\Products\OfflinePages;
use Affibloom\Application\Products\PageFetcher;
use Affibloom\Application\Products\FetchedPage;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductLookup;
use Affibloom\Application\Products\ProductSave;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Fields\FieldsService;
use Affibloom\Application\LinkHealth\AlertDismissal;
use Affibloom\Application\LinkHealth\AlertDismissals;
use Affibloom\Application\Variants\VariantService;
use Affibloom\Domain\Amazon\AmazonProduct;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\RequestLog;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\BulkRun;
use Affibloom\Domain\Product\BulkRunRepository;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Domain\Variant\SlugTaken;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\ProductAbilities;
use Affibloom\Interface\Abilities\Definitions\ProductDataAbilities;
use Affibloom\Interface\Abilities\HiddenHosts;
use Affibloom\Interface\Abilities\RateGuard;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\HostAccess;
use Affibloom\Tests\Unit\Fakes\DashboardKit;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\FixedLocationClicks;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryFieldUsage;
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

	/** @var array<string, mixed> The transients the rate limit keeps. */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();
		$this->kit = new ProductViewKit();
		ProductPreviewKit::stub();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ): string => $url . '?' . urldecode( http_build_query( $args ) ) );
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $title ), '-' ) ) );
		Functions\when( 'get_posts' )->alias( fn(): array => $this->posts ?? array() );
		Functions\when( 'get_post_type_object' )->justReturn( (object) array( 'labels' => (object) array( 'singular_name' => 'Page' ) ) );
		Functions\when( 'get_edit_post_link' )->justReturn( 'https://site.test/wp-admin/post.php?post=9&action=edit' );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		$this->transients = array();
		Functions\when( 'get_transient' )->alias( fn( string $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $name, $value ): bool {
				$this->transients[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
	}

	/** @var PageFetcher|null What the real service fetches pages with; null is a fake that finds nothing. */
	private ?PageFetcher $fetcher = null;

	/** @var array<string, mixed> Settings to change from the defaults. */
	private array $settings = array();

	/** @var Credentials|null The Amazon API credentials; null is none, so Amazon is not configured. */
	private ?Credentials $credentials = null;

	private function service( ?PageFetcher $pages = null ): ProductService {
		$settings = new InMemorySettingsRepository( $this->settings );
		$resolver = new LinkResolver( $pages ?? $this->fetcher ?? new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );

		return new ProductService( $this->kit->products, $resolver, $settings, new ProductInput( $links ), $links, new AmazonDataService( new InMemoryCredentials( $this->credentials ?? new Credentials() ), new FakeAmazonCatalog(), $this->kit->amazon_rows, $this->kit->products ) );
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$service  = $this->service();
		$lookup   = new ProductLookup( $service, $this->kit->products );
		$save     = new ProductSave( $service, new GroupService( $this->kit->groups, $this->kit->products ), fn( string $slug ): ?array => null === $this->posts ? null : array(
			'type' => 'Page',
			'edit' => 'https://site.test/wp-admin/post.php?post=9&action=edit',
		), $this->service( new OfflinePages() ) );
		$quota    = new GuardedCatalog( new FakeAmazonCatalog(), new InMemoryRequestLedger(), static fn(): float => (float) self::NOW );
		$view     = $this->kit->view();
		$never    = static function (): never {
			throw new LogicException( 'Not used by update-product.' );
		};

		return ( new ProductAbilities( static fn() => $lookup, static fn() => $view, static fn(): int => self::NOW, $never, $never, $never, $never, $never, static fn() => $save, static fn() => $quota, $never, static fn() => $service, $never ) )->abilities();
	}

	private function ability(): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( 'affibloom/update-product' === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( 'update-product is not defined' );
	}

	/**
	 * Runs the ability through a Runner whose guard has this much of the day's quota left and free slots.
	 *
	 * @param array<string, mixed> $input The input.
	 * @param int                  $left  Item calls left today.
	 */
	private function call( array $input, int $left = GuardedCatalog::DAILY_LIMIT ): mixed {
		// update-product is open_world, so it needs a guard.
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
			new GuardedCatalog( new FakeAmazonCatalog(), new InMemoryRequestLedger( new RequestLog( gmdate( 'Y-m-d', 1797588000 ), GuardedCatalog::DAILY_LIMIT - $left, 0.0, 0 ) ), static fn(): float => 1797588000.0 ),
			new JobSlots( array( $free, $free ), new InMemorySettingsRepository( array( 'process_limit' => true ) ) ),
			static fn(): int => 1797588000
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
		if ( is_string( $value ) && isset( $schema['maxLength'] ) && mb_strlen( $value ) > $schema['maxLength'] ) {
			$out[] = "$at: too long";
		}
		if ( is_string( $value ) && isset( $schema['pattern'] ) && 1 !== preg_match( '/' . $schema['pattern'] . '/u', $value ) ) {
			$out[] = "$at: does not match the pattern";
		}
		if ( is_array( $value ) && array_is_list( $value ) && ! in_array( 'object', $types, true ) ) {
			if ( isset( $schema['maxItems'] ) && count( $value ) > $schema['maxItems'] ) {
				$out[] = "$at: too many items";
			}
			if ( isset( $schema['minItems'] ) && count( $value ) < $schema['minItems'] ) {
				$out[] = "$at: too few items";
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

	// ---------------------------------------------------------------------------------------------------------------
	// Task AG33: set-product-variants, set-product-fields and dismiss-product-alert (ProductDataAbilities).
	// ---------------------------------------------------------------------------------------------------------------

	/** @var list<string> The keys a post already answers at, for the variants' rules. */
	private array $post_keys = array();

	/** @return list<Ability> */
	private function data_abilities(): array {
		Functions\when( 'wp_kses_post' )->alias( static fn( string $text ): string => strip_tags( $text, '<b><i>' ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( (string) preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ) );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		$test       = $this;
		$taken      = new class( $test ) implements SlugTaken {
			public function __construct( private ProductWriteAbilitiesTest $test ) {}
			public function by_other_variant( string $key, int $product_id ): bool {
				return false;
			}
			public function by_post( string $key ): bool {
				return $this->test->post_has( $key );
			}
			public function by_other_product( string $key, int $product_id ): bool {
				return false;
			}
		};
		$dismissals = new class( $this->kit ) implements AlertDismissals {
			public function __construct( private ProductViewKit $kit ) {}
			public function until( int $product_id, string $bar ): int {
				return $this->kit->closed[ "$product_id:$bar" ] ?? 0;
			}
			public function close( int $product_id, string $bar, int $until ): void {
				$this->kit->closed[ "$product_id:$bar" ] = $until;
				$this->kit->touched[]                    = "closed:$product_id:$bar";
			}
		};
		$service    = $this->service();
		$variants   = new VariantService( $this->kit->variants, $taken );
		$fields     = $this->fields_service();
		$alerts     = new AlertDismissal( $dismissals, $this->kit->products, static fn(): int => self::NOW );

		return ( new ProductDataAbilities( static fn() => $service, static fn() => $variants, static fn() => $fields, static fn() => $alerts ) )->abilities();
	}

	private function fields_service(): FieldsService {
		return new FieldsService( $this->kit->library, $this->kit->products, new InMemoryFieldUsage( $this->kit->products ) );
	}

	/** Whether a post answers at this key (the variants' rules ask). */
	public function post_has( string $key ): bool {
		return in_array( $key, $this->post_keys, true );
	}

	private function data_ability( string $name ): Ability {
		foreach ( $this->data_abilities() as $ability ) {
			if ( 'affibloom/' . $name === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( "$name is not defined" );
	}

	private function act( string $name, array $input ): mixed {
		return ( new Runner( AgentLogTest::silent() ) )->execute( $this->data_ability( $name ) )( $input );
	}

	private function accepted( string $name, array $input ): bool {
		return array() === self::problems( $this->data_ability( $name )->input_schema, $input );
	}

	/** A product with these variants already stored (a key's name is the key in capitals). */
	private function product_with_variants( array $keys ): int {
		$id = (int) $this->product()->id;
		$this->act(
			'set-product-variants',
			array(
				'id'       => $id,
				'variants' => array_map(
					static fn( string $key ): array => array(
						'name' => strtoupper( $key ),
						'key'  => $key,
					),
					$keys
				),
			)
		);

		return $id;
	}

	/**
	 * A product with `$count` new custom fields attached, each with the value "v<id>".
	 *
	 * @return array{0: int, 1: list<int>} The product and the fields.
	 */
	private function product_with_fields( int $count ): array {
		$fields = $this->fields_service();
		$id     = (int) $this->product( 'Fielded', 'https://www.example.com/fielded' . $count )->id;
		$ids    = array();
		for ( $i = 1; $i <= $count; ++$i ) {
			$ids[] = $fields->create( "Field $i", 'text', '' )->id;
		}
		$this->act(
			'set-product-fields',
			array(
				'id'   => $id,
				'rows' => array_map(
					static fn( int $field ): array => array(
						'field' => $field,
						'value' => "v$field",
					),
					$ids
				),
			)
		);

		return array( $id, $ids );
	}

	/** @return list<string> The keys the product's variants have now. */
	private function stored_keys( int $id ): array {
		return array_map( static fn( $variant ): string => $variant->key, $this->kit->variants->for_parent( $id ) );
	}

	public function test_the_data_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->data_abilities() ) );

		foreach ( array( 'set-product-variants', 'set-product-fields' ) as $name ) {
			$ability = $this->data_ability( $name );
			$this->assertTrue( $ability->annotations->destructive, $name );
			$this->assertTrue( $ability->annotations->idempotent, $name );
			$this->assertFalse( $ability->annotations->readonly, $name );
			$this->assertSame( Confirm::When, $ability->confirm, $name );
			$this->assertSame( 'would_remove', $ability->confirm_key, $name );
			$this->assertNotNull( $ability->confirm_check, $name );
			$this->assertNull( $ability->preview, $name );
			$this->assertStringContainsString( 'Replaces the whole list', $ability->description, $name );
			$this->assertSame( array( 'id', 'set-product-variants' === $name ? 'variants' : 'rows' ), $ability->input_schema['required'], $name );
			$this->assertArrayHasKey( 'confirm', $ability->input_schema['properties'], $name );
		}
		$this->assertSame( array( 'rest:POST /products/(?P<id>\d+)/variants', 'rest:PUT /products/(?P<id>\d+)/variants', 'rest:PATCH /products/(?P<id>\d+)/variants', 'ext:Api::set_product_variants' ), $this->data_ability( 'set-product-variants' )->covers );
		$this->assertSame(
			array( 'rest:POST /products/(?P<id>\d+)/fields', 'rest:PUT /products/(?P<id>\d+)/fields', 'rest:PATCH /products/(?P<id>\d+)/fields', 'rest:DELETE /products/(?P<id>\d+)/fields/(?P<field>\d+)', 'rest:POST /editor/schema/rating', 'ext:Api::set_product_field_rows' ),
			$this->data_ability( 'set-product-fields' )->covers
		);

		$dismiss = $this->data_ability( 'dismiss-product-alert' );
		$this->assertFalse( $dismiss->annotations->readonly );
		$this->assertFalse( $dismiss->annotations->destructive );
		$this->assertTrue( $dismiss->annotations->idempotent );
		$this->assertSame( Confirm::Never, $dismiss->confirm );
		$this->assertArrayNotHasKey( 'confirm', $dismiss->input_schema['properties'] );
		$this->assertSame( array( 'rest:POST /products/(?P<id>\d+)/alerts/dismiss', 'ext:Api::dismiss_issue' ), $dismiss->covers );
		foreach ( array( 'set-product-variants', 'set-product-fields', 'dismiss-product-alert' ) as $name ) {
			$this->assertArrayNotHasKey( 'html', $this->data_ability( $name )->output_schema['properties'], $name );
		}
	}

	public function test_set_product_variants_schema_accepts_and_rejects(): void {
		$this->assertTrue( $this->accepted( 'set-product-variants', array( 'id' => 5, 'variants' => array() ) ) );
		$this->assertTrue( $this->accepted( 'set-product-variants', array( 'id' => 5, 'variants' => array( array( 'name' => 'Blue', 'key' => 'blue' ), array( 'name' => '', 'key' => 'red' ) ), 'confirm' => true ) ) );
		$this->assertFalse( $this->accepted( 'set-product-variants', array( 'id' => 5 ) ), 'the whole list is required' );
		$this->assertFalse( $this->accepted( 'set-product-variants', array( 'variants' => array() ) ) );
		$this->assertFalse( $this->accepted( 'set-product-variants', array( 'id' => 0, 'variants' => array() ) ) );
		$this->assertFalse( $this->accepted( 'set-product-variants', array( 'id' => 5, 'variants' => array( array( 'name' => 'x', 'key' => 7 ) ) ) ) );
		$this->assertFalse( $this->accepted( 'set-product-variants', array( 'id' => 5, 'variants' => array( array( 'name' => 'x', 'key' => 'a', 'url' => 'x' ) ) ) ), 'a row is a name and a key' );
		$this->assertFalse( $this->accepted( 'set-product-variants', array( 'id' => 5, 'variants' => array( 'blue' ) ) ) );
		$this->assertFalse( $this->accepted( 'set-product-variants', array( 'id' => 5, 'variants' => array(), 'dry_run' => true ) ), 'no preview, so no dry_run' );
		$this->assertFalse( $this->accepted( 'set-product-variants', array( 'id' => 5, 'variants' => array_fill( 0, 201, array( 'name' => 'x', 'key' => 'a' ) ) ) ) );
	}

	public function test_set_product_fields_schema_accepts_and_rejects(): void {
		$row = array( 'field' => 1, 'value' => '4', 'visible' => true, 'show_name' => false );
		$this->assertTrue( $this->accepted( 'set-product-fields', array( 'id' => 5, 'rows' => array() ) ) );
		$this->assertTrue( $this->accepted( 'set-product-fields', array( 'id' => 5, 'rows' => array( $row, array_merge( $row, array( 'field' => 100 ) ) ), 'confirm' => false ) ) );
		$this->assertFalse( $this->accepted( 'set-product-fields', array( 'id' => 5 ) ) );
		$this->assertFalse( $this->accepted( 'set-product-fields', array( 'id' => 5, 'rows' => array( array( 'value' => 'x', 'visible' => true, 'show_name' => false ) ) ) ), 'a row needs its field' );
		$this->assertFalse( $this->accepted( 'set-product-fields', array( 'id' => 5, 'rows' => array( array_merge( $row, array( 'field' => 0 ) ) ) ) ) );
		$this->assertFalse( $this->accepted( 'set-product-fields', array( 'id' => 5, 'rows' => array( array( 'field' => 1, 'value' => '', 'visible' => 'yes', 'show_name' => false ) ) ) ) );
		$this->assertFalse( $this->accepted( 'set-product-fields', array( 'id' => 5, 'rows' => array( $row + array( 'name' => 'x' ) ) ) ) );
		$this->assertFalse( $this->accepted( 'set-product-fields', array( 'id' => 5, 'rows' => array( array_merge( $row, array( 'field' => 'one' ) ) ) ) ) );
	}

	public function test_dismiss_product_alert_schema_accepts_and_rejects(): void {
		$schema = $this->data_ability( 'dismiss-product-alert' )->input_schema;
		$this->assertTrue( $this->accepted( 'dismiss-product-alert', array( 'id' => 5, 'type' => 'broken' ) ) );
		$this->assertTrue( $this->accepted( 'dismiss-product-alert', array( 'id' => 5, 'type' => 'out_of_stock', 'until' => '2027-01-31' ) ) );
		$this->assertFalse( $this->accepted( 'dismiss-product-alert', array( 'id' => 5 ) ) );
		$this->assertFalse( $this->accepted( 'dismiss-product-alert', array( 'type' => 'broken' ) ) );
		$this->assertFalse( $this->accepted( 'dismiss-product-alert', array( 'id' => 5, 'type' => 'broken', 'confirm' => true ) ) );
		$this->assertFalse( $this->accepted( 'dismiss-product-alert', array( 'id' => 5, 'type' => 'broken', 'until' => 1900000000 ) ), 'until is a date text' );
		$this->assertSame( array( 'broken', 'out_of_stock' ), $schema['properties']['type']['enum'] );
		$pattern = '#' . $schema['properties']['until']['pattern'] . '#';
		foreach ( array( '2027-01-31', '2027-01-31T10:00:00Z', '2027-01-31 10:00:00', '2027-01-31T10:00:00+02:00' ) as $date ) {
			$this->assertSame( 1, preg_match( $pattern, $date ), $date );
		}
		foreach ( array( 'tomorrow', '31/01/2027', '2027-1-31', '' ) as $date ) {
			$this->assertSame( 0, preg_match( $pattern, $date ), $date );
		}
	}

	public function test_the_products_right_is_needed_for_variants_and_fields_and_edit_post_for_the_alert(): void {
		foreach ( array( 'set-product-variants', 'set-product-fields' ) as $name ) {
			$permission = $this->data_ability( $name )->permission;
			$this->caps = array( 'affibloom_products' );
			$this->assertTrue( $permission( array( 'id' => 5 ) ), $name );
			$this->caps = array( 'edit_posts', 'edit_post', 'manage_options' );
			$this->assertFalse( $permission( array( 'id' => 5 ) ), $name );
		}
		$permission = $this->data_ability( 'dismiss-product-alert' )->permission;
		$this->caps = array( 'affibloom_products', 'edit_post' );
		$this->assertTrue( $permission( array( 'id' => 5, 'type' => 'broken' ) ) );
		$this->caps = array( 'affibloom_products' );
		$this->assertFalse( $permission( array( 'id' => 5, 'type' => 'broken' ) ), 'the products right without edit_post' );
		$this->caps = array( 'edit_post', 'manage_options' );
		$this->assertFalse( $permission( array( 'id' => 5, 'type' => 'broken' ) ), 'edit_post without the products right' );
		$this->caps = array( 'affibloom_products', 'edit_post' );
		$this->assertFalse( $permission( array( 'type' => 'broken' ) ), 'no id' );
	}

	public function test_set_product_variants_cleans_stores_and_answers_the_rows(): void {
		$id = (int) $this->product()->id;

		$answer = $this->act( 'set-product-variants', array( 'id' => $id, 'variants' => array( array( 'name' => ' <b>Blue</b><script>x</script> ', 'key' => ' Ball Blue! ' ), array( 'name' => 'Red', 'key' => 'Red' ) ) ) );

		$this->assertSame( 2, $answer['count'] );
		$this->assertSame(
			array(
				array( 'id' => 0, 'name' => '<b>Blue</b>x', 'key' => 'ball-blue', 'url' => 'https://site.test/ball-blue/' ),
				array( 'id' => 0, 'name' => 'Red', 'key' => 'red', 'url' => 'https://site.test/red/' ),
			),
			$answer['variants']
		);
		$this->assertSame( array( 'ball-blue', 'red' ), $this->stored_keys( $id ) );
		$this->assertSame( array(), OutputSchema::violations( $this->data_ability( 'set-product-variants' )->output_schema, $answer ) );
		$this->assertArrayNotHasKey( 'html', $answer );
	}

	public function test_set_product_variants_refusals_answer_their_rest_codes(): void {
		$id              = $this->product_with_variants( array( 'blue' ) );
		$this->post_keys = array( 'about' );

		$taken = $this->act( 'set-product-variants', array( 'id' => $id, 'variants' => array( array( 'name' => 'About', 'key' => 'about' ) ), 'confirm' => true ) );
		$this->assertInstanceOf( WP_Error::class, $taken );
		$this->assertSame( 'affibloom_invalid_field', $taken->get_error_code() );
		$this->assertSame( 422, $taken->get_error_data()['status'] );
		$this->assertSame( array( 'variants.0.key' ), array_keys( $taken->get_error_data()['fields'] ) );
		$this->assertSame( array( 'blue' ), $this->stored_keys( $id ), 'a refused list changes nothing' );

		$empty = $this->act( 'set-product-variants', array( 'id' => $id, 'variants' => array( array( 'name' => 'No key' ) ), 'confirm' => true ) );
		$this->assertSame( 422, $empty->get_error_data()['status'] );

		$missing = $this->act( 'set-product-variants', array( 'id' => 999, 'variants' => array() ) );
		$this->assertInstanceOf( WP_Error::class, $missing );
		$this->assertSame( 'affibloom_not_found', $missing->get_error_code() );
		$this->assertSame( 404, $missing->get_error_data()['status'] );
	}

	public function test_dropping_a_variant_needs_confirm_and_lists_it(): void {
		$id = $this->product_with_variants( array( 'blue', 'red', 'green' ) );

		$refused = $this->act( 'set-product-variants', array( 'id' => $id, 'variants' => array( array( 'name' => 'Blue', 'key' => 'blue' ) ) ) );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'affibloom_confirm_required', $refused->get_error_code() );
		$this->assertSame( 400, $refused->get_error_data()['status'] );
		$this->assertSame(
			array(
				array( 'key' => 'red', 'name' => 'RED' ),
				array( 'key' => 'green', 'name' => 'GREEN' ),
			),
			$refused->get_error_data()['would_remove']
		);

		$done = $this->act( 'set-product-variants', array( 'id' => $id, 'variants' => array( array( 'name' => 'Blue', 'key' => 'blue' ) ), 'confirm' => true ) );
		$this->assertSame( 1, $done['count'] );
		$this->assertSame( array( 'blue' ), $this->stored_keys( $id ) );

		// A key is compared after cleaning: "Blue!" is the variant "blue", not a new one and not a drop.
		$again = $this->act( 'set-product-variants', array( 'id' => $id, 'variants' => array( array( 'name' => 'Blue', 'key' => ' Blue! ' ) ) ) );
		$this->assertSame( array( 'blue' ), array_column( $again['variants'], 'key' ) );
		// Emptying the list drops them all.
		$all = $this->act( 'set-product-variants', array( 'id' => $id, 'variants' => array() ) );
		$this->assertSame( array( array( 'key' => 'blue', 'name' => 'Blue' ) ), $all->get_error_data()['would_remove'] );
	}

	public function test_dropping_a_field_row_needs_confirm_and_lists_it(): void {
		[ $id, $fields ] = $this->product_with_fields( 3 );

		$refused = $this->act( 'set-product-fields', array( 'id' => $id, 'rows' => array( array( 'field' => $fields[0], 'value' => 'v' ) ) ) );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'affibloom_confirm_required', $refused->get_error_code() );
		$this->assertSame( 400, $refused->get_error_data()['status'] );
		$this->assertSame(
			array(
				array( 'field' => $fields[1], 'name' => 'Field 2' ),
				array( 'field' => $fields[2], 'name' => 'Field 3' ),
			),
			$refused->get_error_data()['would_remove']
		);

		$done = $this->act( 'set-product-fields', array( 'id' => $id, 'rows' => array( array( 'field' => $fields[0], 'value' => 'v' ) ), 'confirm' => true ) );
		$this->assertSame( array( array( 'field' => $fields[0], 'value' => 'v', 'visible' => true, 'show_name' => false ) ), $done['rows'] );
		$this->assertSame( array( $fields[0] ), $this->kit->products->fields( $id )->ids() );
		$this->assertSame( array(), OutputSchema::violations( $this->data_ability( 'set-product-fields' )->output_schema, $done ) );
	}

	public function test_a_list_that_only_adds_or_reorders_needs_no_confirm(): void {
		$id = $this->product_with_variants( array( 'blue', 'red' ) );

		$reordered = $this->act( 'set-product-variants', array( 'id' => $id, 'variants' => array( array( 'name' => 'R', 'key' => 'red' ), array( 'name' => 'B', 'key' => 'blue' ), array( 'name' => 'G', 'key' => 'green' ) ) ) );
		$this->assertIsArray( $reordered );
		$this->assertSame( array( 'red', 'blue', 'green' ), array_column( $reordered['variants'], 'key' ) );
		$this->assertSame( array( 'R', 'B', 'G' ), array_column( $reordered['variants'], 'name' ), 'a rename is not a drop' );

		[ $product, $fields ] = $this->product_with_fields( 2 );
		$new                  = $this->fields_service()->create( 'Third', 'text', '' )->id;
		$more                 = $this->act( 'set-product-fields', array( 'id' => $product, 'rows' => array( array( 'field' => $fields[1], 'value' => 'b' ), array( 'field' => $fields[0], 'value' => 'a' ), array( 'field' => $new, 'value' => 'c' ) ) ) );
		$this->assertIsArray( $more );
		$this->assertSame( array( $fields[1], $fields[0], $new ), array_column( $more['rows'], 'field' ) );
		$this->assertSame( array( 'b', 'a', 'c' ), array_column( $more['rows'], 'value' ) );

		// The rating panel's add: field 1 starts a Primary Rating, which always comes first.
		$rating = $this->act( 'set-product-fields', array( 'id' => $product, 'rows' => array( array( 'field' => $fields[1], 'value' => 'b' ), array( 'field' => $fields[0], 'value' => 'a' ), array( 'field' => $new, 'value' => 'c' ), array( 'field' => 1, 'value' => '3.5' ) ) ) );
		$this->assertIsArray( $rating );
		$this->assertSame( array( 1, $fields[1], $fields[0], $new ), array_column( $rating['rows'], 'field' ) );
		$this->assertSame( '3.5', $rating['rows'][0]['value'] );

		// A product with nothing to lose: an empty list is no drop.
		$empty = (int) $this->product( 'Empty', 'https://www.example.com/empty' )->id;
		$this->assertIsArray( $this->act( 'set-product-variants', array( 'id' => $empty, 'variants' => array() ) ) );
		$this->assertIsArray( $this->act( 'set-product-fields', array( 'id' => $empty, 'rows' => array() ) ) );
	}

	public function test_an_unconfirmed_drop_changes_nothing(): void {
		$id                   = $this->product_with_variants( array( 'blue', 'red' ) );
		[ $product, $fields ] = $this->product_with_fields( 2 );
		$variants_before      = $this->kit->variants->saved;
		$fields_before        = $this->kit->products->fields( $product )->to_array();

		foreach ( array( array(), array( 'confirm' => false ) ) as $input ) {
			$one = $this->act( 'set-product-variants', array( 'id' => $id, 'variants' => array( array( 'name' => 'Blue', 'key' => 'blue' ) ) ) + $input );
			$two = $this->act( 'set-product-fields', array( 'id' => $product, 'rows' => array( array( 'field' => $fields[0], 'value' => 'changed' ) ) ) + $input );
			$this->assertSame( 'affibloom_confirm_required', $one->get_error_code() );
			$this->assertSame( 'affibloom_confirm_required', $two->get_error_code() );
		}

		$this->assertEquals( $variants_before, $this->kit->variants->saved );
		$this->assertSame( $fields_before, $this->kit->products->fields( $product )->to_array(), 'not even the kept row changed' );
	}

	public function test_set_product_fields_cleans_input_and_refuses_with_its_rest_codes(): void {
		[ $id, $fields ] = $this->product_with_fields( 1 );

		$cleaned = $this->act( 'set-product-fields', array( 'id' => $id, 'rows' => array( array( 'field' => $fields[0], 'value' => "  One <b>x</b>\n\n Two ", 'visible' => false ) ) ) );
		$this->assertSame( array( array( 'field' => $fields[0], 'value' => 'One x Two', 'visible' => false, 'show_name' => false ) ), $cleaned['rows'] );

		$unknown = $this->act( 'set-product-fields', array( 'id' => $id, 'rows' => array( array( 'field' => 4242, 'value' => 'x' ) ), 'confirm' => true ) );
		$this->assertInstanceOf( WP_Error::class, $unknown );
		$this->assertSame( 'affibloom_invalid_field', $unknown->get_error_code() );
		$this->assertSame( 422, $unknown->get_error_data()['status'] );
		$this->assertSame( array( 'field' ), array_keys( $unknown->get_error_data()['fields'] ) );

		$long = $this->act( 'set-product-fields', array( 'id' => $id, 'rows' => array( array( 'field' => $fields[0], 'value' => str_repeat( 'x', 1001 ) ) ) ) );
		$this->assertSame( 422, $long->get_error_data()['status'] );
		$this->assertSame( array( 'rows.' . $fields[0] ), array_keys( $long->get_error_data()['fields'] ) );
		$this->assertSame( 'One x Two', $this->kit->products->fields( $id )->find( $fields[0] )->value, 'a refused list changes nothing' );

		$missing = $this->act( 'set-product-fields', array( 'id' => 999, 'rows' => array() ) );
		$this->assertSame( 'affibloom_not_found', $missing->get_error_code() );
		$this->assertSame( 404, $missing->get_error_data()['status'] );
	}

	public function test_dismiss_product_alert_closes_the_bar_for_seven_days(): void {
		$id = (int) $this->product()->id;

		$broken = $this->act( 'dismiss-product-alert', array( 'id' => $id, 'type' => 'broken' ) );
		$stock  = $this->act( 'dismiss-product-alert', array( 'id' => $id, 'type' => 'out_of_stock' ) );

		$this->assertSame( array( 'dismiss_until' => self::NOW + 7 * 86400 ), $broken );
		$this->assertSame( array( 'dismiss_until' => self::NOW + 7 * 86400 ), $stock );
		$this->assertSame( array( "$id:broken" => self::NOW + 7 * 86400, "$id:out-of-stock" => self::NOW + 7 * 86400 ), $this->kit->closed );
		$this->assertSame( array(), OutputSchema::violations( $this->data_ability( 'dismiss-product-alert' )->output_schema, $broken ) );
	}

	public function test_until_is_for_an_administrator_only(): void {
		$id    = (int) $this->product()->id;
		$input = array( 'id' => $id, 'type' => 'broken', 'until' => '2030-01-01' );

		$refused = $this->act( 'dismiss-product-alert', $input );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'rest_forbidden', $refused->get_error_code() );
		$this->assertSame( 403, $refused->get_error_data()['status'] );
		$this->assertSame( array(), $this->kit->closed, 'a refused call closes nothing' );

		$this->caps = array( 'affibloom_products', 'manage_options' );
		$allowed    = $this->act( 'dismiss-product-alert', $input );
		$this->assertSame( array( 'dismiss_until' => gmmktime( 0, 0, 0, 1, 1, 2030 ) ), $allowed );
		$this->assertSame( array( "$id:broken" => gmmktime( 0, 0, 0, 1, 1, 2030 ) ), $this->kit->closed );

		$time = $this->act( 'dismiss-product-alert', array( 'until' => '2030-01-01T10:30:00Z' ) + $input );
		$this->assertSame( gmmktime( 10, 30, 0, 1, 1, 2030 ), $time['dismiss_until'] );

		$bad = $this->act( 'dismiss-product-alert', array( 'until' => 'not a date' ) + $input );
		$this->assertInstanceOf( WP_Error::class, $bad );
		$this->assertSame( 'affibloom_invalid_input', $bad->get_error_code() );
		$this->assertSame( 400, $bad->get_error_data()['status'] );
	}

	public function test_dismiss_product_alert_acts_on_any_status_and_refuses_a_missing_product(): void {
		$trashed = (int) $this->product()->id;
		$this->kit->products->trash( $trashed );

		$this->assertSame( self::NOW + 7 * 86400, $this->act( 'dismiss-product-alert', array( 'id' => $trashed, 'type' => 'broken' ) )['dismiss_until'] );

		$missing = $this->act( 'dismiss-product-alert', array( 'id' => 999, 'type' => 'broken' ) );
		$this->assertInstanceOf( WP_Error::class, $missing );
		$this->assertSame( 'affibloom_not_found', $missing->get_error_code() );
		$this->assertSame( 404, $missing->get_error_data()['status'] );
		$this->assertCount( 1, $this->kit->touched );
	}

	public function test_a_row_must_carry_every_key_so_a_key_not_sent_cannot_wipe_a_stored_value(): void {
		$row = array( 'field' => 1, 'value' => '4', 'visible' => true, 'show_name' => false );
		foreach ( array( 'field', 'value', 'visible', 'show_name' ) as $key ) {
			$short = $row;
			unset( $short[ $key ] );
			$this->assertFalse( $this->accepted( 'set-product-fields', array( 'id' => 5, 'rows' => array( $short ) ) ), "a field row without $key" );
		}
		foreach ( array( 'name', 'key' ) as $key ) {
			$short = array( 'name' => 'Blue', 'key' => 'blue' );
			unset( $short[ $key ] );
			$this->assertFalse( $this->accepted( 'set-product-variants', array( 'id' => 5, 'variants' => array( $short ) ) ), "a variant without $key" );
		}
		foreach ( array( 'set-product-variants', 'set-product-fields' ) as $name ) {
			$description = $this->data_ability( $name )->description;
			$this->assertStringContainsString( 'every key of every row', $description, $name );
			$this->assertStringContainsString( 'get-product', $description, $name );
		}
		$this->assertStringContainsString( 'only name and key', $this->data_ability( 'set-product-variants' )->description );
	}

	public function test_full_rows_that_keep_the_stored_values_change_nothing_else(): void {
		[ $id, $fields ] = $this->product_with_fields( 2 );
		$this->act( 'set-product-fields', array( 'id' => $id, 'rows' => array( array( 'field' => $fields[0], 'value' => 'v', 'visible' => false, 'show_name' => true ), array( 'field' => $fields[1], 'value' => 'w', 'visible' => true, 'show_name' => false ) ) ) );
		$before = $this->kit->products->fields( $id )->to_array();

		$kept = $this->act( 'set-product-fields', array( 'id' => $id, 'rows' => $before ) );

		$this->assertSame( $before, $kept['rows'] );
		$this->assertSame( $before, $this->kit->products->fields( $id )->to_array() );

		$variants = $this->product_with_variants( array( 'blue', 'red' ) );
		$stored   = array_map( static fn( $variant ): array => array( 'name' => $variant->name, 'key' => $variant->key ), $this->kit->variants->for_parent( $variants ) );
		$answer   = $this->act( 'set-product-variants', array( 'id' => $variants, 'variants' => $stored ) );
		$this->assertSame( $stored, array_map( static fn( array $row ): array => array( 'name' => $row['name'], 'key' => $row['key'] ), $answer['variants'] ) );
	}

	public function test_the_schema_caps_the_lengths_the_storage_has(): void {
		$long_key  = array( 'name' => 'Blue', 'key' => str_repeat( 'k', 192 ) );
		$long_name = array( 'name' => str_repeat( 'n', 201 ), 'key' => 'blue' );
		$this->assertTrue( $this->accepted( 'set-product-variants', array( 'id' => 5, 'variants' => array( array( 'name' => str_repeat( 'n', 200 ), 'key' => str_repeat( 'k', 191 ) ) ) ) ) );
		$this->assertFalse( $this->accepted( 'set-product-variants', array( 'id' => 5, 'variants' => array( $long_key ) ) ) );
		$this->assertFalse( $this->accepted( 'set-product-variants', array( 'id' => 5, 'variants' => array( $long_name ) ) ) );

		$row = array( 'field' => 1, 'value' => str_repeat( 'v', 1000 ), 'visible' => true, 'show_name' => false );
		$this->assertTrue( $this->accepted( 'set-product-fields', array( 'id' => 5, 'rows' => array( $row ) ) ) );
		$this->assertFalse( $this->accepted( 'set-product-fields', array( 'id' => 5, 'rows' => array( array_merge( $row, array( 'value' => str_repeat( 'v', 1001 ) ) ) ) ) ) );
	}

	public function test_a_variant_key_over_the_column_is_a_422_on_its_row_and_changes_nothing(): void {
		$id = $this->product_with_variants( array( 'blue' ) );

		$refused = $this->act( 'set-product-variants', array( 'id' => $id, 'variants' => array( array( 'name' => 'Long', 'key' => str_repeat( 'k', 192 ) ) ), 'confirm' => true ) );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 422, $refused->get_error_data()['status'] );
		$this->assertSame( array( 'variants.0.key' ), array_keys( $refused->get_error_data()['fields'] ) );
		$this->assertSame( array( 'blue' ), $this->stored_keys( $id ) );
	}

	public function test_until_null_is_not_sent_and_until_empty_is_refused(): void {
		$id                = (int) $this->product()->id;
		$this->caps        = array( 'affibloom_products', 'manage_options' );
		$expected_default  = self::NOW + 7 * 86400;

		$null = $this->act( 'dismiss-product-alert', array( 'id' => $id, 'type' => 'broken', 'until' => null ) );
		$this->assertSame( array( 'dismiss_until' => $expected_default ), $null );

		$this->kit->closed = array();
		$empty             = $this->act( 'dismiss-product-alert', array( 'id' => $id, 'type' => 'broken', 'until' => '' ) );
		$this->assertInstanceOf( WP_Error::class, $empty );
		$this->assertSame( 'affibloom_invalid_input', $empty->get_error_code() );
		$this->assertSame( 400, $empty->get_error_data()['status'] );
		$this->assertSame( array(), $this->kit->closed, 'a refused call closes nothing' );

		// A null from someone who is not an administrator is no choice, so no refusal.
		$this->caps = array( 'affibloom_products' );
		$this->assertSame( array( 'dismiss_until' => $expected_default ), $this->act( 'dismiss-product-alert', array( 'id' => $id, 'type' => 'broken', 'until' => null ) ) );
	}

	public function test_a_field_named_twice_keeps_its_first_row(): void {
		[ $id, $fields ] = $this->product_with_fields( 2 );

		$answer = $this->act( 'set-product-fields', array( 'id' => $id, 'rows' => array( array( 'field' => $fields[1], 'value' => 'first', 'visible' => true, 'show_name' => false ), array( 'field' => $fields[0], 'value' => 'a', 'visible' => true, 'show_name' => false ), array( 'field' => $fields[1], 'value' => 'second', 'visible' => false, 'show_name' => true ) ) ) );

		$this->assertSame( array( $fields[1], $fields[0] ), array_column( $answer['rows'], 'field' ) );
		$this->assertSame( 'first', $answer['rows'][0]['value'] );
		$this->assertTrue( $answer['rows'][0]['visible'] );
		$this->assertSame( array( $fields[1], $fields[0] ), $this->kit->products->fields( $id )->ids() );
	}

	public function test_only_a_call_that_may_ask_amazon_spends_quota(): void {
		$when = $this->ability()->spends_quota_when;

		$this->assertNotNull( $when );
		$this->assertFalse( $when( array( 'id' => 1, 'description' => 'New words' ) ) );
		$this->assertFalse( $when( array( 'id' => 1, 'url' => 'https://www.example.com/boots' ) ) );
		$this->assertFalse( $when( array( 'id' => 1, 'url' => '   ' ) ) );
		$this->assertTrue( $when( array( 'id' => 1, 'url' => 'https://www.amazon.com/dp/B0AAAAAAA1' ) ) );
		$this->assertTrue( $when( array( 'id' => 1, 'url' => 'B0AAAAAAA1' ) ) );
	}

	public function test_a_description_edit_runs_at_the_quota_reserve(): void {
		$id = $this->product()->id;

		$answer = $this->call( array( 'id' => $id, 'name' => 'Renamed' ), GuardedCatalog::RESERVE );

		$this->assertIsArray( $answer );
		$this->assertSame( 'Renamed', $answer['product']['name'] );
	}

	public function test_a_new_amazon_link_is_refused_at_the_quota_reserve_and_saves_nothing(): void {
		$id = $this->product()->id;

		$answer = $this->call( array( 'id' => $id, 'url' => 'https://www.amazon.com/dp/B0AAAAAAA1' ), GuardedCatalog::RESERVE );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_quota_low', $answer->get_error_code() );
		$this->assertSame( 429, $answer->get_error_data()['status'] );
		$this->assertSame( 'https://www.example.com/boots', $this->kit->products->get( $id )->url->value() );
	}

	public function test_a_new_amazon_link_runs_one_call_above_the_reserve(): void {
		$id = $this->product()->id;

		$answer = $this->call( array( 'id' => $id, 'url' => 'https://www.amazon.com/dp/B0AAAAAAA1' ), GuardedCatalog::RESERVE + 1 );

		$this->assertIsArray( $answer );
	}

	public function test_an_edit_to_an_amazon_product_is_refused_at_the_reserve_and_saves_nothing(): void {
		$this->credentials = new Credentials( 'id', 'secret', 'tag-20', '3.1' );
		$id                = $this->amazon_product();

		$answer = $this->call( array( 'id' => $id, 'name' => 'Renamed' ), GuardedCatalog::RESERVE );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'affibloom_quota_low', $answer->get_error_code() );
		$this->assertSame( 'Boots', $this->kit->products->get( $id )->name );
		$this->assertIsArray( $this->call( array( 'id' => $id, 'name' => 'Renamed' ), GuardedCatalog::RESERVE + 1 ), 'above the reserve it runs' );
	}

	public function test_an_edit_to_a_product_that_is_not_amazon_runs_at_the_reserve(): void {
		$this->credentials = new Credentials( 'id', 'secret', 'tag-20', '3.1' );
		$id                = (int) $this->product()->id;

		$this->assertIsArray( $this->call( array( 'id' => $id, 'name' => 'Renamed' ), GuardedCatalog::RESERVE ) );
	}

	public function test_an_edit_to_an_amazon_product_runs_at_the_reserve_when_the_api_is_not_configured(): void {
		$id = $this->amazon_product();

		$this->assertIsArray( $this->call( array( 'id' => $id, 'name' => 'Renamed' ), GuardedCatalog::RESERVE ) );
	}

	public function test_spending_is_judged_without_renaming_or_saving(): void {
		$this->credentials = new Credentials( 'id', 'secret', 'tag-20', '3.1' );
		$id                = $this->amazon_product();
		$before            = $this->kit->products->saved;
		$when              = $this->ability()->spends_quota_when;

		$this->assertTrue( $when( array( 'id' => $id, 'name' => 'x' ) ) );
		$this->assertFalse( $when( array( 'id' => 99999, 'name' => 'x' ) ), 'an unknown product spends nothing (the call answers 404)' );
		$this->assertSame( $before, $this->kit->products->saved );
	}

	public function test_a_dry_run_fetches_no_page_for_geni_us_buttons(): void {
		$this->fetcher = new class() implements PageFetcher {
			public function fetch( string $url ): ?FetchedPage {
				throw new LogicException( 'A dry run must not fetch ' . $url );
			}
		};
		$this->settings = array( 'keep_genius_formatting' => false );
		$id             = (int) $this->product()->id;

		$answer = $this->call( array( 'id' => $id, 'buttons' => array( array( 'url' => 'https://geni.us/abc', 'text' => 'Buy' ) ), 'dry_run' => true ) );

		$this->assertIsArray( $answer );
		$this->assertTrue( $answer['valid'] );
	}

	public function test_more_than_ten_buttons_are_refused_by_the_schema(): void {
		$button = array( 'url' => 'https://example.com', 'text' => 'Buy' );

		$this->assertTrue( $this->accepts( array( 'id' => 5, 'buttons' => array_fill( 0, 10, $button ) ) ) );
		$this->assertFalse( $this->accepts( array( 'id' => 5, 'buttons' => array_fill( 0, 11, $button ) ) ) );
	}

	private function amazon_product(): int {
		return (int) $this->product( 'Boots', 'https://www.amazon.com/dp/B0AAAAAAA1', array( 'type' => ProductType::Amazon, 'asin' => 'B0AAAAAAA1', 'amazon_country' => 'us' ) )->id;
	}
}
