<?php
namespace Affibloom\Tests\Unit\Infrastructure\WordPress;

use Affibloom\Infrastructure\WordPress\PostTypeProductRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use WP_Post;

require_once dirname( __DIR__, 2 ) . '/Stubs/WP_Post.php';

/**
 * Phase A, Task AG32: is_product() and untrash(), the two repository methods restore-products and the Extension's trash
 * rest on.
 */
final class PostTypeProductRepositoryRestoreTest extends TestCase {

	private static function post( string $type, string $status ): WP_Post {
		return new WP_Post(
			(object) array(
				'ID'          => 7,
				'post_type'   => $type,
				'post_status' => $status,
			)
		);
	}

	/** @return array<string, array{WP_Post|null, bool}> */
	public static function posts(): array {
		return array(
			'a published product' => array( self::post( 'affibloom_product', 'publish' ), true ),
			'a draft'             => array( self::post( 'affibloom_product', 'draft' ), true ),
			'a trashed product'   => array( self::post( 'affibloom_product', 'trash' ), true ),
			'a retired product'   => array( self::post( 'affibloom_product', 'affibloom_retired' ), true ),
			'an auto-draft'       => array( self::post( 'affibloom_product', 'auto-draft' ), false ),
			'a page'              => array( self::post( 'page', 'publish' ), false ),
			'no post'             => array( null, false ),
		);
	}

	/**
	 * @dataProvider posts
	 */
	public function test_a_product_has_any_status_but_auto_draft( ?WP_Post $post, bool $expected ): void {
		Functions\when( 'get_post' )->justReturn( $post );

		$this->assertSame( $expected, ( new PostTypeProductRepository() )->is_product( 7 ) );
	}

	public function test_an_id_that_is_not_positive_is_no_product(): void {
		Functions\expect( 'get_post' )->never();

		$this->assertFalse( ( new PostTypeProductRepository() )->is_product( 0 ) );
	}

	/** @return array<string, array{WP_Post|null}> */
	public static function not_in_the_trash(): array {
		return array(
			'published' => array( self::post( 'affibloom_product', 'publish' ) ),
			'retired'   => array( self::post( 'affibloom_product', 'affibloom_retired' ) ),
			'a page'    => array( self::post( 'page', 'trash' ) ),
			'no post'   => array( null ),
		);
	}

	/**
	 * @dataProvider not_in_the_trash
	 */
	public function test_only_a_trashed_product_is_restored( ?WP_Post $post ): void {
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\expect( 'wp_untrash_post' )->never();
		Functions\expect( 'wp_update_post' )->never();

		$this->assertFalse( ( new PostTypeProductRepository() )->untrash( 7 ) );
	}

	public function test_untrash_publishes_through_wordpress_and_puts_the_slug_back(): void {
		Functions\when( 'get_post' )->justReturn( self::post( 'affibloom_product', 'trash' ) );
		Functions\when( 'get_post_meta' )->justReturn( 'boots' );
		Functions\when( 'get_post_field' )->justReturn( 'boots__trashed' );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'is_wp_error' )->justReturn( false );
		Filters\expectAdded( 'wp_untrash_post_status' )->once();
		Functions\expect( 'wp_untrash_post' )->once()->with( 7 )->andReturn( 7 );
		Functions\expect( 'wp_update_post' )->once()->with( array( 'ID' => 7, 'post_name' => 'boots' ), true )->andReturn( 7 );
		Functions\expect( 'delete_post_meta' )->twice();

		$this->assertTrue( ( new PostTypeProductRepository() )->untrash( 7 ) );
		$this->assertFalse( Filters\has( 'wp_untrash_post_status' ), 'The publish filter does not stay on.' );
	}

	/**
	 * Runs untrash() on a trashed product with these meta values, keeping the status filter it adds.
	 *
	 * @param array<string, string> $meta     Meta by key; missing keys read as ''.
	 * @param string                $post_name The slug the post has once WordPress has restored it.
	 * @param bool                  $named     Whether the follow-up wp_update_post() succeeds.
	 * @return array{bool, list<array{string, callable, int}>, list<string>} The result, the filters added, the meta keys deleted.
	 */
	private function untrash_with( array $meta, string $post_name, bool $named ): array {
		$added   = array();
		$removed = array();
		$deleted = array();
		Functions\when( 'get_post' )->justReturn( self::post( 'affibloom_product', 'trash' ) );
		Functions\when( 'get_post_meta' )->alias( static fn( int $id, string $key ): string => $meta[ $key ] ?? '' );
		Functions\when( 'get_post_field' )->justReturn( $post_name );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'is_wp_error' )->alias( static fn( $value ): bool => ! is_int( $value ) );
		Functions\when( 'add_filter' )->alias(
			function ( string $tag, callable $callback, int $priority = 10 ) use ( &$added ): bool {
				$added[] = array( $tag, $callback, $priority );

				return true;
			}
		);
		Functions\when( 'remove_filter' )->alias(
			function ( string $tag, callable $callback, int $priority = 10 ) use ( &$removed ): bool {
				$removed[] = array( $tag, $callback, $priority );

				return true;
			}
		);
		Functions\when( 'wp_untrash_post' )->justReturn( self::post( 'affibloom_product', 'publish' ) );
		Functions\when( 'wp_update_post' )->justReturn( $named ? 7 : 'refused' );
		Functions\when( 'delete_post_meta' )->alias(
			function ( int $id, string $key ) use ( &$deleted ): bool {
				$deleted[] = $key;

				return true;
			}
		);

		$result = ( new PostTypeProductRepository() )->untrash( 7 );

		$this->assertCount( 1, $added );
		$this->assertSame( 'wp_untrash_post_status', $added[0][0] );
		$this->assertSame( PHP_INT_MAX, $added[0][2], 'Added last, so no other filter overrides it.' );
		$this->assertCount( 1, $removed, 'The filter does not stay on.' );
		$this->assertSame( array( $added[0][0], $added[0][2] ), array( $removed[0][0], $removed[0][2] ) );
		$this->assertSame( $added[0][1], $removed[0][1] );

		return array( $result, $added, $deleted );
	}

	public function test_the_status_filter_publishes_when_wordpress_has_no_earlier_status(): void {
		[ $result, $added ] = $this->untrash_with( array( '_wp_desired_post_slug' => 'boots' ), 'boots', true );

		$this->assertTrue( $result );
		$this->assertSame( 'publish', $added[0][1]( 'draft', 7, 'trash' ) );
	}

	public function test_the_status_filter_keeps_the_status_a_trash_recorded(): void {
		[ $result, $added ] = $this->untrash_with(
			array(
				'_wp_desired_post_slug' => 'boots',
				'_wp_trash_meta_status' => 'draft',
			),
			'boots',
			true
		);

		$this->assertTrue( $result );
		$this->assertSame( 'draft', $added[0][1]( 'draft', 7, 'trash' ) );
		$this->assertSame( 'pending', $added[0][1]( 'pending', 7, 'trash' ), "WordPress's own value is returned as it is." );
	}

	public function test_a_slug_that_cannot_be_put_back_does_not_undo_a_restore(): void {
		[ $result, , $deleted ] = $this->untrash_with( array( '_wp_desired_post_slug' => 'boots' ), 'boots__trashed', false );

		$this->assertTrue( $result, 'The product is published, so it is restored.' );
		$this->assertContains( '_wp_desired_post_slug', $deleted );
	}

	public function test_a_restore_clears_the_repoint_pointer(): void {
		[ $result, , $deleted ] = $this->untrash_with( array( '_affibloom_repointed_to' => '9' ), 'boots', true );

		$this->assertTrue( $result );
		$this->assertContains( '_affibloom_repointed_to', $deleted );
		$this->assertContains( '_wp_desired_post_slug', $deleted );
	}

	public function test_untrash_leaves_a_slug_wordpress_already_restored_alone(): void {
		Functions\when( 'get_post' )->justReturn( self::post( 'affibloom_product', 'trash' ) );
		Functions\when( 'get_post_meta' )->justReturn( 'boots' );
		Functions\when( 'get_post_field' )->justReturn( 'boots' );
		Functions\expect( 'wp_untrash_post' )->once()->andReturn( 7 );
		Functions\expect( 'wp_update_post' )->never();
		Functions\expect( 'delete_post_meta' )->twice();

		$this->assertTrue( ( new PostTypeProductRepository() )->untrash( 7 ) );
	}

	public function test_untrash_is_false_when_wordpress_refuses(): void {
		Functions\when( 'get_post' )->justReturn( self::post( 'affibloom_product', 'trash' ) );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\expect( 'wp_untrash_post' )->once()->andReturn( false );
		Functions\expect( 'delete_post_meta' )->never();

		$this->assertFalse( ( new PostTypeProductRepository() )->untrash( 7 ) );
	}
}
