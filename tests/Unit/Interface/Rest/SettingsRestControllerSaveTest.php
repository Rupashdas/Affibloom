<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Products\GeniusCleanupSchedule;
use Affibloom\Application\Products\GeniusCleanupService;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Settings\DetectionChoices;
use Affibloom\Application\Settings\LinkDefaultsService;
use Affibloom\Application\Settings\SettingsService;
use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Display\DisplayType;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Rest\SettingsRestController;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryDisplaySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use Mockery;
use ReflectionClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG46: what POST /settings/tabs/{tab} and POST /settings/display answer and store, pinned before the
 * save moved into SettingsSave (the REST routes keep "off" mode: every checkbox missing from the form is off). Amazon
 * is FakeAmazonCatalog; the credentials are made-up values.
 */
final class SettingsRestControllerSaveTest extends TestCase {

	private InMemorySettingsRepository $settings;

	private InMemoryDisplaySettingsRepository $display_store;

	private InMemoryCredentials $credentials;

	private FakeAmazonCatalog $catalog;

	/** @var list<string> What happened, in order: hooks (with the Amazon calls made so far), geni.us switches, scan rebuilds. */
	private array $events = array();

	/** @var list<array{string, array<string, mixed>}> */
	private array $hooks = array();

	/** Whether the acting user holds manage_options. */
	private bool $admin = true;

	private string $dir = '';

	protected function setUp(): void {
		parent::setUp();
		$this->settings      = new InMemorySettingsRepository( array( 'permission' => 'editor', 'delete_data_on_uninstall' => true, 'nofollow' => true, 'show_prime' => true ) );
		$this->display_store = new InMemoryDisplaySettingsRepository();
		$this->credentials   = new InMemoryCredentials( new Credentials( 'TESTCREDID', 'test-secret-1f', 'tag-20', '3.1' ) );
		$this->catalog       = new FakeAmazonCatalog();
		$this->events        = array();
		$this->hooks         = array();
		$this->admin         = true;

		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ): string => (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => 'manage_options' !== $cap || $this->admin );
		Functions\when( 'do_action' )->alias(
			function ( string $name, ...$arguments ): void {
				if ( 'affibloom_settings_saved' === $name ) {
					$this->hooks[]  = array( $arguments[0], $arguments[1] );
					$this->events[] = 'hook:' . $arguments[0] . ':asked=' . count( $this->catalog->verified );
				}
			}
		);

		$this->dir = sys_get_temp_dir() . '/affibloom-settings-save-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir . '/admin/partials', 0777, true );
		file_put_contents( $this->dir . '/admin/partials/amazon-api-card.php', '<?php echo "CARD " . $view["api"]["state"] . " " . $view["api"]["partner_tag"] . " " . ( $view["settings"]->bool( "show_prime" ) ? "prime" : "noprime" );' );
	}

	protected function tearDown(): void {
		@unlink( $this->dir . '/admin/partials/amazon-api-card.php' );
		@rmdir( $this->dir . '/admin/partials' );
		@rmdir( $this->dir . '/admin' );
		@rmdir( $this->dir );
		parent::tearDown();
	}

	private function controller(): SettingsRestController {
		$test       = $this;
		$schedule   = new class( $test ) implements GeniusCleanupSchedule {
			public function __construct( private SettingsRestControllerSaveTest $test ) {}

			public function next( int $before ): void {
				$this->test->event( 'genius:next:' . $before );
			}

			public function cancel(): void {
				$this->test->event( 'genius:cancel' );
			}
		};
		$products   = ( new ReflectionClass( ProductService::class ) )->newInstanceWithoutConstructor();
		$genius     = new GeniusCleanupService( Mockery::mock( ProductRepository::class ), $products, $schedule );
		$choices    = new class() implements DetectionChoices {
			public function post_types(): array {
				return array( 'post' => 'Posts', 'page' => 'Pages' );
			}

			public function custom_fields(): array {
				return array();
			}

			public function has_acf(): bool {
				return false;
			}
		};
		$settings   = new SettingsService( $this->settings, $choices, fn() => $this->events[] = 'scan' );
		$display    = new DisplaySettingsService( $this->display_store, $this->settings );
		$credential = new CredentialsService( $this->credentials, $this->catalog, $this->settings );
		$navigation = new AdminNavigation();
		$template   = new Template( $this->dir, $navigation, new NoticeBoard( array(), static function (): void {} ) );

		return new SettingsRestController( new LinkDefaultsService( new InMemoryProductRepository() ), $settings, $display, $credential, $genius, $template );
	}

	public function event( string $event ): void {
		$this->events[] = $event;
	}

	/**
	 * @param array<string, mixed> $params The request's fields.
	 */
	private function tab( string $tab, array $params ): WP_REST_Response|WP_Error {
		return $this->controller()->save_tab( new WP_REST_Request( array( 'tab' => $tab ) + $params ) );
	}

	/**
	 * @param array<string, mixed> $params The request's fields.
	 */
	private function display( array $params ): WP_REST_Response {
		return $this->controller()->save_display( new WP_REST_Request( $params ) );
	}

	/** @return array<string, mixed> */
	private function data( WP_REST_Response|WP_Error $answer ): array {
		$this->assertInstanceOf( WP_REST_Response::class, $answer );
		$this->assertSame( 200, $answer->get_status() );

		return $answer->get_data()['data'];
	}

	public function test_a_general_save_answers_the_toast_and_stores_every_posted_value(): void {
		$data = $this->data( $this->tab( 'general', array( 'settings' => array( 'new_tab' => '1', 'nofollow' => '1', 'permission' => 'administrator' ) ) ) );

		$this->assertSame(
			array(
				'message' => 'Settings saved.',
				'failed'  => false,
				'refused' => array(),
			),
			$data
		);
		$stored = $this->settings->get();
		$this->assertTrue( $stored->bool( 'new_tab' ) );
		$this->assertSame( 'administrator', $stored->string( 'permission' ) );
	}

	public function test_a_checkbox_left_out_of_the_form_is_turned_off(): void {
		$this->data( $this->tab( 'general', array( 'settings' => array( 'new_tab' => '1' ) ) ) );

		$this->assertTrue( $this->settings->get()->bool( 'new_tab' ) );
		$this->assertFalse( $this->settings->get()->bool( 'nofollow' ), 'A box that was on and is not posted is off' );
	}

	public function test_a_value_that_is_not_valid_keeps_its_old_value_and_is_named(): void {
		$data = $this->data( $this->tab( 'general', array( 'settings' => array( 'permission' => 'nobody', 'cpu_threshold' => '50' ) ) ) );

		$this->assertSame( 'Some values were not valid and kept their previous setting. Everything else was saved.', $data['message'] );
		$this->assertFalse( $data['failed'] );
		$this->assertSame( array( 'permission' ), $data['refused'] );
		$this->assertSame( 'editor', $this->settings->get()->string( 'permission' ) );
		$this->assertSame( 50, $this->settings->get()->to_array()['cpu_threshold'] );
	}

	public function test_a_field_that_is_not_posted_and_is_not_a_checkbox_keeps_its_value(): void {
		$this->data( $this->tab( 'general', array( 'settings' => array( 'new_tab' => '1' ) ) ) );

		$this->assertSame( 'editor', $this->settings->get()->string( 'permission' ) );
		$this->assertSame( $this->settings->get()->to_array()['link_prefix'], ( new InMemorySettingsRepository() )->get()->to_array()['link_prefix'] );
	}

	public function test_someone_who_is_not_an_administrator_cannot_change_permission_or_deleting_data_and_nothing_says_so(): void {
		$this->admin = false;

		$data = $this->data( $this->tab( 'general', array( 'settings' => array( 'permission' => 'administrator', 'new_tab' => '1' ) ) ) );

		$this->assertSame( 'Settings saved.', $data['message'] );
		$this->assertSame( array(), $data['refused'] );
		$this->assertSame( 'editor', $this->settings->get()->string( 'permission' ) );
		$this->assertTrue( $this->settings->get()->bool( 'delete_data_on_uninstall' ), 'A box that is not posted would be off for an administrator; here the stored value stays' );
		$this->assertTrue( $this->settings->get()->bool( 'new_tab' ), 'The rest of the form is saved' );
	}

	public function test_an_unknown_tab_and_the_display_tab_are_404(): void {
		foreach ( array( 'nonsense', 'display' ) as $tab ) {
			$answer = $this->tab( $tab, array( 'settings' => array( 'show_price' => '1' ) ) );

			$this->assertInstanceOf( WP_Error::class, $answer, $tab );
			$this->assertSame( 'affibloom_unknown_tab', $answer->get_error_code() );
			$this->assertSame( 'Unknown settings tab.', $answer->get_error_message() );
			$this->assertSame( array( 'status' => 404 ), $answer->get_error_data() );
		}
		$this->assertSame( array(), $this->hooks );
	}

	public function test_the_saved_hook_fires_once_with_the_tab_and_every_setting_as_stored(): void {
		$this->data( $this->tab( 'general', array( 'settings' => array( 'permission' => 'nobody', 'new_tab' => '1' ) ) ) );

		$this->assertCount( 1, $this->hooks );
		$this->assertSame( 'general', $this->hooks[0][0] );
		$this->assertSame( $this->settings->get()->to_array(), $this->hooks[0][1], 'A refused value is its old one' );
	}

	public function test_a_change_of_what_detection_scans_rebuilds_the_link_index_once(): void {
		$this->data( $this->tab( 'general', array( 'settings' => array( 'scan_post_types' => array( 'post' ) ) ) ) );
		$this->assertSame( array( 'scan', 'hook:general:asked=0' ), $this->events );

		$this->events = array();
		$this->data( $this->tab( 'general', array( 'settings' => array( 'scan_post_types' => array( 'post' ) ) ) ) );
		$this->assertSame( array( 'hook:general:asked=0' ), $this->events, 'The same scope again rebuilds nothing' );
	}

	public function test_a_tab_other_than_amazon_touches_neither_the_credentials_nor_the_geni_us_job(): void {
		$answer = $this->data( $this->tab( 'general', array( 'settings' => array( 'new_tab' => '1' ), 'amazon_api' => array( 'partner_tag' => 'other-20' ) ) ) );

		$this->assertArrayNotHasKey( 'api_card', $answer );
		$this->assertSame( 'tag-20', $this->credentials->stored->partner_tag );
		$this->assertSame( array(), $this->catalog->verified );
		$this->assertSame( array( 'hook:general:asked=0' ), $this->events );
	}

	public function test_the_amazon_tab_saves_the_card_and_answers_it_drawn_again(): void {
		$data = $this->data(
			$this->tab(
				'amazon',
				array(
					'settings'   => array( 'tracking_id' => 'site-21' ),
					'amazon_api' => array( 'partner_tag' => 'new-20', 'version' => '3.2', 'credential_id' => '', 'secret' => '' ),
				)
			)
		);

		$this->assertSame( 'Settings saved.', $data['message'] );
		$this->assertSame( array(), $data['refused'] );
		$this->assertSame( 'CARD validated new-20 noprime', $data['api_card'], 'The card is drawn from what is stored, after the save (show_prime is a box that was not posted)' );
		$this->assertEquals( new Credentials( 'TESTCREDID', 'test-secret-1f', 'new-20', '3.2' ), $this->credentials->stored, 'A blank Credential ID and Secret keep the stored ones' );
		$this->assertSame( 'site-21', $this->settings->get()->string( 'tracking_id' ) );
		$this->assertCount( 1, $this->catalog->verified, 'Changed credentials are not validated yet, so Save asks Amazon' );
		$this->assertSame( array( 'hook:amazon:asked=0', 'genius:next:0' ), $this->events, 'The hook fires before the geni.us switch and before the credentials are checked (Keep Geni.us Formatting was posted off)' );
	}

	public function test_credentials_that_amazon_has_validated_for_the_store_are_not_asked_again(): void {
		$this->credentials = new InMemoryCredentials( new Credentials( 'TESTCREDID', 'test-secret-1f', 'tag-20', '3.1' ), ( new Credentials( 'TESTCREDID', 'test-secret-1f', 'tag-20', '3.1' ) )->signature( 'us' ) );

		$data = $this->data( $this->tab( 'amazon', array( 'settings' => array(), 'amazon_api' => array( 'partner_tag' => 'tag-20', 'version' => '3.1' ) ) ) );

		$this->assertSame( 'Settings saved.', $data['message'] );
		$this->assertSame( array(), $this->catalog->verified );
	}

	public function test_amazon_being_unavailable_keeps_the_credentials_and_says_so(): void {
		$this->catalog->answer = 'unavailable';

		$data = $this->data( $this->tab( 'amazon', array( 'settings' => array(), 'amazon_api' => array( 'partner_tag' => 'new-20', 'version' => '3.1' ) ) ) );

		$this->assertTrue( $data['failed'] );
		$this->assertStringStartsWith( 'Settings were saved, but Creators API credentials could not be validated.', $data['message'] );
		$this->assertStringContainsString( 'kept', $data['message'] );
		$this->assertSame( 'new-20', $this->credentials->stored->partner_tag );
		$this->assertNull( $this->credentials->refusal );
	}

	public function test_amazon_refusing_the_credentials_keeps_them_marked_refused(): void {
		$this->catalog->answer = 'reject';

		$data = $this->data( $this->tab( 'amazon', array( 'settings' => array(), 'amazon_api' => array( 'partner_tag' => 'new-20', 'version' => '3.1' ) ) ) );

		$this->assertTrue( $data['failed'] );
		$this->assertStringContainsString( 'marked refused', $data['message'] );
		$this->assertSame( 'new-20', $this->credentials->stored->partner_tag );
		$this->assertNotNull( $this->credentials->refusal );
		$this->assertStringStartsWith( 'CARD refused', $data['api_card'] );
	}

	public function test_a_refused_setting_wins_over_an_unverified_card_in_the_toast(): void {
		$this->catalog->answer = 'reject';

		$data = $this->data( $this->tab( 'amazon', array( 'settings' => array( 'tracking_id' => 'not a tag!' ), 'amazon_api' => array( 'partner_tag' => 'new-20', 'version' => '3.1' ) ) ) );

		$this->assertSame( 'Some values were not valid and kept their previous setting. Everything else was saved.', $data['message'] );
		$this->assertFalse( $data['failed'] );
		$this->assertSame( array( 'tracking_id' ), $data['refused'] );
		$this->assertArrayHasKey( 'api_card', $data );
	}

	public function test_turning_keep_geni_us_formatting_off_queues_the_clean_up_and_on_clears_it(): void {
		$this->settings = new InMemorySettingsRepository( array( 'keep_genius_formatting' => true ) );
		$this->data( $this->tab( 'amazon', array( 'settings' => array(), 'amazon_api' => array( 'partner_tag' => 'tag-20', 'version' => '3.1' ) ) ) );
		$this->assertContains( 'genius:next:0', $this->events );

		$this->events = array();
		$this->data( $this->tab( 'amazon', array( 'settings' => array( 'keep_genius_formatting' => '1' ), 'amazon_api' => array( 'partner_tag' => 'tag-20', 'version' => '3.1' ) ) ) );
		$this->assertContains( 'genius:cancel', $this->events );
		$this->assertStringStartsWith( 'hook:amazon:', $this->events[0], 'The hook comes before the geni.us switch' );
		$this->assertSame( 'genius:cancel', $this->events[1] );
	}

	public function test_the_setup_wizards_amazon_step_saves_the_card_too_and_only_its_own_switches(): void {
		$data = $this->data( $this->tab( 'setup_amazon', array( 'settings' => array( 'tracking_id' => 'wizard-20' ), 'amazon_api' => array( 'partner_tag' => 'wiz-20', 'version' => '3.1' ) ) ) );

		$this->assertArrayHasKey( 'api_card', $data );
		$this->assertSame( 'wiz-20', $this->credentials->stored->partner_tag );
		$this->assertSame( 'wizard-20', $this->settings->get()->string( 'tracking_id' ) );
		$this->assertFalse( $this->settings->get()->bool( 'show_prime' ), 'The step\'s own box was not posted' );
		$this->assertSame( array( 'hook:setup_amazon:asked=0' ), $this->events );
	}

	public function test_the_display_save_stores_each_type_sent_and_the_site_wide_fields(): void {
		$data = $this->data(
			$this->display(
				array(
					'settings' => array( 'disclosure_text' => 'We earn a fee.', 'show_price' => '1' ),
					'display'  => array(
						'grid'   => array( 'theme' => 'Geek', 'columns' => '3', 'palette' => array( 'main' => '#112233' ) ),
						'nonsense' => array( 'theme' => 'Geek' ),
					),
				)
			)
		);

		$this->assertSame(
			array(
				'message' => 'Settings saved.',
				'failed'  => false,
				'refused' => array(),
			),
			$data
		);
		$this->assertSame( 'We earn a fee.', $this->settings->get()->string( 'disclosure_text' ) );
		$this->assertTrue( $this->settings->get()->bool( 'show_price' ) );
		$config = $this->display_store->get()->config( DisplayType::grid() );
		$this->assertSame( 'Geek', $config->theme()->name() );
		$this->assertSame( '#112233', $config->palette()->value( 'main' ) );
		$this->assertSame( 3, $this->display_store->get()->columns() );
		$this->assertSame( array( 'display' ), array_column( $this->hooks, 0 ) );
	}

	public function test_a_type_not_sent_is_left_alone_and_a_refused_colour_is_named_once(): void {
		$before = $this->display_store->get()->config( DisplayType::list() )->to_array();

		$data = $this->data(
			$this->display(
				array(
					'settings' => array(),
					'display'  => array(
						'single' => array( 'palette' => array( 'main' => 'not a colour!' ) ),
						'grid'   => array( 'palette' => array( 'main' => 'also bad!' ) ),
					),
				)
			)
		);

		$this->assertSame( 'Some values were not valid and kept their previous setting. Everything else was saved.', $data['message'] );
		$this->assertSame( array( 'main' ), $data['refused'] );
		$this->assertSame( $before, $this->display_store->get()->config( DisplayType::list() )->to_array() );
	}

	public function test_an_unticked_element_checkbox_is_hidden_only_when_the_form_says_the_toggles_were_on_it(): void {
		$this->data( $this->display( array( 'settings' => array(), 'display' => array( 'single' => array( 'theme' => 'Geek' ) ) ) ) );
		$this->assertTrue( $this->display_store->get()->config( DisplayType::single() )->elements()->visible( 'badge' ) );

		$this->data( $this->display( array( 'settings' => array(), 'display' => array( 'single' => array( 'elements_present' => '1', 'elements' => array( 'title' => '1' ) ) ) ) ) );
		$elements = $this->display_store->get()->config( DisplayType::single() )->elements();
		$this->assertTrue( $elements->visible( 'title' ) );
		$this->assertFalse( $elements->visible( 'badge' ) );
	}

	public function test_the_phone_layout_is_replaced_when_the_form_carries_it(): void {
		$this->data( $this->display( array( 'settings' => array(), 'display' => array( 'single' => array( 'layout' => array( 'phone_present' => '1', 'phone' => array( 'orientation' => 'stacked' ) ) ) ) ) ) );
		$this->assertSame( array( 'orientation' => 'stacked' ), $this->display_store->get()->config( DisplayType::single() )->layout()->phone() );

		$this->data( $this->display( array( 'settings' => array(), 'display' => array( 'single' => array( 'layout' => array( 'phone_present' => '1' ) ) ) ) ) );
		$this->assertSame( array(), $this->display_store->get()->config( DisplayType::single() )->layout()->phone(), 'Posted with none: Use desktop layout' );
	}

	public function test_the_wizards_customize_step_saves_its_own_tab_and_names_it_in_the_hook(): void {
		$this->settings = new InMemorySettingsRepository( array( 'show_disclosure' => true, 'show_price' => true, 'disclosure_text' => 'Old' ) );

		$this->data( $this->display( array( 'tab' => 'setup_display', 'settings' => array( 'disclosure_text' => 'New' ) ) ) );

		$this->assertSame( 'New', $this->settings->get()->string( 'disclosure_text' ) );
		$this->assertFalse( $this->settings->get()->bool( 'show_price' ), 'Its own box, not posted' );
		$this->assertSame( 'setup_display', $this->hooks[0][0] );
	}
}
