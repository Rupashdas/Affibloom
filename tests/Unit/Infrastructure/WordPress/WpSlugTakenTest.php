<?php
namespace Affibloom\Tests\Unit\Infrastructure\WordPress;

use Affibloom\Infrastructure\WordPress\WpSlugTaken;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * A variant key must not take an address WordPress already answers at: a post of any status in any public post type,
 * a custom feed, the REST prefix, WordPress's own bases.
 */
final class WpSlugTakenTest extends TestCase {

	/** @var mixed */
	private $previous_wpdb;

	/** @var mixed */
	private $previous_rewrite;

	protected function setUp(): void {
		parent::setUp();
		$this->previous_wpdb    = $GLOBALS['wpdb'] ?? null;
		$this->previous_rewrite = $GLOBALS['wp_rewrite'] ?? null;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']       = $this->previous_wpdb;
		$GLOBALS['wp_rewrite'] = $this->previous_rewrite;
		parent::tearDown();
	}

	/**
	 * @param array<int|string, mixed> $types     Post type names, or name => has_archive / rewrite settings as array( 'has_archive' => , 'rewrite' => ).
	 * @param array<int, mixed>        $captured  The prepared query and its arguments.
	 * @param string                   $pagination The site's pagination base.
	 */
	private function taken( ?int $post_found, array $types = array( 'post', 'page', 'recipe' ), array &$captured = array(), string $pagination = 'page' ): WpSlugTaken {
		$GLOBALS['wpdb']       = new class( $post_found, $captured ) {
			public string $prefix = 'wp_';
			public string $posts  = 'wp_posts';
			public function __construct( private ?int $found, public array &$captured ) {}
			public function prepare( string $query, ...$args ): string {
				// As wpdb does: one array argument holds all the values.
				$args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
				$this->captured = array( $query, $args );
				return $query;
			}
			public function get_var( string $query ) {
				return $this->found;
			}
		};
		$GLOBALS['wp_rewrite'] = (object) array(
			'feeds'                    => array( 'feed', 'rdf', 'rss', 'rss2', 'atom', 'podcast' ),
			'author_base'              => 'author',
			'search_base'              => 'search',
			'comments_base'            => 'comments',
			'pagination_base'          => $pagination,
			'comments_pagination_base' => 'comment-page',
			'category_base'            => 'topics',
			'tag_base'                 => 'labels',
		);
		$objects               = array();
		foreach ( $types as $name => $settings ) {
			if ( is_int( $name ) ) {
				$name     = (string) $settings;
				$settings = array();
			}
			$objects[ $name ] = (object) ( $settings + array(
				'name'        => $name,
				'has_archive' => false,
				'rewrite'     => array( 'slug' => $name ),
			) );
		}
		Functions\when( 'get_post_types' )->justReturn( $objects );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'api' );

		return new WpSlugTaken( new InMemoryProductRepository() );
	}

	public function test_a_post_of_any_status_in_a_public_type_takes_the_slug(): void {
		$captured = array();
		self::assertTrue( $this->taken( 5, array( 'post', 'page', 'recipe' ), $captured )->by_post( 'about' ) );
		self::assertStringContainsString( 'post_status', $captured[0] );
		$args = $captured[1];
		foreach ( array( 'publish', 'future', 'draft', 'pending', 'private' ) as $status ) {
			self::assertContains( $status, $args );
		}
		foreach ( array( 'post', 'page', 'recipe', 'about' ) as $wanted ) {
			self::assertContains( $wanted, $args );
		}
	}

	public function test_a_free_slug_is_not_taken(): void {
		self::assertFalse( $this->taken( null )->by_post( 'my-new-deal' ) );
	}

	public function test_wordpress_addresses_are_taken_even_with_no_post(): void {
		$taken = $this->taken( null );
		foreach ( array( 'podcast', 'api', 'author', 'search', 'comment-page', 'topics', 'labels', 'src' ) as $key ) {
			self::assertTrue( $taken->by_post( $key ), $key );
		}
	}

	public function test_a_public_post_types_archive_is_taken(): void {
		$taken = $this->taken(
			null,
			array(
				'post'   => array(),
				'recipe' => array(
					'has_archive' => true,
					'rewrite'     => array( 'slug' => 'recipes' ),
				),
				'event'  => array(
					'has_archive' => true,
					'rewrite'     => false,
				),
				'book'   => array( 'has_archive' => 'library' ),
				'secret' => array(
					'has_archive' => false,
					'rewrite'     => array( 'slug' => 'hidden' ),
				),
			)
		);
		foreach ( array( 'recipes', 'event', 'library' ) as $key ) {
			self::assertTrue( $taken->by_post( $key ), $key );
		}
		self::assertFalse( $taken->by_post( 'hidden' ) );
		self::assertFalse( $taken->by_post( 'recipe' ) );
	}

	public function test_a_page_number_follows_the_sites_pagination_base(): void {
		$c     = array();
		$taken = $this->taken( null, array( 'post' ), $c, 'seite' );
		self::assertTrue( $taken->by_post( 'seite2' ) );
		self::assertFalse( $taken->by_post( 'page2x' ) );
		self::assertTrue( $this->taken( null )->by_post( 'page2' ) );
	}

	public function test_a_key_with_a_slash_is_not_looked_up_as_a_file(): void {
		$taken = $this->taken( null );
		self::assertTrue( file_exists( ABSPATH . 'src/..' ), 'the path exists, so only the slash rule can leave it free.' );
		self::assertFalse( $taken->by_post( 'src/..' ) );
		self::assertFalse( $taken->by_post( 'src\\..' ) );
		self::assertTrue( $taken->by_post( 'src' ) );
	}

	public function test_a_key_of_only_dots_is_not_looked_up_as_a_file(): void {
		$taken = $this->taken( null );
		self::assertFalse( $taken->by_post( '..' ) );
		self::assertFalse( $taken->by_post( '.' ) );
	}
}
