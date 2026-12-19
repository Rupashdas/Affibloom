<?php
namespace Affibloom\Tests\Unit\Application\Shell;

use Affibloom\Application\Jobs\BackgroundTaskStatus;
use Affibloom\Application\Jobs\QueuedEvents;
use Affibloom\Application\Schema\Schema;
use Affibloom\Application\Shell\SetupFlag;
use Affibloom\Application\Shell\SetupState;
use Affibloom\Application\Shell\SystemStatus;
use Affibloom\Application\Shell\TourState;
use Affibloom\Application\Shell\UpdateSource;
use Affibloom\Application\Upgrade\Migrations;
use Affibloom\Tests\Unit\Fakes\RecordingLock;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG2: what get-system-status reports, from fakes of each port.
 */
final class SystemStatusTest extends TestCase {

	public static function status( string $php, string $setup = '', bool $update = true, string $wp = '7.1.4' ): SystemStatus {
		$schema     = new class() implements Schema {
			public function recreate(): array {
				return array();
			}
			public function exists(): array {
				return array(
					'affibloom_clicks'   => true,
					'affibloom_variants' => false,
				);
			}
		};
		$migrations = new class() implements Migrations {
			public function pending(): bool {
				return true;
			}
			public function run(): array {
				return array();
			}
		};
		$updates    = new class( $update ) implements UpdateSource {
			public function __construct( private bool $update ) {}
			public function available(): bool {
				return $this->update;
			}
			public function update_url(): string {
				return '';
			}
		};
		$flag       = new class( $setup ) implements SetupFlag {
			public function __construct( private string $state ) {}
			public function get(): string {
				return $this->state;
			}
			public function set( string $state ): void {}
		};
		$tour       = new class() implements TourState {
			public function done(): bool {
				return true;
			}
			public function finish(): void {}
		};

		return new SystemStatus(
			array(
				'version' => '1.0.13',
				'php'     => $php,
				'wp'      => $wp,
			),
			$schema,
			$migrations,
			$updates,
			new SetupState( $flag ),
			$tour,
			static fn(): bool => false,
			new BackgroundTaskStatus(
				new class() implements QueuedEvents {
					public function queued( string $hook ): array {
						return 'affibloom_genius_cleanup' === $hook ? array( array( 30 ) ) : array();
					}
				},
				'affibloom_genius_cleanup',
				'affibloom_auto_detect',
				new RecordingLock(),
				array(
					'link_index' => static fn(): array => array(
						'running' => true,
						'pending' => 40,
					),
				)
			),
			static fn(): int => 7000,
			static fn(): array => array(
				'dismissed' => false,
				'showing'   => true,
			)
		);
	}

	public function test_read_reports_each_source(): void {
		$read = self::status( '8.3.1', '' )->read();

		$this->assertSame( '1.0.13', $read['version'] );
		$this->assertSame( '8.3.1', $read['php_version'] );
		$this->assertSame( '7.1.4', $read['wp_version'] );
		$this->assertTrue( $read['requirements_met'] );
		$this->assertFalse( $read['wp_cron_works'] );
		$this->assertTrue( $read['upgrade_pending'] );
		$this->assertTrue( $read['update_available'] );
		$this->assertSame(
			array(
				array(
					'name'   => 'affibloom_clicks',
					'exists' => true,
				),
				array(
					'name'   => 'affibloom_variants',
					'exists' => false,
				),
			),
			$read['tables']
		);
		$this->assertSame( '', $read['setup'] );
		$this->assertTrue( $read['tour_done'] );
		$this->assertArrayNotHasKey( 'mcp_adapter_active', $read );
	}

	public function test_read_reports_the_queues_the_quota_and_the_sitestripe_notice(): void {
		$read = self::status( '8.3.1' )->read();

		$this->assertSame(
			array(
				array(
					'name'    => 'link_index',
					'state'   => 'running',
					'pending' => 40,
				),
				array(
					'name'  => 'geni_us_cleanup',
					'state' => 'waiting',
				),
				array(
					'name'  => 'auto_detect',
					'state' => 'idle',
				),
			),
			$read['queues']
		);
		$this->assertSame( 7000, $read['quota_left_today'] );
		$this->assertSame(
			array(
				'dismissed' => false,
				'showing'   => true,
			),
			$read['sitestripe_notice']
		);
	}

	public function test_old_php_fails_the_requirements(): void {
		$this->assertFalse( self::status( '8.2.0' )->read()['requirements_met'] );
		$this->assertSame( 'done', self::status( '8.3.0', 'done' )->read()['setup'] );
	}

	/**
	 * @return array<string, array{string, string, bool}>
	 */
	public static function boundaries(): array {
		return array(
			'exact minimums'         => array( '8.3.0', '7.1', true ),
			'a patch of the minimum' => array( '8.3.0', '7.1.4', true ),
			'newer'                  => array( '8.4.1', '7.2.0', true ),
			'wp one major short'     => array( '8.3.0', '7.0.9', false ),
			'php one minor short'    => array( '8.2.99', '7.1.4', false ),
			'both short'             => array( '8.2.99', '7.0.9', false ),
			'wp beta of next minor'  => array( '8.3.0', '7.2-beta1', true ),
			'wp beta of the minimum' => array( '8.3.0', '7.1-beta1', false ),
			'wp rc of the minimum'   => array( '8.3.0', '7.1-RC1', false ),
			'php distro suffix'      => array( '8.3.6-1ubuntu1', '7.1.4', true ),
		);
	}

	/**
	 * @dataProvider boundaries
	 *
	 * @param string $php PHP's version.
	 * @param string $wp  WordPress's version.
	 * @param bool   $met Whether the requirements are met.
	 */
	public function test_requirements_at_the_boundaries( string $php, string $wp, bool $met ): void {
		$this->assertSame( $met, self::status( $php, '', true, $wp )->read()['requirements_met'] );
	}

	/**
	 * The minimums are affibloom.php's: its header and its start-up gate. Raising one without the other fails here.
	 */
	public function test_the_minimums_are_the_plugin_headers(): void {
		$plugin = (string) file_get_contents( __DIR__ . '/../../../../affibloom.php' );

		self::assertMatchesRegularExpression( '/^ \* Requires PHP:\s+' . preg_quote( SystemStatus::MIN_PHP, '/' ) . '$/m', $plugin );
		self::assertMatchesRegularExpression( '/^ \* Requires at least:\s+' . preg_quote( SystemStatus::MIN_WP, '/' ) . '$/m', $plugin );
		self::assertStringContainsString( "version_compare( PHP_VERSION, '" . SystemStatus::MIN_PHP . "', '<' )", $plugin );
		self::assertStringContainsString( "version_compare( get_bloginfo( 'version' ), '" . SystemStatus::MIN_WP . "', '<' )", $plugin );
	}
}
