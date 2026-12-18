<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\HiddenHosts;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use Closure;
use LogicException;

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
				return 'read_post' === $cap && ! in_array( (int) ( $args[0] ?? 0 ), $this->unreadable, true );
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
			},
			static fn(): array => array( 'post' => true )
		);

		$this->assertSame( array( 8, 9 ), $hidden->ids() );
		$this->assertSame( HiddenHosts::CANDIDATES + 1, $asked, 'One more than the ceiling is asked, to know the ceiling was passed.' );
	}

	public function test_a_user_who_may_read_everything_hides_nothing(): void {
		$this->unreadable = array();

		$this->assertSame( array(), ( new HiddenHosts( static fn( int $limit ): array => array( 7, 8 ), static fn(): array => array( 'post' => true ) ) )->ids() );
	}

	public function test_a_huge_hidden_set_is_refused_rather_than_listed_unfiltered(): void {
		$all              = range( 1, HiddenHosts::HIDDEN + 1 );
		$this->unreadable = $all;

		try {
			( new HiddenHosts( static fn( int $limit ): array => $all, static fn(): array => array( 'post' => true ) ) )->ids();
			$this->fail( 'A set too large to leave out must be refused.' );
		} catch ( AbilityFailure $failure ) {
			$this->assertSame( 403, $failure->status );
		}
	}

	public function test_too_many_candidates_to_check_is_refused(): void {
		$this->unreadable = array();

		$this->expectException( AbilityFailure::class );
		( new HiddenHosts( static fn( int $limit ): array => range( 1, HiddenHosts::CANDIDATES + 1 ), static fn(): array => array( 'post' => true ) ) )->ids();
	}

	public function test_exactly_the_ceiling_of_hidden_posts_is_still_listed_out(): void {
		$all              = range( 1, HiddenHosts::HIDDEN );
		$this->unreadable = $all;

		$this->assertSame( $all, ( new HiddenHosts( static fn( int $limit ): array => $all, static fn(): array => array( 'post' => true ) ) )->ids() );
	}

	/**
	 * @param list<string> $can The capabilities the user has.
	 */
	private function user_with( array $can ): void {
		Functions\when( 'current_user_can' )->alias(
			function ( string $cap, mixed ...$args ) use ( $can ): bool {
				return 'read_post' === $cap ? ! in_array( (int) ( $args[0] ?? 0 ), $this->unreadable, true ) : in_array( $cap, $can, true );
			}
		);
	}

	private function type( string $others, string $private ): object {
		return (object) array(
			'cap' => (object) array(
				'edit_others_posts'  => $others,
				'read_private_posts' => $private,
			),
		);
	}

	private static function refuse( string $what ): Closure {
		return static fn() => throw new LogicException( $what );
	}

	public function test_nothing_to_check_asks_nobody(): void {
		$this->assertSame( array(), ( new HiddenHosts( self::refuse( 'No candidate is read when there is none.' ), static fn(): array => array() ) )->ids() );
	}

	public function test_an_administrator_over_the_ceiling_still_gets_the_list(): void {
		$this->user_with( array( 'edit_others_posts', 'read_private_posts' ) );
		Functions\when( 'get_post_type_object' )->alias( fn( string $type ): object => $this->type( 'edit_others_posts', 'read_private_posts' ) );

		$hidden = new HiddenHosts( self::refuse( 'Someone who can read every candidate is not made to list them.' ), static fn(): array => array( 'post' => true ) );

		$this->assertSame( array(), $hidden->ids() );
	}

	public function test_an_author_over_the_ceiling_is_refused_rather_than_listed_unfiltered(): void {
		$this->user_with( array( 'edit_posts' ) );

		try {
			( new HiddenHosts( static fn( int $limit ): array => range( 1, HiddenHosts::CANDIDATES + 1 ), static fn(): array => array( 'post' => true ) ) )->ids();
			$this->fail( 'Fail closed.' );
		} catch ( AbilityFailure $failure ) {
			$this->assertSame( 403, $failure->status );
		}
	}

	public function test_an_administrator_is_still_checked_for_a_type_with_its_own_rules(): void {
		$this->user_with( array( 'edit_others_posts', 'read_private_posts' ) );
		$this->unreadable = array( 5 );
		Functions\when( 'get_post_type_object' )->alias( fn( string $type ): object => $this->type( 'edit_others_posts', 'read_private_posts' ) );

		$hidden = new HiddenHosts( static fn( int $limit ): array => array( 5, 6 ), static fn(): array => array(
			'post'         => true,
			'wprm_recipe'  => false,
		) );

		$this->assertSame( array( 5 ), $hidden->ids() );
	}

	public function test_an_administrator_without_a_custom_types_own_capabilities_is_still_checked(): void {
		$this->user_with( array( 'edit_others_posts', 'read_private_posts' ) );
		$this->unreadable = array( 5 );
		Functions\when( 'get_post_type_object' )->alias( fn( string $type ): object => $this->type( 'edit_others_events', 'read_private_events' ) );

		$hidden = new HiddenHosts( static fn( int $limit ): array => array( 5, 6 ), static fn(): array => array( 'event' => true ) );

		$this->assertSame( array( 5 ), $hidden->ids() );
	}

	public function test_a_type_that_is_gone_is_never_skipped(): void {
		$this->user_with( array( 'edit_others_posts', 'read_private_posts' ) );
		$this->unreadable = array( 5 );
		Functions\when( 'get_post_type_object' )->justReturn( null );

		$hidden = new HiddenHosts( static fn( int $limit ): array => array( 5 ), static fn(): array => array( 'gone' => true ) );

		$this->assertSame( array( 5 ), $hidden->ids() );
	}

	public function test_the_published_only_ask_reaches_both_closures(): void {
		$seen   = array();
		$hidden = new HiddenHosts(
			static function ( int $limit, bool $published ) use ( &$seen ): array {
				$seen[] = array( 'candidates', $published );

				return array( 3 );
			},
			static function ( bool $published ) use ( &$seen ): array {
				$seen[] = array( 'types', $published );

				return array( 'wprm_recipe' => false );
			}
		);
		$hidden->ids( true );

		$this->assertSame( array( array( 'types', true ), array( 'candidates', true ) ), $seen );
	}

	public function test_the_posts_read_for_the_check_are_dropped_from_the_cache_chunk_by_chunk(): void {
		$GLOBALS['affibloom_test_cache_dropped'] = array();

		( new HiddenHosts( static fn( int $limit ): array => range( 1, 600 ), static fn(): array => array( 'post' => true ) ) )->ids();

		$dropped = array_map( static fn( array $call ): array => array( count( $call[0] ), $call[1] ), $GLOBALS['affibloom_test_cache_dropped'] );

		$this->assertSame( array( array( 500, 'posts' ), array( 100, 'posts' ) ), $dropped );
	}
}
