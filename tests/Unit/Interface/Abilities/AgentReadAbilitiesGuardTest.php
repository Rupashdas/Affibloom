<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Box\RepointResolver;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Schema\EditorSchema;
use Affibloom\Application\Shortcode\ShortcodeCodec;
use Affibloom\Application\Shortcode\ShortcodeSpec;
use Affibloom\Application\Tables\TableData;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Table\TableStyle;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Definitions\ContentAbilities;
use Affibloom\Interface\Abilities\Definitions\DisplayAbilities;
use Affibloom\Interface\Abilities\Definitions\TableAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Preview\DisplayRenderer;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\LocationPreviewKit;
use Affibloom\Tests\Unit\Fakes\TableKit;
use Affibloom\Tests\Unit\Fakes\TablePreviewKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use WP_Error;

/**
 * Phase A, Tasks AG12 to AG16, as guards across the ten read-only abilities: who may run which, what each refuses at the
 * door, what a hostile value in build-shortcode does, what a draw leaves behind and what the reference promises.
 */
final class AgentReadAbilitiesGuardTest extends TestCase {

	private const TEN = array(
		'affibloom/list-tables',
		'affibloom/get-table',
		'affibloom/list-table-locations',
		'affibloom/preview-table',
		'affibloom/preview-location',
		'affibloom/parse-shortcode',
		'affibloom/build-shortcode',
		'affibloom/shortcode-reference',
		'affibloom/render-display',
		'affibloom/get-schema-preview',
	);

	private TableKit $kit;
	private TablePreviewKit $frame;
	private GroupService $groups;
	private InMemoryProductRepository $products;
	private string $slug;

	/** @var list<int> The posts the acting user may not read. */
	private array $hidden = array();

	/** @var list<int> The posts the acting user may edit. */
	private array $editable = array( 10 );

	/** @var list<string> Capabilities the acting user holds. */
	private array $caps = array( 'edit_posts' );

	/** @var bool Whether the fake block draw throws. */
	private bool $throws = false;

	/** @var list<mixed> What the global post was at each fake draw. */
	private array $seen = array();

	protected function setUp(): void {
		parent::setUp();
		$this->kit   = new TableKit();
		$this->frame = new TablePreviewKit( $this->kit );
		TablePreviewKit::stub();
		LocationPreviewKit::stub();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text ): string => htmlspecialchars_decode( $text, ENT_QUOTES ) );
		Functions\when( 'get_edit_post_link' )->alias( static fn( int $id ): string => 'https://site.test/wp-admin/post.php?post=' . $id . '&action=edit' );
		Functions\when( 'get_permalink' )->alias( static fn( int $id ): string => 'https://site.test/?p=' . $id );
		Functions\when( 'get_post' )->alias(
			static fn( int $id ): object => (object) array(
				'ID'          => $id,
				'post_author' => 5,
			)
		);
		Functions\when( 'get_the_author_meta' )->justReturn( 'Ann' );
		Functions\when( 'shortcode_parse_atts' )->alias(
			static function ( string $text ): array {
				preg_match_all( '/(\w+)="([^"]*)"/', $text, $pairs, PREG_SET_ORDER );
				return array_column( $pairs, 2, 1 );
			}
		);
		Functions\when( 'current_user_can' )->alias(
			function ( string $cap, mixed ...$args ): bool {
				if ( 'edit_post' === $cap ) {
					return in_array( $args[0] ?? 0, $this->editable, true );
				}
				return in_array( $cap, $this->caps, true );
			}
		);
		unset( $GLOBALS['post'] );
		$this->products = new InMemoryProductRepository();
		$this->groups   = new GroupService( new InMemoryGroupRepository(), $this->products );
		$this->slug     = $this->groups->create( 'Best shoes', '' )->slug;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['post'] );
		parent::tearDown();
	}

	/** @return array<string, Ability> */
	private function all(): array {
		$codec    = new ShortcodeCodec( $this->groups );
		$renderer = new DisplayRenderer(
			$codec,
			function ( array $attributes ): string {
				$this->seen[] = $GLOBALS['post'] ?? null;
				if ( $this->throws ) {
					throw new RuntimeException( 'boom' );
				}
				return '<b>' . (int) ( $attributes['productId'] ?? 0 ) . '</b>';
			},
			static fn( array|string $attributes ): string => '<a>link</a>',
			static fn( bool $table ): array => array(
				'styles' => array(),
				'script' => '',
				'root'   => '',
			)
		);
		$schema   = new EditorSchema( $this->products, new InMemoryAmazonProducts(), new RepointResolver( $this->products ), static fn( Product $product ): string => 'https://img.test/' . $product->id . '.jpg' );
		$clock    = static fn(): DateTimeImmutable => new DateTimeImmutable( '2026-12-18 10:00:00', new DateTimeZone( 'UTC' ) );
		$data     = new TableData( $this->kit->service(), fn( int $post ): bool => ! in_array( $post, $this->hidden, true ), static fn(): bool => true );
		$builder  = LocationPreviewKit::builder( fn( int $post ): bool => ! in_array( $post, $this->hidden, true ) );
		$list     = array_merge(
			( new TableAbilities( static fn() => $data, fn() => $this->frame->preview() ) )->abilities(),
			array_values( array_filter( ( new ContentAbilities( static fn() => $builder, static fn() => throw new \LogicException( 'not built' ), static fn(): int => 0, static fn() => throw new \LogicException( 'not built' ), static fn() => throw new \LogicException( 'not built' ) ) )->abilities(), static fn( $ability ): bool => 'affibloom/preview-location' === $ability->name ) ),
			( new DisplayAbilities( static fn() => $codec, static fn() => $renderer, static fn() => $schema, $clock ) )->abilities()
		);
		$by_name  = array();
		foreach ( $list as $ability ) {
			$by_name[ $ability->name ] = $ability;
		}

		return $by_name;
	}

	private function ability( string $name ): Ability {
		return $this->all()[ $name ] ?? $this->fail( "No ability $name" );
	}

	private function run_ability( string $name, ?array $input = array() ): mixed {
		$agents = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};

		return ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	private function allowed( string $name, array $input ): bool {
		return ( $this->ability( $name )->permission )( $input );
	}

	/**
	 * A small JSON Schema check for the keywords these input schemas use.
	 *
	 * @return list<string> What is wrong; empty when the value is accepted.
	 */
	private static function problems( array $schema, mixed $value, string $at = '$' ): array {
		$types = (array) ( $schema['type'] ?? array() );
		$ok    = array() === $types;
		foreach ( $types as $type ) {
			$ok = $ok || match ( $type ) {
				'integer' => is_int( $value ),
				'string'  => is_string( $value ),
				'boolean' => is_bool( $value ),
				'array'   => is_array( $value ) && array_is_list( $value ),
				'object'  => is_array( $value ),
				default   => true,
			};
		}
		if ( ! $ok ) {
			return array( "$at: wrong type" );
		}
		$out = array();
		if ( isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
			$out[] = "$at: not in enum";
		}
		if ( is_int( $value ) && isset( $schema['minimum'] ) && $value < $schema['minimum'] ) {
			$out[] = "$at: below minimum";
		}
		if ( is_string( $value ) && isset( $schema['maxLength'] ) && strlen( $value ) > $schema['maxLength'] ) {
			$out[] = "$at: too long";
		}
		if ( is_array( $value ) && in_array( 'object', $types, true ) ) {
			if ( isset( $schema['maxProperties'] ) && count( $value ) > $schema['maxProperties'] ) {
				$out[] = "$at: too many properties";
			}
			foreach ( $schema['required'] ?? array() as $name ) {
				if ( ! array_key_exists( $name, $value ) ) {
					$out[] = "$at.$name: missing";
				}
			}
			foreach ( $value as $name => $item ) {
				if ( isset( $schema['properties'][ $name ] ) ) {
					$out = array_merge( $out, self::problems( $schema['properties'][ $name ], $item, "$at.$name" ) );
				} elseif ( is_array( $schema['additionalProperties'] ?? null ) ) {
					$out = array_merge( $out, self::problems( $schema['additionalProperties'], $item, "$at.$name" ) );
				} elseif ( false === ( $schema['additionalProperties'] ?? true ) ) {
					$out[] = "$at.$name: unknown key";
				}
			}
		}

		return $out;
	}

	private function accepts( string $name, array $input ): bool {
		return array() === self::problems( $this->ability( $name )->input_schema, $input );
	}

	/** @return array<string, array<string, mixed>> A valid input for each of the ten. */
	private static function valid_inputs(): array {
		return array(
			'affibloom/list-tables'          => array(),
			'affibloom/get-table'            => array( 'id' => 1 ),
			'affibloom/list-table-locations' => array( 'id' => 1 ),
			'affibloom/preview-table'        => array( 'id' => 1 ),
			'affibloom/preview-location'     => array( 'id' => 1 ),
			'affibloom/parse-shortcode'      => array( 'text' => '[affibloom id="7"]' ),
			'affibloom/build-shortcode'      => array( 'kind' => 'single' ),
			'affibloom/shortcode-reference'  => array(),
			'affibloom/render-display'       => array( 'shortcode' => '[affibloom id="7"]' ),
			'affibloom/get-schema-preview'   => array( 'product' => 1 ),
		);
	}

	public function test_an_author_may_run_exactly_the_six_that_need_no_products_capability(): void {
		$this->caps = array( 'edit_posts' );
		$may        = array( 'affibloom/list-tables', 'affibloom/parse-shortcode', 'affibloom/build-shortcode', 'affibloom/shortcode-reference', 'affibloom/render-display', 'affibloom/get-schema-preview' );

		$this->assertCount( 10, $this->all() );
		foreach ( self::TEN as $name ) {
			$this->assertSame( in_array( $name, $may, true ), $this->allowed( $name, self::valid_inputs()[ $name ] ), $name );
		}
	}

	public function test_a_product_manager_who_edits_posts_may_run_all_ten_and_a_reader_none(): void {
		$this->caps = array( 'edit_posts', 'affibloom_products' );
		foreach ( self::TEN as $name ) {
			$this->assertTrue( $this->allowed( $name, self::valid_inputs()[ $name ] ), $name );
		}

		$this->caps = array( 'read' );
		foreach ( self::TEN as $name ) {
			$this->assertFalse( $this->allowed( $name, self::valid_inputs()[ $name ] ), $name );
		}

		$this->caps = array();
		foreach ( self::TEN as $name ) {
			$this->assertFalse( $this->allowed( $name, self::valid_inputs()[ $name ] ), $name );
		}
	}

	public function test_a_post_the_author_cannot_edit_is_refused_for_render_display_and_get_schema_preview(): void {
		$this->caps = array( 'edit_posts' );

		$this->assertTrue( $this->allowed( 'affibloom/render-display', array( 'shortcode' => '[affibloom id="7"]' ) ) );
		$this->assertTrue(
			$this->allowed(
				'affibloom/render-display',
				array(
					'shortcode' => '[affibloom id="7"]',
					'post_id'   => 10,
				)
			)
		);
		$this->assertFalse(
			$this->allowed(
				'affibloom/render-display',
				array(
					'shortcode' => '[affibloom id="7"]',
					'post_id'   => 11,
				)
			)
		);
		$this->assertFalse(
			$this->allowed(
				'affibloom/render-display',
				array(
					'block'   => array( 'productId' => 7 ),
					'post_id' => 11,
				)
			)
		);

		$this->assertTrue( $this->allowed( 'affibloom/get-schema-preview', array( 'product' => 1 ) ) );
		$this->assertTrue(
			$this->allowed(
				'affibloom/get-schema-preview',
				array(
					'product' => 1,
					'post'    => 10,
				)
			)
		);
		$this->assertFalse(
			$this->allowed(
				'affibloom/get-schema-preview',
				array(
					'product' => 1,
					'post'    => 11,
				)
			)
		);

		$this->caps     = array();
		$this->editable = array( 10 );
		$this->assertFalse(
			$this->allowed(
				'affibloom/render-display',
				array(
					'shortcode' => '[affibloom id="7"]',
					'post_id'   => 10,
				)
			),
			'Editing the post is not enough without the capability to insert boxes.'
		);
	}

	public function test_missing_zero_and_negative_ids_are_refused_at_the_door(): void {
		foreach ( array( 'affibloom/get-table', 'affibloom/list-table-locations', 'affibloom/preview-table', 'affibloom/preview-location' ) as $name ) {
			$this->assertTrue( $this->accepts( $name, array( 'id' => 1 ) ), $name );
			$this->assertFalse( $this->accepts( $name, array() ), "$name without id" );
			$this->assertFalse( $this->accepts( $name, array( 'id' => 0 ) ), "$name id 0" );
			$this->assertFalse( $this->accepts( $name, array( 'id' => -3 ) ), "$name id -3" );
			$this->assertFalse( $this->accepts( $name, array( 'id' => '1' ) ), "$name id as text" );
		}
		$this->assertFalse( $this->accepts( 'affibloom/get-schema-preview', array() ) );
		$this->assertFalse( $this->accepts( 'affibloom/get-schema-preview', array( 'product' => 0 ) ) );
		$this->assertFalse(
			$this->accepts(
				'affibloom/get-schema-preview',
				array(
					'product' => 1,
					'post'    => 0,
				)
			)
		);
		$this->assertFalse(
			$this->accepts(
				'affibloom/render-display',
				array(
					'shortcode' => '[affibloom id="7"]',
					'post_id'   => 0,
				)
			)
		);
		$this->assertFalse(
			$this->accepts(
				'affibloom/build-shortcode',
				array(
					'kind'    => 'single',
					'product' => 0,
				)
			)
		);
		$this->assertFalse(
			$this->accepts(
				'affibloom/build-shortcode',
				array(
					'kind'  => 'table',
					'table' => 0,
				)
			)
		);
		$this->assertFalse( $this->accepts( 'affibloom/build-shortcode', array() ) );
		$this->assertFalse( $this->accepts( 'affibloom/list-tables', array( 'page' => 0 ) ) );
		$this->assertFalse(
			$this->accepts(
				'affibloom/list-table-locations',
				array(
					'id'   => 1,
					'page' => 0,
				)
			)
		);
	}

	public function test_every_one_of_the_ten_refuses_an_unknown_key(): void {
		foreach ( self::TEN as $name ) {
			$this->assertTrue( $this->accepts( $name, self::valid_inputs()[ $name ] ), "$name accepts its valid input" );
			$this->assertFalse( $this->accepts( $name, self::valid_inputs()[ $name ] + array( 'surprise' => 1 ) ), "$name takes an unknown key" );
		}
	}

	public function test_text_is_bounded_by_its_max_length(): void {
		$this->assertTrue( $this->accepts( 'affibloom/list-tables', array( 'search' => str_repeat( 'a', 200 ) ) ) );
		$this->assertFalse( $this->accepts( 'affibloom/list-tables', array( 'search' => str_repeat( 'a', 201 ) ) ) );
		$this->assertTrue( $this->accepts( 'affibloom/parse-shortcode', array( 'text' => str_repeat( 'a', 2000 ) ) ) );
		$this->assertFalse( $this->accepts( 'affibloom/parse-shortcode', array( 'text' => str_repeat( 'a', 2001 ) ) ) );
		$this->assertTrue( $this->accepts( 'affibloom/render-display', array( 'shortcode' => str_repeat( 'a', 2000 ) ) ) );
		$this->assertFalse( $this->accepts( 'affibloom/render-display', array( 'shortcode' => str_repeat( 'a', 2001 ) ) ) );
		$this->assertFalse(
			$this->accepts(
				'affibloom/build-shortcode',
				array(
					'kind'  => 'grid',
					'group' => str_repeat( 'a', 201 ),
				)
			)
		);
		$this->assertFalse(
			$this->accepts(
				'affibloom/build-shortcode',
				array(
					'kind'       => 'single',
					'attributes' => array( 'badge' => str_repeat( 'a', 1001 ) ),
				)
			)
		);
		$this->assertTrue(
			$this->accepts(
				'affibloom/build-shortcode',
				array(
					'kind'       => 'single',
					'attributes' => array( 'badge' => str_repeat( 'a', 1000 ) ),
				)
			)
		);
		$this->assertFalse( $this->accepts( 'affibloom/render-display', array( 'block' => array( 'overrides' => array( 'badge' => str_repeat( 'a', 1001 ) ) ) ) ) );
	}

	public function test_build_refuses_a_quote_a_bracket_or_a_comment_end_in_any_value_with_a_400(): void {
		foreach ( array( 'say "hi"', 'a]b', 'x --> y', '<!-- x' ) as $bad ) {
			$result = $this->run_ability(
				'affibloom/build-shortcode',
				array(
					'kind'       => 'single',
					'product'    => 7,
					'attributes' => array( 'badge' => $bad ),
				)
			);

			$this->assertInstanceOf( WP_Error::class, $result, $bad );
			$this->assertSame( 'affibloom_invalid_input', $result->get_error_code(), $bad );
			$this->assertSame( array( 'status' => 400 ), $result->get_error_data(), $bad );
			$this->assertStringContainsString( 'badge', $result->get_error_message(), $bad );
		}
		$group = $this->run_ability(
			'affibloom/build-shortcode',
			array(
				'kind'  => 'grid',
				'group' => 'a"b',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $group );
		$this->assertSame( array( 'status' => 400 ), $group->get_error_data() );
	}

	public function test_build_names_every_unknown_attribute_in_a_400(): void {
		$result = $this->run_ability(
			'affibloom/build-shortcode',
			array(
				'kind'       => 'single',
				'product'    => 7,
				'attributes' => array(
					'badge'    => 'Best',
					'sparkles' => 'yes',
					'onclick'  => 'x',
				),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
		$this->assertStringContainsString( 'sparkles', $result->get_error_message() );
		$this->assertStringContainsString( 'onclick', $result->get_error_message() );
		$this->assertStringNotContainsString( 'badge', $result->get_error_message() );
	}

	public function test_a_table_location_names_no_post_the_user_cannot_read_on_any_page_and_neither_does_preview_location(): void {
		$id = (int) $this->kit->service()->create( 'Shoes', TableStyle::Column )->id;
		for ( $post = 1; $post <= 8; ++$post ) {
			$this->kit->locations->posts[ $id ][] = array(
				'id'    => $post,
				'title' => 'Secret ' . $post,
			);
		}
		$this->hidden = array( 1, 2, 3, 4, 5, 6, 7, 8 );

		foreach ( array( 1, 2 ) as $page ) {
			$answer = $this->run_ability(
				'affibloom/list-table-locations',
				array(
					'id'   => $id,
					'page' => $page,
				)
			);
			$this->assertStringNotContainsString( 'Secret', (string) json_encode( $answer ), "page $page" );
			$this->assertStringNotContainsString( '?p=', (string) json_encode( $answer ), "page $page" );
			$this->assertStringNotContainsString( 'post=', (string) json_encode( $answer ), "page $page" );
			$this->assertSame( 8, $answer['total'] );
		}

		$refused = $this->run_ability( 'affibloom/preview-location', array( 'id' => 1 ) );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( array( 'status' => 403 ), $refused->get_error_data() );
		$this->assertStringNotContainsString( 'Secret', (string) json_encode( array( $refused->get_error_message(), $refused->get_error_data() ) ) );
		$this->assertStringNotContainsString( 'site.test', (string) json_encode( array( $refused->get_error_message(), $refused->get_error_data() ) ) );
	}

	public function test_render_display_in_a_post_sets_the_global_for_the_draw_and_leaves_none_behind(): void {
		$answer = $this->run_ability(
			'affibloom/render-display',
			array(
				'block'   => array( 'productId' => 7 ),
				'post_id' => 10,
			)
		);

		$this->assertSame( '<b>7</b>', $answer['html'] );
		$this->assertSame( array( 10 ), array_map( static fn( mixed $post ): mixed => is_object( $post ) ? $post->ID : $post, $this->seen ) );
		$this->assertArrayNotHasKey( 'post', $GLOBALS );
	}

	public function test_render_display_puts_a_global_post_back_as_it_was_also_when_the_draw_throws(): void {
		$before          = (object) array( 'ID' => 3 );
		$GLOBALS['post'] = $before;

		$this->run_ability(
			'affibloom/render-display',
			array(
				'block'   => array( 'productId' => 7 ),
				'post_id' => 10,
			)
		);
		$this->assertSame( $before, $GLOBALS['post'] );

		$this->throws = true;
		$failed       = $this->run_ability(
			'affibloom/render-display',
			array(
				'block'   => array( 'productId' => 7 ),
				'post_id' => 10,
			)
		);
		$this->assertInstanceOf( WP_Error::class, $failed );
		$this->assertSame( array( 'status' => 500 ), $failed->get_error_data() );
		$this->assertSame( $before, $GLOBALS['post'] );

		unset( $GLOBALS['post'] );
		$this->run_ability(
			'affibloom/render-display',
			array(
				'block'   => array( 'productId' => 7 ),
				'post_id' => 10,
			)
		);
		$this->assertArrayNotHasKey( 'post', $GLOBALS );
	}

	public function test_a_render_in_a_post_and_a_schema_preview_write_nothing_and_ask_no_network(): void {
		foreach ( array( 'update_option', 'add_option', 'update_post_meta', 'add_post_meta', 'set_transient', 'wp_insert_post', 'wp_update_post', 'wp_remote_get', 'wp_remote_post', 'wp_remote_request', 'wp_safe_remote_get', 'wp_safe_remote_post', 'wp_schedule_single_event', 'do_action' ) as $function ) {
			Functions\expect( $function )->never();
		}
		$product = (int) $this->products->save( new Product( null, 'Ball', \Affibloom\Domain\Product\AffiliateUrl::from_string( 'https://www.example.com/b' ), \Affibloom\Domain\Product\ProductType::Other, true, true, false, true ) )->id;

		$this->run_ability(
			'affibloom/render-display',
			array(
				'shortcode' => '[affibloom id="7"]',
				'post_id'   => 10,
			)
		);
		$this->run_ability(
			'affibloom/render-display',
			array(
				'block'   => array( 'productId' => 7 ),
				'post_id' => 10,
			)
		);
		$answer = $this->run_ability(
			'affibloom/get-schema-preview',
			array(
				'product' => $product,
				'post'    => 10,
			)
		);

		$this->assertSame( 'Ann', $answer['author'] );
	}

	public function test_the_reference_is_a_resource_and_every_attribute_in_it_is_one_build_accepts(): void {
		$ability = $this->ability( 'affibloom/shortcode-reference' );

		$this->assertSame( 'resource', $ability->meta['mcp']['type'] );
		$this->assertSame( 'affibloom://reference/shortcode', $ability->meta['mcp']['uri'] );

		$reference = $this->run_ability( 'affibloom/shortcode-reference' );
		$codec     = new ShortcodeCodec( $this->groups );
		$through   = array(
			'id'         => 'product or table',
			'type'       => 'kind',
			'group'      => 'group',
			'categories' => 'group (Lasso\'s alias of it)',
			'category'   => 'group (Lasso\'s alias of it)',
			'table_id'   => 'table',
		);
		$refused   = array();
		foreach ( $reference['attributes'] as $row ) {
			$builds = false;
			foreach ( $row['kinds'] as $kind ) {
				$spec = array(
					'kind'       => $kind,
					'attributes' => array( $row['name'] => self::value_for( $row ) ),
				);
				if ( 'group' === ShortcodeSpec::target( $kind ) ) {
					$spec['group'] = $this->slug;
				} elseif ( 'table' === $kind ) {
					$spec['table'] = 3;
				} elseif ( 'ai-text' === $kind ) {
					$spec['attributes'] += array( 'prompt' => 'Say hi' );
				} else {
					$spec['product'] = 7;
				}
				try {
					$codec->build( $spec );
					$builds = true;
					break;
				} catch ( \InvalidArgumentException $e ) {
					$this->assertStringNotContainsString( 'Unknown attributes', $e->getMessage(), $row['name'] . ' is in the reference but unknown to build' );
					if ( isset( $through[ $row['name'] ] ) && str_contains( $e->getMessage(), 'as kind, product, group or table' ) ) {
						// Named by the build spec's own kind, product, group and table, as the 400 says.
						$builds = true;
						break;
					}
					$last = $e->getMessage();
				}
			}
			if ( ! $builds ) {
				$refused[ $row['name'] ] = $last ?? '';
			}
		}

		$this->assertSame( array(), $refused, 'Attributes the reference lists that build() refuses for every kind.' );
		$this->assertContains( 'badge', array_column( $reference['attributes'], 'name' ) );
	}

	/** @param array{name: string, type: string, values: list<string>} $row */
	private static function value_for( array $row ): string|int {
		return match ( $row['type'] ) {
			'enum', 'toggle' => $row['values'][0],
			'integer'        => 3,
			'url'            => 'https://example.test/a',
			default          => 'abc',
		};
	}
}
