<?php
namespace Affibloom\Tests\Unit\Interface\Front;

use Affibloom\Application\Cloak\CloakResolver;
use Affibloom\Domain\Cloak\NetworkSubIds;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Infrastructure\WordPress\WpPostSlugGuard;
use Affibloom\Interface\Front\CloakedLinkRedirect;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryVariantRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use RuntimeException;

/**
 * Task AG20, characterization: where a cloaked address goes today, whatever class answers it.
 */
final class CloakedLinkRedirectTest extends TestCase {

	private InMemoryProductRepository $repo;

	/** @var list<string> The slugs of posts or pages the site has. */
	private array $posts = array();

	protected function setUp(): void {
		parent::setUp();
		$this->repo = new InMemoryProductRepository();
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'https://site.test' . $path );
		Functions\when( 'site_url' )->justReturn( 'https://site.test' );
		Functions\when( 'sanitize_url' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'term_exists' )->justReturn( null );
		Functions\when( 'get_posts' )->alias( fn( array $args ): array => in_array( $args['name'], $this->posts, true ) ? array( 1 ) : array() );
		Functions\when( 'wp_redirect' )->alias(
			static function ( string $location, int $status ): never {
				throw new RuntimeException( $status . ' ' . $location );
			}
		);
	}

	protected function tearDown(): void {
		unset( $_SERVER['REQUEST_URI'], $_SERVER['HTTP_REFERER'] );
		parent::tearDown();
	}

	private function redirect( string $prefix = '', array $history = array(), array $variants = array() ): CloakedLinkRedirect {
		$networks = new class() implements NetworkSubIds {
			public function first_for( string $url ): ?string {
				return null;
			}
		};

		return new CloakedLinkRedirect(
			new CloakResolver( $this->repo, new InMemoryVariantRepository( $variants ) ),
			new InMemorySettingsRepository(
				array(
					'link_prefix'          => $prefix,
					'cloak_prefix_history' => $history,
				)
			),
			new WpPostSlugGuard(),
			$networks
		);
	}

	private function product( string $slug ): Product {
		return $this->repo->save(
			Product::draft( ucfirst( $slug ), AffiliateUrl::from_string( 'https://shop.example/' . $slug ), Settings::from_array( array() ) )->with(
				array(
					'slug'     => $slug,
					'nofollow' => false,
					'cloak'    => false,
				)
			)
		);
	}

	/** What wp_redirect was given for a request, "302 <location>". */
	private function redirected( CloakedLinkRedirect $redirect, string $uri ): string {
		$_SERVER['REQUEST_URI'] = $uri;
		try {
			$redirect->redirect();
		} catch ( RuntimeException $answer ) {
			return $answer->getMessage();
		}
		return 'none';
	}

	public function test_a_prefix_from_the_history_still_resolves(): void {
		$shoe = $this->product( 'shoe' );
		$go   = $this->redirect( 'go', array( 'old' ) );

		$this->assertSame( $shoe->id, $go->target( '/go/shoe/' )['product'] );
		$this->assertSame( $shoe->id, $go->target( '/old/shoe/' )['product'] );
		$this->assertNull( $go->target( '/other/shoe/' ) );
		$this->assertSame( '302 https://shop.example/shoe', $this->redirected( $go, '/old/shoe/' ) );
	}

	public function test_a_post_slug_wins(): void {
		$this->product( 'shoe' );
		$this->posts = array( 'shoe' );

		$this->assertNull( $this->redirect()->target( '/shoe/' ) );
		$this->assertSame( 'none', $this->redirected( $this->redirect(), '/shoe/' ) );
	}

	public function test_a_variant_slug_goes_to_its_url(): void {
		$shoe = $this->product( 'shoe' );
		$go   = $this->redirect( 'go', array(), array( 'shoe-ig' => 'shoe' ) );

		$target = $go->target( '/shoe-ig/' );
		$this->assertSame( $shoe->id, $target['product'] );
		$this->assertSame( 'https://shop.example/shoe', $target['destination'] );
		$this->assertSame( '302 https://shop.example/shoe', $this->redirected( $go, '/shoe-ig/' ) );
	}

	public function test_a_retired_product_goes_to_its_target(): void {
		$old  = $this->product( 'old' );
		$live = $this->product( 'live' );
		$this->repo->retire( $old, (int) $live->id );

		$target = $this->redirect()->target( '/old/' );
		$this->assertSame( $live->id, $target['product'] );
		$this->assertSame( 'https://shop.example/live', $target['destination'] );
		$this->assertSame( '302 https://shop.example/live', $this->redirected( $this->redirect(), '/old/' ) );
	}

	public function test_the_query_keeps_fifty_named_parameters(): void {
		$this->product( 'shoe' );
		$query = array( 'bad!key' => 'x' );
		for ( $i = 1; $i <= 60; $i++ ) {
			$query[ 'p' . $i ] = (string) $i;
		}
		$answer = $this->redirected( $this->redirect(), '/shoe/?' . http_build_query( $query ) );

		parse_str( (string) wp_parse_url( $answer, PHP_URL_QUERY ), $sent );
		$this->assertCount( 50, $sent );
		$this->assertSame( '1', $sent['p1'] );
		$this->assertSame( '50', $sent['p50'] );
		$this->assertArrayNotHasKey( 'p51', $sent );
		$this->assertArrayNotHasKey( 'bad!key', $sent );
	}
}
