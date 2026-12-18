<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Domain\LinkIndex\DisplayType;
use Affibloom\Domain\LinkIndex\LinkLocation;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\ContentAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Tests\Unit\Fakes\LocationPreviewKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG13: preview-location.
 */
final class ContentAbilitiesTest extends TestCase {

	/** @var list<int> The posts the acting user was asked about. */
	private array $asked = array();

	/** @var list<int> The posts the acting user may not read. */
	private array $hidden = array();

	protected function setUp(): void {
		parent::setUp();
		LocationPreviewKit::stub();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
	}

	/**
	 * @param array<string, string> $sources What the host post holds, by source.
	 * @return list<Ability>
	 */
	private function abilities( ?LinkLocation $row = null, array $sources = array() ): array {
		$builder = LocationPreviewKit::builder(
			function ( int $post ): bool {
				$this->asked[] = $post;
				return ! in_array( $post, $this->hidden, true );
			},
			$row,
			$sources
		);

		return ( new ContentAbilities( static fn() => $builder, static fn() => throw new LogicException( 'not built' ), static fn(): int => 0, static fn() => throw new LogicException( 'not built' ), static fn() => throw new LogicException( 'not built' ) ) )->abilities();
	}

	private function ability(): Ability {
		return $this->abilities()[0];
	}

	private function run_ability( ?array $input, ?LinkLocation $row = null, array $sources = array() ): mixed {
		$agents  = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};
		$ability = $this->abilities( $row, $sources )[0];

		return ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $ability )( $input );
	}

	private static function link(): LinkLocation {
		return new LinkLocation( host_id: 7, host_url: 'https://site.test/?p=7', source: 'content', occurrence: 1, product_id: 5, link_type: 'product', display_type: DisplayType::TEXT, url: 'https://x.test/a', url_md5: md5( 'a' ), anchor_text: 'this' );
	}

	public function test_the_ability_and_what_it_covers(): void {
		$abilities = $this->abilities();
		$ability   = $abilities[0];

		$this->assertCount( 6, $abilities );
		$this->assertSame( 'affibloom/preview-location', $ability->name );
		$this->assertSame( Category::Content, $ability->category );
		$this->assertSame( Toolset::Main, $ability->toolset );
		$this->assertTrue( $ability->annotations->readonly );
		$this->assertSame( array( 'rest:GET /locations/(?P<id>\d+)/preview' ), $ability->covers );
		$this->assertSame( array(), CatalogRules::problems( $abilities ) );
	}

	public function test_it_requires_a_location_id_from_one_and_nothing_else(): void {
		$schema = $this->ability()->input_schema;

		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array( 'id' ), $schema['required'] );
		$this->assertSame( array( 'integer', 1 ), array( $schema['properties']['id']['type'], $schema['properties']['id']['minimum'] ) );
		$this->assertSame( array( 'id' ), array_keys( $schema['properties'] ) );
	}

	public function test_it_is_for_product_managers(): void {
		$can = array( 'edit_posts' );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);

		$this->assertFalse( ( $this->ability()->permission )( array( 'id' => 1 ) ) );
		$can = array( 'affibloom_products' );
		$this->assertTrue( ( $this->ability()->permission )( array( 'id' => 1 ) ) );
	}

	public function test_a_display_answers_its_html_and_the_frame_and_matches_the_output_schema(): void {
		$answer = $this->run_ability( array( 'id' => 1 ) );

		$this->assertIsArray( $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
		$this->assertSame( array( 'kind', 'title', 'html', 'styles', 'script', 'root' ), array_keys( $answer ) );
		$this->assertSame( array( 'display', 'Secret draft', '[affibloom id="5"]' ), array( $answer['kind'], $answer['title'], $answer['html'] ) );
		$this->assertSame( array( 7 ), $this->asked );
	}

	public function test_a_link_answers_its_paragraph_without_a_frame_and_matches_the_output_schema(): void {
		$includes = affibloom_test_wp_includes();
		if ( null === $includes ) {
			$this->markTestSkipped( 'WordPress\'s HTML parser is read from the install the plugin sits in, or from WP_ROOT.' );
		}
		if ( ! class_exists( \WP_HTML_Tag_Processor::class, false ) ) {
			require_once $includes . 'class-wp-token-map.php';
			foreach ( array( 'html5-named-character-references', 'class-wp-html-attribute-token', 'class-wp-html-span', 'class-wp-html-text-replacement', 'class-wp-html-decoder', 'class-wp-html-tag-processor' ) as $file ) {
				require_once $includes . 'html-api/' . $file . '.php';
			}
		}
		Functions\when( 'wp_has_noncharacters' )->justReturn( false );
		Functions\when( 'esc_attr' )->alias( 'htmlspecialchars' );
		Functions\when( 'wp_kses_uri_attributes' )->justReturn( array( 'href', 'src' ) );

		$answer = $this->run_ability( array( 'id' => 1 ), self::link(), array( 'content' => '<p>Read <a href="https://x.test/a">this</a> now</p>' ) );

		$this->assertIsArray( $answer );
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
		$this->assertSame( array( 'kind', 'title', 'html' ), array_keys( $answer ) );
		$this->assertSame( 'link', $answer['kind'] );
		$this->assertStringContainsString( 'target="_blank"', $answer['html'] );
	}

	public function test_an_unknown_location_is_a_404(): void {
		$result = $this->run_ability( array( 'id' => 99 ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_location_not_found', $result->get_error_code() );
		$this->assertSame( array( 'status' => 404 ), $result->get_error_data() );
	}

	public function test_a_location_in_a_post_the_user_cannot_read_is_refused_like_the_route_does(): void {
		$this->hidden = array( 7 );

		$result = $this->run_ability( array( 'id' => 1 ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
		$this->assertSame( array( 'status' => 403 ), $result->get_error_data() );
		$this->assertStringNotContainsString( 'Secret draft', (string) json_encode( array( $result->get_error_message(), $result->get_error_data() ) ) );
	}

	public function test_the_builder_is_built_only_when_called(): void {
		$built     = 0;
		$abilities = ( new ContentAbilities(
			static function () use ( &$built ) {
				++$built;
				throw new LogicException( 'built' );
			},
			static fn() => throw new LogicException( 'not built' ),
			static fn(): int => 0,
			static fn() => throw new LogicException( 'not built' ),
			static fn() => throw new LogicException( 'not built' )
		) )->abilities();

		$this->assertCount( 6, $abilities );
		$this->assertSame( 0, $built );
	}
}
