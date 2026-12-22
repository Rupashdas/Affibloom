<?php
namespace Affibloom\Tests\Unit\Interface\Admin;

use Affibloom\Domain\Group\Group;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * The group pickers' JSON block, printed by WordPress: the id and type the script reads it by, and names that cannot
 * end the element.
 */
final class GroupChoicesTemplateTest extends TestCase {

	public function test_the_json_block_keeps_its_id_type_and_encoding(): void {
		$printed = array();
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text ): string => htmlspecialchars_decode( $text, ENT_QUOTES ) );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\expect( 'wp_print_inline_script_tag' )->once()->andReturnUsing(
			static function ( string $data, array $attributes ) use ( &$printed ): void {
				$printed = array( $data, $attributes );
			}
		);

		$view = array( 'groups' => array( new Group( 3, 'A &amp; </script> B', 'a-b', '', 0 ) ) );
		include dirname( __DIR__, 4 ) . '/templates/admin/partials/group-choices.php';

		self::assertSame(
			array(
				'type' => 'application/json',
				'id'   => 'affibloom-group-choices',
			),
			$printed[1]
		);
		self::assertDoesNotMatchRegularExpression( '/[<>&\']/', $printed[0] );
		self::assertSame(
			array(
				array(
					'id'   => 3,
					'name' => 'A & </script> B',
				),
			),
			json_decode( $printed[0], true )
		);
	}
}
