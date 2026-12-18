<?php
namespace Affibloom\Tests\Unit\Application\Cloak;

use Affibloom\Application\Cloak\CloakResolver;
use Affibloom\Application\Cloak\CloakTargetPreview;
use Affibloom\Domain\Cloak\NetworkSubIds;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Infrastructure\WordPress\WpPostSlugGuard;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryVariantRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Task AG20: where a cloaked address goes, answered without sending anyone there.
 */
final class CloakTargetPreviewTest extends TestCase {

	private InMemoryProductRepository $repo;

	/** @var list<string> The slugs of posts or pages the site has. */
	private array $posts = array();

	protected function setUp(): void {
		parent::setUp();
		$this->repo = new InMemoryProductRepository();
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'https://site.test' . $path );
		Functions\when( 'site_url' )->justReturn( 'https://site.test' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'term_exists' )->justReturn( null );
		Functions\when( 'get_posts' )->alias( fn( array $args ): array => in_array( $args['name'], $this->posts, true ) ? array( 1 ) : array() );
	}

	private function preview( string $prefix = 'go', array $variants = array() ): CloakTargetPreview {
		$networks = new class() implements NetworkSubIds {
			public function first_for( string $url ): ?string {
				return str_contains( $url, 'network.example' ) ? 'subid' : null;
			}
		};

		return new CloakTargetPreview(
			new CloakResolver( $this->repo, new InMemoryVariantRepository( $variants ) ),
			new InMemorySettingsRepository( array( 'link_prefix' => $prefix ) ),
			new WpPostSlugGuard(),
			$networks
		);
	}

	private function product( string $slug, string $url = '', bool $cloak = true ): Product {
		return $this->repo->save(
			Product::draft( ucfirst( $slug ), AffiliateUrl::from_string( '' === $url ? 'https://shop.example/' . $slug : $url ), Settings::from_array( array() ) )->with(
				array(
					'slug'     => $slug,
					'nofollow' => false,
					'cloak'    => $cloak,
				)
			)
		);
	}

	public function test_a_cloaked_address_answers_where_it_goes(): void {
		$shoe = $this->product( 'shoe' );

		$this->assertSame(
			array(
				'product'     => $shoe->id,
				'destination' => 'https://shop.example/shoe',
				'final_url'   => 'https://shop.example/shoe',
				'status'      => 302,
				'robots'      => true,
			),
			$this->preview()->resolve( '/go/shoe/' )
		);
	}

	public function test_the_reader_s_query_and_referer_shape_the_final_url(): void {
		$this->product( 'shoe', 'https://shop.example/shoe?a=1' );
		$preview = $this->preview();

		$found = $preview->resolve( '/go/shoe/?utm_source=mail&a=2&b=3&lcid=9', 'https://blog.test/post/' );
		$this->assertSame( 'https://shop.example/shoe?a=1&utm_source=mail&b=3', $found['final_url'] );
		$this->assertSame( 'https://shop.example/shoe?a=1', $found['destination'] );

		$this->product( 'net', 'https://network.example/offer' );
		$this->assertSame( 'https://network.example/offer?subid=abc', $preview->resolve( '/go/net/?sid=abc', 'https://blog.test/' )['final_url'] );
		$this->assertSame( 'https://network.example/offer?sid=abc', $preview->resolve( '/go/net/?sid=abc', 'https://site.test/own' )['final_url'], 'A reader from this site is not turned into a sub ID.' );
	}

	public function test_an_address_that_is_nothing_answers_null(): void {
		$this->product( 'shoe' );
		$this->posts = array( 'page' );
		$this->product( 'page' );

		$this->assertNull( $this->preview()->resolve( '/go/nothing/' ) );
		$this->assertNull( $this->preview()->resolve( '/shoe/' ), 'Without the prefix it is no address.' );
		$this->assertNull( $this->preview( '' )->resolve( '/page/' ), 'A post with the slug wins.' );
		$this->assertNull( $this->preview()->resolve( '' ) );
	}

	public function test_a_retired_product_answers_where_it_points_and_a_trashed_one_nothing(): void {
		$old  = $this->product( 'old' );
		$live = $this->product( 'live' );
		$gone = $this->product( 'gone' );
		$this->repo->retire( $old, (int) $live->id );
		$this->repo->trash( (int) $gone->id );

		$this->assertSame( $live->id, $this->preview()->resolve( '/go/old/' )['product'] );
		$this->assertSame( 'https://shop.example/live', $this->preview()->resolve( '/go/old/' )['destination'] );
		$this->assertNull( $this->preview()->resolve( '/go/gone/' ) );
	}

	public function test_a_variant_answers_as_its_product(): void {
		$shoe = $this->product( 'shoe' );

		$this->assertSame( $shoe->id, $this->preview( 'go', array( 'shoe-ig' => 'shoe' ) )->resolve( '/shoe-ig/' )['product'] );
	}

	public function test_the_query_keeps_fifty_named_parameters(): void {
		$this->product( 'shoe' );
		$query = array( 'bad!key' => 'x' );
		for ( $i = 1; $i <= 60; $i++ ) {
			$query[ 'p' . $i ] = (string) $i;
		}
		parse_str( (string) wp_parse_url( $this->preview()->resolve( '/go/shoe/?' . http_build_query( $query ) )['final_url'], PHP_URL_QUERY ), $sent );

		$this->assertCount( 50, $sent );
		$this->assertArrayNotHasKey( 'bad!key', $sent );
	}

	public function test_the_address_of_a_slug_is_its_current_cloaked_path(): void {
		$this->assertSame( '/go/shoe/', $this->preview()->address( 'shoe' ) );
		$this->assertSame( '/shoe/', $this->preview( '' )->address( 'shoe' ) );
		$this->assertSame( '/go/a%20b/', $this->preview()->address( 'a b' ) );
	}

	/** A reader's click is logged by the click script and the click route, never by an address: resolving writes nothing. */
	public function test_a_resolve_sends_nothing_logs_no_click_and_reads_no_request(): void {
		$this->product( 'shoe' );
		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->shouldNotReceive( 'query' );
		$wpdb->shouldNotReceive( 'insert' );
		$wpdb->shouldNotReceive( 'prepare' );
		$GLOBALS['wpdb'] = $wpdb;
		foreach ( array( 'wp_redirect', 'update_option', 'add_option', 'set_transient', 'set_site_transient', 'wp_remote_get', 'wp_remote_head', 'wp_safe_remote_get', 'do_action' ) as $function ) {
			Functions\expect( $function )->never();
		}
		$_SERVER['REQUEST_URI']  = '/go/other/?x=1';
		$_SERVER['HTTP_REFERER'] = 'https://elsewhere.test/';
		$_GET                    = array( 'x' => 'y' );

		try {
			$found = $this->preview()->resolve( '/go/shoe/' );
		} finally {
			unset( $GLOBALS['wpdb'], $_SERVER['REQUEST_URI'], $_SERVER['HTTP_REFERER'] );
			$_GET = array();
		}

		$this->assertSame( 'https://shop.example/shoe', $found['final_url'] );
	}
}
