<?php
namespace Affibloom\Tests\Unit\Application\Settings;

use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Products\GeniusCleanupSchedule;
use Affibloom\Application\Products\GeniusCleanupService;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Settings\SettingsSave;
use Affibloom\Application\Settings\SettingsService;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Display\DisplayType;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryDisplaySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use InvalidArgumentException;
use Mockery;
use ReflectionClass;

/**
 * Phase A, Task AG46: SettingsSave, the one save of the Settings tabs and the Display screen. "Off" mode is the screens'
 * (a checkbox missing from the form is off); "keep" mode is the abilities' (what is not sent is not changed). Amazon is
 * FakeAmazonCatalog and the credentials are made-up values: no test asks the real Amazon.
 */
final class SettingsSaveTest extends TestCase {

	private InMemorySettingsRepository $settings;

	private InMemoryDisplaySettingsRepository $display_store;

	private InMemoryCredentials $credentials;

	private FakeAmazonCatalog $catalog;

	/** @var list<array{string, array<string, mixed>}> */
	private array $hooks = array();

	/** @var list<string> */
	private array $genius = array();

	protected function setUp(): void {
		parent::setUp();
		$this->settings      = new InMemorySettingsRepository( array( 'permission' => 'editor', 'delete_data_on_uninstall' => false, 'nofollow' => true, 'show_prime' => true ) );
		$this->display_store = new InMemoryDisplaySettingsRepository();
		$this->credentials   = new InMemoryCredentials( new Credentials( 'TESTCREDID', 'test-secret-1f', 'tag-20', '3.1' ) );
		$this->catalog       = new FakeAmazonCatalog();
		$this->hooks         = array();
		$this->genius        = array();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'do_action' )->alias(
			function ( string $name, ...$arguments ): void {
				if ( 'affibloom_settings_saved' === $name ) {
					$this->hooks[] = array( $arguments[0], $arguments[1] );
				}
			}
		);
	}

	public function genius_event( string $event ): void {
		$this->genius[] = $event;
	}

	private function save(): SettingsSave {
		$test     = $this;
		$schedule = new class( $test ) implements GeniusCleanupSchedule {
			public function __construct( private SettingsSaveTest $test ) {}

			public function next( int $before ): void {
				$this->test->genius_event( 'next' );
			}

			public function cancel(): void {
				$this->test->genius_event( 'cancel' );
			}
		};
		$products = ( new ReflectionClass( ProductService::class ) )->newInstanceWithoutConstructor();

		return new SettingsSave(
			new SettingsService( $this->settings ),
			new DisplaySettingsService( $this->display_store, $this->settings ),
			new CredentialsService( $this->credentials, $this->catalog, $this->settings ),
			new GeniusCleanupService( Mockery::mock( ProductRepository::class ), $products, $schedule )
		);
	}

	public function test_off_mode_turns_off_a_checkbox_that_was_not_sent(): void {
		$answer = $this->save()->tab( 'general', array( 'new_tab' => '1' ), false, true );

		$this->assertTrue( $this->settings->get()->bool( 'new_tab' ) );
		$this->assertFalse( $this->settings->get()->bool( 'nofollow' ) );
		$this->assertSame( array( 'new_tab' ), $answer['saved'] );
		$this->assertSame( array(), $answer['refused'] );
		$this->assertSame( 'saved', $answer['notice'] );
	}

	public function test_keep_mode_keeps_unsent_switches(): void {
		$answer = $this->save()->tab( 'general', array( 'new_tab' => true ), true, true );

		$this->assertTrue( $this->settings->get()->bool( 'new_tab' ) );
		$this->assertTrue( $this->settings->get()->bool( 'nofollow' ), 'A switch that was on and was not sent stays on' );
		$this->assertSame( 'editor', $this->settings->get()->string( 'permission' ) );
		$this->assertSame( array( 'new_tab' ), $answer['saved'] );
	}

	public function test_keep_mode_can_turn_a_named_switch_off(): void {
		$this->save()->tab( 'general', array( 'nofollow' => false ), true, true );

		$this->assertFalse( $this->settings->get()->bool( 'nofollow' ) );
	}

	/** @return array<string, array{string}> */
	public static function tabs(): array {
		$tabs = array();
		foreach ( array_keys( ( new SettingsService( new InMemorySettingsRepository() ) )->fields() ) as $tab ) {
			$tabs[ $tab ] = array( $tab );
		}

		return $tabs;
	}

	/** @dataProvider tabs */
	public function test_keep_mode_never_turns_off_an_unmentioned_checkbox_on_any_tab( string $tab ): void {
		$fields = ( new SettingsService( $this->settings ) )->fields()[ $tab ];
		$on     = array( 'ga_tracking_id' => 'G-ABC123' );
		foreach ( $fields as $key => $type ) {
			if ( 'bool' === $type ) {
				$on[ $key ] = true;
			}
		}
		$this->settings = new InMemorySettingsRepository( $on );
		$before         = $this->settings->get()->to_array();

		$this->save()->tab( $tab, array(), true, true );

		$this->assertSame( $before, $this->settings->get()->to_array(), "Nothing sent changes nothing on $tab" );
	}

	public function test_keys_that_are_not_fields_of_the_tab_are_refused_and_listed_and_nothing_else_is_lost(): void {
		$answer = $this->save()->tab( 'amazon', array( 'new_tab' => true, 'secret' => 'test-secret-9z', 'show_prime' => false, 'tracking_id' => 'site-21' ), true, true );

		$this->assertSame( array( 'new_tab', 'secret' ), $answer['refused'] );
		$this->assertSame( array( 'show_prime', 'tracking_id' ), $answer['saved'] );
		$this->assertSame( 'partly-saved', $answer['notice'] );
		$this->assertSame( ( new InMemorySettingsRepository() )->get()->bool( 'new_tab' ), $this->settings->get()->bool( 'new_tab' ), 'A key of another tab changes nothing' );
		$this->assertFalse( $this->settings->get()->bool( 'show_prime' ) );
		$this->assertSame( 'site-21', $this->settings->get()->string( 'tracking_id' ) );
		$this->assertStringNotContainsString( 'test-secret-9z', json_encode( $answer ) );
	}

	public function test_a_value_the_cleaner_refuses_is_listed_and_keeps_its_old_value(): void {
		$answer = $this->save()->tab( 'general', array( 'permission' => 'nobody', 'new_tab' => true ), true, true );

		$this->assertSame( array( 'permission' ), $answer['refused'] );
		$this->assertSame( array( 'new_tab' ), $answer['saved'] );
		$this->assertSame( 'editor', $this->settings->get()->string( 'permission' ) );
	}

	public function test_an_unknown_tab_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );

		$this->save()->tab( 'nonsense', array(), true, true );
	}

	public function test_a_non_admin_keeps_permission_and_deleting_data_as_stored_in_both_modes(): void {
		$this->settings = new InMemorySettingsRepository( array( 'permission' => 'editor', 'delete_data_on_uninstall' => true ) );

		$off = $this->save()->tab( 'general', array( 'permission' => 'administrator', 'new_tab' => '1' ), false, false );
		$this->assertSame( 'editor', $this->settings->get()->string( 'permission' ) );
		$this->assertTrue( $this->settings->get()->bool( 'delete_data_on_uninstall' ), 'Not posted: an administrator would turn it off; here it stays' );
		$this->assertSame( array( 'new_tab' ), $off['saved'] );
		$this->assertSame( array(), $off['refused'] );

		$keep = $this->save()->tab( 'general', array( 'permission' => 'administrator', 'delete_data_on_uninstall' => false ), true, false );
		$this->assertSame( 'editor', $this->settings->get()->string( 'permission' ) );
		$this->assertTrue( $this->settings->get()->bool( 'delete_data_on_uninstall' ) );
		$this->assertSame( array(), $keep['saved'] );
		$this->assertSame( array(), $keep['refused'] );
	}

	public function test_an_admin_changes_them(): void {
		$this->save()->tab( 'general', array( 'permission' => 'administrator', 'delete_data_on_uninstall' => true ), true, true );

		$this->assertSame( 'administrator', $this->settings->get()->string( 'permission' ) );
		$this->assertTrue( $this->settings->get()->bool( 'delete_data_on_uninstall' ) );
	}

	public function test_it_never_reads_the_current_user(): void {
		Functions\expect( 'current_user_can' )->never();
		Functions\expect( 'wp_get_current_user' )->never();
		Functions\expect( 'get_current_user_id' )->never();

		$this->save()->tab( 'general', array( 'new_tab' => true ), true, false );
		$this->save()->tab( 'amazon', array(), false, true );
		$this->save()->display( 'grid', array( 'theme' => 'Geek' ), true, false );
	}

	public function test_the_saved_hook_fires_once_after_a_tab_with_the_tab_and_the_stored_settings(): void {
		$this->save()->tab( 'general', array( 'new_tab' => true, 'permission' => 'nobody' ), true, true );

		$this->assertCount( 1, $this->hooks );
		$this->assertSame( 'general', $this->hooks[0][0] );
		$this->assertSame( $this->settings->get()->to_array(), $this->hooks[0][1] );
	}

	public function test_a_tab_other_than_amazon_does_not_touch_the_credentials(): void {
		$this->save()->tab( 'general', array( 'new_tab' => true ), true, true );

		$this->assertSame( array(), $this->catalog->verified );
		$this->assertSame( array(), $this->genius );
	}

	public function test_keep_mode_on_the_amazon_tab_keeps_every_credential_and_asks_amazon_only_for_what_is_not_validated(): void {
		$stored = new Credentials( 'TESTCREDID', 'test-secret-1f', 'tag-20', '3.1' );
		$this->credentials = new InMemoryCredentials( $stored, $stored->signature( 'us' ) );

		$answer = $this->save()->tab( 'amazon', array( 'tracking_id' => 'site-21' ), true, true );

		$this->assertEquals( $stored, $this->credentials->stored, 'The Partner tag and Version are not blanked by a save that did not send them' );
		$this->assertSame( $stored->signature( 'us' ), $this->credentials->signature );
		$this->assertSame( array(), $this->catalog->verified, 'Validated credentials are not asked again' );
		$this->assertNull( $answer['unverified'] );
		$this->assertSame( 'saved', $answer['notice'] );
	}

	public function test_keep_mode_on_the_amazon_tab_validates_credentials_that_are_saved_but_not_validated_as_the_screen_does(): void {
		$answer = $this->save()->tab( 'amazon', array( 'tracking_id' => 'site-21' ), true, true );

		$this->assertCount( 1, $this->catalog->verified );
		$this->assertEquals( new Credentials( 'TESTCREDID', 'test-secret-1f', 'tag-20', '3.1' ), $this->catalog->verified[0] );
		$this->assertNull( $answer['unverified'] );
		$this->assertNull( $this->credentials->refusal );
	}

	public function test_keep_mode_reports_credentials_amazon_refused_or_could_not_check(): void {
		$this->catalog->answer = 'reject';
		$refused               = $this->save()->tab( 'amazon', array(), true, true );
		$this->assertSame( 'refused', $refused['unverified'] );
		$this->assertSame( 'amazon-unverified-refused', $refused['notice'] );
		$this->assertNotNull( $this->credentials->refusal );

		$this->credentials     = new InMemoryCredentials( new Credentials( 'TESTCREDID', 'test-secret-1f', 'tag-20', '3.1' ) );
		$this->catalog->answer = 'unavailable';
		$kept                  = $this->save()->tab( 'amazon', array(), true, true );
		$this->assertSame( 'kept', $kept['unverified'] );
		$this->assertSame( 'amazon-unverified-kept', $kept['notice'] );
		$this->assertStringNotContainsString( 'test-secret-1f', json_encode( array( $refused, $kept ) ) );
	}

	public function test_the_geni_us_switch_acts_on_the_amazon_tabs_in_keep_mode(): void {
		$this->settings = new InMemorySettingsRepository( array( 'keep_genius_formatting' => true ) );
		$this->save()->tab( 'amazon', array( 'keep_genius_formatting' => false ), true, true );
		$this->assertSame( array( 'next' ), $this->genius );

		$this->genius = array();
		$this->save()->tab( 'amazon', array( 'keep_genius_formatting' => true ), true, true );
		$this->assertSame( array( 'cancel' ), $this->genius );

		$this->genius = array();
		$this->save()->tab( 'amazon', array(), true, true );
		$this->assertSame( array(), $this->genius, 'Not sent: not changed' );
	}

	public function test_display_off_mode_replaces_the_elements_and_the_phone_layout_as_the_form_sends_them(): void {
		$answer = $this->save()->display(
			'single',
			array(
				'elements_present' => '1',
				'elements'         => array( 'title' => '1' ),
				'layout'           => array( 'phone_present' => '1' ),
			),
			false,
			false
		);

		$elements = $this->display_store->get()->config( DisplayType::single() )->elements();
		$this->assertTrue( $elements->visible( 'title' ) );
		$this->assertFalse( $elements->visible( 'badge' ), 'Off mode: an element not ticked is hidden' );
		$this->assertSame( array(), $answer['refused'] );
		$this->assertSame( array(), $this->hooks, 'The Display screen announces once, after both stores' );
	}

	public function test_display_keep_mode_merges_elements_and_phone_layout(): void {
		$this->save()->display( 'single', array( 'elements' => array( 'badge' => false ), 'layout' => array( 'phone' => array( 'orientation' => 'stacked' ) ) ), true, false );
		$this->save()->display( 'single', array( 'elements' => array( 'prime' => false ), 'layout' => array( 'phone' => array( 'imagePosition' => 'top' ) ) ), true, false );

		$config   = $this->display_store->get()->config( DisplayType::single() );
		$elements = $config->elements();
		$this->assertFalse( $elements->visible( 'badge' ), 'The first call\'s element is kept by the second' );
		$this->assertFalse( $elements->visible( 'prime' ) );
		$this->assertTrue( $elements->visible( 'title' ) );
		$this->assertSame( 'stacked', $config->layout()->phone()['orientation'] );
		$this->assertSame( 'top', $config->layout()->phone()['imagePosition'] );
	}

	public function test_display_keep_mode_with_nothing_about_elements_or_phone_changes_neither(): void {
		$this->save()->display( 'single', array( 'elements' => array( 'badge' => false ), 'layout' => array( 'phone' => array( 'orientation' => 'stacked' ) ) ), true, false );
		$before = $this->display_store->get()->to_array();

		$answer = $this->save()->display( 'single', array( 'theme' => 'Geek' ), true, false );

		$after = $this->display_store->get()->to_array();
		$this->assertSame( 'Geek', $after['single']['theme'] );
		$this->assertSame( $before['single']['elements'], $after['single']['elements'] );
		$this->assertSame( $before['single']['layout'], $after['single']['layout'] );
		$this->assertSame( array( 'theme' ), $answer['saved'] );
	}

	public function test_display_keep_mode_does_not_freeze_price_when_it_was_not_named(): void {
		$this->save()->display( 'single', array( 'elements' => array( 'badge' => false ) ), true, false );
		$this->assertArrayNotHasKey( 'price', $this->display_store->get()->config( DisplayType::single() )->elements()->to_array(), 'Price still follows Show Price' );

		$this->save()->display( 'single', array( 'elements' => array( 'price' => false ) ), true, false );
		$this->assertFalse( $this->display_store->get()->config( DisplayType::single() )->elements()->to_array()['price'] );
	}

	public function test_clear_phone_overrides_removes_them_and_then_applies_what_was_sent(): void {
		$this->save()->display( 'grid', array( 'layout' => array( 'phone' => array( 'align' => 'left' ) ) ), true, false );
		$this->assertNotSame( array(), $this->display_store->get()->config( DisplayType::grid() )->layout()->phone() );

		$this->save()->display( 'grid', array(), true, true );
		$this->assertSame( array(), $this->display_store->get()->config( DisplayType::grid() )->layout()->phone() );

		$this->save()->display( 'grid', array( 'layout' => array( 'phone' => array( 'align' => 'center' ) ) ), true, true );
		$this->assertSame( array( 'align' => 'center' ), $this->display_store->get()->config( DisplayType::grid() )->layout()->phone() );
	}

	public function test_display_keep_mode_keeps_the_other_types_and_lists_a_refused_colour(): void {
		$list_before = $this->display_store->get()->config( DisplayType::list() )->to_array();

		$answer = $this->save()->display( 'grid', array( 'palette' => array( 'main' => 'not a colour!', 'title' => '#445566' ), 'columns' => 3 ), true, false );

		$this->assertSame( array( 'main' ), $answer['refused'] );
		$this->assertSame( array( 'palette', 'columns' ), $answer['saved'] );
		$this->assertSame( '#445566', $this->display_store->get()->config( DisplayType::grid() )->palette()->value( 'title' ) );
		$this->assertSame( 3, $this->display_store->get()->columns() );
		$this->assertSame( $list_before, $this->display_store->get()->config( DisplayType::list() )->to_array() );
	}

	public function test_a_palette_whose_every_value_was_refused_is_not_saved(): void {
		$answer = $this->save()->display( 'grid', array( 'palette' => array( 'main' => 'not a colour!' ) ), true, false );

		$this->assertSame( array(), $answer['saved'] );
		$this->assertSame( array( 'main' ), $answer['refused'] );
	}

	public function test_display_can_announce_the_save_for_a_caller_that_saves_nothing_else(): void {
		$this->save()->display( 'single', array( 'theme' => 'Geek' ), true, false, true );

		$this->assertCount( 1, $this->hooks );
		$this->assertSame( 'display', $this->hooks[0][0] );
	}
}
