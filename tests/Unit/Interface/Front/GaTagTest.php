<?php
namespace Affibloom\Tests\Unit\Interface\Front;

use Affibloom\Interface\Front\GaTag;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * C3 R11 since 1.1.1: PHP prints nothing of Google's, only Affibloom's own script, which asks the visitor's consent first.
 */
final class GaTagTest extends TestCase {

	/** @param array<string, mixed> $settings The settings. */
	private function tag( array $settings ): GaTag {
		return new GaTag( 'https://site.test/plugin/', '9.9', 'affibloom/affibloom.php', new InMemorySettingsRepository( $settings ) );
	}

	public function test_only_affiblooms_consent_script_is_enqueued_after_the_consent_api(): void {
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_script_is' )->justReturn( true );
		Functions\expect( 'wp_enqueue_script' )->once()->with( GaTag::HANDLE, 'https://site.test/plugin/assets/front/analytics.js', array( 'wp-consent-api' ), '9.9', true );
		Functions\expect( 'wp_add_inline_script' )->once()->with(
			GaTag::HANDLE,
			'window.affibloomAnalytics = {"ids":["G-ONE","G-TWO"],"config":{"send_page_view":false,"anonymize_ip":true}};',
			'before'
		);

		$this->tag( array( 'ga_tracking_id' => 'G-ONE, G-TWO', 'ga_click_tracking' => true, 'ga_anonymize_ip' => true ) )->enqueue();
	}

	public function test_without_click_tracking_or_an_id_nothing_is_enqueued(): void {
		Functions\expect( 'wp_enqueue_script' )->never();

		$this->tag( array( 'ga_tracking_id' => '', 'ga_click_tracking' => true ) )->enqueue();
		$this->tag( array( 'ga_tracking_id' => 'G-ONE', 'ga_click_tracking' => false ) )->enqueue();
		self::assertTrue( true );
	}

	public function test_the_consent_api_is_told_affibloom_follows_it(): void {
		$tag = $this->tag( array() );
		$tag->register();

		self::assertNotFalse( has_filter( 'wp_consent_api_registered_affibloom/affibloom.php', '__return_true' ) );
	}
}
