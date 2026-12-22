<?php
namespace Affibloom\Tests\Unit\Interface\Admin;

use Affibloom\Application\Amazon\BannerDismissals;
use Affibloom\Application\LinkHealth\LinkIssueQuery;
use Affibloom\Interface\Admin\BrokenLinksNotice;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * The broken links notice on WordPress's Dashboard: dismissible, remembered per person while the count stays, and its
 * link escaped.
 */
final class BrokenLinksNoticeTest extends TestCase {

	private int $broken = 3;

	private BannerDismissals $dismissals;

	/** @var list<string> */
	private array $scripts = array();

	protected function setUp(): void {
		parent::setUp();
		$this->broken     = 3;
		$this->scripts    = array();
		$this->dismissals = new class() implements BannerDismissals {
			/** @var array<int, string> */
			public array $stored = array();

			public function get( int $user ): string {
				return $this->stored[ $user ] ?? '';
			}

			public function set( int $user, string $fingerprint ): void {
				$this->stored[ $user ] = $fingerprint;
			}
		};
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'dashboard' ) );
		Functions\when( 'get_transient' )->alias( fn(): array => array( 'broken' => $this->broken ) );
		Functions\when( 'add_query_arg' )->justReturn( 'https://site.test/wp-admin/admin.php?page=affibloom' );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'number_format_i18n' )->alias( static fn( $number ): string => (string) $number );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'wp_enqueue_script' )->alias(
			function ( string $handle ): void {
				$this->scripts[] = $handle;
			}
		);
	}

	private function notice(): BrokenLinksNotice {
		// The transient answers the count, so the query is never asked.
		$alerts = ( new \ReflectionClass( LinkIssueQuery::class ) )->newInstanceWithoutConstructor();

		return new BrokenLinksNotice( $alerts, $this->dismissals, 'https://site.test/p/', '1.0' );
	}

	private function printed(): string {
		ob_start();
		$this->notice()->dashboard_notice();

		return (string) ob_get_clean();
	}

	public function test_the_dashboard_notice_is_dismissible_and_brings_its_script(): void {
		$this->assertStringContainsString( 'notice notice-warning is-dismissible" data-affibloom-broken-links', $this->printed() );
		$this->assertStringContainsString( '<a href="https://site.test/wp-admin/admin.php?page=affibloom">', $this->printed() );

		$this->notice()->enqueue( 'post.php' );
		$this->assertSame( array(), $this->scripts );
		$this->notice()->enqueue( 'index.php' );
		$this->assertSame( array( BrokenLinksNotice::SCRIPT ), $this->scripts );
	}

	public function test_a_dismissal_holds_until_the_count_changes(): void {
		$this->assertSame( 204, $this->notice()->dismiss()->get_status() );

		$this->assertSame( '', $this->printed() );
		$this->notice()->enqueue( 'index.php' );
		$this->assertSame( array(), $this->scripts );
		// Affibloom's own pages still list it.
		$this->assertCount( 1, $this->notice()->notices( 'affibloom' ) );

		$this->broken = 4;
		$this->assertStringContainsString( 'is-dismissible', $this->printed() );
	}
}
