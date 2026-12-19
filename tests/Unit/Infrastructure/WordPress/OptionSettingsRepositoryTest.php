<?php
namespace Affibloom\Tests\Unit\Infrastructure\WordPress;

use Affibloom\Domain\Settings\Settings;
use Affibloom\Infrastructure\WordPress\OptionSettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Decision B4 reversed and deviation 168 (2026-11-25; schema steps 13 and 14): the removed settings are no settings, and
 * the cleanup takes their stored values out of `affibloom_settings`.
 */
final class OptionSettingsRepositoryTest extends TestCase {

	public function test_the_cleanup_removes_the_three_keys_and_keeps_the_rest(): void {
		$stored = array(
			'tracking_id'                    => 'vbvault-20',
			'commission_upgrades'            => true,
			'mobile_deep_linking'            => false,
			'international_click'            => true,
			'shorten_amazon_links'           => false,
			'performance_mode'               => 'balanced',
			'show_disclosure_list'           => true,
			'force_change_from_link_details' => true,
			'cpu_threshold'                  => 80,
		);
		Functions\when( 'get_option' )->justReturn( $stored );
		$written = null;
		Functions\expect( 'update_option' )->once()->andReturnUsing(
			static function ( string $option, array $value, bool $autoload ) use ( &$written ): bool {
				self::assertSame( OptionSettingsRepository::OPTION, $option );
				self::assertTrue( $autoload );
				$written = $value;
				return true;
			}
		);

		OptionSettingsRepository::remove_retired();

		self::assertSame(
			array(
				'tracking_id'          => 'vbvault-20',
				'shorten_amazon_links' => false,
				'cpu_threshold'        => 80,
			),
			$written
		);
	}

	public function test_the_cleanup_writes_nothing_when_no_key_is_stored(): void {
		Functions\when( 'get_option' )->justReturn( array( 'tracking_id' => 'vbvault-20' ) );
		Functions\expect( 'update_option' )->never();

		OptionSettingsRepository::remove_retired();
		self::assertTrue( true );
	}

	/**
	 * Schema step 15 (1.1.1): a stored Custom CSS joins the site's own Additional CSS, after what is there, and leaves the
	 * option; the other settings stay.
	 */
	public function test_a_stored_custom_css_moves_to_the_sites_additional_css(): void {
		$written = null;
		Functions\when( 'get_option' )->justReturn( array( 'tracking_id' => 'vbvault-20', 'custom_css' => '.affibloom-box > a { color: red; }' ) );
		Functions\when( 'wp_get_custom_css' )->justReturn( 'body { margin: 0; }' );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\expect( 'kses_remove_filters' )->once();
		Functions\expect( 'kses_init' )->once();
		Functions\expect( 'wp_update_custom_css_post' )->once()->with( "body { margin: 0; }\n\n/* Moved from Affibloom's Custom CSS setting. */\n.affibloom-box > a { color: red; }" )->andReturn( new \stdClass() );
		Functions\when( 'update_option' )->alias(
			static function ( string $option, array $value ) use ( &$written ): bool {
				$written = $value;
				return true;
			}
		);

		OptionSettingsRepository::move_custom_css();

		self::assertSame( array( 'tracking_id' => 'vbvault-20' ), $written );
	}

	/**
	 * @dataProvider nothing_to_move
	 *
	 * @param array<string, mixed> $stored What is stored.
	 * @param string               $site   The site's Additional CSS.
	 * @param int                  $writes How often the option is written.
	 */
	public function test_no_css_to_move_leaves_the_additional_css_alone( array $stored, string $site, int $writes ): void {
		Functions\when( 'get_option' )->justReturn( $stored );
		Functions\when( 'wp_get_custom_css' )->justReturn( $site );
		Functions\expect( 'wp_update_custom_css_post' )->never();
		Functions\expect( 'update_option' )->times( $writes )->andReturn( true );

		OptionSettingsRepository::move_custom_css();
		self::assertTrue( true );
	}

	/** @return array<string, array{array<string, mixed>, string, int}> */
	public static function nothing_to_move(): array {
		return array(
			'no such key'   => array( array( 'tracking_id' => 'a-20' ), '', 0 ),
			'an empty one'  => array( array( 'custom_css' => '' ), '', 1 ),
			'moved already' => array( array( 'custom_css' => 'a{color:red}' ), "b{}\na{color:red}", 1 ),
		);
	}

	public function test_a_css_wordpress_cannot_save_stays_stored(): void {
		Functions\when( 'get_option' )->justReturn( array( 'custom_css' => 'a{color:red}' ) );
		Functions\when( 'wp_get_custom_css' )->justReturn( '' );
		Functions\when( 'kses_remove_filters' )->justReturn( null );
		Functions\expect( 'kses_init' )->once();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'is_wp_error' )->justReturn( true );
		Functions\when( 'wp_update_custom_css_post' )->justReturn(
			new class() {
				public function get_error_message(): string {
					return 'No.';
				}
			}
		);
		Functions\expect( 'update_option' )->never();

		$this->expectException( \RuntimeException::class );
		OptionSettingsRepository::move_custom_css();
	}

	public function test_the_three_keys_are_no_settings(): void {
		foreach ( OptionSettingsRepository::RETIRED as $key ) {
			self::assertArrayNotHasKey( $key, Settings::DEFAULTS );
			self::assertArrayNotHasKey( $key, Settings::from_array( array( $key => true ) )->to_array() );
		}
	}
}
