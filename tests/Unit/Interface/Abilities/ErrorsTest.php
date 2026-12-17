<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Interface\Abilities\Errors;
use Affibloom\Tests\Unit\TestCase;

/**
 * The failures an ability answers with.
 */
final class ErrorsTest extends TestCase {

	public function test_forbidden_is_the_403_the_rest_routes_answer_with(): void {
		$failure = Errors::forbidden( 'You cannot view this.' );

		$this->assertSame( 'rest_forbidden', $failure->error_code );
		$this->assertSame( 403, $failure->status );
		$this->assertSame( 'You cannot view this.', $failure->getMessage() );
	}
}
