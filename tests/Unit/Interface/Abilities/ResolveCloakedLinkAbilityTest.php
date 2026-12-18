<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Cloak\CloakResolver;
use Affibloom\Application\Cloak\CloakTargetPreview;
use Affibloom\Domain\Cloak\NetworkSubIds;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Infrastructure\WordPress\WpPostSlugGuard;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\ContentAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryVariantRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use WP_Error;

/**
 * Phase A, Task AG20: resolve-cloaked-link.
 */
final class ResolveCloakedLinkAbilityTest extends TestCase {

	private InMemoryProductRepository $repo;

	protected function setUp(): void {
		parent::setUp();
		$this->repo = new InMemoryProductRepository();
		Functions\when( '__' )->returnArg();
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'affibloom_products' === $cap );
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'https://www.site.test' . $path );
		Functions\when( 'site_url' )->justReturn( 'https://www.site.test' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'term_exists' )->justReturn( null );
		Functions\when( 'get_posts' )->justReturn( array() );
	}

	private function product( string $slug, string $url = '' ): Product {
		return $this->repo->save(
			Product::draft( ucfirst( $slug ), AffiliateUrl::from_string( '' === $url ? 'https://shop.example/' . $slug : $url ), Settings::from_array( array() ) )->with(
				array(
					'slug'     => $slug,
					'nofollow' => false,
					'cloak'    => true,
				)
			)
		);
	}

	private function ability(): Ability {
		$networks = new class() implements NetworkSubIds {
			public function first_for( string $url ): ?string {
				return null;
			}
		};
		$preview  = new CloakTargetPreview( new CloakResolver( $this->repo, new InMemoryVariantRepository() ), new InMemorySettingsRepository( array( 'link_prefix' => 'go' ) ), new WpPostSlugGuard(), $networks );
		$all      = ( new ContentAbilities( static fn() => throw new LogicException( 'not built' ), static fn() => throw new LogicException( 'not built' ), static fn(): int => 0, static fn() => throw new LogicException( 'not built' ), static fn() => throw new LogicException( 'not built' ), static fn() => $preview ) )->abilities();
		foreach ( $all as $ability ) {
			if ( 'affibloom/resolve-cloaked-link' === $ability->name ) {
				return $ability;
			}
		}
		$this->fail( 'resolve-cloaked-link is not defined' );
	}

	private function run_ability( ?array $input ): mixed {
		$agents = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};

		return ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $this->ability() )( $input );
	}

	private function assertError( mixed $result, string $code, int $status ): void {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( array( 'status' => $status ), $result->get_error_data() );
	}

	public function test_the_ability_and_what_it_is(): void {
		$ability = $this->ability();

		$this->assertSame( Category::Content, $ability->category );
		$this->assertSame( Toolset::Main, $ability->toolset );
		$this->assertTrue( $ability->annotations->readonly );
		$this->assertSame( array(), CatalogRules::problems( array( $ability ) ) );
	}

	public function test_the_schema_bounds_every_input(): void {
		$schema = $this->ability()->input_schema;

		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertArrayNotHasKey( 'required', $schema );
		$this->assertArrayNotHasKey( 'oneOf', $schema );
		$this->assertSame( 2000, $schema['properties']['url']['maxLength'] );
		$this->assertSame( 200, $schema['properties']['slug']['maxLength'] );
		$this->assertSame( 2000, $schema['properties']['referer']['maxLength'] );
		$this->assertSame( 'object', $schema['properties']['query']['type'] );
		$this->assertSame( 50, $schema['properties']['query']['maxProperties'] );
		$this->assertSame( 2000, $schema['properties']['query']['additionalProperties']['maxLength'] );
	}

	public function test_it_is_for_product_managers(): void {
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'edit_posts' === $cap );
		$this->assertFalse( ( $this->ability()->permission )( array() ) );

		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'affibloom_products' === $cap );
		$this->assertTrue( ( $this->ability()->permission )( array() ) );
	}

	public function test_a_slug_answers_where_its_cloaked_address_goes(): void {
		$shoe = $this->product( 'shoe' );

		$answer = $this->run_ability( array( 'slug' => 'shoe' ) );

		$this->assertSame(
			array(
				'product'     => $shoe->id,
				'destination' => 'https://shop.example/shoe',
				'final_url'   => 'https://shop.example/shoe',
				'status'      => 302,
				'robots'      => true,
			),
			$answer
		);
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
	}

	public function test_a_full_url_with_its_query_and_a_referer(): void {
		$this->product( 'shoe', 'https://shop.example/shoe?a=1' );

		$answer = $this->run_ability(
			array(
				'url'     => 'https://site.test/go/shoe/?utm_source=mail&a=2#top',
				'query'   => array(
					'b'          => '3',
					'utm_source' => 'news',
				),
				'referer' => 'https://blog.test/post/',
			)
		);

		$this->assertSame( 'https://shop.example/shoe?a=1&utm_source=news&b=3', $answer['final_url'] );
		$this->assertSame( 'https://shop.example/shoe?a=1', $answer['destination'] );
	}

	public function test_a_path_is_taken_as_this_site_s(): void {
		$shoe = $this->product( 'shoe' );

		$this->assertSame( $shoe->id, $this->run_ability( array( 'url' => '/go/shoe/' ) )['product'] );
		$this->assertSame( $shoe->id, $this->run_ability( array( 'url' => 'https://WWW.Site.test/go/shoe' ) )['product'] );
	}

	public function test_exactly_one_of_url_and_slug(): void {
		$this->product( 'shoe' );

		foreach ( array(
			null,
			array(),
			array( 'query' => array( 'a' => '1' ) ),
			array(
				'url'  => '/go/shoe/',
				'slug' => 'shoe',
			),
			array(
				'url'  => '',
				'slug' => '',
			),
		) as $input ) {
			$this->assertError( $this->run_ability( $input ), 'affibloom_invalid_input', 400 );
		}
	}

	public function test_a_url_for_another_site_is_a_400(): void {
		$this->product( 'shoe' );

		foreach ( array( 'https://other.test/go/shoe/', 'https://site.test.evil.example/go/shoe/', 'ftp://site.test/go/shoe/', '//other.test/go/shoe/' ) as $url ) {
			$this->assertError( $this->run_ability( array( 'url' => $url ) ), 'affibloom_invalid_input', 400 );
		}
	}

	public function test_an_address_that_matches_nothing_is_a_404(): void {
		$this->product( 'shoe' );

		foreach ( array( array( 'slug' => 'nothing' ), array( 'url' => '/go/nothing/' ), array( 'url' => '/shoe/' ), array( 'url' => '/' ) ) as $input ) {
			$this->assertError( $this->run_ability( $input ), 'affibloom_not_found', 404 );
		}
	}

	public function test_a_trashed_product_is_a_404_and_a_retired_one_answers_its_target(): void {
		$old  = $this->product( 'old' );
		$live = $this->product( 'live' );
		$gone = $this->product( 'gone' );
		$this->repo->retire( $old, (int) $live->id );
		$this->repo->trash( (int) $gone->id );

		$this->assertSame( 'https://shop.example/live', $this->run_ability( array( 'slug' => 'old' ) )['destination'] );
		$this->assertError( $this->run_ability( array( 'slug' => 'gone' ) ), 'affibloom_not_found', 404 );
	}

	public function test_the_query_keeps_fifty_named_parameters_and_drops_the_rest(): void {
		$this->product( 'shoe' );
		$query = array( 'bad!key' => 'x' );
		for ( $i = 1; $i <= 49; $i++ ) {
			$query[ 'p' . $i ] = (string) $i;
		}

		$answer = $this->run_ability(
			array(
				'url'   => '/go/shoe/?u1=1&u2=2&u3=3',
				'query' => $query,
			)
		);
		parse_str( (string) wp_parse_url( $answer['final_url'], PHP_URL_QUERY ), $sent );

		$this->assertCount( 50, $sent );
		$this->assertArrayNotHasKey( 'bad!key', $sent );
	}

	public function test_the_service_is_built_only_when_called(): void {
		$abilities = ( new ContentAbilities( static fn() => throw new LogicException( 'not built' ), static fn() => throw new LogicException( 'not built' ), static fn(): int => 0, static fn() => throw new LogicException( 'not built' ), static fn() => throw new LogicException( 'not built' ) ) )->abilities();

		$this->assertSame( 'affibloom/resolve-cloaked-link', $abilities[4]->name );
	}
}
