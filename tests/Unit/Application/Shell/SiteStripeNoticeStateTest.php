<?php
namespace Affibloom\Tests\Unit\Application\Shell;

use Affibloom\Application\Shell\SiteStripeNotice;
use Affibloom\Interface\Admin\SiteStripeNotice as AdminNotice;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG52: the SiteStripe notice's state, now in the Application layer: one option, read and written here by the
 * admin notice, the × route, the Extension API, get-system-status and dismiss-notice alike.
 */
final class SiteStripeNoticeStateTest extends TestCase {

	/** @var array<string, mixed> */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();
		$this->options = array();
		Functions\when( 'get_option' )->alias( fn( string $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;

				return true;
			}
		);
	}

	public function test_it_is_not_dismissed_until_someone_dismisses_it(): void {
		self::assertFalse( ( new SiteStripeNotice() )->dismissed() );

		( new SiteStripeNotice() )->dismiss();

		self::assertTrue( ( new SiteStripeNotice() )->dismissed() );
		self::assertSame( array( 'affibloom_sitestripe_notice' => '0' ), $this->options );
	}

	public function test_a_repeat_stores_the_same_value(): void {
		( new SiteStripeNotice() )->dismiss();
		( new SiteStripeNotice() )->dismiss();

		self::assertSame( array( 'affibloom_sitestripe_notice' => '0' ), $this->options );
	}

	public function test_the_admin_notice_reads_and_writes_the_same_state(): void {
		AdminNotice::dismiss();
		self::assertTrue( ( new SiteStripeNotice() )->dismissed() );
		self::assertSame( SiteStripeNotice::OPTION, AdminNotice::OPTION );

		$this->options = array();
		( new SiteStripeNotice() )->dismiss();
		self::assertTrue( AdminNotice::dismissed() );
	}
}
