<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Groups\GroupService;
use Affibloom\Application\Shortcode\ShortcodeCodec;
use Affibloom\Application\Shortcode\ShortcodeSpec;
use Affibloom\Domain\Shortcode\DisplayKind;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\DisplayAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Tests\Unit\Fakes\InMemoryGroupRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG14: parse-shortcode, build-shortcode and the shortcode-reference resource.
 */
final class DisplayAbilitiesTest extends TestCase {

	private GroupService $groups;
	private string $slug;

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
		$this->groups = new GroupService( new InMemoryGroupRepository(), new InMemoryProductRepository() );
		$this->slug   = $this->groups->create( 'Best shoes', '' )->slug;
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$codec = new ShortcodeCodec( $this->groups );

		return ( new DisplayAbilities( static fn() => $codec ) )->abilities();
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

	public function test_the_three_abilities_and_what_they_cover(): void {
		$this->assertSame( array( 'affibloom/parse-shortcode', 'affibloom/build-shortcode', 'affibloom/shortcode-reference' ), array_map( static fn( Ability $a ): string => $a->name, $this->abilities() ) );
		foreach ( $this->abilities() as $ability ) {
			$this->assertSame( Category::Displays, $ability->category );
			$this->assertSame( Toolset::Main, $ability->toolset );
			$this->assertTrue( $ability->annotations->readonly );
		}
		$this->assertSame( array( 'rest:POST /editor/shortcode', 'ext:Api::block_for_shortcode' ), $this->ability( 'affibloom/parse-shortcode' )->covers );
		$this->assertSame( array(), $this->ability( 'affibloom/build-shortcode' )->covers );
		$this->assertSame( array(), $this->ability( 'affibloom/shortcode-reference' )->covers );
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
	}

	public function test_parse_takes_text_of_up_to_two_thousand_characters(): void {
		$schema = $this->ability( 'affibloom/parse-shortcode' )->input_schema;

		$this->assertSame( array( 'text' ), $schema['required'] );
		$this->assertSame( 2000, $schema['properties']['text']['maxLength'] );
		$this->assertTrue( $this->accepts( 'affibloom/parse-shortcode', array( 'text' => str_repeat( 'a', 2000 ) ) ) );
		$this->assertFalse( $this->accepts( 'affibloom/parse-shortcode', array( 'text' => str_repeat( 'a', 2001 ) ) ) );
		$this->assertFalse( $this->accepts( 'affibloom/parse-shortcode', array() ) );
		$this->assertFalse( $this->accepts( 'affibloom/parse-shortcode', array( 'text' => 'x', 'extra' => 1 ) ) );
	}

	public function test_build_takes_a_kind_a_target_and_bounded_attributes(): void {
		$name   = 'affibloom/build-shortcode';
		$schema = $this->ability( $name )->input_schema;

		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array( 'kind' ), $schema['required'] );
		$this->assertSame( array_map( static fn( DisplayKind $kind ): string => $kind->value, DisplayKind::cases() ), $schema['properties']['kind']['enum'] );
		$this->assertSame( array( 'type' => 'integer', 'minimum' => 1 ), array_intersect_key( $schema['properties']['product'], array( 'type' => 1, 'minimum' => 1 ) ) );
		$this->assertSame( array( 'integer', 1 ), array( $schema['properties']['table']['type'], $schema['properties']['table']['minimum'] ) );
		$this->assertArrayHasKey( 'maxLength', $schema['properties']['group'] );
		$this->assertArrayHasKey( 'maxProperties', $schema['properties']['attributes'] );
		$this->assertArrayHasKey( 'maxLength', $schema['properties']['attributes']['additionalProperties'] );

		$this->assertTrue( $this->accepts( $name, array( 'kind' => 'single', 'product' => 7, 'attributes' => array( 'badge' => 'x', 'limit' => 3 ) ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'kind' => 'carousel' ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'kind' => 'single', 'product' => 0 ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'kind' => 'single', 'attributes' => array( 'badge' => true ) ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'kind' => 'single', 'attributes' => array( 'badge' => str_repeat( 'a', 1001 ) ) ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'kind' => 'single', 'extra' => 1 ) ) );
		$names = array_fill_keys( array_map( static fn( int $n ): string => "n$n", range( 1, 200 ) ), 'x' );
		$this->assertFalse( $this->accepts( $name, array( 'kind' => 'single', 'attributes' => $names ) ) );
	}

	public function test_the_reference_takes_no_input(): void {
		$schema = $this->ability( 'affibloom/shortcode-reference' )->input_schema;

		$this->assertArrayNotHasKey( 'properties', $schema );
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertTrue( $this->accepts( 'affibloom/shortcode-reference', array() ) );
		$this->assertFalse( $this->accepts( 'affibloom/shortcode-reference', array( 'x' => 1 ) ) );
	}

	public function test_an_author_who_may_insert_boxes_may_use_all_three_and_a_reader_may_not(): void {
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

		$box = $this->run_ability( 'affibloom/build-shortcode', array( 'kind' => 'single', 'product' => 7, 'attributes' => array( 'badge' => 'Best' ) ) );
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

		$link = $this->run_ability( 'affibloom/build-shortcode', array( 'kind' => 'link', 'product' => 7, 'attributes' => array( 'label' => 'Buy', 'columns' => '3' ) ) );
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
			'colour'      => array( 'kind' => 'single', 'product' => 1, 'attributes' => array( 'colour' => 'red' ) ),
			'badge'       => array( 'kind' => 'single', 'product' => 1, 'attributes' => array( 'badge' => 'say "hi"' ) ),
			'group'       => array( 'kind' => 'grid', 'group' => 'nope' ),
			'product'     => array( 'kind' => 'single' ),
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

	public function test_none_of_the_three_writes_or_reaches_out(): void {
		foreach ( array( 'update_option', 'add_option', 'delete_option', 'set_transient', 'update_user_meta', 'update_post_meta', 'wp_insert_post', 'wp_update_post', 'wp_schedule_single_event', 'wp_schedule_event', 'spawn_cron', 'wp_remote_get', 'wp_remote_post', 'do_action' ) as $writer ) {
			Functions\expect( $writer )->never();
		}

		$this->run_ability( 'affibloom/parse-shortcode', array( 'text' => '[affibloom id="7"]' ) );
		$this->run_ability( 'affibloom/build-shortcode', array( 'kind' => 'single', 'product' => 7 ) );
		$this->run_ability( 'affibloom/shortcode-reference' );
	}

	public function test_the_codec_is_built_only_when_called(): void {
		$built = 0;
		$fail  = static function () use ( &$built ) {
			++$built;
			throw new LogicException( 'built' );
		};

		$this->assertCount( 3, ( new DisplayAbilities( $fail ) )->abilities() );
		$this->assertSame( 0, $built );
	}
}
