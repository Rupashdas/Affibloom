<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\HiddenHosts;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, fix round 1: the posts the acting user may not read, which the agent lists leave out whole.
 */
final class HiddenHostsTest extends TestCase {

	/** @var list<int> The posts the user may not read. */
	private array $unreadable = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'current_user_can' )->alias(
			function ( string $cap, mixed ...$args ): bool {
				return 'read_post' !== $cap || ! in_array( (int) ( $args[0] ?? 0 ), $this->unreadable, true );
			}
		);
	}

	public function test_only_the_non_public_hosts_the_user_cannot_read_are_hidden(): void {
		$this->unreadable = array( 8, 9, 100 );
		$asked            = 0;
		$hidden           = new HiddenHosts(
			static function ( int $limit ) use ( &$asked ): array {
				$asked = $limit;

				return array( 7, 8, 9 );
			}
		);

		$this->assertSame( array( 8, 9 ), $hidden->ids() );
		$this->assertSame( HiddenHosts::CANDIDATES + 1, $asked, 'One more than the ceiling is asked, to know the ceiling was passed.' );
	}

	public function test_a_user_who_may_read_everything_hides_nothing(): void {
		$this->unreadable = array();

		$this->assertSame( array(), ( new HiddenHosts( static fn( int $limit ): array => array( 7, 8 ) ) )->ids() );
	}

	public function test_a_huge_hidden_set_is_refused_rather_than_listed_unfiltered(): void {
		$all              = range( 1, HiddenHosts::HIDDEN + 1 );
		$this->unreadable = $all;

		try {
			( new HiddenHosts( static fn( int $limit ): array => $all ) )->ids();
			$this->fail( 'A set too large to leave out must be refused.' );
		} catch ( AbilityFailure $failure ) {
			$this->assertSame( 403, $failure->status );
		}
	}

	public function test_too_many_candidates_to_check_is_refused(): void {
		$this->unreadable = array();

		$this->expectException( AbilityFailure::class );
		( new HiddenHosts( static fn( int $limit ): array => range( 1, HiddenHosts::CANDIDATES + 1 ) ) )->ids();
	}

	public function test_exactly_the_ceiling_of_hidden_posts_is_still_listed_out(): void {
		$all              = range( 1, HiddenHosts::HIDDEN );
		$this->unreadable = $all;

		$this->assertSame( $all, ( new HiddenHosts( static fn( int $limit ): array => $all ) )->ids() );
	}
}
