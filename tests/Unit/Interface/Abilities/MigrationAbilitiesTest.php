<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Logs\Logger;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Extension\ProductAccess;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AgentLog;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\MigrationAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG53: import-product and migrate-product-meta, over the real Extension adapter (ProductAccess) with the
 * library and the dates writer stood in for. Who may call, the confirm refusal, each write and each 422, and that a refused
 * call writes nothing.
 */
final class MigrationAbilitiesTest extends TestCase {

	private InMemoryProductRepository $products;

	/** @var list<array{0: int, 1: string, 2: string}> The dates written. */
	private array $dates = array();

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'manage_options' );

	/** @var list<string> The services the definitions were asked to build. */
	private array $built = array();

	/** @var list<string> What the agent log was asked to write. */
	public array $log_lines = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'sanitize_title' )->alias( static fn ( string $title ): string => trim( (string) preg_replace( '/[^a-z0-9_]+/', '-', strtolower( $title ) ), '-' ) );
		Functions\when( 'wp_unique_post_slug' )->returnArg();
		Functions\when( 'current_user_can' )->alias( fn ( string $cap ): bool => in_array( $cap, $this->caps, true ) );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		$this->products = new InMemoryProductRepository();
		$this->dates    = array();
		$this->built    = array();
		$this->caps     = array( 'manage_options' );
	}

	private function access(): ProductAccess {
		$fetcher  = new FakePageFetcher();
		$resolver = new LinkResolver( $fetcher );
		$settings = new InMemorySettingsRepository();
		$links    = new LinkNormaliser( $resolver, $settings );
		$service  = new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );

		return new ProductAccess(
			$service,
			$this->products,
			function ( int $id, string $created, string $modified ): void {
				$this->dates[] = array( $id, $created, $modified );
			},
			static fn ( int $id ): ?array => array( '2000-01-01 00:00:00', '2000-01-02 00:00:00' )
		);
	}

	/** @return list<Ability> */
	private function abilities(): array {
		return ( new MigrationAbilities(
			function (): ProductAccess {
				$this->built[] = 'access';

				return $this->access();
			},
			function (): ProductRepository {
				$this->built[] = 'products';

				return $this->products;
			},
			// The four data abilities are tested in MigrationDataAbilitiesTest; these two never build their services.
			static function (): never {
				throw new LogicException( 'not in this test' );
			},
			static function (): never {
				throw new LogicException( 'not in this test' );
			},
			static function (): never {
				throw new LogicException( 'not in this test' );
			},
			static function (): never {
				throw new LogicException( 'not in this test' );
			},
			static function (): never {
				throw new LogicException( 'not in this test' );
			},
			static function (): never {
				throw new LogicException( 'not in this test' );
			}
		) )->abilities();
	}

	private function ability( string $name ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( 'affibloom/' . $name === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( "$name is not defined" );
	}

	private function runner(): Runner {
		$logger = new class( $this ) implements Logger {
			public function __construct( private MigrationAbilitiesTest $test ) {}

			public function write( LogType $type, string $message, bool $force = false ): void {
				$this->test->log_lines[] = $type->name . ' ' . $message;
			}
		};

		return new Runner( new AgentLog( $logger, static fn(): string => 'admin', static fn(): bool => true ) );
	}

	/**
	 * A call as core makes it: the permission callback, then the runner.
	 *
	 * @param array<string, mixed> $input The call's input.
	 */
	private function call( string $name, array $input ): mixed {
		$ability = $this->ability( $name );
		if ( ! $this->runner()->permit( $ability )( $input ) ) {
			return new WP_Error( 'rest_forbidden', 'forbidden', array( 'status' => 403 ) );
		}

		return $this->runner()->execute( $ability )( $input );
	}

	/** @param array<string, mixed> $input The call's input. */
	private function permitted( string $name, array $input = array() ): bool {
		return $this->runner()->permit( $this->ability( $name ) )( $input );
	}

	private function assertRefused( mixed $answer, string $code, int $status ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( $status, $answer->get_error_data()['status'] );

		return $answer;
	}

	/** @param array<string, mixed> $input The call's input. */
	private static function accepts( Ability $ability, array $input ): bool {
		return array() === ProductWriteAbilitiesTest::problems( $ability->input_schema, $input );
	}

	private function product( string $name = 'Shoe', string $url = 'https://a.example/shoe' ): int {
		return $this->access()->import( array( 'name' => $name, 'url' => $url ), '', '' );
	}

	private function assertNothingWritten( int $products = 0 ): void {
		$this->assertCount( $products, $this->products->saved, 'No product was made or saved' );
		$this->assertSame( array(), $this->products->retired, 'Nothing was retired' );
		$this->assertSame( array(), $this->products->domains, 'No domain was written' );
		$this->assertSame( array(), $this->dates, 'No date was written' );
	}

	// What the abilities are.

	public function test_the_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );
		$this->assertSame( array( 'affibloom/import-product', 'affibloom/migrate-product-meta' ), array_slice( array_map( static fn( Ability $a ): string => $a->name, $this->abilities() ), 0, 2 ) );

		$import  = $this->ability( 'import-product' );
		$migrate = $this->ability( 'migrate-product-meta' );

		$this->assertSame( array( 'ext:Api::import_product' ), $import->covers );
		$this->assertSame( array( 'ext:Api::set_product_domain', 'ext:Api::set_product_address', 'ext:Api::date_product', 'ext:Api::retire_product' ), $migrate->covers );
		foreach ( array( $import, $migrate ) as $ability ) {
			// D: it skips the screens' rules and may overwrite. Never read-only, never idempotent (a repeat imports again or is refused), never outside the site.
			$this->assertSame( array( false, true, false, false ), array( $ability->annotations->readonly, $ability->annotations->destructive, $ability->annotations->idempotent, $ability->annotations->open_world ), $ability->name );
			$this->assertSame( Confirm::Always, $ability->confirm, $ability->name );
			$this->assertNull( $ability->preview, $ability->name );
			$this->assertFalse( $ability->spends_quota, $ability->name );
			$this->assertStringContainsString( ' Migration: skips the checks the screens make.', $ability->description, $ability->name );
			$this->assertArrayHasKey( 'confirm', $ability->input_schema['properties'], $ability->name );
			$this->assertNotContains( 'confirm', $ability->input_schema['required'], $ability->name );
		}
		$this->assertSame( array( 'name', 'url' ), $import->input_schema['required'] );
		$this->assertSame( array( 'id' ), $migrate->input_schema['required'] );
		$this->assertSame( array( 'id' ), $import->output_schema['required'] );
		$this->assertSame( array( 'id', 'changed' ), $migrate->output_schema['required'] );
	}

	public function test_the_descriptions_say_what_each_call_can_overwrite(): void {
		$import = $this->ability( 'import-product' )->description;
		foreach ( array( 'Migration: skips the checks the screens make.', 'duplicate', 'tracking', 'fetches nothing', 'confirm: true', 'affibloom_confirm_required', '422', 'manage_options', 'dates', 'domain', 'permalink' ) as $words ) {
			$this->assertStringContainsString( $words, $import, $words );
		}
		$migrate = $this->ability( 'migrate-product-meta' )->description;
		foreach ( array( 'Migration: skips the checks the screens make.', 'slug', 'old_slugs', 'cloak', 'created', 'modified', 'domain', 'retire_to', 'repoint-product', 'changed', 'confirm: true', 'affibloom_confirm_required', '422', 'manage_options' ) as $words ) {
			$this->assertStringContainsString( $words, $migrate, $words );
		}
	}

	public function test_import_product_only_adds_so_a_clear_request_is_enough(): void {
		$import = $this->ability( 'import-product' );

		$this->assertSame( \Affibloom\Interface\Abilities\Reversibility::Reversible, $import->reversibility );
		$this->assertStringStartsWith( \Affibloom\Interface\Abilities\Reversibility::Reversible->sentence(), $import->description );
		$this->assertStringContainsString( 'trash-products', $import->description );
		$this->assertStringNotContainsString( 'only after they agreed', $import->description );
	}

	public function test_the_input_schemas_take_what_the_abilities_say(): void {
		$import = $this->ability( 'import-product' );
		$this->assertTrue( self::accepts( $import, array( 'name' => 'Shoe', 'url' => 'https://a.example/' ) ) );
		$this->assertTrue( self::accepts( $import, array( 'name' => 'Shoe', 'url' => 'https://a.example/', 'badge' => 'Best', 'features' => array( 'a' ), 'dates' => array( 'created' => '2024-01-02 03:04:05', 'modified' => '2024-02-03 04:05:06' ), 'domain' => 'usa.mizuno.com', 'confirm' => true ) ) );
		$this->assertFalse( self::accepts( $import, array( 'url' => 'https://a.example/' ) ), 'name is required' );
		$this->assertFalse( self::accepts( $import, array( 'name' => 'Shoe' ) ), 'url is required' );
		$this->assertFalse( self::accepts( $import, array( 'name' => 'Shoe', 'url' => 'https://a.example/', 'groups' => array( 1 ) ) ), 'An import has no groups' );
		$this->assertFalse( self::accepts( $import, array( 'name' => 'Shoe', 'url' => 'https://a.example/', 'dates' => array( 'created' => '2024-01-02 03:04:05' ) ) ), 'dates go as a pair' );
		$this->assertFalse( self::accepts( $import, array( 'name' => 'Shoe', 'url' => 'https://a.example/', 'dates' => array( 'created' => 'yesterday', 'modified' => 'today' ) ) ) );
		$this->assertFalse( self::accepts( $import, array( 'name' => 'Shoe', 'url' => 'https://a.example/', 'confirm' => 'yes' ) ) );
		$this->assertFalse( self::accepts( $import, array( 'name' => 'Shoe', 'url' => 'https://a.example/', 'dry_run' => true ) ), 'No dry run' );

		$migrate = $this->ability( 'migrate-product-meta' );
		$this->assertTrue( self::accepts( $migrate, array( 'id' => 5 ) ) );
		$this->assertTrue( self::accepts( $migrate, array( 'id' => 5, 'slug' => 'a', 'old_slugs' => array( 'b' ), 'cloak' => true, 'created' => '2024-01-02 03:04:05', 'modified' => '2024-02-03 04:05:06', 'domain' => 'a.com', 'retire_to' => 0, 'confirm' => true ) ) );
		$this->assertFalse( self::accepts( $migrate, array() ), 'id is required' );
		$this->assertFalse( self::accepts( $migrate, array( 'id' => 0 ) ) );
		$this->assertFalse( self::accepts( $migrate, array( 'id' => 5, 'retire_to' => -1 ) ) );
		$this->assertFalse( self::accepts( $migrate, array( 'id' => 5, 'created' => '2024-01-02' ) ) );
		$this->assertFalse( self::accepts( $migrate, array( 'id' => 5, 'name' => 'x' ) ), 'Not a field of this ability' );
		$this->assertFalse( self::accepts( $migrate, array( 'id' => 5, 'dry_run' => true ) ) );
	}

	// Permission: manage_options only, and nothing built to decide it.

	public function test_import_product_refuses_a_user_with_the_product_and_settings_rights_but_not_manage_options(): void {
		$this->caps = array( 'affibloom_products', 'affibloom_settings', 'affibloom_insert_boxes', 'edit_posts', 'read' );
		$input      = array( 'name' => 'Shoe', 'url' => 'https://a.example/', 'confirm' => true );

		$this->assertFalse( $this->permitted( 'import-product', $input ) );
		$this->assertRefused( $this->call( 'import-product', $input ), 'rest_forbidden', 403 );

		$this->assertSame( array(), $this->built, 'No service was built to decide it' );
		$this->assertNothingWritten();
		$this->caps = array( 'manage_options' );
		$this->assertTrue( $this->permitted( 'import-product', $input ) );
		$this->assertSame( array(), $this->built );
	}

	public function test_migrate_product_meta_refuses_a_user_with_the_product_and_settings_rights_but_not_manage_options(): void {
		$id         = $this->product();
		$this->built = array();
		$this->caps = array( 'affibloom_products', 'affibloom_settings', 'affibloom_insert_boxes', 'edit_posts', 'read' );
		$input      = array( 'id' => $id, 'slug' => 'taken-over', 'retire_to' => 0, 'domain' => 'x.com', 'created' => '2024-01-02 03:04:05', 'modified' => '2024-02-03 04:05:06', 'confirm' => true );

		$this->assertFalse( $this->permitted( 'migrate-product-meta', $input ) );
		$this->assertRefused( $this->call( 'migrate-product-meta', $input ), 'rest_forbidden', 403 );

		$this->assertSame( array(), $this->built );
		$this->assertNothingWritten( 1 );
		$this->assertNotNull( $this->products->get( $id ), 'Still published' );
		$this->caps = array( 'manage_options' );
		$this->assertTrue( $this->permitted( 'migrate-product-meta', $input ) );
	}

	// Confirm: always, and what the refusal says.

	public function test_import_product_without_confirm_is_refused_and_writes_nothing(): void {
		$answer = $this->assertRefused( $this->call( 'import-product', array( 'name' => 'Shoe', 'url' => 'https://a.example/' ) ), 'affibloom_confirm_required', 400 );

		$this->assertSame( array( 'status' => 400 ), $answer->get_error_data(), 'No preview: the refusal lists nothing' );
		$this->assertStringContainsString( '"confirm": true', $answer->get_error_message() );
		$this->assertSame( array(), $this->built, 'Nothing was built' );
		$this->assertNothingWritten();
		$this->assertRefused( $this->call( 'import-product', array( 'name' => 'Shoe', 'url' => 'https://a.example/', 'confirm' => false ) ), 'affibloom_confirm_required', 400 );
		$this->assertNothingWritten();
	}

	public function test_migrate_product_meta_without_confirm_is_refused_and_writes_nothing(): void {
		$id          = $this->product();
		$this->built = array();
		$answer      = $this->assertRefused( $this->call( 'migrate-product-meta', array( 'id' => $id, 'slug' => 'new-slug', 'retire_to' => 0, 'domain' => 'x.com', 'created' => '2024-01-02 03:04:05', 'modified' => '2024-02-03 04:05:06' ) ), 'affibloom_confirm_required', 400 );

		$this->assertSame( array( 'status' => 400 ), $answer->get_error_data() );
		$this->assertSame( array(), $this->built );
		$this->assertNothingWritten( 1 );
		$this->assertNotNull( $this->products->get( $id ), 'Not retired' );
	}

	// import-product.

	public function test_an_import_makes_a_product_with_its_dates_and_domain_and_answers_its_id(): void {
		$answer = $this->call(
			'import-product',
			array(
				'name'      => 'Neo 2',
				'url'       => 'https://mizunousa.sjv.io/3k03Oy',
				'badge'     => 'Best',
				'features'  => array( 'Light' ),
				'dates'     => array( 'created' => '2024-01-02 03:04:05', 'modified' => '2024-02-03 04:05:06' ),
				'domain'    => ' WWW.usa.mizuno.com ',
				'confirm'   => true,
			)
		);

		$this->assertIsArray( $answer );
		$id = $answer['id'];
		$this->assertSame( array( 'id' => $id ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'import-product' )->output_schema, $answer ) );
		$product = $this->products->get( $id );
		$this->assertSame( 'Neo 2', $product->name );
		$this->assertSame( 'Best', $product->badge );
		$this->assertSame( array( 'Light' ), $product->features );
		$this->assertSame( array( array( $id, '2024-01-02 03:04:05', '2024-02-03 04:05:06' ) ), $this->dates );
		$this->assertSame( array( $id => 'usa.mizuno.com' ), $this->products->domains );
	}

	public function test_an_import_checks_no_duplicate_and_keeps_the_link_as_given(): void {
		$one = $this->call( 'import-product', array( 'name' => 'Shoe', 'url' => 'https://www.amazon.com/dp/B0TEST0001?tag=other-20', 'confirm' => true ) );
		$two = $this->call( 'import-product', array( 'name' => 'Shoe again', 'url' => 'https://www.amazon.com/dp/B0TEST0001?tag=other-20', 'confirm' => true ) );

		$this->assertNotSame( $one['id'], $two['id'], 'A second product with the same link, as the Extension API makes it' );
		$this->assertSame( 'https://www.amazon.com/dp/B0TEST0001?tag=other-20', $this->products->get( $one['id'] )->url->value(), 'No tracking-tag rule' );
		$this->assertSame( array(), $this->dates, 'No dates sent, none written' );
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function bad_imports(): array {
		return array(
			'a link that is not a link'     => array( array( 'name' => 'Shoe', 'url' => 'not a link' ), 'url: invalid_url' ),
			'a name that is blank'          => array( array( 'name' => '   ', 'url' => 'https://a.example/' ), 'name: required' ),
			'a date that is no date'        => array( array( 'name' => 'Shoe', 'url' => 'https://a.example/', 'dates' => array( 'created' => '2024-13-45 03:04:05', 'modified' => '2024-02-03 04:05:06' ) ), 'dates.created: invalid_date' ),
			'a domain that is no domain'    => array( array( 'name' => 'Shoe', 'url' => 'https://a.example/', 'domain' => '///' ), 'domain: invalid' ),
		);
	}

	/**
	 * @dataProvider bad_imports
	 * @param array<string, mixed> $input   The fields.
	 * @param string               $message What the refusal says.
	 */
	public function test_an_import_that_is_refused_is_a_422_and_makes_nothing( array $input, string $message ): void {
		$answer = $this->assertRefused( $this->call( 'import-product', $input + array( 'confirm' => true ) ), 'affibloom_invalid_input', 422 );

		$this->assertSame( $message, $answer->get_error_message() );
		$this->assertNothingWritten();
	}

	// migrate-product-meta.

	public function test_the_address_is_set_and_what_is_not_sent_is_kept(): void {
		$id = $this->product();
		$this->access()->set_address( $id, 'shoe', array( 'old-shoe' ), true );

		$answer = $this->call( 'migrate-product-meta', array( 'id' => $id, 'slug' => 'shoe-go', 'confirm' => true ) );

		$this->assertSame( array( 'id' => $id, 'changed' => array( 'slug' ) ), $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'migrate-product-meta' )->output_schema, $answer ) );
		$this->assertSame( array( 'slug' => 'shoe-go', 'old_slugs' => array( 'old-shoe' ), 'cloak' => true, 'retired' => false ), $this->access()->address( $id ) );

		$this->call( 'migrate-product-meta', array( 'id' => $id, 'old_slugs' => array( 'a-b', 'shoe-go' ), 'confirm' => true ) );
		$this->assertSame( array( 'slug' => 'shoe-go', 'old_slugs' => array( 'a-b' ), 'cloak' => true, 'retired' => false ), $this->access()->address( $id ) );

		$answer = $this->call( 'migrate-product-meta', array( 'id' => $id, 'cloak' => false, 'confirm' => true ) );
		$this->assertSame( array( 'id' => $id, 'changed' => array( 'cloak' ) ), $answer );
		$this->assertSame( array( 'slug' => 'shoe-go', 'old_slugs' => array( 'a-b' ), 'cloak' => false, 'retired' => false ), $this->access()->address( $id ) );
	}

	public function test_the_domain_and_both_dates_are_written(): void {
		$id = $this->product();

		$answer = $this->call( 'migrate-product-meta', array( 'id' => $id, 'domain' => 'WWW.usa.mizuno.com', 'created' => '2024-01-02 03:04:05', 'modified' => '2024-02-03 04:05:06', 'confirm' => true ) );

		$this->assertSame( array( 'id' => $id, 'changed' => array( 'domain', 'created', 'modified' ) ), $answer );
		$this->assertSame( array( $id => 'usa.mizuno.com' ), $this->products->domains );
		$this->assertSame( array( array( $id, '2024-01-02 03:04:05', '2024-02-03 04:05:06' ) ), $this->dates );
	}

	public function test_a_retire_with_no_pointer_and_one_with_a_pointer_then_the_dates_last(): void {
		$old    = $this->product( 'Old', 'https://b.example/' );
		$target = $this->product( 'Target', 'https://c.example/' );
		$gone   = $this->product( 'Gone', 'https://d.example/' );

		$none = $this->call( 'migrate-product-meta', array( 'id' => $old, 'retire_to' => 0, 'created' => '2024-01-02 03:04:05', 'modified' => '2024-02-03 04:05:06', 'confirm' => true ) );
		$some = $this->call( 'migrate-product-meta', array( 'id' => $gone, 'retire_to' => $target, 'confirm' => true ) );

		$this->assertSame( array( 'id' => $old, 'changed' => array( 'retire_to', 'created', 'modified' ) ), $none );
		$this->assertSame( array( 'id' => $gone, 'changed' => array( 'retire_to' ) ), $some );
		$this->assertSame( 0, $this->products->repointed_to( $old ), 'Retired with no pointer' );
		$this->assertSame( $target, $this->products->repointed_to( $gone ) );
		$this->assertNull( $this->products->get( $old ) );
		$this->assertSame( array( array( $old, '2024-01-02 03:04:05', '2024-02-03 04:05:06' ) ), $this->dates );
	}

	public function test_a_retired_product_keeps_its_address_edit_and_its_dates_are_written(): void {
		$id = $this->product();
		$this->call( 'migrate-product-meta', array( 'id' => $id, 'retire_to' => 0, 'confirm' => true ) );

		$answer = $this->call( 'migrate-product-meta', array( 'id' => $id, 'slug' => 'late', 'created' => '2024-01-02 03:04:05', 'modified' => '2024-02-03 04:05:06', 'confirm' => true ) );

		$this->assertSame( array( 'id' => $id, 'changed' => array( 'slug', 'created', 'modified' ) ), $answer );
		$this->assertTrue( $this->access()->address( $id )['retired'] );
		$this->assertSame( 'late', $this->access()->address( $id )['slug'] );
	}

	public function test_a_trashed_product_is_dated(): void {
		$id = $this->product();
		$this->access()->trash( $id );

		$answer = $this->call( 'migrate-product-meta', array( 'id' => $id, 'created' => '2024-01-02 03:04:05', 'modified' => '2024-02-03 04:05:06', 'confirm' => true ) );

		$this->assertSame( array( 'id' => $id, 'changed' => array( 'created', 'modified' ) ), $answer );
		$this->assertSame( array( array( $id, '2024-01-02 03:04:05', '2024-02-03 04:05:06' ) ), $this->dates );
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function bad_migrations(): array {
		return array(
			'a retire into itself'          => array( array( 'retire_to' => '@self' ), 'to: same_product' ),
			'a retire to no product'        => array( array( 'retire_to' => 987654 ), 'to: not_a_product' ),
			'a slug another product has'    => array( array( 'slug' => 'other' ), 'slug: taken (other, product @other)' ),
			'one date alone'                => array( array( 'created' => '2024-01-02 03:04:05' ), 'created: needs modified' ),
			'a date that is no date'        => array( array( 'created' => '2024-02-31 03:04:05', 'modified' => '2024-02-03 04:05:06' ), 'created: invalid_date' ),
			'a domain that is no domain'    => array( array( 'domain' => '///' ), 'domain: invalid' ),
		);
	}

	/**
	 * @dataProvider bad_migrations
	 * @param array<string, mixed> $input   What to change.
	 * @param string               $message What the refusal says.
	 */
	public function test_a_migration_that_is_refused_is_a_422_and_writes_nothing_even_of_its_other_keys( array $input, string $message ): void {
		$id    = $this->product();
		$other = $this->product( 'Other', 'https://o.example/' );
		$this->access()->set_address( $other, 'other', array(), true );
		$this->dates = array();
		foreach ( $input as $key => $value ) {
			if ( '@self' === $value ) {
				$input[ $key ] = $id;
			}
		}
		// A key that would be written first if the call were not checked as a whole.
		$input += array( 'cloak' => false, 'domain' => $input['domain'] ?? 'fine.com' );

		$answer = $this->assertRefused( $this->call( 'migrate-product-meta', array( 'id' => $id, 'confirm' => true ) + $input ), 'affibloom_invalid_input', 422 );

		$this->assertSame( str_replace( '@other', (string) $other, $message ), $answer->get_error_message() );
		$this->assertNothingWritten( 2 );
		$this->assertTrue( $this->access()->address( $id )['cloak'], 'The cloak was not changed' );
		$this->assertNotNull( $this->products->get( $id ), 'Not retired' );
	}

	public function test_a_slug_wordpress_would_change_on_save_is_refused_before_anything_is_written(): void {
		$id = $this->product();
		$this->access()->set_address( $id, 'shoe', array( 'old-shoe' ), true );
		$asked = array();
		// WordPress keeps "feed" (a reserved flat slug) or a slug a draft holds for itself: it answers a suffixed one.
		Functions\when( 'wp_unique_post_slug' )->alias(
			static function ( string $slug, int $post_id, string $status, string $type, int $parent ) use ( &$asked ): string {
				$asked[] = array( $slug, $post_id, $status, $type, $parent );

				return 'feed' === $slug ? 'feed-2' : $slug;
			}
		);
		$this->dates = array();

		$answer = $this->assertRefused( $this->call( 'migrate-product-meta', array( 'id' => $id, 'slug' => 'Feed', 'old_slugs' => array(), 'cloak' => false, 'domain' => 'x.com', 'retire_to' => 0, 'created' => '2024-01-02 03:04:05', 'modified' => '2024-02-03 04:05:06', 'confirm' => true ) ), 'affibloom_invalid_input', 422 );

		$this->assertSame( 'slug: taken (feed, saved as feed-2)', $answer->get_error_message() );
		$this->assertSame( array( array( 'feed', $id, 'publish', 'affibloom_product', 0 ) ), $asked );
		$this->assertNothingWritten( 1 );
		$this->assertSame( array( 'slug' => 'shoe', 'old_slugs' => array( 'old-shoe' ), 'cloak' => true, 'retired' => false ), $this->access()->address( $id ), 'The address is untouched' );
		$this->assertNotNull( $this->products->get( $id ), 'Not retired' );
	}

	public function test_a_cloak_only_call_on_a_stored_slug_wordpress_would_change_is_refused_before_anything_is_written(): void {
		$id = $this->product();
		$this->access()->set_address( $id, 'feed', array(), true );
		$asked = array();
		Functions\when( 'wp_unique_post_slug' )->alias(
			static function ( string $slug, int $post_id, string $status, string $type, int $parent ) use ( &$asked ): string {
				$asked[] = array( $slug, $post_id, $status, $type, $parent );

				return 'feed' === $slug ? 'feed-2' : $slug;
			}
		);

		foreach ( array( array( 'cloak' => false ), array( 'old_slugs' => array( 'a-b' ) ) ) as $change ) {
			$answer = $this->assertRefused( $this->call( 'migrate-product-meta', array( 'id' => $id, 'confirm' => true ) + $change ), 'affibloom_invalid_input', 422 );
			$this->assertSame( 'slug: taken (feed, saved as feed-2)', $answer->get_error_message() );
		}
		$this->assertSame( array( 'feed', $id, 'publish', 'affibloom_product', 0 ), $asked[0] );
		$this->assertSame( array( 'slug' => 'feed', 'old_slugs' => array(), 'cloak' => true, 'retired' => false ), $this->access()->address( $id ), 'The address is untouched' );
	}

	public function test_a_retire_to_on_a_retired_or_trashed_product_is_a_422_and_writes_nothing(): void {
		$target  = $this->product( 'Target', 'https://t.example/' );
		$retired = $this->product( 'Old', 'https://b.example/' );
		$trashed = $this->product( 'Gone', 'https://c.example/' );
		$this->access()->retire( $retired, 0 );
		$this->access()->trash( $trashed );
		$this->dates = array();

		foreach ( array( $retired, $trashed ) as $id ) {
			$answer = $this->assertRefused( $this->call( 'migrate-product-meta', array( 'id' => $id, 'retire_to' => $target, 'created' => '2024-01-02 03:04:05', 'modified' => '2024-02-03 04:05:06', 'confirm' => true ) ), 'affibloom_invalid_input', 422 );
			$this->assertSame( 'retire_to: product_not_published', $answer->get_error_message() );
		}
		$this->assertSame( array(), $this->dates );
		$this->assertSame( 0, $this->products->repointed_to( $retired ), 'Still as it was retired' );
	}

	public function test_the_description_says_the_partial_write_slug_and_retire_rules(): void {
		$migrate = $this->ability( 'migrate-product-meta' )->description;
		foreach ( array( 'retire_to needs a published product', 'old_slugs', 'replaced, not added to', 'keeps answering only if', 'may leave the earlier keys written', '500' ) as $words ) {
			$this->assertStringContainsString( $words, $migrate, $words );
		}
	}

	public function test_import_product_bounds_its_text_and_lists(): void {
		$schema = $this->ability( 'import-product' )->input_schema['properties'];
		foreach ( array( 'name', 'url', 'button_text', 'theme', 'image_url', 'badge', 'price', 'description', 'disclosure', 'permalink' ) as $field ) {
			$this->assertArrayHasKey( 'maxLength', $schema[ $field ], $field );
		}
		$this->assertArrayHasKey( 'maxItems', $schema['features'] );
		$this->assertArrayHasKey( 'maxLength', $schema['features']['items'] );
		$this->assertArrayHasKey( 'maxItems', $schema['buttons'] );
		$this->assertArrayHasKey( 'maxLength', $schema['buttons']['items']['properties']['url'] );
		$this->assertArrayHasKey( 'maxLength', $schema['buttons']['items']['properties']['text'] );
		$import = $this->ability( 'import-product' );
		$this->assertFalse( self::accepts( $import, array( 'name' => str_repeat( 'a', 70000 ), 'url' => 'https://a.example/' ) ) );
		$this->assertFalse( self::accepts( $import, array( 'name' => 'Shoe', 'url' => 'https://a.example/', 'features' => array_fill( 0, 500, 'x' ) ) ) );
	}

	public function test_an_id_that_is_no_product_is_a_422_for_every_key(): void {
		$product = $this->product();

		foreach ( array( array( 'slug' => 'x' ), array( 'domain' => 'x.com' ), array( 'retire_to' => 0 ), array( 'created' => '2024-01-02 03:04:05', 'modified' => '2024-02-03 04:05:06' ), array() ) as $input ) {
			$answer = $this->assertRefused( $this->call( 'migrate-product-meta', array( 'id' => 555, 'confirm' => true ) + $input ), 'affibloom_invalid_input', 422 );
			$this->assertSame( 'No product 555.', $answer->get_error_message() );
		}
		$this->assertNothingWritten( 1 );
		$this->assertNotNull( $this->products->get( $product ) );
	}

	public function test_a_domain_on_a_retired_or_trashed_product_is_refused_because_it_would_be_dropped(): void {
		$retired = $this->product( 'Old', 'https://b.example/' );
		$trashed = $this->product( 'Gone', 'https://c.example/' );
		$this->access()->retire( $retired, 0 );
		$this->access()->trash( $trashed );

		foreach ( array( $retired, $trashed ) as $id ) {
			$answer = $this->assertRefused( $this->call( 'migrate-product-meta', array( 'id' => $id, 'domain' => 'x.com', 'confirm' => true ) ), 'affibloom_invalid_input', 422 );
			$this->assertSame( 'domain: product_not_published', $answer->get_error_message() );
		}
		$this->assertSame( array(), $this->products->domains );
	}

	public function test_a_page_is_no_product_and_the_dates_writer_is_never_reached(): void {
		$answer = $this->assertRefused( $this->call( 'migrate-product-meta', array( 'id' => 77, 'created' => '2024-01-02 03:04:05', 'modified' => '2024-02-03 04:05:06', 'confirm' => true ) ), 'affibloom_invalid_input', 422 );

		$this->assertSame( 'No product 77.', $answer->get_error_message() );
		$this->assertSame( array(), $this->dates );
	}
}
