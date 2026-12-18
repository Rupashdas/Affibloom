<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Jobs\JobSlots;
use Affibloom\Application\Upgrade\UpgradeLock;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG31: how a full set of background slots is known, without taking one.
 */
final class JobSlotsFullTest extends TestCase {

	private static function lock( bool $held ): UpgradeLock {
		return new class( $held ) implements UpgradeLock {
			public int $acquired = 0;
			public function __construct( private bool $held ) {}
			public function acquire(): bool {
				++$this->acquired;
				return ! $this->held;
			}
			public function release(): void {}
			public function is_held(): bool {
				return $this->held;
			}
		};
	}

	private static function slots( bool $limit, UpgradeLock ...$locks ): JobSlots {
		return new JobSlots( array_values( $locks ), new InMemorySettingsRepository( array( 'process_limit' => $limit ) ) );
	}

	public function test_it_is_full_when_the_limit_is_on_and_both_slots_are_held(): void {
		$this->assertTrue( self::slots( true, self::lock( true ), self::lock( true ) )->is_full() );
	}

	public function test_a_free_slot_means_it_is_not_full(): void {
		$this->assertFalse( self::slots( true, self::lock( true ), self::lock( false ) )->is_full() );
	}

	public function test_with_the_limit_off_it_is_never_full(): void {
		$this->assertFalse( self::slots( false, self::lock( true ), self::lock( true ) )->is_full() );
	}

	public function test_asking_takes_no_slot(): void {
		$first = self::lock( false );
		self::slots( true, $first, self::lock( false ) )->is_full();

		$this->assertSame( 0, $first->acquired );
	}
}
