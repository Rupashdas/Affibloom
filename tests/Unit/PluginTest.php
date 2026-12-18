<?php
namespace Affibloom\Tests\Unit;

use Affibloom\Plugin;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

final class PluginTest extends TestCase {

	/** The plugin's own file: Plugin reads resources/ and assets/ from the directory holding it. */
	private const FILE = __DIR__ . '/../../affibloom.php';

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'plugin_dir_url' )->justReturn( 'https://example.test/wp-content/plugins/affibloom/' );
		// The update notice's source names the plugin as WordPress does (Task ON2).
		Functions\when( 'plugin_basename' )->justReturn( 'affibloom/affibloom.php' );
		// The link index's classifier tells the site's own links by its address (Task 35A).
		Functions\when( 'site_url' )->justReturn( 'https://example.test' );
		// The link index notice links to the Link Index card (Task ON4).
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
	}

	/** Task ON2: other plugins' notices leave Affibloom's pages late in admin_head. */
	public function test_boot_hides_other_plugins_notices_on_affibloom_pages(): void {
		Plugin::boot( self::FILE );

		self::assertSame( 99999, has_action( 'admin_head', 'Affibloom\Interface\Admin\ForeignNotices->remove()' ) );
	}

	/** Task LM1: helper plugins get the extension API on plugins_loaded. */
	public function test_boot_hands_helpers_the_extension_api_on_plugins_loaded(): void {
		Plugin::boot( self::FILE );

		self::assertNotFalse( has_action( 'plugins_loaded', 'Affibloom\Extension\ReadyAction->fire()' ) );
	}

	public function test_boot_registers_the_admin_menu_and_its_assets(): void {
		Plugin::boot( self::FILE );

		self::assertNotFalse( has_action( 'admin_menu', 'Affibloom\Interface\Admin\AdminMenu->add_pages()' ) );
		self::assertNotFalse( has_action( 'admin_enqueue_scripts', 'Affibloom\Interface\Admin\AdminAssets->enqueue()' ) );
		self::assertNotFalse( has_action( 'admin_head', 'Affibloom\Interface\Admin\AdminMenu->hide_detail_pages()' ) );
	}

	public function test_boot_runs_the_upgrade_on_admin_pages_and_watches_the_version_on_init(): void {
		Plugin::boot( self::FILE );

		self::assertSame( 10, has_action( 'admin_init', 'Affibloom\Interface\UpgradeHooks->upgrade()' ) );
		self::assertSame( 20, has_action( 'init', 'Affibloom\Interface\UpgradeHooks->watch_version()' ) );
	}

	/**
	 * The product page is a submenu page, so WordPress checks the capability and the Dashboard stays highlighted; it
	 * is taken out of the menu after admin_menu, as Lasso's link details page is never listed. Its guard runs on the
	 * page's load hook, before any output, so a missing product can still be redirected. A group's page (Task G1) is
	 * handled the same way, and so is a field's (Task FL2). The lists are listed in Lasso's order, Fields included
	 * (Task ON1, F38 R11).
	 */
	public function test_the_product_page_and_the_logs_page_are_registered_hidden(): void {
		Functions\when( '__' )->returnArg();
		Functions\when( 'add_menu_page' )->justReturn( 'toplevel_page_affibloom' );
		$slugs = array();
		Functions\expect( 'add_submenu_page' )
			->times( 13 )
			->andReturnUsing(
				static function ( string $parent, string $title, string $menu, string $cap, string $slug ) use ( &$slugs ): string {
					$slugs[] = $slug;
					return 'affibloom_page_' . $slug;
				}
			);
		Functions\expect( 'remove_submenu_page' )->once()->with( 'affibloom', 'affibloom-product' );
		Functions\expect( 'remove_submenu_page' )->once()->with( 'affibloom', 'affibloom-group' );
		Functions\expect( 'remove_submenu_page' )->once()->with( 'affibloom', 'affibloom-field' );
		Functions\expect( 'remove_submenu_page' )->once()->with( 'affibloom', 'affibloom-table' );
		Functions\expect( 'remove_submenu_page' )->once()->with( 'affibloom', 'affibloom-logs' );
		Functions\expect( 'remove_submenu_page' )->once()->with( 'affibloom', 'affibloom-db-status' );
		Functions\expect( 'remove_submenu_page' )->once()->with( 'affibloom', 'affibloom-setup' );
		// Brain Monkey records hooks without running them: run these two callbacks as WordPress would.
		$run = static function ( callable $callback ): void {
			$callback();
		};
		Actions\expectAdded( 'admin_menu' )->whenHappen( $run );
		Actions\expectAdded( 'admin_head' )->whenHappen( $run );

		Plugin::boot( self::FILE );

		self::assertSame(
			array( 'affibloom', 'affibloom-opportunities', 'affibloom-tables', 'affibloom-groups', 'affibloom-fields', 'affibloom-settings', 'affibloom-product', 'affibloom-group', 'affibloom-field', 'affibloom-table', 'affibloom-logs', 'affibloom-setup', 'affibloom-db-status' ),
			$slugs
		);
		self::assertNotFalse( has_action( 'load-affibloom_page_affibloom-product', 'Affibloom\Interface\Admin\ProductScreen->guard()' ) );
		self::assertNotFalse( has_action( 'load-affibloom_page_affibloom-group', 'Affibloom\Interface\Admin\GroupScreen->guard()' ) );
		self::assertNotFalse( has_action( 'load-affibloom_page_affibloom-field', 'Affibloom\Interface\Admin\FieldScreen->guard()' ) );
	}

	/**
	 * Phase A, Task AG3: an agent call from nobody (no user logged in) is logged as "unknown", not with a blank name.
	 *
	 * @dataProvider agent_log_users
	 */
	public function test_the_agent_log_names_the_current_user_or_unknown( bool|string $login, string $expected ): void {
		$dir = sys_get_temp_dir() . '/affibloom-plugin-agent-log-' . uniqid();
		Functions\when( 'get_option' )->justReturn( '' );
		Functions\when( 'wp_upload_dir' )->justReturn( array( 'basedir' => $dir ) );
		Functions\when( 'wp_get_current_user' )->justReturn( (object) array( 'user_login' => $login ) );
		Functions\when( '__' )->returnArg();
		$execute = null;
		Functions\when( 'wp_register_ability' )->alias(
			static function ( string $name, array $args ) use ( &$execute ): void {
				if ( 'affibloom/get-system-status' === $name ) {
					$execute = $args['execute_callback'];
				}
			}
		);
		Actions\expectAdded( 'wp_abilities_api_init' )->whenHappen(
			static function ( callable $callback ): void {
				$callback();
			}
		);

		Plugin::boot( self::FILE );

		self::assertNotNull( $execute );
		$execute( array() ); // The call fails (WordPress is not loaded here), and the failure is logged with the user's name.
		$files = (array) glob( $dir . '/affibloom-logs/*_agent.log.php' );
		self::assertCount( 1, $files );
		self::assertStringContainsString( '] ' . $expected . ' affibloom/get-system-status error', (string) file_get_contents( (string) $files[0] ) );

		foreach ( (array) glob( $dir . '/affibloom-logs/{,.}*', GLOB_BRACE ) as $file ) {
			if ( is_file( (string) $file ) ) {
				unlink( (string) $file );
			}
		}
		rmdir( $dir . '/affibloom-logs' );
		rmdir( $dir );
	}

	/**
	 * Phase A, Task AG1: Plugin lists the definition classes by hand, so a definition added under Definitions/ and left
	 * out of Plugin would be checked by the coverage manifest yet never offered to agents.
	 */
	public function test_every_ability_definition_class_is_registered_by_the_plugin(): void {
		Functions\when( '__' )->returnArg();
		$registered = array();
		Functions\when( 'wp_register_ability' )->alias(
			static function ( string $name ) use ( &$registered ): void {
				$registered[] = $name;
			}
		);
		Actions\expectAdded( 'wp_abilities_api_init' )->whenHappen(
			static function ( callable $callback ): void {
				$callback();
			}
		);

		Plugin::boot( self::FILE );

		$found = array();
		foreach ( glob( __DIR__ . '/../../src/Interface/Abilities/Definitions/*.php' ) ?: array() as $file ) {
			$class      = new \ReflectionClass( 'Affibloom\\Interface\\Abilities\\Definitions\\' . basename( $file, '.php' ) );
			$arguments  = array_map(
				static fn(): \Closure => static fn() => throw new \LogicException( 'not in this test' ),
				$class->getConstructor()?->getParameters() ?? array()
			);
			$definition = $class->newInstanceArgs( $arguments );
			foreach ( $definition->abilities() as $ability ) {
				$found[] = $ability->name;
			}
		}
		sort( $found );
		sort( $registered );

		self::assertNotSame( array(), $found );
		self::assertSame( $found, $registered, 'Plugin must list every class in src/Interface/Abilities/Definitions/' );
	}

	/**
	 * Phase A, Task AG9: the preview-product ability reads, so the use cases it draws from must resolve links over a
	 * fetcher that never fetches; the REST routes and the admin keep the real one.
	 */
	public function test_the_ability_preview_never_reaches_a_fetching_page_fetcher(): void {
		$plugin = ( new \ReflectionClass( Plugin::class ) )->newInstanceWithoutConstructor();
		( new \ReflectionProperty( Plugin::class, 'file' ) )->setValue( $plugin, self::FILE );

		$fetcher = static function ( object $service ): object {
			$rules    = ( new \ReflectionProperty( $service, 'rules' ) )->getValue( $service );
			$resolver = ( new \ReflectionProperty( $rules, 'links' ) )->getValue( $rules );

			return ( new \ReflectionProperty( $resolver, 'pages' ) )->getValue( $resolver );
		};
		$call    = static fn( string $method ): object => ( new \ReflectionMethod( Plugin::class, $method ) )->invoke( $plugin );

		self::assertInstanceOf( \Affibloom\Application\Products\OfflinePages::class, $fetcher( $call( 'offline_product_service' ) ) );
		self::assertInstanceOf( \Affibloom\Infrastructure\Http\WpPageFetcher::class, $fetcher( $call( 'product_service' ) ) );
	}

	/**
	 * @return array<string, array{0: bool|string, 1: string}>
	 */
	public static function agent_log_users(): array {
		return array(
			'logged in'                   => array( 'editor', 'editor' ),
			'logged out, empty login'     => array( '', 'unknown' ),
			'logged out, WordPress value' => array( false, 'unknown' ),
		);
	}
}
