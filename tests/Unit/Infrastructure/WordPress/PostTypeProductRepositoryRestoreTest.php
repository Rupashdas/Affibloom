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
		Functions\expect( 'delete_post_meta' )->once()->with( 7, '_wp_desired_post_slug' );

		$this->assertTrue( ( new PostTypeProductRepository() )->untrash( 7 ) );
		$this->assertFalse( Filters\has( 'wp_untrash_post_status' ), 'The publish filter does not stay on.' );
	}

	public function test_untrash_leaves_a_slug_wordpress_already_restored_alone(): void {
		Functions\when( 'get_post' )->justReturn( self::post( 'affibloom_product', 'trash' ) );
		Functions\when( 'get_post_meta' )->justReturn( 'boots' );
		Functions\when( 'get_post_field' )->justReturn( 'boots' );
		Functions\expect( 'wp_untrash_post' )->once()->andReturn( 7 );
		Functions\expect( 'wp_update_post' )->never();
		Functions\expect( 'delete_post_meta' )->once()->with( 7, '_wp_desired_post_slug' );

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
