<?php
namespace Affibloom\Tests\Unit\Interface\Admin;

use Affibloom\Application\Shell\SetupFlag;
use Affibloom\Application\Shell\SetupState;
use Affibloom\Interface\Admin\SetupRedirect;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * F38 N1, D13 (Task ON6), deviation 153: a site whose migrator says no to the wizard never gets it, not even after the
 * migrator is deactivated (staging 2026-11-30, second run: the next Affibloom page opened the wizard, whose steps
 * would overwrite the migrated settings).
 */
final class SetupRedirectTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$_GET['page'] = 'affibloom-logs';
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( true );
		// AdminMenu::requested_page() reads the page through AdminRequest, which answers on admin requests only.
		Functions\when( 'is_admin' )->justReturn( true );
	}

	protected function tearDown(): void {
		unset( $_GET['page'] );
		parent::tearDown();
	}

	public function test_a_first_visit_the_migrator_declines_is_used_up_so_no_later_visit_opens_the_wizard(): void {
		$flag     = new class() implements SetupFlag {
			public string $state = SetupState::PENDING;
			public function get(): string {
				return $this->state;
			}
			public function set( string $state ): void {
				$this->state = $state;
			}
		};
		$redirect = new SetupRedirect( new SetupState( $flag ) );
		Filters\expectApplied( 'affibloom_setup_wanted' )->once()->andReturn( false );
		Functions\expect( 'wp_safe_redirect' )->never();

		$redirect->maybe_open();
		self::assertSame( SetupState::SHOWN, $flag->state );

		// The migrator deactivated: nothing says no any more, and still nothing opens.
		$redirect->maybe_open();
		self::assertSame( SetupState::SHOWN, $flag->state );
	}
}
