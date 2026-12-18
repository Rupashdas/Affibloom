<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Box\RepointResolver;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Schema\EditorSchema;
use Affibloom\Application\Shortcode\ShortcodeCodec;
use Affibloom\Application\Shortcode\ShortcodeSpec;
use Affibloom\Domain\Fields\ProductFields;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductType;
use Affibloom\Domain\Shortcode\DisplayKind;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\DisplayAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Interface\Preview\DisplayRenderer;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG14: parse-shortcode, build-shortcode and the shortcode-reference resource.
 */
final class DisplayAbilitiesTest extends TestCase {

	private GroupService $groups;
	private string $slug;
	/** @var list<array{string, mixed}> What the fake draws were asked: the way in and what they were given. */
	private array $drawn = array();
	private InMemoryProductRepository $products;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'shortcode_parse_atts' )->alias(
			static function ( string $text ): array {
				preg_match_all( '/(\w+)="([^"]*)"/', $text, $pairs, PREG_SET_ORDER );
				return array_column( $pairs, 2, 1 );
			}
		);
		$this->products = new InMemoryProductRepository();
		$this->groups   = new GroupService( new InMemoryGroupRepository(), $this->products );
		$this->slug     = $this->groups->create( 'Best shoes', '' )->slug;
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$codec    = new ShortcodeCodec( $this->groups );
		$renderer = new DisplayRenderer(
			$codec,
			function ( array $attributes ): string {
				$this->drawn[] = array( 'block', $attributes );
				return '<b>' . (int) ( $attributes['productId'] ?? 0 ) . '</b>';
			},
			function ( array|string $attributes ): string {
				$this->drawn[] = array( 'shortcode', $attributes );
				return '<a>link</a>';
			},
			static fn( bool $table ): array => array(
				'styles' => array( 'https://site.test/box.css' ),
				'script' => 'https://site.test/box.js',
				'root'   => ':root{}',
			)
		);

		$schema = new EditorSchema( $this->products, new InMemoryAmazonProducts(), new RepointResolver( $this->products ), static fn( Product $product ): string => 'https://img.test/' . $product->id . '.jpg' );
		$clock  = static fn(): DateTimeImmutable => new DateTimeImmutable( '2026-12-18 10:00:00', new DateTimeZone( 'UTC' ) );

		return ( new DisplayAbilities( static fn() => $codec, static fn() => $renderer, static fn() => $schema, $clock ) )->abilities();
	}

	private function ability( string $name ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( $name === $ability->name ) {
				return $ability;
			}
		}
		$this->fail( "No ability $name" );
	}

	private function run_ability( string $name, ?array $input = array() ): mixed {
		$agents = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};

		return ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	/**
	 * A small JSON Schema check for the keywords these input schemas use (as the other guard tests have).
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

	public function test_the_abilities_and_what_they_cover(): void {
		$this->assertSame( array( 'affibloom/parse-shortcode', 'affibloom/build-shortcode', 'affibloom/shortcode-reference', 'affibloom/render-display', 'affibloom/get-schema-preview' ), array_map( static fn( Ability $a ): string => $a->name, $this->abilities() ) );
		foreach ( $this->abilities() as $ability ) {
			$this->assertSame( Category::Displays, $ability->category );
			$this->assertSame( Toolset::Main, $ability->toolset );
			$this->assertTrue( $ability->annotations->readonly );
		}
		$this->assertSame( array( 'rest:POST /editor/shortcode', 'ext:Api::block_for_shortcode' ), $this->ability( 'affibloom/parse-shortcode' )->covers );
		$this->assertSame( array(), $this->ability( 'affibloom/build-shortcode' )->covers );
		$this->assertSame( array(), $this->ability( 'affibloom/shortcode-reference' )->covers );
		$this->assertSame( array( 'rest:POST /editor/preview' ), $this->ability( 'affibloom/render-display' )->covers );
		$this->assertSame( array( 'rest:GET /editor/schema' ), $this->ability( 'affibloom/get-schema-preview' )->covers );
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );
	}

	public function test_the_reference_is_a_resource_with_its_uri_and_the_others_are_tools(): void {
		$this->assertSame(
			array(
				'mcp' => array(
					'type'     => 'resource',
					'uri'      => 'affibloom://reference/shortcode',
					'mimeType' => 'application/json',
				),
			),
			$this->ability( 'affibloom/shortcode-reference' )->meta
		);
		$this->assertSame( array(), $this->ability( 'affibloom/parse-shortcode' )->meta );
		$this->assertSame( array(), $this->ability( 'affibloom/build-shortcode' )->meta );
		$this->assertSame( array(), $this->ability( 'affibloom/render-display' )->meta );
		$this->assertSame( array(), $this->ability( 'affibloom/get-schema-preview' )->meta );
	}

	public function test_parse_takes_text_of_up_to_two_thousand_characters(): void {
		$schema = $this->ability( 'affibloom/parse-shortcode' )->input_schema;

		$this->assertSame( array( 'text' ), $schema['required'] );
		$this->assertSame( 2000, $schema['properties']['text']['maxLength'] );
		$this->assertTrue( $this->accepts( 'affibloom/parse-shortcode', array( 'text' => str_repeat( 'a', 2000 ) ) ) );
		$this->assertFalse( $this->accepts( 'affibloom/parse-shortcode', array( 'text' => str_repeat( 'a', 2001 ) ) ) );
		$this->assertFalse( $this->accepts( 'affibloom/parse-shortcode', array() ) );
		$this->assertFalse(
			$this->accepts(
				'affibloom/parse-shortcode',
				array(
					'text'  => 'x',
					'extra' => 1,
				)
			)
		);
	}

	public function test_build_takes_a_kind_a_target_and_bounded_attributes(): void {
		$name   = 'affibloom/build-shortcode';
		$schema = $this->ability( $name )->input_schema;

		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array( 'kind' ), $schema['required'] );
		$this->assertSame( array_map( static fn( DisplayKind $kind ): string => $kind->value, DisplayKind::cases() ), $schema['properties']['kind']['enum'] );
		$this->assertSame(
			array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			array_intersect_key(
				$schema['properties']['product'],
				array(
					'type'    => 1,
					'minimum' => 1,
				)
			)
		);
		$this->assertSame( array( 'integer', 1 ), array( $schema['properties']['table']['type'], $schema['properties']['table']['minimum'] ) );
		$this->assertArrayHasKey( 'maxLength', $schema['properties']['group'] );
		$this->assertArrayHasKey( 'maxProperties', $schema['properties']['attributes'] );
		$this->assertArrayHasKey( 'maxLength', $schema['properties']['attributes']['additionalProperties'] );

		$this->assertTrue(
			$this->accepts(
				$name,
				array(
					'kind'       => 'single',
					'product'    => 7,
					'attributes' => array(
						'badge' => 'x',
						'limit' => 3,
					),
				)
			)
		);
		$this->assertFalse( $this->accepts( $name, array( 'kind' => 'carousel' ) ) );
		$this->assertFalse(
			$this->accepts(
				$name,
				array(
					'kind'    => 'single',
					'product' => 0,
				)
			)
		);
		$this->assertFalse(
			$this->accepts(
				$name,
				array(
					'kind'       => 'single',
					'attributes' => array( 'badge' => true ),
				)
			)
		);
		$this->assertFalse(
			$this->accepts(
				$name,
				array(
					'kind'       => 'single',
					'attributes' => array( 'badge' => str_repeat( 'a', 1001 ) ),
				)
			)
		);
		$this->assertFalse(
			$this->accepts(
				$name,
				array(
					'kind'  => 'single',
					'extra' => 1,
				)
			)
		);
		$names = array_fill_keys( array_map( static fn( int $n ): string => "n$n", range( 1, 200 ) ), 'x' );
		$this->assertFalse(
			$this->accepts(
				$name,
				array(
					'kind'       => 'single',
					'attributes' => $names,
				)
			)
		);
	}

	public function test_the_reference_takes_no_input(): void {
		$schema = $this->ability( 'affibloom/shortcode-reference' )->input_schema;

		$this->assertArrayNotHasKey( 'properties', $schema );
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertTrue( $this->accepts( 'affibloom/shortcode-reference', array() ) );
		$this->assertFalse( $this->accepts( 'affibloom/shortcode-reference', array( 'x' => 1 ) ) );
	}

	public function test_an_author_who_may_insert_boxes_may_use_all_of_them_and_a_reader_may_not(): void {
		$can = array( 'edit_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);

		foreach ( $this->abilities() as $ability ) {
			$this->assertTrue( ( $ability->permission )( array() ), $ability->name );
		}
		$can = array( 'read' );
		foreach ( $this->abilities() as $ability ) {
			$this->assertFalse( ( $ability->permission )( array() ), $ability->name );
		}
	}

	public function test_parse_answers_the_block_s_display_and_matches_its_schema(): void {
		$ability = $this->ability( 'affibloom/parse-shortcode' );

		$answer = $this->run_ability( 'affibloom/parse-shortcode', array( 'text' => '[affibloom id="7" badge="Best" rating="4.5" schema_review="enable"]' ) );

		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame(
			array(
				'kind'       => 'single',
				'attributes' => array(
					'id'            => '7',
					'badge'         => 'Best',
					'rating'        => '4.5',
					'schema_review' => 'enable',
				),
				'block'      => array(
					'type'       => 'single',
					'product_id' => 7,
					'group_id'   => 0,
					'table_id'   => 0,
					'overrides'  => array( 'badge' => 'Best' ),
					'schema'     => array( 'schemaReview' => true ),
					'lost'       => array( 'rating' ),
				),
			),
			$answer
		);
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), $ability->output_schema['required'] );
	}

	public function test_parse_of_a_kind_the_block_cannot_draw_still_answers_with_a_null_block(): void {
		$ability = $this->ability( 'affibloom/parse-shortcode' );

		$answer = $this->run_ability( 'affibloom/parse-shortcode', array( 'text' => '[affibloom type="link" id="7" label="Buy"]' ) );

		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( 'link', $answer['kind'] );
		$this->assertNull( $answer['block'] );
		$group = $this->run_ability( 'affibloom/parse-shortcode', array( 'text' => '[affibloom type="list" group="' . $this->slug . '"]' ) );
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $group ) );
		$this->assertSame( 'list', $group['block']['type'] );
		// A block with no overrides or schema settings: empty maps encode as {} (the schema says object), never [].
		$this->assertStringContainsString( '"overrides":{}', (string) json_encode( $group ) );
		$this->assertStringContainsString( '"schema":{}', (string) json_encode( $group ) );
		$bare = $this->run_ability( 'affibloom/parse-shortcode', array( 'text' => '[affibloom]' ) );
		$this->assertStringContainsString( '"attributes":{}', (string) json_encode( $bare ) );
	}

	public function test_parse_of_text_that_is_not_one_shortcode_is_a_400(): void {
		foreach ( array( 'hello', '[other id="1"]', '[affibloom id="1"] and more' ) as $text ) {
			$result = $this->run_ability( 'affibloom/parse-shortcode', array( 'text' => $text ) );

			$this->assertInstanceOf( WP_Error::class, $result, $text );
			$this->assertSame( 'affibloom_invalid_input', $result->get_error_code() );
			$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
		}
	}

	public function test_build_answers_the_shortcode_and_the_block_and_matches_its_schema(): void {
		$ability = $this->ability( 'affibloom/build-shortcode' );

		$box = $this->run_ability(
			'affibloom/build-shortcode',
			array(
				'kind'       => 'single',
				'product'    => 7,
				'attributes' => array( 'badge' => 'Best' ),
			)
		);
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $box ) );
		$this->assertSame(
			array(
				'shortcode'    => '[affibloom id="7" badge="Best"]',
				'block_markup' => '<!-- wp:affibloom/product-box {"type":"single","productId":7,"overrides":{"badge":"Best"}} /-->',
				'form'         => 'block',
				'reason'       => '',
				'dropped'      => array(),
			),
			$box
		);

		$link = $this->run_ability(
			'affibloom/build-shortcode',
			array(
				'kind'       => 'link',
				'product'    => 7,
				'attributes' => array(
					'label'   => 'Buy',
					'columns' => '3',
				),
			)
		);
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $link ) );
		$this->assertSame( 'shortcode', $link['form'] );
		$this->assertSame( '[affibloom id="7" type="link" label="Buy"]', $link['shortcode'] );
		$this->assertStringStartsWith( '<!-- wp:shortcode -->', $link['block_markup'] );
		$this->assertStringContainsString( 'link', $link['reason'] );
		$this->assertSame( array( 'columns' ), $link['dropped'] );
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), $ability->output_schema['required'] );
	}

	public function test_build_refuses_with_a_400_that_names_what_to_change(): void {
		$cases = array(
			'colour'  => array(
				'kind'       => 'single',
				'product'    => 1,
				'attributes' => array( 'colour' => 'red' ),
			),
			'badge'   => array(
				'kind'       => 'single',
				'product'    => 1,
				'attributes' => array( 'badge' => 'say "hi"' ),
			),
			'group'   => array(
				'kind'  => 'grid',
				'group' => 'nope',
			),
			'product' => array( 'kind' => 'single' ),
		);
		foreach ( $cases as $word => $input ) {
			$result = $this->run_ability( 'affibloom/build-shortcode', $input );

			$this->assertInstanceOf( WP_Error::class, $result, $word );
			$this->assertSame( 'affibloom_invalid_input', $result->get_error_code(), $word );
			$this->assertSame( array( 'status' => 400 ), $result->get_error_data(), $word );
			$this->assertStringContainsStringIgnoringCase( $word, $result->get_error_message(), $word );
		}
	}

	public function test_the_reference_lists_every_attribute_and_kind_and_matches_its_schema(): void {
		$ability = $this->ability( 'affibloom/shortcode-reference' );

		$answer = $this->run_ability( 'affibloom/shortcode-reference' );

		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( ShortcodeSpec::names(), array_column( $answer['attributes'], 'name' ) );
		$this->assertSame( ShortcodeSpec::kinds(), $answer['kinds'] );
		$this->assertSame( ShortcodeSpec::find( 'theme' ), $answer['attributes'][ array_search( 'theme', ShortcodeSpec::names(), true ) ] );
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), $ability->output_schema['required'] );
	}

	public function test_the_reference_marks_the_target_rows_and_the_group_aliases(): void {
		$answer = $this->run_ability( 'affibloom/shortcode-reference' );
		$rows   = array_column( $answer['attributes'], null, 'name' );

		foreach ( array( 'type', 'id', 'group', 'categories', 'category', 'table_id' ) as $name ) {
			$this->assertTrue( $rows[ $name ]['target'], $name );
		}
		$this->assertFalse( $rows['badge']['target'] );
		$this->assertSame( array( 'group', 'group', '' ), array( $rows['categories']['alias_of'], $rows['category']['alias_of'], $rows['group']['alias_of'] ) );
		$this->assertContains( 'target', $this->ability( 'affibloom/shortcode-reference' )->output_schema['properties']['attributes']['items']['required'] );
		$this->assertStringContainsString( 'never from attributes', $this->ability( 'affibloom/build-shortcode' )->description );
	}

	public function test_render_takes_text_or_a_block_a_post_and_nothing_else(): void {
		$name   = 'affibloom/render-display';
		$schema = $this->ability( $name )->input_schema;

		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertArrayNotHasKey( 'required', $schema );
		$this->assertSame( 2000, $schema['properties']['shortcode']['maxLength'] );
		$this->assertSame( array( 'integer', 1 ), array( $schema['properties']['post_id']['type'], $schema['properties']['post_id']['minimum'] ) );
		$block = $schema['properties']['block'];
		$this->assertSame( 40, $block['maxProperties'] );
		$this->assertSame( 1000, $block['additionalProperties']['maxLength'] );
		$this->assertSame( 60, $block['properties']['overrides']['maxProperties'] );
		$this->assertSame( 1000, $block['properties']['overrides']['additionalProperties']['maxLength'] );

		$this->assertTrue(
			$this->accepts(
				$name,
				array(
					'shortcode' => '[affibloom id="7"]',
					'post_id'   => 3,
				)
			)
		);
		$this->assertTrue(
			$this->accepts(
				$name,
				array(
					'block' => array(
						'type'         => 'button',
						'productId'    => 7,
						'overrides'    => array( 'theme' => 'Lab' ),
						'schemaReview' => true,
					),
				)
			)
		);
		$this->assertFalse( $this->accepts( $name, array( 'shortcode' => str_repeat( 'a', 2001 ) ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'block' => array( 'type' => 'carousel' ) ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'block' => array( 'productId' => -1 ) ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'block' => array( 'overrides' => array( 'badge' => str_repeat( 'a', 1001 ) ) ) ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'block' => array( 'note' => str_repeat( 'a', 1001 ) ) ) ) );
		$this->assertFalse(
			$this->accepts(
				$name,
				array(
					'shortcode' => 'x',
					'post_id'   => 0,
				)
			)
		);
		$this->assertFalse(
			$this->accepts(
				$name,
				array(
					'shortcode' => 'x',
					'extra'     => 1,
				)
			)
		);
	}

	public function test_render_needs_edit_post_only_when_a_post_is_given(): void {
		$can = array( 'edit_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap, mixed ...$args ) use ( &$can ): bool {
				return in_array( $args[0] ?? $cap, $can, true ) || in_array( $cap . ':' . ( $args[0] ?? '' ), $can, true );
			}
		);
		$permission = $this->ability( 'affibloom/render-display' )->permission;

		$this->assertTrue( $permission( array( 'shortcode' => '[affibloom id="7"]' ) ) );
		$this->assertFalse(
			$permission(
				array(
					'shortcode' => '[affibloom id="7"]',
					'post_id'   => 3,
				)
			)
		);
		$can = array( 'edit_posts', 'edit_post:3' );
		$this->assertTrue(
			$permission(
				array(
					'shortcode' => '[affibloom id="7"]',
					'post_id'   => 3,
				)
			)
		);
		$this->assertFalse(
			$permission(
				array(
					'shortcode' => '[affibloom id="7"]',
					'post_id'   => 4,
				)
			)
		);
		$can = array( 'edit_post:3' );
		$this->assertFalse(
			$permission(
				array(
					'shortcode' => '[affibloom id="7"]',
					'post_id'   => 3,
				)
			)
		);
		$can = array( 'read' );
		$this->assertFalse( $permission( array( 'shortcode' => '[affibloom id="7"]' ) ) );
	}

	public function test_render_draws_text_and_a_block_and_matches_its_schema(): void {
		$ability = $this->ability( 'affibloom/render-display' );
		Functions\when( 'current_user_can' )->justReturn( false );

		$text = $this->run_ability( 'affibloom/render-display', array( 'shortcode' => '[affibloom id="7" badge="Best"]' ) );
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $text ) );
		$this->assertSame(
			array(
				'html'      => '<b>7</b>',
				'styles'    => array( 'https://site.test/box.css' ),
				'script'    => 'https://site.test/box.js',
				'root'      => ':root{}',
				'shortcode' => '[affibloom id="7" badge="Best"]',
				'edit_url'  => '',
			),
			$text
		);

		$block = $this->run_ability(
			'affibloom/render-display',
			array(
				'block' => array(
					'type'      => 'button',
					'productId' => 7,
				),
			)
		);
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $block ) );
		$this->assertSame( array( 'html', 'styles', 'script', 'root', 'shortcode', 'edit_url' ), array_keys( $block ) );
		$this->assertSame( '[affibloom id="7" type="button"]', $block['shortcode'] );
		$this->assertSame( array( 'block', 'block' ), array_column( $this->drawn, 0 ) );
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), $ability->output_schema['required'] );
	}

	public function test_render_draws_a_kind_the_block_cannot_express_through_the_shortcode(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$answer = $this->run_ability( 'affibloom/render-display', array( 'shortcode' => '[affibloom type="link" id="7" label="Buy"]' ) );

		$this->assertSame( '<a>link</a>', $answer['html'] );
		$this->assertSame(
			array(
				array(
					'shortcode',
					array(
						'type'  => 'link',
						'id'    => '7',
						'label' => 'Buy',
					),
				),
			),
			$this->drawn
		);
	}

	public function test_render_passes_the_post_and_the_products_permission_to_the_renderer(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ): string => $url . '?' . http_build_query( $args ) );
		Functions\when( 'get_post' )->alias( static fn( int $id ): object => (object) array( 'ID' => $id ) );

		$answer = $this->run_ability(
			'affibloom/render-display',
			array(
				'block'   => array( 'productId' => 7 ),
				'post_id' => 12,
			)
		);

		$this->assertSame( 'https://site.test/wp-admin/admin.php?page=affibloom-product&id=7', $answer['edit_url'] );
		$this->assertArrayNotHasKey( 'post', $GLOBALS );
	}

	public function test_render_refuses_neither_both_and_a_display_that_names_nothing_with_a_400(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$cases = array(
			'neither'    => array(),
			'both'       => array(
				'shortcode' => '[affibloom id="7"]',
				'block'     => array( 'productId' => 7 ),
			),
			'no product' => array( 'block' => array( 'type' => 'button' ) ),
			'empty'      => array( 'block' => array() ),
			'a group'    => array( 'block' => array( 'type' => 'grid' ) ),
			'words'      => array( 'shortcode' => 'hello' ),
			'two'        => array( 'shortcode' => '[affibloom id="1"] and more' ),
			'blank'      => array( 'shortcode' => '' ),
		);
		foreach ( $cases as $word => $input ) {
			$result = $this->run_ability( 'affibloom/render-display', $input );

			$this->assertInstanceOf( WP_Error::class, $result, $word );
			$this->assertSame( 'affibloom_invalid_input', $result->get_error_code(), $word );
			$this->assertSame( array( 'status' => 400 ), $result->get_error_data(), $word );
		}
		$this->assertSame( array(), $this->drawn );
	}

	public function test_none_of_them_writes_or_reaches_out(): void {
		foreach ( array( 'update_option', 'add_option', 'delete_option', 'set_transient', 'update_user_meta', 'update_post_meta', 'wp_insert_post', 'wp_update_post', 'wp_schedule_single_event', 'wp_schedule_event', 'spawn_cron', 'wp_remote_get', 'wp_remote_post', 'do_action' ) as $writer ) {
			Functions\expect( $writer )->never();
		}

		$this->run_ability( 'affibloom/parse-shortcode', array( 'text' => '[affibloom id="7"]' ) );
		$this->run_ability(
			'affibloom/build-shortcode',
			array(
				'kind'    => 'single',
				'product' => 7,
			)
		);
		$this->run_ability( 'affibloom/shortcode-reference' );
	}

	public function test_the_codec_is_built_only_when_called(): void {
		$built = 0;
		$fail  = static function () use ( &$built ) {
			++$built;
			throw new LogicException( 'built' );
		};

		$this->assertCount( 5, ( new DisplayAbilities( $fail, $fail, $fail, $fail ) )->abilities() );
		$this->assertSame( 0, $built );
	}

	/** @param array<string, mixed> $changes */
	private function product( array $changes = array() ): int {
		$product = new Product( null, 'Molten V5', AffiliateUrl::from_string( 'https://www.example.com/v5' ), ProductType::Other, true, true, false, true );

		return (int) $this->products->save( $product->with( $changes + array( 'price' => '$49.5' ) ) )->id;
	}

	public function test_the_schema_preview_takes_a_product_and_optionally_a_post(): void {
		$name   = 'affibloom/get-schema-preview';
		$schema = $this->ability( $name )->input_schema;

		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array( 'product' ), $schema['required'] );
		$this->assertSame( array( 'integer', 1 ), array( $schema['properties']['product']['type'], $schema['properties']['product']['minimum'] ) );
		$this->assertSame( array( 'integer', 1 ), array( $schema['properties']['post']['type'], $schema['properties']['post']['minimum'] ) );
		$this->assertTrue( $this->accepts( $name, array( 'product' => 7 ) ) );
		$this->assertTrue(
			$this->accepts(
				$name,
				array(
					'product' => 7,
					'post'    => 3,
				)
			)
		);
		$this->assertFalse( $this->accepts( $name, array() ) );
		$this->assertFalse( $this->accepts( $name, array( 'product' => 0 ) ) );
		$this->assertFalse(
			$this->accepts(
				$name,
				array(
					'product' => 7,
					'post'    => 0,
				)
			)
		);
		$this->assertFalse(
			$this->accepts(
				$name,
				array(
					'product' => 7,
					'extra'   => 1,
				)
			)
		);
	}

	public function test_the_schema_preview_needs_edit_post_only_when_a_post_is_given(): void {
		$can = array( 'edit_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap, mixed ...$args ) use ( &$can ): bool {
				return in_array( $cap . ':' . ( $args[0] ?? '' ), $can, true ) || in_array( $cap, $can, true ) && array() === $args;
			}
		);
		$permission = $this->ability( 'affibloom/get-schema-preview' )->permission;

		$this->assertTrue( $permission( array( 'product' => 7 ) ) );
		$this->assertFalse(
			$permission(
				array(
					'product' => 7,
					'post'    => 3,
				)
			)
		);
		$can = array( 'edit_posts', 'edit_post:3' );
		$this->assertTrue(
			$permission(
				array(
					'product' => 7,
					'post'    => 3,
				)
			)
		);
		$this->assertFalse(
			$permission(
				array(
					'product' => 7,
					'post'    => 4,
				)
			)
		);
		$can = array( 'edit_post:3' );
		$this->assertFalse( $permission( array( 'product' => 7 ) ) );
	}

	public function test_the_schema_preview_answers_the_fields_and_the_json_ld_and_matches_its_schema(): void {
		Functions\when( 'get_post' )->alias( static fn( int $id ): ?object => 9 === $id ? (object) array( 'post_author' => 5 ) : null );
		Functions\when( 'get_the_author_meta' )->alias( static fn( string $field, int $user ): string => 'display_name' === $field && 5 === $user ? 'Ann' : '' );
		$id = $this->product();
		$this->products->save_fields(
			$id,
			ProductFields::from_array(
				array(
					array(
						'field' => ProductFields::RATING_ID,
						'value' => '4.5',
					),
					array(
						'field' => ProductFields::PROS_ID,
						'value' => 'Light',
					),
					array(
						'field' => ProductFields::CONS_ID,
						'value' => 'Loud',
					),
				)
			)
		);
		$ability = $this->ability( 'affibloom/get-schema-preview' );

		$answer = $this->run_ability(
			'affibloom/get-schema-preview',
			array(
				'product' => $id,
				'post'    => 9,
			)
		);

		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame(
			array(
				'author'   => 'Ann',
				'price'    => '49.50',
				'currency' => 'USD',
				'rating'   => '4.5',
				'pros'     => array( 'Light' ),
				'cons'     => array( 'Loud' ),
			),
			array_diff_key( $answer, array( 'json_ld' => 1 ) )
		);
		$ld = json_decode( $answer['json_ld'], true );
		$this->assertSame( array( 'Molten V5', 'Ann', '49.50', 'USD', '4.5' ), array( $ld['name'], $ld['review']['author']['name'], $ld['offers']['price'], $ld['offers']['priceCurrency'], $ld['review']['reviewRating']['ratingValue'] ) );
		$this->assertArrayHasKey( 'positiveNotes', $ld['review'] );
		$this->assertArrayHasKey( 'negativeNotes', $ld['review'] );
		$this->assertEqualsCanonicalizing( array_keys( $ability->output_schema['properties'] ), $ability->output_schema['required'] );
		$this->assertSame( array( 'string', 'null' ), $ability->output_schema['properties']['json_ld']['type'] );

		$bare = $this->run_ability( 'affibloom/get-schema-preview', array( 'product' => $id ) );
		$this->assertSame( '', $bare['author'] );
		$this->assertSame( '', json_decode( $bare['json_ld'], true )['review']['author']['name'] );
	}

	public function test_the_schema_preview_of_a_product_that_is_not_there_is_the_routes_404(): void {
		$result = $this->run_ability( 'affibloom/get-schema-preview', array( 'product' => 4040 ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_product_not_found', $result->get_error_code() );
		$this->assertSame( array( 'status' => 404 ), $result->get_error_data() );
	}

	public function test_the_schema_preview_writes_nothing_and_reaches_nowhere(): void {
		foreach ( array( 'update_option', 'add_option', 'set_transient', 'update_post_meta', 'wp_update_post', 'wp_schedule_single_event', 'spawn_cron', 'wp_remote_get', 'wp_remote_post', 'do_action' ) as $writer ) {
			Functions\expect( $writer )->never();
		}
		$id = $this->product();

		$this->assertIsArray( $this->run_ability( 'affibloom/get-schema-preview', array( 'product' => $id ) ) );
	}
}
