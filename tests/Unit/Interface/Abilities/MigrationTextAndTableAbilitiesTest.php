<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Display\AiTextService;
use Affibloom\Application\Logs\Logger;
use Affibloom\Domain\Display\AiText;
use Affibloom\Domain\Display\AiTextRepository;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Extension\TableAccess;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AgentLog;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\MigrationAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryTables;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG55: manage-ai-text and put-table, over the real Extension adapter (TableAccess) and the real AiTextService
 * on in-memory stores. Who may call, the confirm refusal (for list and get too), what each call replaces, each refusal, and
 * that a refused call writes nothing.
 */
final class MigrationTextAndTableAbilitiesTest extends TestCase {

	private InMemoryProductRepository $products;
	private InMemoryTables $tables;

	/** @var array<string, string> The AI texts kept, by key. */
	private array $texts = array();

	/** @var int How many times the AI text store was written. */
	private int $text_writes = 0;

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'manage_options' );

	/** @var list<string> The services the definitions were asked to build. */
	private array $built = array();

	/** @var list<string> What the agent log was asked to write. */
	public array $log_lines = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		// A stand-in for wp_kses_post: it drops script and style blocks.
		Functions\when( 'wp_kses_post' )->alias( static fn ( string $text ): string => (string) preg_replace( '#<(script|style)\b.*?</\1>#is', '', $text ) );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		// Stand-ins: esc_url_raw keeps only http(s) and root-relative addresses; wp_kses keeps only the span tags.
		Functions\when( 'esc_url_raw' )->alias( static fn ( string $url, ?array $protocols = null ): string => 1 === preg_match( '#^(https?://|/)#i', $url ) ? $url : '' );
		Functions\when( 'wp_kses' )->alias( static fn ( string $text ): string => (string) preg_replace( '#<(?!/?span\b)[^>]*>#i', '', $text ) );
		Functions\when( 'current_user_can' )->alias( fn ( string $cap ): bool => in_array( $cap, $this->caps, true ) );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		$this->products    = new InMemoryProductRepository();
		$this->tables      = new InMemoryTables();
		$this->texts       = array();
		$this->text_writes = 0;
		$this->built       = array();
		$this->caps        = array( 'manage_options' );
	}

	public function stored_texts(): array {
		return $this->texts;
	}

	public function keep_text( string $key, string $text ): void {
		++$this->text_writes;
		$this->texts[ $key ] = $text;
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$never = static function (): never {
			throw new LogicException( 'not in this test' );
		};

		return ( new MigrationAbilities(
			$never,
			$never,
			$never,
			$never,
			$never,
			$never,
			function (): TableAccess {
				$this->built[] = 'tables';

				return new TableAccess( $this->tables, static fn ( int $field ): bool => $field < 1000 || $field >= 99990, $this->products );
			},
			function (): AiTextService {
				$this->built[] = 'ai_texts';

				return new AiTextService(
					new class( $this ) implements AiTextRepository {
						public function __construct( private MigrationTextAndTableAbilitiesTest $test ) {}
						public function find( string $key ): ?string {
							return $this->test->stored_texts()[ $key ] ?? null;
						}
						public function save( string $key, string $text ): void {
							$this->test->keep_text( $key, $text );
						}
						public function all(): array {
							return $this->test->stored_texts();
						}
					}
				);
			}
		) )->abilities();
	}

	public function test_manage_ai_text_does_not_call_a_read_permanent(): void {
		$text = $this->ability( 'manage-ai-text' );
		$kind = \Affibloom\Interface\Abilities\Reversibility::Permanent;

		$this->assertStringStartsWith( $kind->sentence( \Affibloom\Interface\Abilities\Confirm::Always, true ), $text->description );
		$this->assertStringStartsNotWith( 'This cannot be undone', $text->description );
		$this->assertStringContainsString( 'stores something', $text->description );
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
			public function __construct( private MigrationTextAndTableAbilitiesTest $test ) {}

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

	private function product( string $name = 'Shoe' ): int {
		return (int) $this->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://a.example/' . strtolower( $name ) ), Settings::from_array( array() ) ) )->id;
	}

	/**
	 * A whole table to put.
	 *
	 * @return array<string, mixed>
	 */
	private function table( int $product ): array {
		return array(
			'id'              => 0,
			'name'            => 'Shoes',
			'style'           => 'row',
			'theme'           => 'Geek',
			'show_headers'    => false,
			'show_field_name' => true,
			'products'        => array(
				array(
					'id'    => $product,
					'badge' => 'Best',
				),
			),
			'groups'          => array(
				array(
					'id'     => 'g_a',
					'fields' => array( 5 ),
				),
			),
			'values'          => array( $product => array( 5 => 'Light' ) ),
			'confirm'         => true,
		);
	}

	/** Nothing was stored in either store. */
	private function assertNothingWritten(): void {
		$this->assertSame( array(), $this->tables->stored, 'No table was written' );
		$this->assertSame( array(), $this->texts, 'No AI text was written' );
		$this->assertSame( 0, $this->text_writes );
	}

	/**
	 * Every call the two abilities take, each with an input that would run if it were allowed.
	 *
	 * @return array<string, array{string, array<string, mixed>}>
	 */
	public static function calls(): array {
		return array(
			'put-table'            => array( 'put-table', array( 'id' => 0 ) ),
			'manage-ai-text list'  => array( 'manage-ai-text', array( 'action' => 'list' ) ),
			'manage-ai-text get'   => array( 'manage-ai-text', array( 'action' => 'get', 'prompt' => 'Best shoes?' ) ),
			'manage-ai-text store' => array(
				'manage-ai-text',
				array(
					'action' => 'store',
					'prompt' => 'Best shoes?',
					'text'   => '<p>These.</p>',
				),
			),
		);
	}

	/**
	 * @param array<string, mixed> $input The call's own keys.
	 * @return array<string, mixed>
	 */
	private function full( string $name, array $input ): array {
		if ( 'put-table' !== $name ) {
			return $input;
		}
		$table = $this->table( $this->product() );
		unset( $table['confirm'] );

		return array_merge( $table, $input );
	}

	// What the abilities are.

	public function test_the_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );
		$this->assertSame(
			array( 'affibloom/import-product', 'affibloom/migrate-product-meta', 'affibloom/import-amazon-data', 'affibloom/import-link-issue', 'affibloom/import-clicks', 'affibloom/set-original-link', 'affibloom/manage-ai-text', 'affibloom/put-table' ),
			array_map( static fn( Ability $a ): string => $a->name, $this->abilities() )
		);
		$this->assertSame( array( 'ext:Api::ai_text', 'ext:Api::store_ai_text' ), $this->ability( 'manage-ai-text' )->covers );
		$this->assertSame( array( 'ext:Api::put_table' ), $this->ability( 'put-table' )->covers );
		foreach ( array( 'manage-ai-text', 'put-table' ) as $name ) {
			$ability = $this->ability( $name );
			$this->assertFalse( $ability->annotations->readonly, $name );
			$this->assertTrue( $ability->annotations->destructive, $name );
			$this->assertFalse( $ability->annotations->open_world, $name );
			$this->assertSame( Confirm::Always, $ability->confirm, $name );
			$this->assertNull( $ability->preview, $name );
			$this->assertFalse( $ability->spends_quota, $name );
			$this->assertStringContainsString( ' Migration: skips the checks the screens make.', $ability->description, $name );
			$this->assertStringContainsString( 'manage_options', $ability->description, $name );
			$this->assertArrayHasKey( 'confirm', $ability->input_schema['properties'], $name );
			$this->assertNotContains( 'confirm', $ability->input_schema['required'], $name );
		}
		$this->assertTrue( $this->ability( 'manage-ai-text' )->annotations->idempotent, 'The same text stored again changes nothing more' );
		$this->assertFalse( $this->ability( 'put-table' )->annotations->idempotent, 'Each put raises the revision' );
		$description = $this->ability( 'put-table' )->description;
		$this->assertStringContainsString( 'replaces the whole table', $description );
		$this->assertStringContainsString( 'no revision check', $description );
		$this->assertStringContainsString( 'whole list', $description, 'The part-3 wording for whole-list writes' );
	}

	// Who may call.

	/**
	 * @dataProvider calls
	 * @param array<string, mixed> $input The call.
	 */
	public function test_a_user_with_the_product_and_settings_rights_but_not_manage_options_is_refused_before_anything_runs( string $name, array $input ): void {
		$input       = $this->full( $name, $input ) + array( 'confirm' => true );
		$this->built = array();
		$this->caps  = array( 'affibloom_products', 'affibloom_settings', 'affibloom_insert_boxes', 'edit_posts', 'edit_others_posts', 'read' );

		$this->assertFalse( $this->runner()->permit( $this->ability( $name ) )( $input ) );
		$this->assertRefused( $this->call( $name, $input ), 'rest_forbidden', 403 );

		$this->assertSame( array(), $this->built, 'No service was built to decide it' );
		$this->assertNothingWritten();
		$this->caps = array( 'manage_options' );
		$this->assertTrue( $this->runner()->permit( $this->ability( $name ) )( $input ) );
		$this->assertSame( array(), $this->built );
	}

	// Confirm: always, also for list and get, and what the refusal says.

	/**
	 * @dataProvider calls
	 * @param array<string, mixed> $input The call.
	 */
	public function test_without_confirm_the_call_is_refused_with_no_preview_and_writes_nothing( string $name, array $input ): void {
		$input       = $this->full( $name, $input );
		$this->built = array();

		foreach ( array( $input, $input + array( 'confirm' => false ) ) as $call ) {
			$answer = $this->assertRefused( $this->call( $name, $call ), 'affibloom_confirm_required', 400 );

			$this->assertSame( array( 'status' => 400 ), $answer->get_error_data(), 'No preview: the refusal lists nothing' );
			$this->assertStringContainsString( '"confirm": true', $answer->get_error_message() );
		}
		$this->assertSame( array(), $this->built, 'Nothing was built' );
		$this->assertNothingWritten();
	}

	public function test_the_refusal_for_list_and_get_does_not_say_they_change_data_and_store_does(): void {
		foreach ( array( array( 'action' => 'list' ), array( 'action' => 'get', 'prompt' => 'A prompt' ) ) as $read ) {
			$message = $this->assertRefused( $this->call( 'manage-ai-text', $read ), 'affibloom_confirm_required', 400 )->get_error_message();

			$this->assertStringNotContainsString( 'changes or deletes', $message, $read['action'] . ' only reads' );
			$this->assertStringContainsString( 'only reads', $message );
			$this->assertStringContainsString( '"confirm": true', $message );
		}
		$message = $this->assertRefused( $this->call( 'manage-ai-text', array( 'action' => 'store', 'prompt' => 'A prompt', 'text' => 'Words' ) ), 'affibloom_confirm_required', 400 )->get_error_message();
		$this->assertStringContainsString( 'changes or deletes data', $message );
		$this->assertStringContainsString( 'changes or deletes data', $this->assertRefused( $this->call( 'put-table', $this->full( 'put-table', array() ) ), 'affibloom_confirm_required', 400 )->get_error_message() );
	}

	// put-table.

	public function test_put_table_makes_a_new_table_and_answers_its_id_and_revision(): void {
		$product = $this->product();
		$answer  = $this->call( 'put-table', $this->table( $product ) );

		$this->assertSame( array( 'id', 'revision' ), array_keys( $answer ) );
		$table = $this->tables->get( $answer['id'] );
		$this->assertSame( 'Shoes', $table->name );
		$this->assertSame( 0, $answer['revision'] );
		$this->assertSame( array( $product => array( 5 => 'Light' ) ), $table->values );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'put-table' )->output_schema, $answer ) );
	}

	public function test_put_table_replaces_the_whole_table_with_no_revision_check(): void {
		$one = $this->product( 'One' );
		$two = $this->product( 'Two' );
		$id  = $this->call( 'put-table', $this->table( $one ) )['id'];

		$answer = $this->call(
			'put-table',
			array(
				'id'              => $id,
				'name'            => 'Renamed',
				'style'           => 'column',
				'theme'           => 'Cactus',
				'show_headers'    => true,
				'show_field_name' => false,
				'products'        => array( array( 'id' => $two ) ),
				'groups'          => array(),
				'values'          => new \stdClass(),
				'confirm'         => true,
			)
		);
		$table  = $this->tables->get( $id );

		$this->assertSame( array( 'id' => $id, 'revision' => 1 ), $answer );
		$this->assertCount( 1, $this->tables->stored, 'In place' );
		$this->assertSame( 'Renamed', $table->name );
		$this->assertSame( array( $two ), array_map( static fn ( $p ): int => $p->id, $table->products ), 'The first product is dropped' );
		$this->assertSame( array(), $table->groups, 'Its rows and fields are dropped' );
		$this->assertSame( array(), $table->values, 'Its cells are dropped' );
	}

	public function test_put_table_refuses_what_the_adapter_refuses_with_a_422_and_writes_nothing(): void {
		$product = $this->product();
		$id      = $this->call( 'put-table', $this->table( $product ) )['id'];
		$before  = $this->tables->get( $id );
		$cases   = array(
			'name: table_title_blank'          => array( 'name' => '   ' ),
			'products: product_invalid (9999)' => array( 'products' => array( array( 'id' => 9999 ) ) ),
			'groups: field_invalid (1000)'     => array(
				'groups' => array(
					array(
						'id'     => 'g_a',
						'fields' => array( 1000 ),
					),
				),
			),
		);
		foreach ( $cases as $message => $change ) {
			$answer = $this->assertRefused( $this->call( 'put-table', $change + $this->table( $product ) + array( 'id' => $id ) ), 'affibloom_invalid_input', 422 );
			$this->assertSame( $message, $answer->get_error_message() );
		}
		$answer = $this->assertRefused( $this->call( 'put-table', array( 'id' => 77 ) + $this->table( $product ) ), 'affibloom_invalid_input', 422 );
		$this->assertSame( 'No table 77.', $answer->get_error_message() );

		$this->assertSame( $before, $this->tables->get( $id ), 'The table is as it was' );
		$this->assertCount( 1, $this->tables->stored );
	}

	public function test_put_table_input_schema_takes_the_whole_table_and_bounds_it(): void {
		$ability = $this->ability( 'put-table' );
		$input   = $this->table( 5 );
		$input['values'] = array();

		$this->assertTrue( self::accepts( $ability, $input ) );
		foreach ( array( 'id', 'name', 'style', 'theme', 'show_headers', 'show_field_name', 'products', 'groups', 'values' ) as $key ) {
			$this->assertContains( $key, $ability->input_schema['required'], "$key is required: a left-out part would empty the table" );
		}
		$this->assertFalse( self::accepts( $ability, array_merge( $input, array( 'id' => -1 ) ) ), 'No negative id' );
		$this->assertFalse( self::accepts( $ability, array_merge( $input, array( 'extra' => 1 ) ) ), 'No unknown key' );
		$this->assertSame( array( 'column', 'row' ), $ability->input_schema['properties']['style']['enum'] );
		$this->assertContains( 'Geek', $ability->input_schema['properties']['theme']['enum'] );
		$this->assertTrue( self::accepts( $ability, array_merge( $input, array( 'name' => str_repeat( 'a', 10000 ) ) ) ), 'The builder takes a name of 10,000 characters' );
		$this->assertFalse( self::accepts( $ability, array_merge( $input, array( 'name' => str_repeat( 'a', 10001 ) ) ) ) );
		$cell = $ability->input_schema['properties']['values']['patternProperties']['^[1-9][0-9]*$']['patternProperties']['^[1-9][0-9]*$'];
		$this->assertSame( 10000, $cell['maxLength'], 'A cell of 10,000 characters, as the builder takes' );
		$this->assertFalse( $ability->input_schema['properties']['values']['additionalProperties'], 'Only numeric product ids' );
		$this->assertFalse( self::accepts( $ability, array_merge( $input, array( 'products' => array( array( 'id' => 5, 'badge' => str_repeat( 'a', 10001 ) ) ) ) ) ) );
		$this->assertFalse( self::accepts( $ability, array_merge( $input, array( 'groups' => array( array( 'id' => '', 'fields' => array() ) ) ) ) ), 'A row needs an id' );
		$this->assertFalse( self::accepts( $ability, array_merge( $input, array( 'products' => array_fill( 0, 501, array( 'id' => 5 ) ) ) ) ), 'At most 500 products' );
	}

	// put-table: button cells and badges.

	/**
	 * A table as get-table answers it, with only the documented renames and drops, plus its `buttons` map.
	 *
	 * @return array<string, mixed>
	 */
	private function round_trip( int $product ): array {
		$answer = array(
			'id'              => 0,
			'title'           => 'Shoes',
			'style'           => 'row',
			'theme'           => 'Geek',
			'show_headers'    => false,
			'show_field_name' => true,
			'revision'        => 3,
			'products'        => array(
				array(
					'id'           => $product,
					'name'         => 'Shoe',
					'badge'        => 'Best',
					'amazon_price' => '$10',
				),
			),
			'rows'            => array(
				array(
					'id'     => 'g_a',
					'fields' => array(
						array( 'id' => 5, 'name' => 'Weight', 'kind' => 'text' ),
						array( 'id' => 99992, 'name' => 'Primary Button', 'kind' => 'button' ),
						array( 'id' => 99993, 'name' => 'Secondary Button', 'kind' => 'button' ),
					),
				),
			),
			'values'          => array( $product => array( 5 => 'Light', 99992 => 'Get it', 99993 => 'Review' ) ),
			'buttons'         => array(
				$product => array(
					99992 => array( 'button_text' => 'Get it', 'url' => 'https://a.example/go' ),
					99993 => array( 'button_text' => 'Review', 'url' => 'https://a.example/review' ),
				),
			),
		);

		return array(
			'id'              => 0,
			'name'            => $answer['title'],
			'style'           => $answer['style'],
			'theme'           => $answer['theme'],
			'show_headers'    => $answer['show_headers'],
			'show_field_name' => $answer['show_field_name'],
			'products'        => array( array( 'id' => $product, 'badge' => 'Best' ) ),
			'groups'          => array( array( 'id' => 'g_a', 'fields' => array( 5, 99992, 99993 ) ) ),
			'values'          => $answer['values'],
			'buttons'         => $answer['buttons'],
			'confirm'         => true,
		);
	}

	public function test_put_table_keeps_the_button_cells_of_what_get_table_answers(): void {
		$product = $this->product();
		$input   = $this->round_trip( $product );

		// The test's schema checker does not read patternProperties, so the maps are checked as keys and by shape.
		$this->assertTrue( self::accepts( $this->ability( 'put-table' ), array_merge( $input, array( 'values' => array(), 'buttons' => array() ) ) ), 'buttons is a key of the input' );
		$this->assertNotContains( 'buttons', $this->ability( 'put-table' )->input_schema['required'], 'buttons is optional' );
		$button = $this->ability( 'put-table' )->input_schema['properties']['buttons']['patternProperties']['^[1-9][0-9]*$']['patternProperties']['^[1-9][0-9]*$'];
		$this->assertSame( array( 'button_text', 'url' ), $button['required'] );
		$id     = $this->call( 'put-table', $input )['id'];
		$values = $this->tables->get( $id )->values[ $product ];

		$this->assertSame( 'Light', $values[5] );
		$this->assertSame( array( 'button_text' => 'Get it', 'url' => 'https://a.example/go' ), json_decode( $values[99992], true ) );
		$this->assertSame( array( 'button_text' => 'Review', 'url' => 'https://a.example/review' ), json_decode( $values[99993], true ) );
		$this->assertStringStartsWith( '{"button_text":"Get it","url":', $values[99992], 'The screen\'s key order' );
	}

	public function test_put_table_cleans_a_button_cells_text_and_address_and_a_products_badge(): void {
		$product                                           = $this->product();
		$input                                             = $this->round_trip( $product );
		$input['buttons'][ $product ][99992]['button_text'] = 'Get <script>alert(1)</script>it';
		$input['buttons'][ $product ][99993]['url']         = 'javascript:alert(1)';
		$input['products'][0]['badge']                      = '<span class="medal"></span> Best<img src=x onerror=alert(1)>';
		$id     = $this->call( 'put-table', $input )['id'];
		$table  = $this->tables->get( $id );
		$values = $table->values[ $product ];

		$this->assertSame( 'Get it', json_decode( $values[99992], true )['button_text'] );
		$this->assertSame( '', json_decode( $values[99993], true )['url'] );
		$this->assertSame( '<span class="medal"></span> Best', $table->products[0]->badge );
	}

	public function test_put_table_cleans_valid_button_json_sent_in_values_too(): void {
		$product                          = $this->product();
		$input                            = $this->round_trip( $product );
		$input['buttons']                 = array();
		$input['values'][ $product ][99992] = '{"button_text":"Go<script>x</script>","url":"https://a.example/go"}';
		$input['values'][ $product ][99993] = '{"button_text":"Review","url":"https://a.example/r"}';
		$id                               = $this->call( 'put-table', $input )['id'];
		$values                           = $this->tables->get( $id )->values[ $product ];

		$this->assertSame( array( 'button_text' => 'Go', 'url' => 'https://a.example/go' ), json_decode( $values[99992], true ) );
		$this->assertSame( array( 'button_text' => 'Review', 'url' => 'https://a.example/r' ), json_decode( $values[99993], true ) );
	}

	public function test_put_table_refuses_text_in_a_button_field_that_has_no_buttons_entry_and_writes_nothing(): void {
		$product          = $this->product();
		$input            = $this->round_trip( $product );
		$input['buttons'] = array();

		$answer = $this->assertRefused( $this->call( 'put-table', $input ), 'affibloom_invalid_input', 422 );

		$this->assertSame( "values: button_cell ($product, 99992)", $answer->get_error_message() );
		$this->assertSame( array(), $this->tables->stored );
	}

	public function test_put_table_description_names_the_changes_from_get_tables_answer(): void {
		$description = $this->ability( 'put-table' )->description;

		foreach ( array( 'title', 'name', 'rows', 'groups', 'revision', 'amazon_price', 'buttons' ) as $word ) {
			$this->assertStringContainsString( $word, $description );
		}
		$this->assertStringNotContainsString( 'send what get-table gives', $description );
		$this->assertStringNotContainsString( 'so send what get-table or set-table-cell gives', $description );
	}

	// manage-ai-text.

	public function test_list_answers_every_text_with_its_key_and_writes_nothing(): void {
		$this->texts = array(
			AiText::key( 'One?', 'html' )  => '<p>First.</p>',
			AiText::key( 'Two?', 'text' ) => 'Second.',
		);
		$answer      = $this->call( 'manage-ai-text', array( 'action' => 'list', 'confirm' => true ) );

		$this->assertSame(
			array(
				array( 'key' => AiText::key( 'One?', 'html' ), 'text' => '<p>First.</p>' ),
				array( 'key' => AiText::key( 'Two?', 'text' ), 'text' => 'Second.' ),
			),
			$answer['items']
		);
		$this->assertSame( 0, $this->text_writes );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'manage-ai-text' )->output_schema, $answer ) );
		$this->texts = array();
		$this->assertSame( array(), $this->call( 'manage-ai-text', array( 'action' => 'list', 'confirm' => true ) )['items'] );
	}

	public function test_get_answers_the_stored_text_for_a_prompt_and_a_format_or_404(): void {
		$this->texts = array(
			AiText::key( 'One?', 'html' ) => '<p>First.</p>',
			AiText::key( 'One?', 'text' ) => 'Plain.',
		);
		$html        = $this->call( 'manage-ai-text', array( 'action' => 'get', 'prompt' => ' One? ', 'confirm' => true ) );
		$plain       = $this->call( 'manage-ai-text', array( 'action' => 'get', 'prompt' => 'One?', 'format' => 'text', 'confirm' => true ) );

		$this->assertSame( '<p>First.</p>', $html['text'] );
		$this->assertSame( 'Plain.', $plain['text'] );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'manage-ai-text' )->output_schema, $html ) );
		$this->assertRefused( $this->call( 'manage-ai-text', array( 'action' => 'get', 'prompt' => 'Nothing stored', 'confirm' => true ) ), 'affibloom_not_found', 404 );
		$this->assertSame( 0, $this->text_writes );
	}

	public function test_store_cleans_the_text_stores_it_and_says_whether_it_replaced_one(): void {
		$first = $this->call(
			'manage-ai-text',
			array(
				'action'  => 'store',
				'prompt'  => ' Best shoes? ',
				'text'    => '<p>These.</p><script>alert(1)</script>',
				'confirm' => true,
			)
		);
		$key   = AiText::key( 'Best shoes?', 'html' );

		$this->assertSame( array( $key => '<p>These.</p>' ), $this->texts, 'The script is removed before it is stored' );
		$this->assertSame( '<p>These.</p>', $first['text'] );
		$this->assertFalse( $first['replaced'] );
		$this->assertSame( array(), OutputSchema::violations( $this->ability( 'manage-ai-text' )->output_schema, $first ) );

		$second = $this->call( 'manage-ai-text', array( 'action' => 'store', 'prompt' => 'Best shoes?', 'text' => '<p>New.</p>', 'confirm' => true ) );
		$this->assertTrue( $second['replaced'] );
		$this->assertSame( array( $key => '<p>New.</p>' ), $this->texts, 'The earlier text is replaced' );

		$this->call( 'manage-ai-text', array( 'action' => 'store', 'prompt' => 'Best shoes?', 'format' => 'text', 'text' => 'Plain', 'confirm' => true ) );
		$this->assertSame( 'Plain', $this->texts[ AiText::key( 'Best shoes?', 'text' ) ] );
		$this->assertCount( 2, $this->texts );
	}

	public function test_store_refuses_a_text_with_no_words_once_cleaned_and_a_blank_prompt(): void {
		foreach ( array(
			array( 'prompt' => 'Best?', 'text' => '<script>alert(1)</script>' ),
			array( 'prompt' => 'Best?', 'text' => '<p> </p>' ),
			array( 'prompt' => '   ', 'text' => '<p>Words</p>' ),
		) as $call ) {
			$this->assertRefused( $this->call( 'manage-ai-text', array( 'action' => 'store', 'confirm' => true ) + $call ), 'affibloom_invalid_input', 400 );
		}

		$this->assertNothingWritten();
	}

	public function test_the_action_decides_which_other_keys_are_allowed(): void {
		$bad = array(
			array( 'action' => 'list', 'prompt' => 'x' ),
			array( 'action' => 'list', 'text' => 'x' ),
			array( 'action' => 'list', 'format' => 'html' ),
			array( 'action' => 'get' ),
			array( 'action' => 'get', 'prompt' => 'x', 'text' => 'x' ),
			array( 'action' => 'store', 'prompt' => 'x' ),
			array( 'action' => 'store', 'text' => 'x' ),
		);
		foreach ( $bad as $call ) {
			$this->assertRefused( $this->call( 'manage-ai-text', $call + array( 'confirm' => true ) ), 'affibloom_invalid_input', 400 );
		}

		$this->assertNothingWritten();
	}

	public function test_manage_ai_text_input_schema_bounds_the_keys(): void {
		$ability = $this->ability( 'manage-ai-text' );

		$this->assertSame( array( 'action' ), $ability->input_schema['required'] );
		$this->assertTrue( self::accepts( $ability, array( 'action' => 'store', 'prompt' => str_repeat( 'a', 10000 ), 'text' => str_repeat( 'a', 65535 ) ) ) );
		$this->assertFalse( self::accepts( $ability, array( 'action' => 'store', 'prompt' => str_repeat( 'a', 10001 ), 'text' => 'x' ) ) );
		$this->assertFalse( self::accepts( $ability, array( 'action' => 'store', 'prompt' => 'x', 'text' => str_repeat( 'a', 65536 ) ) ) );
		$this->assertSame( array( 'list', 'get', 'store' ), $ability->input_schema['properties']['action']['enum'] );
		$this->assertSame( array( 'html', 'text' ), $ability->input_schema['properties']['format']['enum'] );
		$this->assertFalse( self::accepts( $ability, array( 'action' => 'list', 'extra' => 1 ) ) );
	}
}
