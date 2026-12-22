<?php
namespace Affibloom\Tests\Unit\Interface\Admin;

use Affibloom\Application\Settings\SettingsService;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Application\Shell\TableSetup;
use Affibloom\Infrastructure\Schema\AffibloomTables;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Admin\DbStatusScreen;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * The DB Status screen (Task TL4), characterized before Task AG51 moved its loop into TableSetup: its nonce-checked button
 * creates or brings up to date every Affibloom table and lists each with what happened ("Table already exists.", dbDelta's lines, or
 * the reason a table could not be made). The view it hands the template must not change.
 */
final class DbStatusScreenTest extends TestCase {

	private string $dir = '';

	private bool $bad_nonce = false;

	/** @var list<string> The nonce actions checked. */
	private array $checked = array();

	/** @var mixed */
	private $saved_wpdb;

	/** @var array<string, list<string>> What dbDelta answers for a table, by its full name. */
	private array $delta = array();

	/** @var list<string> The tables that do not exist in the fake database even after dbDelta. */
	private array $missing = array();

	/** @var list<string> The CREATE TABLE statements dbDelta was given. */
	public array $created = array();

	protected function setUp(): void {
		parent::setUp();
		$this->saved_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->delta      = array();
		$this->missing    = array();
		$this->created    = array();
		$this->dir        = sys_get_temp_dir() . '/affibloom-dbstatus-' . uniqid();
		mkdir( $this->dir . '/admin', 0777, true );
		file_put_contents( $this->dir . '/admin/db-status.php', '<?php $GLOBALS["affibloom_db_status_view"] = $view;' );
		unset( $GLOBALS['affibloom_db_status_view'] );
		Functions\when( '__' )->returnArg();
		Functions\when( 'dbDelta' )->alias(
			function ( string $sql ): array {
				$this->created[] = $sql;
				preg_match( '/CREATE TABLE (\S+) \(/', $sql, $match );

				return $this->delta[ $match[1] ] ?? array();
			}
		);
		$GLOBALS['wpdb'] = $this->wpdb();
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->bad_nonce = false;
		$this->checked   = array();
		Functions\when( 'check_admin_referer' )->alias(
			function ( string $action ): void {
				$this->checked[] = $action;
				if ( $this->bad_nonce ) {
					throw new \DomainException( 'bad nonce' );
				}
			}
		);
		$_POST[ DbStatusScreen::ACTION ] = '1';
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->saved_wpdb;
		unset( $_POST[ DbStatusScreen::ACTION ] );
		unset( $GLOBALS['affibloom_db_status_view'] );
		@unlink( $this->dir . '/admin/db-status.php' );
		@rmdir( $this->dir . '/admin' );
		@rmdir( $this->dir );
		parent::tearDown();
	}

	private function wpdb(): object {
		return new class( $this ) {
			public string $prefix     = 'wp_';
			public string $posts      = 'wp_posts';
			public string $last_error = 'Disk full';
			public function __construct( private DbStatusScreenTest $test ) {}
			public function esc_like( string $text ): string {
				return addcslashes( $text, '_%\\' );
			}
			public function prepare( string $query, string ...$args ): string {
				foreach ( $args as $arg ) {
					$query = (string) preg_replace( '/%s/', "'" . str_replace( '\\', '', $arg ) . "'", $query, 1 );
				}

				return $query;
			}
			public function get_var( string $query ): ?string {
				if ( str_contains( $query, 'TABLE_COLLATION' ) ) {
					return 'utf8mb4_unicode_520_ci';
				}
				preg_match( "/SHOW TABLES LIKE '(.*)'/", $query, $match );

				return in_array( $match[1], $this->test->missing(), true ) ? null : $match[1];
			}
		};
	}

	/** @return list<string> */
	public function missing(): array {
		return $this->missing;
	}

	/** @return array{tabs: list<string>, rows: list<array{name: string, output: list<string>}>} */
	private function view(): array {
		$settings = new SettingsService( new InMemorySettingsRepository() );
		$navigation = new AdminNavigation();
		$template   = new Template( $this->dir, $navigation, new NoticeBoard( array(), static function (): void {} ) );

		( new DbStatusScreen( $template, $settings, new TableSetup( new AffibloomTables() ) ) )->render();

		return $GLOBALS['affibloom_db_status_view'];
	}

	/** @return list<string> Every table's full name, in the order the screen lists them. */
	private static function names(): array {
		return array_map( static fn( $table ): string => 'wp_' . $table->name(), AffibloomTables::all() );
	}

	public function test_opening_the_page_repairs_nothing(): void {
		unset( $_POST[ DbStatusScreen::ACTION ] );

		$this->assertSame( array(), $this->view()['rows'] );
		$this->assertSame( array(), $this->checked );
		$this->assertSame( array(), $this->created );
	}

	public function test_the_button_is_checked_by_its_nonce_before_anything_runs(): void {
		$this->bad_nonce = true;

		try {
			$this->view();
			$this->fail( 'A bad nonce stops the page' );
		} catch ( \DomainException ) {
			$this->assertSame( array( DbStatusScreen::ACTION ), $this->checked );
			$this->assertSame( array(), $this->created );
		}
	}

	public function test_every_table_is_listed_in_order_with_the_site_prefix_and_the_settings_tabs(): void {
		$view = $this->view();

		$this->assertCount( 7, $view['rows'] );
		$this->assertSame( self::names(), array_column( $view['rows'], 'name' ) );
		$this->assertSame( ( new SettingsService( new InMemorySettingsRepository() ) )->tabs(), $view['tabs'] );
		$this->assertCount( 7, $this->created, 'dbDelta ran once for each table' );
	}

	public function test_a_table_that_needed_nothing_says_it_already_exists(): void {
		foreach ( $this->view()['rows'] as $row ) {
			$this->assertSame( array( 'Table already exists.' ), $row['output'], $row['name'] );
		}
	}

	public function test_a_table_dbdelta_changed_lists_dbdeltas_lines(): void {
		$names                 = self::names();
		$this->delta[ $names[3] ] = array(
			$names[3]  => 'Created table ' . $names[3],
			'new_col' => 'Added column ' . $names[3] . '.price',
		);

		$rows = $this->view()['rows'];

		$this->assertSame( array( 'Created table ' . $names[3], 'Added column ' . $names[3] . '.price' ), $rows[3]['output'] );
		$this->assertSame( array( 'Table already exists.' ), $rows[2]['output'] );
		$this->assertSame( array( 'Table already exists.' ), $rows[4]['output'] );
	}

	public function test_a_table_that_could_not_be_made_says_why_and_the_rest_are_still_listed(): void {
		$names         = self::names();
		$this->missing = array( $names[1] );

		$rows = $this->view()['rows'];

		$this->assertCount( 7, $rows );
		$this->assertSame( array( 'The table ' . $names[1] . ' could not be created: Disk full' ), $rows[1]['output'] );
		$this->assertSame( array( 'Table already exists.' ), $rows[0]['output'] );
		$this->assertSame( array( 'Table already exists.' ), $rows[6]['output'] );
	}
}
