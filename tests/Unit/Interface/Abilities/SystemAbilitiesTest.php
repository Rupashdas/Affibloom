<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\SystemAbilities;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;

/**
 * Phase A, Task AG2: the system abilities.
 */
final class SystemAbilitiesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\Functions\when( '__' )->returnArg();
	}

	private static function status() {
		$abilities = ( new SystemAbilities( static fn() => throw new LogicException( 'not in this test' ) ) )->abilities();

		return $abilities[0];
	}

	public function test_get_system_status_accepts_no_input(): void {
		$ability = self::status();

		$this->assertSame( 'affibloom/get-system-status', $ability->name );
		$this->assertSame( array(), $ability->input_schema['default'] );
		$this->assertArrayNotHasKey( 'properties', $ability->input_schema );
		$this->assertSame( Category::System, $ability->category );
		$this->assertSame( Toolset::Admin, $ability->toolset );
		$this->assertSame( array( 'ext:Api::version', 'ext:Api::tour_done' ), $ability->covers );
	}

	public function test_permission_follows_the_settings_capability(): void {
		Functions\expect( 'current_user_can' )->twice()->with( 'affibloom_settings' )->andReturn( false, true );
		$permission = self::status()->permission;

		$this->assertFalse( $permission( array() ) );
		$this->assertTrue( $permission( array() ) );
	}

	public function test_the_service_is_built_only_when_called(): void {
		$built     = 0;
		$abilities = ( new SystemAbilities(
			static function () use ( &$built ) {
				++$built;
				throw new LogicException( 'built' );
			}
		) )->abilities();

		$this->assertCount( 1, $abilities );
		$this->assertSame( 0, $built );
	}
}
