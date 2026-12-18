<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Amazon\GuardedCatalog;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Jobs\JobSlots;
use Affibloom\Application\LinkIndex\LinkIndexRebuild;
use Affibloom\Application\Logs\Logger;
use Affibloom\Application\Products\GeniusCleanupSchedule;
use Affibloom\Application\Products\GeniusCleanupService;
use Affibloom\Application\Products\ProductService;
use Affibloom\Application\Settings\LinkDefaultsService;
use Affibloom\Application\Settings\SettingsSave;
use Affibloom\Application\Settings\SettingsService;
use Affibloom\Application\Upgrade\UpgradeLock;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\RequestLog;
use Affibloom\Domain\Display\DisplaySettings;
use Affibloom\Domain\Display\DisplayType;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Domain\Product\AffiliateUrl;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Product\ProductRepository;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AgentLog;
use Affibloom\Interface\Abilities\Confirm;
use Affibloom\Interface\Abilities\Definitions\SettingsWriteAbilities;
use Affibloom\Interface\Abilities\RateGuard;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryDisplaySettingsRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemoryRequestLedger;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\Fakes\LinkIndexKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use LogicException;
use Mockery;
use ReflectionClass;
use WP_Error;

/**
 * Phase A, Task AG46: update-settings and update-display-settings, over the real SettingsSave, the settings and display
 * services and the Amazon card's service, with Amazon itself mocked (FakeAmazonCatalog: no test asks the real Amazon).
 * The credentials are made-up values.
 */
final class SettingsWriteAbilitiesTest extends TestCase {

	private const NOW = 1797588000;

	private const SECRET = 'test-secret-9f3a';

	private const CREDENTIAL_ID = 'test-credential-id-77b';

	private InMemorySettingsRepository $settings;

	private InMemoryDisplaySettingsRepository $display_store;

	private InMemoryCredentials $credentials;

	private FakeAmazonCatalog $catalog;

	/** @var list<string> The capabilities the acting user holds. */
	private array $caps = array( 'affibloom_settings', 'manage_options' );

	/** @var array<string, mixed> The transients the rate limit keeps. */
	private array $transients = array();

	/** @var list<string> The services the definitions were asked to build. */
	private array $built = array();

	/** @var list<string> Every line the agent log was asked to write. */
	public array $log_lines = array();

	/** @var list<string> Every action a call did (name and arguments, as JSON). */
	private array $actions = array();

	/** @var list<string> What the geni.us job was told. */
	public array $genius = array();

	/** The products the link default is pushed to, unless a test swaps in a mock. */
	private ProductRepository $products;

	/** The link index and what an ability did to it (AG49). */
	private LinkIndexKit $link_kit;

	protected function setUp(): void {
		parent::setUp();
		$this->settings      = new InMemorySettingsRepository( array( 'permission' => 'editor', 'delete_data_on_uninstall' => false, 'nofollow' => true, 'show_prime' => true ) );
		$this->display_store = new InMemoryDisplaySettingsRepository();
		$this->credentials   = new InMemoryCredentials( new Credentials( self::CREDENTIAL_ID, self::SECRET, 'tag-20', '3.1' ) );
		$this->catalog       = new FakeAmazonCatalog();
		$this->caps          = array( 'affibloom_settings', 'manage_options' );
		$this->transients    = array();
		$this->built         = array();
		$this->log_lines     = array();
		$this->actions       = array();
		$this->genius        = array();
		$this->products      = new InMemoryProductRepository();
		$this->link_kit      = new LinkIndexKit();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( trim( $title ) ) );
		Functions\when( '_n' )->alias( static fn( string $one, string $many, int $count ): string => 1 === $count ? $one : $many );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
		Functions\when( 'do_action' )->alias(
			function ( string $name, ...$arguments ): void {
				$this->actions[] = $name . ' ' . json_encode( $arguments );
			}
		);
		Functions\when( 'get_transient' )->alias( fn( string $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $name, $value ): bool {
				$this->transients[ $name ] = $value;

				return true;
			}
		);
	}

	private function save(): SettingsSave {
		$test     = $this;
		$schedule = new class( $test ) implements GeniusCleanupSchedule {
			public function __construct( private SettingsWriteAbilitiesTest $test ) {}

			public function next( int $before ): void {
				$this->test->genius[] = 'next';
			}

			public function cancel(): void {
				$this->test->genius[] = 'cancel';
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

	/** @return list<Ability> */
	private function abilities(): array {
		return ( new SettingsWriteAbilities(
			function (): SettingsSave {
				$this->built[] = 'save';

				return $this->save();
			},
			function (): SettingsService {
				$this->built[] = 'settings';

				return new SettingsService( $this->settings );
			},
			function (): LinkDefaultsService {
				$this->built[] = 'link_defaults';

				return new LinkDefaultsService( $this->products );
			},
			function (): LinkIndexRebuild {
				$this->built[] = 'link_index';

				return $this->link_kit->rebuild();
			}
		) )->abilities();
	}

	private function ability( string $name ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( 'affibloom/' . $name === $ability->name ) {
				return $ability;
			}
		}
		throw new LogicException( "$name is not defined" );
	}

	private function logger(): Logger {
		return new class( $this ) implements Logger {
			public function __construct( private SettingsWriteAbilitiesTest $test ) {}

			public function write( LogType $type, string $message, bool $force = false ): void {
				$this->test->log_lines[] = $type->name . ' ' . $message;
			}
		};
	}

	private function runner(): Runner {
		$slot  = new class() implements UpgradeLock {
			public function acquire(): bool {
				return true;
			}

			public function release(): void {}

			public function is_held(): bool {
				return false;
			}
		};
		$quota = new GuardedCatalog( new FakeAmazonCatalog(), new InMemoryRequestLedger( new RequestLog( gmdate( 'Y-m-d', self::NOW ), 0, 0.0, 0 ) ), static fn(): float => (float) self::NOW );
		$guard = new RateGuard( $quota, new JobSlots( array( $slot, $slot ), new InMemorySettingsRepository( array( 'process_limit' => true ) ) ), static fn(): int => self::NOW );

		return new Runner( new AgentLog( $this->logger(), static fn(): string => 'admin', static fn(): bool => true ), static fn(): RateGuard => $guard );
	}

	/** @param array<string, mixed> $input The call's input. */
	private function call( string $name, array $input ): mixed {
		return $this->runner()->execute( $this->ability( $name ) )( $input );
	}

	private function permitted( string $name, array $input = array() ): bool {
		return $this->runner()->permit( $this->ability( $name ) )( $input );
	}

	private function assertRefused( mixed $answer, string $code, int $status ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( $status, $answer->get_error_data()['status'] );

		return $answer;
	}

	/** @param array<string, mixed> $input The call's input. */
	private static function accepts( Ability $ability, array $input ): bool {
		return array() === ProductWriteAbilitiesTest::problems( $ability->input_schema, $input );
	}

	/** @param array<string, mixed> $answer A successful answer. */
	private function assertFitsOutput( string $name, array $answer ): void {
		$this->assertSame( array(), ProductWriteAbilitiesTest::problems( $this->ability( $name )->output_schema, $answer ) );
	}

	/** Nothing was saved: the settings, the display, the credentials, the hooks and the card were not touched. */
	private function assertNothingWritten( array $settings_before, array $display_before ): void {
		$this->assertSame( $settings_before, $this->settings->get()->to_array() );
		$this->assertSame( $display_before, $this->display_store->get()->to_array() );
		$this->assertSame( array(), $this->actions, 'No settings-saved hook' );
		$this->assertSame( array(), $this->catalog->verified, 'Amazon was not asked' );
		$this->assertSame( array(), $this->genius );
	}

	// What the abilities are.

	public function test_the_abilities_follow_the_catalog_rules_and_cover_their_entry_points(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$settings = $this->ability( 'update-settings' );
		$display  = $this->ability( 'update-display-settings' );

		$this->assertSame( array( 'rest:POST /settings/tabs/(?P<tab>[a-z_]+)', 'ext:Api::save_settings' ), $settings->covers );
		$this->assertSame( array( 'rest:POST /settings/display', 'ext:Api::save_display' ), $display->covers );
		// W I O: it writes, a repeat changes nothing more, and a save of the Amazon tab can ask Amazon for a token. Never destructive.
		$this->assertSame( array( false, false, true, true ), array( $settings->annotations->readonly, $settings->annotations->destructive, $settings->annotations->idempotent, $settings->annotations->open_world ) );
		// W I: it writes and reaches nothing outside.
		$this->assertSame( array( false, false, true, false ), array( $display->annotations->readonly, $display->annotations->destructive, $display->annotations->idempotent, $display->annotations->open_world ) );
		$this->assertSame( Confirm::When, $settings->confirm );
		$this->assertNotNull( $settings->confirm_check );
		$this->assertSame( 'would_change', $settings->confirm_key );
		$this->assertSame( Confirm::Never, $display->confirm );
		foreach ( array( $settings, $display ) as $ability ) {
			$this->assertFalse( $ability->spends_quota, $ability->name . ': a token is not a catalogue request' );
			$this->assertFalse( $ability->background, $ability->name );
			$this->assertNull( $ability->preview, $ability->name );
			$this->assertSame( array( 'saved', 'refused' ), $ability->output_schema['required'], $ability->name );
		}
		$this->assertArrayHasKey( 'confirm', $settings->input_schema['properties'] );
		$this->assertArrayNotHasKey( 'confirm', $display->input_schema['properties'] );
		$this->assertArrayNotHasKey( 'dry_run', $settings->input_schema['properties'] );
		$this->assertSame( array( 'tab', 'values' ), $settings->input_schema['required'] );
		$this->assertSame( array( 'type' ), $display->input_schema['required'] );
	}

	public function test_the_descriptions_say_what_is_true_by_code_and_status(): void {
		$settings = $this->ability( 'update-settings' )->description;
		foreach ( array( 'keeps its value', 'refused', 'affibloom_admin_only', '403', 'manage_options', 'affibloom_confirm_required', '400', 'would_change', 'confirm: true', 'permission', 'delete_data_on_uninstall', 'stored value needs no confirm', 'validate-amazon-credentials', 'can reach Amazon', 'amazon_unverified', 'access token', 'no quota is spent', 'affibloom_rate_limited', 'retry_after', '30 outside calls', 'ability_invalid_input', 'settings right', 'get-settings', 'scan_post_types', 'affibloom_settings_saved', 'logs', 'import', 'enable_logs', 'tracking_id_blacklist', 'default_thumbnail', 'education_hidden', 'setup_', '20,000 characters', '200 items', '200 characters', '100,000' ) as $words ) {
			$this->assertStringContainsString( $words, $settings, $words );
		}
		$display = $this->ability( 'update-display-settings' )->description;
		foreach ( array( 'single, grid or list', 'clear_phone_overrides', 'affibloom_invalid_input', 'refused', 'saved', 'update-settings', 'display tab', 'preview-display', 'get-display-settings', 'ability_invalid_input', 'settings right', 'affibloom_settings_saved', 'replaces the saved phone overrides', 'send the saved phone overrides' ) as $words ) {
			$this->assertStringContainsString( $words, $display, $words );
		}
		// The credentials are never named as an input that is read.
		$this->assertStringNotContainsString( self::SECRET, $settings . $display );
	}

	public function test_the_input_schemas_take_what_the_abilities_say(): void {
		$settings = $this->ability( 'update-settings' );

		$this->assertTrue( self::accepts( $settings, array( 'tab' => 'general', 'values' => array( 'new_tab' => true ) ) ) );
		$this->assertTrue( self::accepts( $settings, array( 'tab' => 'amazon', 'values' => array( 'tracking_id' => 'a-20', 'tracking_id_whitelist' => array( 'a-20', 'b-21' ) ), 'confirm' => true ) ) );
		$this->assertFalse( self::accepts( $settings, array( 'values' => array( 'new_tab' => true ) ) ), 'tab is required' );
		$this->assertFalse( self::accepts( $settings, array( 'tab' => 'general' ) ), 'values is required' );
		$this->assertFalse( self::accepts( $settings, array( 'tab' => 'general', 'values' => array( 'new_tab' => true ), 'dry_run' => true ) ) );
		$this->assertFalse( self::accepts( $settings, array( 'tab' => 'general', 'values' => array( 'new_tab' => true ), 'confirm' => 'yes' ) ) );
		$this->assertSame( array( 'general', 'display', 'amazon', 'logs', 'import' ), $settings->input_schema['properties']['tab']['enum'] );
		$this->assertNotContains( 'setup_amazon', $settings->input_schema['properties']['tab']['enum'], 'The wizard\'s tabs are not offered' );
		$this->assertTrue( self::accepts( $settings, array( 'tab' => 'logs', 'values' => array( 'enable_logs' => true ) ) ) );
		$this->assertTrue( self::accepts( $settings, array( 'tab' => 'import', 'values' => array( 'default_thumbnail' => 'https://example.org/a.png', 'education_hidden' => array( 'links' ) ) ) ) );
		$limits = $settings->input_schema['properties']['values'];
		$this->assertSame( 20000, $limits['additionalProperties']['maxLength'] );
		$this->assertSame( 200, $limits['additionalProperties']['maxItems'] );
		$this->assertSame( 200, $limits['additionalProperties']['items']['maxLength'] );
		$this->assertSame( 100000, $limits['properties']['custom_css']['maxLength'], 'The screen has no cap on Custom CSS, and a site\'s own stylesheet is longer than 20,000' );
		$this->assertSame( 'string', $limits['properties']['custom_css']['type'] );
		$this->assertSame( 1, $settings->input_schema['properties']['values']['minProperties'], 'An empty values object is core\'s 400' );

		$display = $this->ability( 'update-display-settings' );
		$this->assertTrue( self::accepts( $display, array( 'type' => 'grid', 'values' => array( 'theme' => 'Geek', 'columns' => 3, 'elements' => array( 'badge' => false ), 'layout' => array( 'phone' => array( 'align' => 'left' ) ) ) ) ) );
		$this->assertTrue( self::accepts( $display, array( 'type' => 'single', 'clear_phone_overrides' => true ) ) );
		$this->assertFalse( self::accepts( $display, array( 'values' => array( 'theme' => 'Geek' ) ) ), 'type is required' );
		$this->assertSame( array( 'single', 'grid', 'list' ), $display->input_schema['properties']['type']['enum'] );
		$this->assertFalse( self::accepts( $display, array( 'type' => 'grid', 'values' => array( 'show_price' => true ) ) ), 'A site-wide field is update-settings\'s' );
		$this->assertNotContains( 'Nope', $display->input_schema['properties']['values']['properties']['theme']['enum'] );
		$this->assertSame( 3, $display->input_schema['properties']['values']['properties']['columns']['maximum'] );
		$this->assertFalse( self::accepts( $display, array( 'type' => 'grid', 'values' => array( 'elements' => array( 'badge' => 'no' ) ) ) ) );
		$this->assertFalse( self::accepts( $display, array( 'type' => 'grid', 'clear_phone_overrides' => 'yes' ) ) );
	}

	// Permission, and nothing built before it.

	public function test_permission_is_the_settings_right_and_nothing_is_built_to_decide_it(): void {
		foreach ( array( 'update-settings' => array( 'tab' => 'general', 'values' => array( 'permission' => 'administrator' ) ), 'update-display-settings' => array( 'type' => 'grid' ) ) as $name => $input ) {
			$this->caps = array( 'affibloom_settings' );
			$this->assertTrue( $this->permitted( $name, $input ), "$name for the settings right" );
			foreach ( array( array( 'affibloom_products' ), array( 'edit_posts' ), array() ) as $caps ) {
				$this->caps = $caps;
				$this->assertFalse( $this->permitted( $name, $input ), "$name for " . implode( ',', $caps ) );
			}
		}
		$this->assertSame( array(), $this->built, 'No service was built to decide who may call' );
		$this->assertSame( array(), $this->actions );
	}

	// Confirm.

	public function test_changing_permission_needs_confirm_and_lists_the_change(): void {
		$answer = $this->call( 'update-settings', array( 'tab' => 'general', 'values' => array( 'permission' => 'administrator' ) ) );

		$error = $this->assertRefused( $answer, 'affibloom_confirm_required', 400 );
		$this->assertEquals(
			array(
				'status'       => 400,
				'would_change' => array(
					array(
						'key'  => 'permission',
						'from' => 'editor',
						'to'   => 'administrator',
					),
				),
			),
			$error->get_error_data()
		);
		$this->assertSame( 'editor', $this->settings->get()->string( 'permission' ) );
	}

	public function test_turning_on_delete_data_on_uninstall_needs_confirm(): void {
		$answer = $this->call( 'update-settings', array( 'tab' => 'general', 'values' => array( 'delete_data_on_uninstall' => true, 'new_tab' => true ) ) );

		$error = $this->assertRefused( $answer, 'affibloom_confirm_required', 400 );
		$this->assertSame(
			array(
				array(
					'key'  => 'delete_data_on_uninstall',
					'from' => false,
					'to'   => true,
				),
			),
			$error->get_error_data()['would_change']
		);
		$this->assertFalse( $this->settings->get()->bool( 'delete_data_on_uninstall' ) );
	}

	public function test_both_changes_are_listed_and_confirm_true_saves_them(): void {
		$input  = array( 'tab' => 'general', 'values' => array( 'permission' => 'administrator', 'delete_data_on_uninstall' => '1', 'new_tab' => false ) );
		$answer = $this->call( 'update-settings', $input );
		$error  = $this->assertRefused( $answer, 'affibloom_confirm_required', 400 );
		$this->assertSame( array( 'permission', 'delete_data_on_uninstall' ), array_column( $error->get_error_data()['would_change'], 'key' ) );

		$saved = $this->call( 'update-settings', $input + array( 'confirm' => true ) );

		$this->assertSame(
			array(
				'saved'   => array( 'permission', 'delete_data_on_uninstall', 'new_tab' ),
				'refused' => array(),
			),
			$saved
		);
		$this->assertSame( 'administrator', $this->settings->get()->string( 'permission' ) );
		$this->assertTrue( $this->settings->get()->bool( 'delete_data_on_uninstall' ) );
		$this->assertFalse( $this->settings->get()->bool( 'new_tab' ) );
		$this->assertFitsOutput( 'update-settings', $saved );
	}

	public function test_sending_the_stored_value_needs_no_confirm(): void {
		$answer = $this->call( 'update-settings', array( 'tab' => 'general', 'values' => array( 'permission' => 'editor', 'delete_data_on_uninstall' => false, 'new_tab' => true ) ) );

		$this->assertSame(
			array(
				'saved'   => array( 'permission', 'delete_data_on_uninstall', 'new_tab' ),
				'refused' => array(),
			),
			$answer
		);
	}

	public function test_a_value_the_save_would_refuse_changes_nothing_and_needs_no_confirm(): void {
		$answer = $this->call( 'update-settings', array( 'tab' => 'general', 'values' => array( 'permission' => 'nobody' ) ) );

		$this->assertSame(
			array(
				'saved'   => array(),
				'refused' => array( 'permission' ),
			),
			$answer
		);
		$this->assertSame( 'editor', $this->settings->get()->string( 'permission' ) );
	}

	public function test_the_other_tabs_and_keys_never_need_confirm(): void {
		$answer = $this->call( 'update-settings', array( 'tab' => 'amazon', 'values' => array( 'tracking_id' => 'site-21', 'permission' => 'administrator' ) ) );

		$this->assertSame( array( 'tracking_id' ), $answer['saved'] );
		$this->assertSame( array( 'permission' ), $answer['refused'], 'permission is no field of the amazon tab' );
		$this->assertSame( 'editor', $this->settings->get()->string( 'permission' ) );
	}

	public function test_a_non_admin_is_refused_before_confirm_is_asked(): void {
		$this->caps = array( 'affibloom_settings' );
		$before     = $this->settings->get()->to_array();
		$display    = $this->display_store->get()->to_array();

		// A change that would need confirm, with and without it, and the stored value: every one is 403, never a confirm and never a silent keep.
		foreach ( array(
			array( 'permission' => 'administrator' ),
			array( 'delete_data_on_uninstall' => true ),
			array( 'permission' => 'editor' ),
			array( 'permission' => 'administrator', 'new_tab' => false ),
		) as $values ) {
			foreach ( array( array(), array( 'confirm' => true ), array( 'confirm' => false ) ) as $confirm ) {
				$error = $this->assertRefused( $this->call( 'update-settings', array( 'tab' => 'general', 'values' => $values ) + $confirm ), 'affibloom_admin_only', 403 );
				$this->assertSame( array_values( array_intersect( array( 'permission', 'delete_data_on_uninstall' ), array_keys( $values ) ) ), $error->get_error_data()['keys'] );
				$this->assertArrayNotHasKey( 'would_change', $error->get_error_data() );
			}
		}
		$this->assertNothingWritten( $before, $display );
		$this->assertContains( 'Agent admin affibloom/update-settings refused affibloom_admin_only', $this->log_lines );
	}

	public function test_a_non_admin_still_saves_the_other_keys(): void {
		$this->caps = array( 'affibloom_settings' );

		$answer = $this->call( 'update-settings', array( 'tab' => 'general', 'values' => array( 'new_tab' => false, 'link_prefix' => 'go' ) ) );

		$this->assertSame( array( 'new_tab', 'link_prefix' ), $answer['saved'] );
		$this->assertFalse( $this->settings->get()->bool( 'new_tab' ) );
		$this->assertSame( 'go', $this->settings->get()->string( 'link_prefix' ) );
	}

	public function test_an_unconfirmed_change_writes_nothing(): void {
		$before  = $this->settings->get()->to_array();
		$display = $this->display_store->get()->to_array();

		$answer = $this->call( 'update-settings', array( 'tab' => 'general', 'values' => array( 'permission' => 'administrator', 'new_tab' => false, 'nofollow' => false ) ) );

		$this->assertRefused( $answer, 'affibloom_confirm_required', 400 );
		$this->assertNothingWritten( $before, $display );
		$this->assertNotContains( 'save', $this->built, 'The save was not even built' );
		$this->assertContains( 'Agent admin affibloom/update-settings refused affibloom_confirm_required', $this->log_lines );
	}

	// Keep mode.

	public function test_one_switch_changes_and_every_other_keeps_its_value(): void {
		$before = $this->settings->get()->to_array();

		$answer = $this->call( 'update-settings', array( 'tab' => 'general', 'values' => array( 'new_tab' => false ) ) );

		$this->assertSame(
			array(
				'saved'   => array( 'new_tab' ),
				'refused' => array(),
			),
			$answer
		);
		$this->assertSame( array_merge( $before, array( 'new_tab' => false ) ), $this->settings->get()->to_array() );
		$this->assertSame( array( 'affibloom_settings_saved' ), array_map( static fn( string $action ): string => explode( ' ', $action )[0], $this->actions ) );
	}

	public function test_the_logs_tab_turns_logging_on_and_off(): void {
		$this->assertSame( false, $this->settings->get()->bool( 'enable_logs' ) );

		$answer = $this->call( 'update-settings', array( 'tab' => 'logs', 'values' => array( 'enable_logs' => true ) ) );

		$this->assertSame(
			array(
				'saved'   => array( 'enable_logs' ),
				'refused' => array(),
			),
			$answer
		);
		$this->assertTrue( $this->settings->get()->bool( 'enable_logs' ) );
		$this->assertSame( array( 'affibloom_settings_saved' ), array_map( static fn( string $action ): string => explode( ' ', $action )[0], $this->actions ) );
		$this->assertSame( array(), $this->call( 'update-settings', array( 'tab' => 'logs', 'values' => array( 'enable_logs' => 'no' ) ) )['refused'], 'Any other value is off, as on the screen' );
		$this->assertFalse( $this->settings->get()->bool( 'enable_logs' ) );
		$this->assertSame( array( 'new_tab' ), $this->call( 'update-settings', array( 'tab' => 'logs', 'values' => array( 'new_tab' => true ) ) )['refused'] );
	}

	public function test_the_import_tab_saves_the_blacklist_the_thumbnail_and_the_hidden_boxes_as_the_extension_cleans_them(): void {
		$before = $this->settings->get()->to_array();

		$answer = $this->call(
			'update-settings',
			array(
				'tab'    => 'import',
				'values' => array(
					'tracking_id_blacklist' => array( 'b-21', 'a-20', 'a-20' ),
					'default_thumbnail'     => 'https://example.org/box.png',
					'education_hidden'      => array( 'content', 'links' ),
				),
			)
		);

		$this->assertSame(
			array(
				'saved'   => array( 'tracking_id_blacklist', 'default_thumbnail', 'education_hidden' ),
				'refused' => array(),
			),
			$answer
		);
		$this->assertSame(
			array_merge(
				$before,
				array(
					'tracking_id_blacklist' => array( 'a-20', 'b-21' ),
					'default_thumbnail'     => 'https://example.org/box.png',
					'education_hidden'      => array( 'content', 'links' ),
				)
			),
			$this->settings->get()->to_array()
		);
		// One key alone changes only that key; the others keep their value.
		$this->assertSame( array(), $this->call( 'update-settings', array( 'tab' => 'import', 'values' => array( 'default_thumbnail' => '' ) ) )['refused'] );
		$this->assertSame( '', $this->settings->get()->string( 'default_thumbnail' ) );
		$this->assertSame( array( 'a-20', 'b-21' ), $this->settings->get()->list( 'tracking_id_blacklist' ) );
		$this->assertSame( array( 'content', 'links' ), $this->settings->get()->list( 'education_hidden' ) );
		$this->assertSame( array(), $this->catalog->verified, 'The import tab never asks Amazon' );
	}

	public function test_the_import_tab_refuses_what_the_extension_refuses(): void {
		$answer = $this->call(
			'update-settings',
			array(
				'tab'    => 'import',
				'values' => array(
					'tracking_id_blacklist' => array( 'not a tag' ),
					'default_thumbnail'     => 'not a url',
					'education_hidden'      => array( 'links', 'unknown' ),
				),
			)
		);

		$this->assertSame( array(), $answer['saved'] );
		$this->assertSame( array( 'tracking_id_blacklist', 'default_thumbnail', 'education_hidden' ), $answer['refused'] );
		$this->assertSame( array(), $this->settings->get()->list( 'tracking_id_blacklist' ) );
		$this->assertSame( '', $this->settings->get()->string( 'default_thumbnail' ) );
		$this->assertSame( array(), $this->settings->get()->list( 'education_hidden' ) );
	}

	public function test_the_logs_and_import_tabs_need_no_confirm_and_no_admin(): void {
		$this->caps = array( 'affibloom_settings' );

		$this->assertSame( array( 'enable_logs' ), $this->call( 'update-settings', array( 'tab' => 'logs', 'values' => array( 'enable_logs' => true ) ) )['saved'] );
		$this->assertSame( array( 'education_hidden' ), $this->call( 'update-settings', array( 'tab' => 'import', 'values' => array( 'education_hidden' => array( 'links' ) ) ) )['saved'] );
	}

	public function test_keys_that_are_not_settings_of_the_tab_are_refused_and_listed(): void {
		$answer = $this->call( 'update-settings', array( 'tab' => 'display', 'values' => array( 'show_price' => true, 'new_tab' => false, 'secret' => self::SECRET, 'credential_id' => self::CREDENTIAL_ID, 'disclosure_text' => 'We earn a fee.' ) ) );

		$this->assertSame(
			array(
				'saved'   => array( 'show_price', 'disclosure_text' ),
				'refused' => array( 'new_tab', 'secret', 'credential_id' ),
			),
			$answer
		);
		$this->assertTrue( $this->settings->get()->bool( 'new_tab' ) === ( new InMemorySettingsRepository() )->get()->bool( 'new_tab' ), 'A key of another tab is not saved' );
		$this->assertSame( array(), $this->catalog->verified, 'The display tab never asks Amazon' );
		$this->assertEquals( new Credentials( self::CREDENTIAL_ID, self::SECRET, 'tag-20', '3.1' ), $this->credentials->stored, 'The credentials are not touched by keys named like them' );
	}

	public function test_the_amazon_tab_keeps_the_stored_credentials_and_asks_amazon_only_to_validate_them(): void {
		$answer = $this->call( 'update-settings', array( 'tab' => 'amazon', 'values' => array( 'tracking_id' => 'site-21' ) ) );

		$this->assertSame(
			array(
				'saved'   => array( 'tracking_id' ),
				'refused' => array(),
			),
			$answer
		);
		$this->assertCount( 1, $this->catalog->verified, 'Saved but not validated: validated, as the screen does' );
		$this->assertEquals( new Credentials( self::CREDENTIAL_ID, self::SECRET, 'tag-20', '3.1' ), $this->credentials->stored );
		$this->assertNull( $this->credentials->refusal );

		// Validated for the store now: not asked again.
		$this->catalog->verified = array();
		$this->call( 'update-settings', array( 'tab' => 'amazon', 'values' => array( 'tracking_id' => 'site-22' ) ) );
		$this->assertSame( array(), $this->catalog->verified );
	}

	public function test_credentials_amazon_refuses_or_cannot_check_are_said_and_kept(): void {
		$this->catalog->answer = 'reject';
		$refused               = $this->call( 'update-settings', array( 'tab' => 'amazon', 'values' => array( 'show_prime' => false ) ) );
		$this->assertSame(
			array(
				'saved'             => array( 'show_prime' ),
				'refused'           => array(),
				'amazon_unverified' => 'refused',
			),
			$refused
		);
		$this->assertFitsOutput( 'update-settings', $refused );
		$this->assertNotNull( $this->credentials->refusal );
		$this->assertFalse( $this->settings->get()->bool( 'show_prime' ), 'The settings are saved either way' );

		$this->credentials     = new InMemoryCredentials( new Credentials( self::CREDENTIAL_ID, self::SECRET, 'tag-20', '3.1' ) );
		$this->catalog->answer = 'unavailable';
		$kept                  = $this->call( 'update-settings', array( 'tab' => 'amazon', 'values' => array( 'show_prime' => true ) ) );
		$this->assertSame( 'kept', $kept['amazon_unverified'] );
		$this->assertFitsOutput( 'update-settings', $kept );
		$this->assertSame( 'tag-20', $this->credentials->stored->partner_tag );
	}

	public function test_the_geni_us_job_follows_the_switch_on_the_amazon_tab(): void {
		$this->settings = new InMemorySettingsRepository( array( 'keep_genius_formatting' => true ) );

		$this->call( 'update-settings', array( 'tab' => 'amazon', 'values' => array( 'keep_genius_formatting' => false ) ) );
		$this->assertSame( array( 'next' ), $this->genius );
	}

	// The call's own limits.

	public function test_a_call_that_can_reach_amazon_meets_the_rate_limit_and_an_unconfirmed_one_does_not_count(): void {
		$this->transients['affibloom_ability_rate_7'] = array(
			'start' => self::NOW - 20,
			'count' => 29,
		);
		// Refused for a missing confirm: not counted.
		$this->assertRefused( $this->call( 'update-settings', array( 'tab' => 'general', 'values' => array( 'permission' => 'administrator' ) ) ), 'affibloom_confirm_required', 400 );
		$this->assertSame( 29, $this->transients['affibloom_ability_rate_7']['count'] );

		$this->assertSame( array( 'new_tab' ), $this->call( 'update-settings', array( 'tab' => 'general', 'values' => array( 'new_tab' => false ) ) )['saved'], 'The 30th call' );
		$error = $this->assertRefused( $this->call( 'update-settings', array( 'tab' => 'general', 'values' => array( 'new_tab' => true ) ) ), 'affibloom_rate_limited', 429 );
		$this->assertArrayHasKey( 'retry_after', $error->get_error_data() );
		$this->assertFalse( $this->settings->get()->bool( 'new_tab' ), 'The 31st call wrote nothing' );
	}

	public function test_the_display_ability_is_closed_world_and_is_never_rate_limited(): void {
		$this->transients['affibloom_ability_rate_7'] = array(
			'start' => self::NOW - 20,
			'count' => 30,
		);

		$answer = $this->call( 'update-display-settings', array( 'type' => 'grid', 'values' => array( 'theme' => 'Geek' ) ) );

		$this->assertSame( array( 'theme' ), $answer['saved'] );
	}

	// update-display-settings.

	public function test_display_keep_mode_merges_elements_and_phone_layout(): void {
		$first  = $this->call( 'update-display-settings', array( 'type' => 'single', 'values' => array( 'elements' => array( 'badge' => false ), 'layout' => array( 'phone' => array( 'orientation' => 'stacked' ) ) ) ) );
		$second = $this->call( 'update-display-settings', array( 'type' => 'single', 'values' => array( 'elements' => array( 'prime' => false ), 'layout' => array( 'phone' => array( 'imagePosition' => 'top' ) ) ) ) );

		$this->assertSame(
			array(
				'saved'   => array( 'elements', 'layout' ),
				'refused' => array(),
			),
			$second
		);
		$this->assertFitsOutput( 'update-display-settings', $first );
		$config   = $this->display_store->get()->config( DisplayType::single() );
		$elements = $config->elements();
		$this->assertFalse( $elements->visible( 'badge' ) );
		$this->assertFalse( $elements->visible( 'prime' ) );
		$this->assertTrue( $elements->visible( 'title' ) );
		$this->assertSame( array( 'orientation' => 'stacked', 'imagePosition' => 'top' ), $config->layout()->phone() );
		$this->assertSame( array( 'affibloom_settings_saved', 'affibloom_settings_saved' ), array_map( static fn( string $action ): string => explode( ' ', $action )[0], $this->actions ) );
		$this->assertStringStartsWith( 'affibloom_settings_saved ["display",', $this->actions[0] );
	}

	public function test_clear_phone_overrides_removes_them_alone_or_before_setting_new_ones(): void {
		$this->call( 'update-display-settings', array( 'type' => 'grid', 'values' => array( 'layout' => array( 'phone' => array( 'align' => 'left', 'ctaWidth' => 'full' ) ) ) ) );

		$cleared = $this->call( 'update-display-settings', array( 'type' => 'grid', 'clear_phone_overrides' => true ) );
		$this->assertSame( array( 'layout' ), $cleared['saved'] );
		$this->assertSame( array(), $this->display_store->get()->config( DisplayType::grid() )->layout()->phone() );

		$this->call( 'update-display-settings', array( 'type' => 'grid', 'values' => array( 'layout' => array( 'phone' => array( 'align' => 'left', 'ctaWidth' => 'full' ) ) ) ) );
		$this->call( 'update-display-settings', array( 'type' => 'grid', 'clear_phone_overrides' => true, 'values' => array( 'layout' => array( 'phone' => array( 'align' => 'center' ) ) ) ) );
		$this->assertSame( array( 'align' => 'center' ), $this->display_store->get()->config( DisplayType::grid() )->layout()->phone() );
	}

	public function test_display_keeps_the_other_types_and_the_site_wide_fields_and_lists_a_refused_colour(): void {
		$list_before = $this->display_store->get()->config( DisplayType::list() )->to_array();
		$site_before = $this->settings->get()->to_array();

		$answer = $this->call( 'update-display-settings', array( 'type' => 'grid', 'values' => array( 'palette' => array( 'main' => 'not a colour!', 'title' => '#445566' ), 'columns' => 2, 'theme' => 'Geek' ) ) );

		$this->assertSame(
			array(
				'saved'   => array( 'palette', 'columns', 'theme' ),
				'refused' => array( 'main' ),
			),
			$answer
		);
		$this->assertFitsOutput( 'update-display-settings', $answer );
		$this->assertSame( $list_before, $this->display_store->get()->config( DisplayType::list() )->to_array() );
		$this->assertSame( $site_before, $this->settings->get()->to_array(), 'The site-wide display fields are update-settings\'s' );
		$this->assertSame( 2, $this->display_store->get()->columns() );
	}

	public function test_a_display_call_with_nothing_to_do_is_a_400(): void {
		$before = $this->display_store->get()->to_array();

		foreach ( array( array( 'type' => 'grid' ), array( 'type' => 'grid', 'values' => array() ), array( 'type' => 'grid', 'clear_phone_overrides' => false ) ) as $input ) {
			$this->assertRefused( $this->call( 'update-display-settings', $input ), 'affibloom_invalid_input', 400 );
		}
		$this->assertSame( $before, $this->display_store->get()->to_array() );
		$this->assertSame( array(), $this->actions );
	}

	// AG47: reset-display-settings and apply-link-default-to-all.

	/** @param array<string, mixed> $settings The product's own switches. */
	private function product( string $name, array $settings = array() ): void {
		$this->products->save( Product::draft( $name, AffiliateUrl::from_string( 'https://a.example/' . strtolower( $name ) ), Settings::from_array( $settings ) ) );
	}

	private function memory(): InMemoryProductRepository {
		$this->assertInstanceOf( InMemoryProductRepository::class, $this->products );

		return $this->products;
	}

	/** Every display-tab key and the display model away from their defaults, with the other settings changed too. */
	private function displayed(): void {
		$this->settings->save(
			$this->settings->get()->with(
				array(
					'show_disclosure'         => false,
					'disclosure_text'         => 'Own words.',
					'show_price'              => false,
					'show_disclosure_grid'    => true,
					'show_disclosure_table'   => false,
					'link_from_display_title' => false,
					'keep_site_stripe_ui'     => true,
					'custom_css'              => '.a { color: red; }',
					'new_tab'                 => false,
				)
			)
		);
		$this->display_store->save( $this->display_store->get()->with_columns( 2 ) );
	}

	public function test_the_reset_and_link_default_abilities_are_defined_as_the_plan_says(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$reset = $this->ability( 'reset-display-settings' );
		$apply = $this->ability( 'apply-link-default-to-all' );

		$this->assertSame( array( 'rest:POST /settings/display/reset' ), $reset->covers );
		$this->assertSame( array( 'rest:POST /settings/link-defaults/apply' ), $apply->covers );
		// Destructive, a repeat changes nothing more, nothing outside the site.
		foreach ( array( $reset, $apply ) as $ability ) {
			$this->assertSame( array( false, true, true, false ), array( $ability->annotations->readonly, $ability->annotations->destructive, $ability->annotations->idempotent, $ability->annotations->open_world ), $ability->name );
			$this->assertSame( Confirm::Always, $ability->confirm, $ability->name );
			$this->assertFalse( $ability->spends_quota, $ability->name );
		}
		$this->assertNull( $reset->preview );
		$this->assertSame( array( 'confirm' ), array_keys( $reset->input_schema['properties'] ) );
		$this->assertSame( array( 'reset' ), $reset->output_schema['required'] );
		$this->assertNotNull( $apply->preview );
		$this->assertSame( array( 'key', 'on', 'dry_run', 'confirm' ), array_keys( $apply->input_schema['properties'] ) );
		$this->assertSame( array( 'key', 'on' ), $apply->input_schema['required'] );
		$this->assertSame( LinkDefaultsService::KEYS, $apply->input_schema['properties']['key']['enum'] );
		$this->assertSame( array( 'updated', 'would_update', 'dry_run' ), array_keys( $apply->output_schema['properties'] ) );
	}

	public function test_the_input_schemas_of_the_reset_and_link_default_abilities(): void {
		$reset = $this->ability( 'reset-display-settings' );
		$apply = $this->ability( 'apply-link-default-to-all' );

		$this->assertTrue( self::accepts( $reset, array() ) );
		$this->assertTrue( self::accepts( $reset, array( 'confirm' => true ) ) );
		$this->assertFalse( self::accepts( $reset, array( 'dry_run' => true ) ), 'Reset has no dry run' );
		$this->assertFalse( self::accepts( $reset, array( 'type' => 'grid' ) ), 'The screen\'s type is a REST concern' );
		$this->assertTrue( self::accepts( $apply, array( 'key' => 'nofollow', 'on' => false ) ) );
		$this->assertTrue( self::accepts( $apply, array( 'key' => 'link_cloaking', 'on' => true, 'dry_run' => true, 'confirm' => true ) ) );
		// The test's validator does not read enums: core does, so a key outside the six is its 400 ability_invalid_input.
		$this->assertNotContains( 'allow_duplicates', $apply->input_schema['properties']['key']['enum'] );
		$this->assertCount( 6, $apply->input_schema['properties']['key']['enum'] );
		$this->assertFalse( self::accepts( $apply, array( 'on' => true ) ) );
		$this->assertFalse( self::accepts( $apply, array( 'key' => 'nofollow' ) ) );
		$this->assertFalse( self::accepts( $apply, array( 'key' => 'nofollow', 'on' => 'yes' ) ) );
		$this->assertFalse( self::accepts( $apply, array( 'key' => 'nofollow', 'on' => true, 'value' => true ) ) );
	}

	public function test_the_reset_and_link_default_descriptions_say_what_is_true(): void {
		$reset = $this->ability( 'reset-display-settings' )->description;
		foreach ( array( 'every display type', 'column count', 'disclosure_text', 'show_price', 'show_disclosure', 'show_disclosure_grid', 'show_disclosure_table', 'link_from_display_title', 'keep_site_stripe_ui', 'custom_css', 'General tab', 'Every other setting', 'affibloom_confirm_required', '400', 'confirm: true', 'reset: true', 'ability_invalid_input', 'settings right', 'repeat' ) as $words ) {
			$this->assertStringContainsString( $words, $reset, $words );
		}
		$apply = $this->ability( 'apply-link-default-to-all' )->description;
		foreach ( array( 'new_tab', 'nofollow', 'sponsored', 'show_disclosure', 'link_cloaking', 'detect_opportunities', 'every product', 'trash', 'link_cloaking', 'cloak', 'dry_run', 'would_update', 'updated', 'affibloom_confirm_required', '400', 'confirm: true', 'ability_invalid_input', 'settings right', 'not changed', 'dry run wins', 'repeat' ) as $words ) {
			$this->assertStringContainsString( $words, $apply, $words );
		}
	}

	public function test_the_reset_and_link_default_abilities_need_the_settings_right_and_build_nothing_to_decide_it(): void {
		foreach ( array( 'reset-display-settings' => array(), 'apply-link-default-to-all' => array( 'key' => 'nofollow', 'on' => false ) ) as $name => $input ) {
			$this->caps = array( 'affibloom_settings' );
			$this->assertTrue( $this->permitted( $name, $input ), "$name for the settings right" );
			foreach ( array( array( 'affibloom_products' ), array( 'edit_posts' ), array() ) as $caps ) {
				$this->caps = $caps;
				$this->assertFalse( $this->permitted( $name, $input ), "$name for " . implode( ',', $caps ) );
			}
		}
		$this->assertSame( array(), $this->built, 'No service was built to decide who may call' );
	}

	public function test_reset_without_confirm_writes_nothing(): void {
		$this->displayed();
		$before  = $this->settings->get()->to_array();
		$display = $this->display_store->get()->to_array();

		foreach ( array( array(), array( 'confirm' => false ) ) as $input ) {
			$this->assertRefused( $this->call( 'reset-display-settings', $input ), 'affibloom_confirm_required', 400 );
		}

		$this->assertNothingWritten( $before, $display );
		$this->assertContains( 'Agent admin affibloom/reset-display-settings refused affibloom_confirm_required', $this->log_lines );
	}

	public function test_reset_with_confirm_puts_the_display_model_and_the_display_tab_back_and_changes_nothing_else(): void {
		$this->displayed();
		$before = $this->settings->get()->to_array();

		$answer = $this->call( 'reset-display-settings', array( 'confirm' => true ) );

		$this->assertSame( array( 'reset' => true ), $answer );
		$this->assertFitsOutput( 'reset-display-settings', $answer );
		$this->assertSame( DisplaySettings::defaults()->to_array(), $this->display_store->get()->to_array() );
		$after   = $this->settings->get()->to_array();
		$changed = array_keys( array_filter( $before, static fn( $value, string $key ): bool => $value !== $after[ $key ], ARRAY_FILTER_USE_BOTH ) );
		sort( $changed );
		$this->assertSame( array( 'custom_css', 'disclosure_text', 'keep_site_stripe_ui', 'link_from_display_title', 'show_disclosure', 'show_disclosure_grid', 'show_disclosure_table', 'show_price' ), $changed );
		foreach ( $changed as $key ) {
			$this->assertSame( Settings::DEFAULTS[ $key ], $after[ $key ], $key );
		}
		$this->assertFalse( $after['new_tab'], 'A General link default that is not on the display tab keeps its value' );
		$this->assertSame( 'editor', $after['permission'] );
		$this->assertSame( array(), $this->actions, 'As the screen\'s reset, no settings-saved hook' );
		$this->assertSame( $answer, $this->call( 'reset-display-settings', array( 'confirm' => true ) ), 'A repeat changes nothing more' );
		$this->assertSame( $after, $this->settings->get()->to_array() );
	}

	public function test_a_dry_run_of_reset_is_refused_because_it_has_none(): void {
		$this->displayed();
		$before  = $this->settings->get()->to_array();
		$display = $this->display_store->get()->to_array();

		$this->assertRefused( $this->call( 'reset-display-settings', array( 'dry_run' => true, 'confirm' => true ) ), 'affibloom_invalid_input', 400 );

		$this->assertNothingWritten( $before, $display );
	}

	public function test_link_default_dry_run_writes_nothing(): void {
		$repository = Mockery::mock( ProductRepository::class );
		$repository->shouldReceive( 'count_flag_differing' )->once()->with( 'nofollow', false )->andReturn( 4 );
		$repository->shouldNotReceive( 'set_flag_for_all' );
		$this->products = $repository;

		$answer = $this->call( 'apply-link-default-to-all', array( 'key' => 'nofollow', 'on' => false, 'dry_run' => true ) );

		$this->assertSame(
			array(
				'would_update' => 4,
				'dry_run'      => true,
			),
			$answer
		);
		$this->assertFitsOutput( 'apply-link-default-to-all', $answer );
	}

	public function test_link_default_dry_run_with_confirm_still_writes_nothing(): void {
		$repository = Mockery::mock( ProductRepository::class );
		$repository->shouldReceive( 'count_flag_differing' )->once()->with( 'cloak', true )->andReturn( 2 );
		$repository->shouldNotReceive( 'set_flag_for_all' );
		$this->products = $repository;

		$answer = $this->call( 'apply-link-default-to-all', array( 'key' => 'link_cloaking', 'on' => true, 'dry_run' => true, 'confirm' => true ) );

		$this->assertSame(
			array(
				'would_update' => 2,
				'dry_run'      => true,
			),
			$answer
		);
		$this->assertContains( 'Agent admin affibloom/apply-link-default-to-all ok dry_run', $this->log_lines );
	}

	public function test_a_link_default_dry_run_on_real_products_leaves_every_flag_as_it_was(): void {
		$this->product( 'One' );
		$this->product( 'Two', array( 'nofollow' => false ) );
		$this->product( 'Three' );
		$before = $this->memory()->saved;

		$answer = $this->call( 'apply-link-default-to-all', array( 'key' => 'nofollow', 'on' => false, 'dry_run' => true ) );

		$this->assertSame( 2, $answer['would_update'], 'Two are on, one is already off' );
		$this->assertSame( array(), $this->memory()->flags_set );
		$this->assertEquals( $before, $this->memory()->saved );
	}

	public function test_link_default_without_confirm_lists_the_count(): void {
		$this->product( 'One' );
		$this->product( 'Two', array( 'nofollow' => false ) );
		$this->product( 'Three' );

		foreach ( array( array(), array( 'confirm' => false ) ) as $confirm ) {
			$error = $this->assertRefused( $this->call( 'apply-link-default-to-all', array( 'key' => 'nofollow', 'on' => false ) + $confirm ), 'affibloom_confirm_required', 400 );

			$this->assertSame( 2, $error->get_error_data()['would_update'] );
		}
		$this->assertSame( array(), $this->memory()->flags_set, 'Nothing was written' );
		$this->assertCount( 2, array_filter( $this->memory()->saved, static fn( Product $product ): bool => $product->nofollow ) );
		$this->assertContains( 'Agent admin affibloom/apply-link-default-to-all refused affibloom_confirm_required', $this->log_lines );
	}

	public function test_link_default_with_confirm_sets_the_switch_on_every_product_and_answers_how_many_hold_it(): void {
		$this->product( 'One' );
		$this->product( 'Two', array( 'nofollow' => false ) );

		$answer = $this->call( 'apply-link-default-to-all', array( 'key' => 'nofollow', 'on' => false, 'confirm' => true ) );

		$this->assertSame( array( 'updated' => 2 ), $answer, 'As REST answers: every product that holds the value now' );
		$this->assertFitsOutput( 'apply-link-default-to-all', $answer );
		$this->assertSame( array( 'nofollow' => false ), $this->memory()->flags_set );
		foreach ( $this->memory()->saved as $product ) {
			$this->assertFalse( $product->nofollow );
			$this->assertTrue( $product->new_tab, 'Nothing else changes' );
		}
		$this->assertSame( 0, $this->call( 'apply-link-default-to-all', array( 'key' => 'nofollow', 'on' => false, 'dry_run' => true ) )['would_update'], 'Nothing is left to update' );
	}

	public function test_link_cloaking_is_pushed_to_the_cloak_field_and_counted_there(): void {
		$this->product( 'One', array( 'link_cloaking' => false ) );

		$this->assertSame( 1, $this->call( 'apply-link-default-to-all', array( 'key' => 'link_cloaking', 'on' => true, 'dry_run' => true ) )['would_update'] );
		$this->call( 'apply-link-default-to-all', array( 'key' => 'link_cloaking', 'on' => true, 'confirm' => true ) );

		$this->assertSame( array( 'cloak' => true ), $this->memory()->flags_set );
	}

	public function test_a_key_that_is_not_a_link_default_is_refused_as_rest_refuses_it_when_the_schema_is_skipped(): void {
		$this->product( 'One' );
		foreach ( array( array( 'dry_run' => true ), array( 'confirm' => true ), array() ) as $extra ) {
			$error = $this->assertRefused( $this->call( 'apply-link-default-to-all', array( 'key' => 'allow_duplicates', 'on' => true ) + $extra ), 'affibloom_unknown_default', 422 );

			$this->assertSame( 'This default cannot be applied to existing products.', $error->get_error_message() );
		}
		$this->assertSame( array(), $this->memory()->flags_set );
	}

	public function test_the_link_default_ability_is_closed_world_and_is_never_rate_limited(): void {
		$this->product( 'One' );
		$this->transients['affibloom_ability_rate_7'] = array(
			'start' => self::NOW - 20,
			'count' => 30,
		);

		$this->assertSame( array( 'updated' => 1 ), $this->call( 'apply-link-default-to-all', array( 'key' => 'sponsored', 'on' => true, 'confirm' => true ) ) );
	}

	// AG49: rebuild-link-index.

	/** The same call, answered through JSON as an agent receives it (an empty map is `[]` here, as the validator reads it). */
	private function over_the_wire( mixed $answer ): array {
		return (array) json_decode( (string) json_encode( $answer ), true );
	}

	public function test_the_rebuild_ability_is_defined_as_the_plan_says(): void {
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );

		$ability = $this->ability( 'rebuild-link-index' );

		$this->assertSame( array( 'rest:POST /link-index/rebuild', 'cli:wp affibloom links', 'cron:affibloom_link_index_start', 'cron:affibloom_link_index_batch' ), $ability->covers );
		// W: it writes; it is not destructive (a rebuild only regenerates rows); a repeat of a start is refused, so it is not idempotent; it reaches nothing outside the site.
		$this->assertSame( array( false, false, false, false ), array( $ability->annotations->readonly, $ability->annotations->destructive, $ability->annotations->idempotent, $ability->annotations->open_world ) );
		$this->assertSame( Confirm::Never, $ability->confirm );
		$this->assertFalse( $ability->spends_quota );
		$this->assertFalse( $ability->background, 'It asks Amazon for nothing: the quota reserve and the slots are for background work that spends quota' );
		$this->assertNotNull( $ability->preview );
		$this->assertSame( array( 'scope', 'post_id', 'dry_run' ), array_keys( $ability->input_schema['properties'] ) );
		$this->assertSame( array( 'all', 'post' ), $ability->input_schema['properties']['scope']['enum'] );
		$this->assertSame( array( 'scope' ), $ability->input_schema['required'] );
		$this->assertSame( array( 'started', 'indexed', 'would_index', 'dry_run' ), array_keys( $ability->output_schema['properties'] ) );
		$this->assertArrayNotHasKey( 'required', $ability->output_schema );
	}

	public function test_the_rebuild_description_says_what_is_true_by_code_and_status(): void {
		$description = $this->ability( 'rebuild-link-index' )->description;

		foreach ( array( 'scope', 'all', 'post_id', 'started: true', 'background', 'WP-Cron', 'get-link-index-status', '409', 'affibloom_rebuild_running', 'indexed', 'hosts', 'tied', 'by_type', 'dry_run: true', 'would_index', 'affibloom_link_index_indexed', '422', 'affibloom_dry_run_needs_post', '400', 'affibloom_invalid_input', 'ability_invalid_input', 'settings right', 'edit that post', '403', 'outside', 'quota', 'not indexed', 'no confirm', 'The call itself asks no outside site', 'may be recorded for Auto-Detect', 'make products in the background', 'learned into the whitelist', 'A dry run fires nothing', 'confirm included' ) as $words ) {
			$this->assertStringContainsString( $words, $description, $words );
		}
		$this->assertStringNotContainsString( 'only this site', $description, 'The index action has listeners that reach beyond the index' );
	}

	public function test_the_rebuild_input_schema_takes_what_the_ability_says(): void {
		$ability = $this->ability( 'rebuild-link-index' );

		$this->assertTrue( self::accepts( $ability, array( 'scope' => 'all' ) ) );
		$this->assertTrue( self::accepts( $ability, array( 'scope' => 'post', 'post_id' => 7 ) ) );
		$this->assertTrue( self::accepts( $ability, array( 'scope' => 'post', 'post_id' => 7, 'dry_run' => true ) ) );
		$this->assertFalse( self::accepts( $ability, array() ), 'scope is required' );
		$this->assertFalse( self::accepts( $ability, array( 'scope' => 'post', 'post_id' => '7' ) ) );
		$this->assertFalse( self::accepts( $ability, array( 'scope' => 'post', 'post_id' => 0 ) ) );
		$this->assertFalse( self::accepts( $ability, array( 'scope' => 'all', 'confirm' => true ) ), 'It needs no confirm' );
		$this->assertFalse( self::accepts( $ability, array( 'scope' => 'all', 'dry_run' => 'yes' ) ) );
	}

	public function test_a_digit_string_post_id_is_checked_and_indexed_as_that_post(): void {
		$this->caps = array( 'affibloom_settings' );
		$this->assertFalse( $this->permitted( 'rebuild-link-index', array( 'scope' => 'post', 'post_id' => '7' ) ), 'edit_post is checked for the string too' );
		$this->caps = array( 'affibloom_settings', 'edit_post' );
		$this->assertTrue( $this->permitted( 'rebuild-link-index', array( 'scope' => 'post', 'post_id' => '7' ) ) );

		$answer = $this->call( 'rebuild-link-index', array( 'scope' => 'post', 'post_id' => '7' ) );

		$this->assertSame( 1, $answer['indexed']['hosts'] );
		$this->assertSame( array( 'replace 7' ), $this->link_kit->rows->calls );
		$this->assertRefused( $this->call( 'rebuild-link-index', array( 'scope' => 'post', 'post_id' => '7x' ) ), 'affibloom_invalid_input', 400 );
	}

	public function test_the_rebuild_needs_the_settings_right_and_for_one_post_the_right_to_edit_it(): void {
		foreach ( array( array( 'scope' => 'all' ), array( 'scope' => 'post', 'post_id' => 7 ), array( 'scope' => 'post', 'post_id' => 7, 'dry_run' => true ) ) as $input ) {
			$this->caps = array( 'affibloom_settings', 'edit_post' );
			$this->assertTrue( $this->permitted( 'rebuild-link-index', $input ), json_encode( $input ) );
			foreach ( array( array( 'affibloom_products', 'edit_post' ), array( 'edit_posts' ), array() ) as $caps ) {
				$this->caps = $caps;
				$this->assertFalse( $this->permitted( 'rebuild-link-index', $input ), json_encode( $input ) . ' for ' . implode( ',', $caps ) );
			}
		}
		// The settings right alone starts a rebuild of everything, but names no post it may not edit.
		$this->caps = array( 'affibloom_settings' );
		$this->assertTrue( $this->permitted( 'rebuild-link-index', array( 'scope' => 'all' ) ) );
		$this->assertFalse( $this->permitted( 'rebuild-link-index', array( 'scope' => 'post', 'post_id' => 7 ) ), 'A post the user may not edit' );
		$this->assertFalse( $this->permitted( 'rebuild-link-index', array( 'scope' => 'post', 'post_id' => 7, 'dry_run' => true ) ), 'A dry run reads the post too' );
		$this->assertSame( array(), $this->built, 'No service was built to decide who may call' );
		$this->assertSame( array(), $this->link_kit->rows->calls );
	}

	public function test_scope_all_starts_a_background_rebuild_and_indexes_nothing_in_the_call(): void {
		$answer = $this->call( 'rebuild-link-index', array( 'scope' => 'all' ) );

		$this->assertSame( array( 'started' => true ), $answer );
		$this->assertFitsOutput( 'rebuild-link-index', $answer );
		$this->assertSame( array( 'running', 0, 2 ), array( $this->link_kit->state->status, $this->link_kit->state->done, $this->link_kit->state->total ) );
		$this->assertSame( 1, $this->link_kit->dispatched, 'The first batch is queued, as REST queues it' );
		$this->assertSame( array(), $this->link_kit->rows->calls, 'Nothing is indexed in the call' );
		$this->assertContains( 'Agent admin affibloom/rebuild-link-index ok', $this->log_lines );
	}

	public function test_scope_all_while_a_rebuild_runs_is_a_409_and_changes_nothing(): void {
		$running                      = new \Affibloom\Domain\LinkIndex\RebuildState( \Affibloom\Domain\LinkIndex\RebuildState::RUNNING, \Affibloom\Domain\LinkIndex\RebuildState::FULL, 1, 2, '2026-12-01 10:00:00' );
		$this->link_kit->state = $running;

		$error = $this->assertRefused( $this->call( 'rebuild-link-index', array( 'scope' => 'all' ) ), 'affibloom_rebuild_running', 409 );

		$this->assertSame( 'A rebuild is already running.', $error->get_error_message(), 'The words REST answers with' );
		$this->assertSame( $running, $this->link_kit->state );
		$this->assertSame( 0, $this->link_kit->dispatched );
		$this->assertContains( 'Agent admin affibloom/rebuild-link-index refused affibloom_rebuild_running', $this->log_lines );

		// A second call right after a start is refused the same way.
		$this->link_kit->state = new \Affibloom\Domain\LinkIndex\RebuildState();
		$this->assertSame( array( 'started' => true ), $this->call( 'rebuild-link-index', array( 'scope' => 'all' ) ) );
		$this->assertRefused( $this->call( 'rebuild-link-index', array( 'scope' => 'all' ) ), 'affibloom_rebuild_running', 409 );
		$this->assertSame( 1, $this->link_kit->dispatched );
	}

	public function test_scope_post_indexes_that_post_now_and_answers_its_figures(): void {
		$this->link_kit->products->save( Product::draft( 'A', AffiliateUrl::from_string( 'https://shop.test/a/' ), Settings::from_array( array() ) ) );

		$answer = $this->call( 'rebuild-link-index', array( 'scope' => 'post', 'post_id' => 7 ) );

		$this->assertSame(
			array(
				'indexed' => array(
					'hosts'    => 1,
					'links'    => 3,
					'tied'     => 2,
					'products' => 1,
					'by_type'  => array(
						'product'  => 2,
						'external' => 1,
					),
				),
			),
			$answer
		);
		$this->assertFitsOutput( 'rebuild-link-index', $answer );
		$this->assertSame( array( 'replace 7' ), $this->link_kit->rows->calls );
		$this->assertSame( array( 7 ), $this->link_kit->indexed, 'The indexed action is told, as the CLI tells it' );
		$this->assertSame( 0, $this->link_kit->dispatched, 'No background rebuild is started' );
	}

	public function test_scope_post_of_a_post_that_is_not_indexed_removes_its_rows_as_the_command_does(): void {
		$answer = $this->call( 'rebuild-link-index', array( 'scope' => 'post', 'post_id' => 8 ) );

		$this->assertSame( 0, $answer['indexed']['hosts'] );
		$this->assertSame( 0, $answer['indexed']['links'] );
		$this->assertFitsOutput( 'rebuild-link-index', $this->over_the_wire( $answer ) );
		$this->assertSame( array( 'delete 8' ), $this->link_kit->rows->calls );
	}

	public function test_scope_post_works_while_a_background_rebuild_runs(): void {
		$this->link_kit->state = new \Affibloom\Domain\LinkIndex\RebuildState( \Affibloom\Domain\LinkIndex\RebuildState::RUNNING, \Affibloom\Domain\LinkIndex\RebuildState::FULL, 1, 2, '2026-12-01 10:00:00' );

		$answer = $this->call( 'rebuild-link-index', array( 'scope' => 'post', 'post_id' => 7 ) );

		$this->assertSame( 1, $answer['indexed']['hosts'], 'As wp affibloom links rebuild --post does while a rebuild runs' );
		$this->assertSame( 'running', $this->link_kit->state->status, 'The background run is not touched' );
	}

	public function test_link_index_dry_run_writes_nothing(): void {
		$this->link_kit->products->save( Product::draft( 'A', AffiliateUrl::from_string( 'https://shop.test/a/' ), Settings::from_array( array() ) ) );

		$answer = $this->call( 'rebuild-link-index', array( 'scope' => 'post', 'post_id' => 7, 'dry_run' => true ) );
		$none   = $this->call( 'rebuild-link-index', array( 'scope' => 'post', 'post_id' => 8, 'dry_run' => true, 'confirm' => true ) );

		$this->assertSame(
			array(
				'would_index' => array(
					'hosts'    => 1,
					'links'    => 3,
					'tied'     => 2,
					'products' => 1,
					'by_type'  => array(
						'product'  => 2,
						'external' => 1,
					),
				),
				'dry_run'     => true,
			),
			$answer
		);
		$this->assertFitsOutput( 'rebuild-link-index', $answer );
		$this->assertSame( array( 0, 0, true ), array( $none['would_index']['hosts'], $none['would_index']['links'], $none['dry_run'] ) );
		$this->assertFitsOutput( 'rebuild-link-index', $this->over_the_wire( $none ) );
		$this->assertSame( array(), $this->link_kit->rows->calls, 'No row stored, none removed, not even for the post that is not indexed' );
		$this->assertSame( array(), $this->link_kit->rows->rows );
		$this->assertSame( array(), $this->link_kit->indexed, 'No affibloom_link_index_indexed action' );
		$this->assertSame( 0, $this->link_kit->dispatched );
		$this->assertSame( 'idle', $this->link_kit->state->status, 'No rebuild was started' );
		$this->assertContains( 'Agent admin affibloom/rebuild-link-index ok dry_run', $this->log_lines );
	}

	public function test_link_index_dry_run_with_scope_all_is_refused(): void {
		foreach ( array( array( 'scope' => 'all', 'dry_run' => true ), array( 'scope' => 'all', 'dry_run' => true, 'confirm' => true ) ) as $input ) {
			$error = $this->assertRefused( $this->call( 'rebuild-link-index', $input ), 'affibloom_dry_run_needs_post', 422 );
			$this->assertStringContainsString( 'scope', $error->get_error_message() );
		}

		$this->assertSame( 'idle', $this->link_kit->state->status, 'Nothing was started' );
		$this->assertSame( 0, $this->link_kit->dispatched );
		$this->assertSame( array(), $this->link_kit->rows->calls );
		$this->assertContains( 'Agent admin affibloom/rebuild-link-index refused affibloom_dry_run_needs_post', $this->log_lines );
	}

	public function test_the_post_and_the_scope_must_agree_and_nothing_is_done_when_they_do_not(): void {
		foreach ( array(
			array( 'scope' => 'all', 'post_id' => 7 ),
			array( 'scope' => 'all', 'post_id' => 7, 'dry_run' => true ),
			array( 'scope' => 'post' ),
			array( 'scope' => 'post', 'dry_run' => true ),
			array( 'scope' => 'post', 'post_id' => 0 ),
		) as $input ) {
			$this->assertRefused( $this->call( 'rebuild-link-index', $input ), 'affibloom_invalid_input', 400 );
		}

		$this->assertSame( 'idle', $this->link_kit->state->status );
		$this->assertSame( 0, $this->link_kit->dispatched );
		$this->assertSame( array(), $this->link_kit->rows->calls );
		$this->assertSame( array(), $this->link_kit->indexed );
	}

	public function test_the_rebuild_is_closed_world_and_is_never_rate_limited_or_held_by_the_slots(): void {
		$this->transients['affibloom_ability_rate_7'] = array(
			'start' => self::NOW - 20,
			'count' => 30,
		);

		$this->assertSame( array( 'started' => true ), $this->call( 'rebuild-link-index', array( 'scope' => 'all' ) ) );
	}

	// Secrets.

	public function test_no_secret_is_in_any_output_error_log_line_or_description(): void {
		$answers = array();
		$tabs    = array(
			array( 'amazon', array( 'tracking_id' => 'site-21', 'secret' => self::SECRET, 'credential_id' => self::CREDENTIAL_ID, 'partner_tag' => 'x-20' ) ),
			array( 'general', array( 'new_tab' => false, 'client_secret' => self::SECRET ) ),
			array( 'display', array( 'disclosure_text' => 'We earn a fee.' ) ),
		);
		foreach ( array( 'ok', 'reject', 'unavailable' ) as $mode ) {
			$this->catalog->answer = $mode;
			$this->credentials     = new InMemoryCredentials( new Credentials( self::CREDENTIAL_ID, self::SECRET, 'tag-20', '3.1' ) );
			foreach ( $tabs as [ $tab, $values ] ) {
				$answers[] = $this->call( 'update-settings', array( 'tab' => $tab, 'values' => $values ) );
			}
		}
		$answers[] = $this->call( 'update-settings', array( 'tab' => 'general', 'values' => array( 'permission' => 'administrator', 'client_secret' => self::SECRET ) ) );
		$this->caps = array( 'affibloom_settings' );
		$answers[]  = $this->call( 'update-settings', array( 'tab' => 'general', 'values' => array( 'permission' => 'administrator', 'client_secret' => self::SECRET ) ) );
		$answers[]  = $this->call( 'update-display-settings', array( 'type' => 'grid', 'values' => array( 'theme' => 'Geek' ) ) );

		$seen = array( json_encode( $this->log_lines ), json_encode( $this->actions ) );
		foreach ( $answers as $answer ) {
			$seen[] = $answer instanceof WP_Error ? json_encode( array( $answer->get_error_code(), $answer->get_error_message(), $answer->get_error_data() ) ) : json_encode( $answer );
		}
		foreach ( array( 'update-settings', 'update-display-settings' ) as $name ) {
			$ability = $this->ability( $name );
			$seen[]  = json_encode( array( $ability->name, $ability->label, $ability->description, $ability->input_schema, $ability->output_schema, $ability->meta ) );
		}
		foreach ( $seen as $text ) {
			$this->assertStringNotContainsString( self::SECRET, $text );
			$this->assertStringNotContainsString( self::CREDENTIAL_ID, $text );
		}
		// The settings-saved hook carries the settings, which hold no credential.
		$this->assertNotSame( array(), $this->actions );
		$this->assertNotSame( array(), $this->catalog->verified, 'Amazon was only ever the fake' );
	}
}
