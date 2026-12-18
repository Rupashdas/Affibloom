<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Interface\Abilities\Permissions;
use Affibloom\Interface\Admin\Capabilities;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * The permission closures AG29 adds: the administrator, and the products capability together with a post the input names.
 */
final class PermissionsTest extends TestCase {

	public function test_admin_follows_manage_options(): void {
		Functions\expect( 'current_user_can' )->with( 'manage_options' )->andReturn( true, false );

		$admin = Permissions::admin();

		$this->assertTrue( $admin( array() ) );
		$this->assertFalse( $admin( array() ) );
	}

	public function test_products_and_edit_post_needs_both_rights(): void {
		Functions\expect( 'current_user_can' )->andReturnUsing(
			static fn( string $cap, int ...$args ): bool => match ( $cap ) {
				Capabilities::PRODUCTS => true,
				'edit_post'            => 118 === ( $args[0] ?? 0 ),
				default                => false,
			}
		);

		$check = Permissions::products_and_edit_post( 'post' );

		$this->assertTrue( $check( array( 'post' => 118 ) ) );
		$this->assertTrue( $check( array( 'post' => '118' ) ) );
		$this->assertFalse( $check( array( 'post' => 119 ) ) );
	}

	public function test_a_user_without_the_products_capability_is_refused_without_asking_about_the_post(): void {
		Functions\expect( 'current_user_can' )->once()->with( Capabilities::PRODUCTS )->andReturn( false );

		$this->assertFalse( ( Permissions::products_and_edit_post( 'post' ) )( array( 'post' => 118 ) ) );
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function bad_posts(): array {
		return array(
			'missing'     => array( array() ),
			'zero'        => array( array( 'post' => 0 ) ),
			'negative'    => array( array( 'post' => -4 ) ),
			'a string'    => array( array( 'post' => 'abc' ) ),
			'a float'     => array( array( 'post' => 1.5 ) ),
			'null'        => array( array( 'post' => null ) ),
			'other key'   => array( array( 'id' => 118 ) ),
		);
	}

	/**
	 * @dataProvider bad_posts
	 *
	 * @param array<string, mixed> $input The input.
	 */
	public function test_a_missing_or_non_positive_post_is_refused( array $input ): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		$this->assertFalse( ( Permissions::products_and_edit_post( 'post' ) )( $input ) );
	}
}
