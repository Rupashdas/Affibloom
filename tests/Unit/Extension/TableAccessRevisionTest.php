<?php
namespace Affibloom\Tests\Unit\Extension;

use Affibloom\Extension\TableAccess;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryTables;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG55: `TableAccess::revision()`, the stored revision, which put-table answers. `get()` and `put()` are
 * unchanged (AiTextAndTableAccessCharacterizationTest).
 */
final class TableAccessRevisionTest extends TestCase {

	public function test_the_revision_is_the_stored_one_or_null_for_no_table(): void {
		Functions\when( '__' )->returnArg();
		$tables = new InMemoryTables();
		$access = new TableAccess( $tables, static fn ( int $field ): bool => true, new InMemoryProductRepository() );
		$id     = $access->put( 0, array( 'name' => 'T' ) );

		$this->assertSame( 0, $access->revision( $id ) );
		$access->put( $id, array( 'name' => 'T' ) );
		$this->assertSame( 1, $access->revision( $id ) );
		$this->assertNull( $access->revision( 99 ) );
	}
}
