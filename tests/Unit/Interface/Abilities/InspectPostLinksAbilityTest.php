<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\LinkIndex\RenderedLinks;
use Affibloom\Infrastructure\WordPress\BoxDetector;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\ContentAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Interface\Front\ClickScript;
use Affibloom\Interface\Front\DisplayRenderFilter;
use Affibloom\Interface\Front\LinkAttributesFilter;
use Affibloom\Interface\Preview\PostLinkInspector;
use Affibloom\Interface\PublicLinks;
use Affibloom\Tests\Unit\Fakes\InMemoryLinkLocations;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG21: inspect-post-links.
 */
final class InspectPostLinksAbilityTest extends TestCase {

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_products' );

	/** @var list<int> The posts the acting user may edit. */
	private array $editable = array( 5 );

	/** @var list<int> The posts that exist. */
	private array $posts = array( 5, 6 );

	private int $built = 0;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$includes = affibloom_test_wp_includes();
		if ( null === $includes ) {
			self::markTestSkipped( 'WordPress\'s HTML parser is read from the install the plugin sits in, or from WP_ROOT.' );
		}
		if ( ! class_exists( \WP_HTML_Tag_Processor::class, false ) ) {
			require_once $includes . 'class-wp-token-map.php';
			foreach ( array( 'html5-named-character-references', 'class-wp-html-attribute-token', 'class-wp-html-span', 'class-wp-html-text-replacement', 'class-wp-html-decoder', 'class-wp-html-tag-processor' ) as $file ) {
				require_once $includes . 'html-api/' . $file . '.php';
			}
		}
	}

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_post_field' )->justReturn( '<p><a href="https://other.test/x">x</a></p>' );
		Functions\when( 'wp_has_noncharacters' )->justReturn( false );
		Functions\when( 'esc_attr' )->alias( 'htmlspecialchars' );
		Functions\when( 'wp_kses_uri_attributes' )->justReturn( array( 'href', 'src' ) );
		Functions\when( 'get_post' )->alias( fn( int $id ) => in_array( $id, $this->posts, true ) ? (object) array( 'ID' => $id ) : null );
		Functions\when( 'current_user_can' )->alias(
			function ( string $cap, mixed ...$args ): bool {
				if ( 'edit_post' === $cap ) {
					$post = $args[0] ?? 0;
					return in_array( is_object( $post ) ? $post->ID : $post, $this->editable, true );
				}
				return in_array( $cap, $this->caps, true );
			}
		);
	}

	private function ability(): Ability {
		$repository = new InMemorySettingsRepository();
		$rendered   = new RenderedLinks( new InMemoryLinkLocations(), new InMemoryProductRepository() );
		$public     = new PublicLinks( $repository );
		$fail       = static fn() => throw new LogicException( 'not built' );
		$inspector  = function () use ( $rendered, $repository, $public ): PostLinkInspector {
			++$this->built;
			return new PostLinkInspector( new LinkAttributesFilter( $rendered, $public ), new DisplayRenderFilter( $rendered, $repository ), new ClickScript( 'https://site.test/p/', '1', $repository ), new BoxDetector(), $public );
		};
		foreach ( ( new ContentAbilities( $fail, $fail, static fn(): int => 0, $fail, $fail, $fail, $inspector ) )->abilities() as $ability ) {
			if ( 'affibloom/inspect-post-links' === $ability->name ) {
				return $ability;
			}
		}
		$this->fail( 'inspect-post-links is not defined' );
	}

	private function run_ability( ?array $input ): mixed {
		$agents = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};

		return ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $this->ability() )( $input );
	}

	public function test_the_ability_and_what_it_is(): void {
		$ability = $this->ability();

		$this->assertSame( Category::Content, $ability->category );
		$this->assertSame( Toolset::Main, $ability->toolset );
		$this->assertTrue( $ability->annotations->readonly );
		$this->assertSame( array(), CatalogRules::problems( array( $ability ) ) );
		$this->assertSame( array( 'ext:Api::original_link', 'ext:Api::link_ties' ), $ability->covers );
	}

	public function test_the_schema_needs_a_post_from_one_and_nothing_else(): void {
		$schema = $this->ability()->input_schema;

		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array( 'post' ), $schema['required'] );
		$this->assertSame( array( 'post' ), array_keys( $schema['properties'] ) );
		$this->assertSame( array( 'integer', 1 ), array( $schema['properties']['post']['type'], $schema['properties']['post']['minimum'] ) );
	}

	public function test_it_is_for_product_managers(): void {
		$this->caps = array( 'edit_posts' );
		$this->assertFalse( ( $this->ability()->permission )( array( 'post' => 5 ) ) );

		$this->caps = array( 'affibloom_products' );
		$this->assertTrue( ( $this->ability()->permission )( array( 'post' => 5 ) ) );
	}

	public function test_a_post_answers_its_links_and_matches_the_output_schema(): void {
		$answer = $this->run_ability( array( 'post' => 5 ) );

		$this->assertIsArray( $answer );
		$this->assertSame( 'https://other.test/x', $answer['links'][0]['href'] );
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
	}

	public function test_an_unknown_post_is_a_404(): void {
		$result = $this->run_ability( array( 'post' => 99 ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'affibloom_not_found', $result->get_error_code() );
		$this->assertSame( array( 'status' => 404 ), $result->get_error_data() );
		$this->assertSame( 0, $this->built );
	}

	public function test_a_post_the_user_may_not_edit_is_refused_and_not_inspected(): void {
		$result = $this->run_ability( array( 'post' => 6 ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
		$this->assertSame( array( 'status' => 403 ), $result->get_error_data() );
		$this->assertSame( 0, $this->built );
	}

	public function test_a_user_without_the_products_capability_never_learns_whether_a_post_exists(): void {
		$this->caps = array( 'edit_posts' );
		$ability    = $this->ability();

		$this->assertFalse( ( $ability->permission )( array( 'post' => 99 ) ) );
		$this->assertFalse( ( $ability->permission )( array( 'post' => 5 ) ) );
	}

	public function test_the_inspector_is_built_only_when_called(): void {
		$this->ability();

		$this->assertSame( 0, $this->built );
	}
}
