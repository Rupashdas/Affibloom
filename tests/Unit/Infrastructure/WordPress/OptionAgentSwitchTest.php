<?php
namespace Affibloom\Tests\Unit\Infrastructure\WordPress;

use Affibloom\Infrastructure\WordPress\OptionAgentSwitch;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG2: agent access is on only for the stored value '1' (fail closed).
 */
final class OptionAgentSwitchTest extends TestCase {

	/**
	 * Each stored value and whether it means on.
	 *
	 * @return array<string, array{mixed, bool}>
	 */
	public static function stored_values(): array {
		return array(
			'one string'  => array( '1', true ),
			'one integer' => array( 1, true ),
			'missing'     => array( '', false ),
			'zero string' => array( '0', false ),
			'zero int'    => array( 0, false ),
			'false'       => array( false, false ),
			'yes'         => array( 'yes', false ),
			'true string' => array( 'true', false ),
			'two'         => array( '2', false ),
			'padded'      => array( ' 1', false ),
		);
	}

	/**
	 * @dataProvider stored_values
	 *
	 * @param mixed $stored The option's value.
	 * @param bool  $on     Whether agents are on.
	 */
	public function test_only_one_means_on( mixed $stored, bool $on ): void {
		Functions\expect( 'get_option' )->once()->with( 'affibloom_agent_access', '' )->andReturn( $stored );

		$this->assertSame( $on, ( new OptionAgentSwitch() )->on() );
	}
}
