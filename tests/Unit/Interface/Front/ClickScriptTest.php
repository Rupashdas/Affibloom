<?php
namespace Affibloom\Tests\Unit\Interface\Front;

use Affibloom\Interface\Front\ClickScript;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;

/**
 * Task 37D, finding C1: with LiteSpeed's "Load JS Deferred: Delayed" (production's setting) the click script waited for
 * the reader's first move, so the first click on a box, often the reader's first act, was not counted. The script and
 * its settings line are marked for the optimisers to leave them alone.
 */
final class ClickScriptTest extends TestCase {

	public function test_the_click_script_and_its_settings_are_never_delayed_or_combined(): void {
		$script = new ClickScript( 'https://example.test/', '1.0.0', new InMemorySettingsRepository() );
		$kept   = array(
			'data-no-defer'    => '1',
			'data-no-optimize' => '1',
			'data-cfasync'     => 'false',
		);

		self::assertSame( array( 'id' => 'affibloom-clicks-js', 'src' => 'x.js' ) + $kept, $script->script_attributes( array( 'id' => 'affibloom-clicks-js', 'src' => 'x.js' ) ) );
		self::assertSame( array( 'id' => 'affibloom-clicks-js-before' ) + $kept, $script->inline_attributes( array( 'id' => 'affibloom-clicks-js-before' ) ) );
	}

	/**
	 * `affibloom_event_tracking` false (Lasso's `lasso_event_tracking`; Task GF5): no click script, though tracking is on.
	 */
	public function test_site_code_can_turn_tracking_off(): void {
		\Brain\Monkey\Functions\when( 'is_admin' )->justReturn( false );
		\Brain\Monkey\Functions\when( 'wp_script_is' )->justReturn( false );
		\Brain\Monkey\Filters\expectApplied( 'affibloom_event_tracking' )->twice()->with( true )->andReturn( false );
		\Brain\Monkey\Functions\expect( 'wp_enqueue_script' )->never();

		( new ClickScript( 'https://example.test/', '1.0.0', new InMemorySettingsRepository( array( 'click_tracking' => true ) ) ) )->enqueue();
		self::assertFalse( ClickScript::tracking_allowed() );
	}

	/**
	 * Task AG21: asking whether a page would load the script enqueues nothing and registers nothing.
	 */
	public function test_would_load_says_yes_for_a_tied_link_and_enqueues_nothing(): void {
		\Brain\Monkey\Functions\when( 'is_admin' )->justReturn( false );
		\Brain\Monkey\Functions\when( 'get_post_meta' )->justReturn( '' );
		\Brain\Monkey\Functions\expect( 'wp_enqueue_script' )->never();
		\Brain\Monkey\Functions\expect( 'wp_add_inline_script' )->never();
		\Brain\Monkey\Functions\expect( 'wp_script_is' )->never();
		$script = new ClickScript( 'https://example.test/', '1.0.0', new InMemorySettingsRepository() );

		self::assertTrue( $script->would_load( '<a href="/x" data-affibloom-id="3">x</a>', 5 ) );
		self::assertTrue( $script->would_load( '<p>[affibloom id="3"]</p>', 5 ), 'A box asks for the script too.' );
		self::assertFalse( $script->would_load( '<a href="/x">x</a>', 5 ) );
	}

	public function test_would_load_follows_the_same_gates_as_enqueue(): void {
		\Brain\Monkey\Functions\when( 'get_post_meta' )->justReturn( '' );
		$tied = '<a href="/x" data-affibloom-id="3">x</a>';

		\Brain\Monkey\Functions\when( 'is_admin' )->justReturn( true );
		self::assertFalse( ( new ClickScript( 'u/', '1', new InMemorySettingsRepository() ) )->would_load( $tied, 5 ), 'Not in the admin.' );

		\Brain\Monkey\Functions\when( 'is_admin' )->justReturn( false );
		self::assertFalse( ( new ClickScript( 'u/', '1', new InMemorySettingsRepository( array( 'click_tracking' => false ) ) ) )->would_load( $tied, 5 ), 'Tracking off.' );
	}

	public function test_would_load_is_false_when_site_code_turns_tracking_off(): void {
		\Brain\Monkey\Functions\when( 'is_admin' )->justReturn( false );
		\Brain\Monkey\Functions\when( 'get_post_meta' )->justReturn( '' );
		\Brain\Monkey\Filters\expectApplied( 'affibloom_event_tracking' )->once()->with( true )->andReturn( false );

		self::assertFalse( ( new ClickScript( 'u/', '1', new InMemorySettingsRepository() ) )->would_load( '<a data-affibloom-id="3">x</a>', 5 ) );
	}

	public function test_would_load_reads_a_box_from_the_posts_elementor_data(): void {
		\Brain\Monkey\Functions\when( 'is_admin' )->justReturn( false );
		\Brain\Monkey\Functions\when( 'get_post_meta' )->justReturn( '[{"shortcode":"[affibloom id=3]"}]' );

		self::assertTrue( ( new ClickScript( 'u/', '1', new InMemorySettingsRepository() ) )->would_load( '<p>text</p>', 5 ) );
	}

	public function test_other_scripts_are_left_as_they_are(): void {
		$script = new ClickScript( 'https://example.test/', '1.0.0', new InMemorySettingsRepository() );

		self::assertSame( array( 'id' => 'jquery-core-js' ), $script->script_attributes( array( 'id' => 'jquery-core-js' ) ) );
		self::assertSame( array( 'id' => 'affibloom-box-layout-js-before' ), $script->inline_attributes( array( 'id' => 'affibloom-box-layout-js-before' ) ) );
	}
}
