<?php
/**
 * Base class for unit tests that touch WordPress functions.
 *
 * @package Affibloom
 */

namespace Affibloom\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * Base class for unit tests that touch WordPress functions.
 */
abstract class TestCase extends PHPUnitTestCase {
	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		// Nothing in the unit suite is an admin request. A test about an admin screen
		// says so itself, with its own when() after this has run. WordPress's pure
		// helpers are defined for real in the bootstrap instead.
		Functions\when( 'is_admin' )->justReturn( false );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}
}
