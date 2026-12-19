<?php
namespace Affibloom\Tests\Unit\Infrastructure\WordPress;

use Affibloom\Application\Monetize\AffiliateDetector;
use Affibloom\Application\Monetize\AutoDetectRun;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Monetize\NetworkRegistry;
use Affibloom\Infrastructure\WordPress\OptionLock;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryDetectedLinks;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * The upgrade lock (Task TL2): Lasso's lasso_db_migration_lock_v2, one option holding its expiry, five minutes.
 */
final class OptionLockTest extends TestCase {
	/** @var array<string, mixed> */
	private array $options = array();

	/** @var mixed */
	private $previous_wpdb;

	/** @var int How many INSERT IGNOREs the fake database drops (a rival's row got there first). */
	private int $ignore = 0;

	/** @var int How many conditional updates the fake database refuses (a rival got there first). */
	private int $refuse = 0;

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		parent::tearDown();
	}

	protected function setUp(): void {
		parent::setUp();
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$test                = $this;
		$GLOBALS['wpdb']     = new class( $test ) {
			public string $options = 'wp_options';
			public function __construct( private OptionLockTest $test ) {}
			public function prepare( string $query, mixed ...$args ): string {
				return $query . '|' . implode( '|', array_map( 'strval', $args ) );
			}
			public function query( string $sql ): int|false {
				return $this->test->insert_ignore( $sql );
			}
			/** @param array<string, mixed> $data @param array<string, mixed> $where */
			public function update( string $table, array $data, array $where ): int|false {
				return $this->test->conditional( 'update', $where, $data['option_value'] ?? null );
			}
			/** @param array<string, mixed> $where */
			public function delete( string $table, array $where ): int|false {
				return $this->test->conditional( 'delete', $where, null );
			}
		};
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'get_option' )->alias( fn( string $name ): mixed => $this->options[ $name ] ?? false );
		Functions\when( 'update_option' )->alias(
			function ( string $name, mixed $value ): bool {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $name ): bool {
				unset( $this->options[ $name ] );
				return true;
			}
		);
	}

	/**
	 * The fake database's conditional write: only when the stored value is the one the caller read.
	 *
	 * @param array<string, mixed> $where The option name and the value expected.
	 * @internal Called by the fake $wpdb.
	 */
	public function conditional( string $kind, array $where, mixed $value ): int {
		$name = (string) $where['option_name'];
		if ( $this->refuse > 0 ) {
			--$this->refuse;
			return 0;
		}
		if ( ! array_key_exists( $name, $this->options ) || (string) $this->options[ $name ] !== (string) $where['option_value'] ) {
			return 0;
		}
		if ( 'delete' === $kind ) {
			unset( $this->options[ $name ] );
		} else {
			if ( (string) $this->options[ $name ] === (string) $value ) {
				return 0; // MySQL reports changed rows: an UPDATE that sets the same value affects none.
			}
			$this->options[ $name ] = $value;
		}
		return 1;
	}

	/**
	 * The fake database's INSERT IGNORE of the lock row: 1 when the row was created, 0 when one exists already.
	 *
	 * @internal Called by the fake $wpdb.
	 */
	public function insert_ignore( string $sql ): int {
		self::assertStringContainsString( 'INSERT IGNORE', $sql );
		self::assertStringContainsString( "'off'", $sql );
		$parts = explode( '|', $sql, 4 );
		$name  = $parts[2];
		$value = $parts[3];
		if ( $this->ignore > 0 ) {
			--$this->ignore;
			return 0;
		}
		if ( array_key_exists( $name, $this->options ) ) {
			return 0;
		}
		$this->options[ $name ] = $value;
		return 1;
	}

	public function test_a_free_lock_is_taken_for_five_minutes_and_released(): void {
		$lock   = new OptionLock( 'affibloom_upgrade_lock', 300 );
		$before = time();

		self::assertTrue( $lock->acquire() );
		self::assertGreaterThanOrEqual( $before + 300, (int) $this->options['affibloom_upgrade_lock'] );
		self::assertLessThanOrEqual( time() + 300, (int) $this->options['affibloom_upgrade_lock'] );

		$lock->release();
		self::assertArrayNotHasKey( 'affibloom_upgrade_lock', $this->options );
	}

	public function test_a_held_lock_is_refused(): void {
		$this->options['affibloom_upgrade_lock'] = time() + 120;

		self::assertFalse( ( new OptionLock( 'affibloom_upgrade_lock', 300 ) )->acquire() );
	}

	public function test_a_lock_older_than_five_minutes_is_cleared_and_taken(): void {
		$this->options['affibloom_upgrade_lock'] = time() - 1;

		self::assertTrue( ( new OptionLock( 'affibloom_upgrade_lock', 300 ) )->acquire() );
		self::assertGreaterThan( time(), (int) $this->options['affibloom_upgrade_lock'] );
	}

	public function test_a_missing_lock_is_not_held(): void {
		self::assertFalse( ( new OptionLock( 'affibloom_upgrade_lock', 300 ) )->is_held() );
	}

	public function test_a_lock_in_force_is_held_and_reading_changes_nothing(): void {
		$this->options['affibloom_upgrade_lock'] = time() + 120;
		$lock                                    = new OptionLock( 'affibloom_upgrade_lock', 300 );

		self::assertTrue( $lock->is_held() );
		self::assertArrayHasKey( 'affibloom_upgrade_lock', $this->options );
	}

	public function test_an_expired_lock_is_not_held(): void {
		$this->options['affibloom_upgrade_lock'] = time() - 1;

		self::assertFalse( ( new OptionLock( 'affibloom_upgrade_lock', 300 ) )->is_held() );
		self::assertArrayHasKey( 'affibloom_upgrade_lock', $this->options, 'is_held only reads.' );
	}

	public function test_a_release_never_removes_a_lock_another_run_now_holds(): void {
		$first = new OptionLock( 'affibloom_upgrade_lock', 300 );
		self::assertTrue( $first->acquire() );
		// The first run took too long: its lock expired and a second run took over.
		$this->options['affibloom_upgrade_lock'] = time() - 1;
		$second                                  = new OptionLock( 'affibloom_upgrade_lock', 300 );
		self::assertTrue( $second->acquire() );

		$first->release();

		self::assertArrayHasKey( 'affibloom_upgrade_lock', $this->options );
		self::assertTrue( $second->is_held() );
		$second->release();
		self::assertArrayNotHasKey( 'affibloom_upgrade_lock', $this->options );
	}

	public function test_a_lock_in_the_old_format_is_not_removed_by_a_release(): void {
		$this->options['affibloom_upgrade_lock'] = time() + 120;

		( new OptionLock( 'affibloom_upgrade_lock', 300 ) )->release();

		self::assertArrayHasKey( 'affibloom_upgrade_lock', $this->options );
	}

	public function test_renewing_pushes_the_expiry_out_while_the_lock_is_ours(): void {
		$lock = new OptionLock( 'affibloom_upgrade_lock', 300 );
		$lock->acquire();
		$this->options['affibloom_upgrade_lock'] = ( time() + 5 ) . '|' . explode( '|', (string) $this->options['affibloom_upgrade_lock'] )[1];

		self::assertTrue( $lock->renew() );
		self::assertGreaterThanOrEqual( time() + 299, (int) $this->options['affibloom_upgrade_lock'] );
	}

	public function test_renewing_fails_when_another_run_holds_the_lock(): void {
		$first = new OptionLock( 'affibloom_upgrade_lock', 300 );
		$first->acquire();
		$this->options['affibloom_upgrade_lock'] = time() - 1;
		( new OptionLock( 'affibloom_upgrade_lock', 300 ) )->acquire();

		self::assertFalse( $first->renew() );
	}

	public function test_renewing_without_having_taken_the_lock_fails(): void {
		self::assertFalse( ( new OptionLock( 'affibloom_upgrade_lock', 300 ) )->renew() );
	}

	public function test_a_takeover_that_loses_the_race_fails_and_leaves_the_rival_lock(): void {
		$this->options['affibloom_upgrade_lock'] = time() - 1;
		$this->refuse                            = 1;
		$lock                                    = new OptionLock( 'affibloom_upgrade_lock', 300 );

		self::assertFalse( $lock->acquire() );
		self::assertSame( time() - 1, (int) $this->options['affibloom_upgrade_lock'] );
		self::assertFalse( $lock->renew(), 'A failed taker holds nothing.' );
	}

	public function test_two_takers_of_one_expired_lock_cannot_both_win(): void {
		$stale                                   = (string) ( time() - 5 );
		$this->options['affibloom_upgrade_lock'] = $stale;
		$a                                       = new OptionLock( 'affibloom_upgrade_lock', 300 );
		$b                                       = new OptionLock( 'affibloom_upgrade_lock', 300 );

		self::assertTrue( $a->acquire() );
		self::assertFalse( $b->acquire(), 'B sees A\'s live lock.' );
		self::assertTrue( $a->renew() );
	}

	public function test_renewing_an_expired_lock_of_ours_fails_and_changes_nothing(): void {
		$lock = new OptionLock( 'affibloom_upgrade_lock', 300 );
		$lock->acquire();
		$token                                   = explode( '|', (string) $this->options['affibloom_upgrade_lock'] )[1];
		$expired                                 = ( time() - 1 ) . '|' . $token;
		$this->options['affibloom_upgrade_lock'] = $expired;

		self::assertFalse( $lock->renew() );
		self::assertSame( $expired, $this->options['affibloom_upgrade_lock'] );
	}

	public function test_a_release_after_expiry_does_nothing(): void {
		$lock = new OptionLock( 'affibloom_upgrade_lock', 300 );
		$lock->acquire();
		$token                                   = explode( '|', (string) $this->options['affibloom_upgrade_lock'] )[1];
		$expired                                 = ( time() - 1 ) . '|' . $token;
		$this->options['affibloom_upgrade_lock'] = $expired;

		$lock->release();

		self::assertSame( $expired, $this->options['affibloom_upgrade_lock'] );
	}

	public function test_a_lock_in_the_old_integer_format_can_be_taken_over_once_expired(): void {
		$this->options['affibloom_upgrade_lock'] = time() - 10;

		self::assertTrue( ( new OptionLock( 'affibloom_upgrade_lock', 300 ) )->acquire() );
		self::assertStringContainsString( '|', (string) $this->options['affibloom_upgrade_lock'] );
	}

	public function test_a_missing_lock_row_that_a_rival_inserts_first_is_not_taken(): void {
		$this->ignore = 2; // Both INSERT IGNOREs affect no row: another request's row was there first.

		self::assertFalse( ( new OptionLock( 'affibloom_upgrade_lock', 300 ) )->acquire() );
		self::assertArrayNotHasKey( 'affibloom_upgrade_lock', $this->options );
	}

	public function test_renewing_in_the_same_second_as_the_take_still_succeeds(): void {
		$lock = new OptionLock( 'affibloom_upgrade_lock', 300 );
		self::assertTrue( $lock->acquire() );
		$stored = $this->options['affibloom_upgrade_lock'];

		self::assertTrue( $lock->renew() );
		self::assertTrue( $lock->renew() );
		self::assertSame( $stored, $this->options['affibloom_upgrade_lock'] );
	}

	public function test_a_run_that_renews_in_the_second_it_took_the_lock_still_makes_its_links(): void {
		$detected = new InMemoryDetectedLinks();
		$settings = new InMemorySettingsRepository();
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );
		$service  = new ProductService( new InMemoryProductRepository(), $resolver, $settings, new ProductInput( $links ), $links, InMemoryAmazonProducts::without_amazon() );
		$detector = new AffiliateDetector( NetworkRegistry::from_array( require dirname( __DIR__, 4 ) . '/resources/networks.php' ), $detected, $service );
		foreach ( array( 'jR4ZQP', 'QYX4zz' ) as $i => $code ) {
			$detected->rows[ $i + 1 ] = array(
				'url'     => 'https://mizunousa.sjv.io/' . $code,
				'network' => 'x',
				'product' => 0,
			);
		}

		$answer = ( new AutoDetectRun( $detector, new OptionLock( 'affibloom_auto_detect_lock', 300 ), $settings ) )->run();

		self::assertSame( 2, $answer['created'] );
	}
}
