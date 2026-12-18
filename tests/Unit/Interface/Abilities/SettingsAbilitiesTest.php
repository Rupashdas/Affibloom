<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Icons\IconService;
use Affibloom\Application\Icons\SiteIcons;
use Affibloom\Application\LinkIndex\LinkIndexStatus;
use Affibloom\Application\Logs\LogFiles;
use Affibloom\Application\Logs\LogReader;
use Affibloom\Application\Settings\DetectionChoices;
use Affibloom\Application\Settings\SettingsService;
use Affibloom\Domain\Display\DisplaySettings;
use Affibloom\Domain\Icons\Icon;
use Affibloom\Domain\Icons\IconRepository;
use Affibloom\Domain\Icons\IconSet;
use Affibloom\Domain\LinkIndex\LinkIndexStats;
use Affibloom\Domain\LinkIndex\LinkLocationRepository;
use Affibloom\Domain\LinkIndex\RebuildState;
use Affibloom\Domain\LinkIndex\RebuildStateRepository;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Domain\Display\DisplayType;
use Affibloom\Domain\Display\Elements;
use Affibloom\Domain\Display\Theme;
use Affibloom\Domain\Display\DisplaySettingsRepository;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Domain\Settings\SettingsRepository;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\SettingsAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Admin\Capabilities;
use Affibloom\Interface\Admin\IconChoices;
use Affibloom\Tests\Unit\Fakes\DisplayPreviewKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Phase A, Task AG22: get-settings and get-display-settings.
 */
final class SettingsAbilitiesTest extends TestCase {

	private const SENTINEL = 'SENTINEL-d41d8cd98f00b204e9800998ecf8427e';

	/** @var array<string, mixed> What the settings option holds, as the abilities read it. */
	private array $stored = array();

	/** @var int How many times a write was asked of the settings or display repository. */
	private int $writes = 0;

	/** @var array<string, string> The post types the site offers. */
	private array $post_types = array( 'review' => 'Reviews' );

	/** @var array<string, string> The ACF fields the site offers. */
	private array $custom_fields = array();

	/** @var list<Icon> The icons the site holds. */
	private array $icon_set = array();

	/** @var RebuildState The link index's rebuild state. */
	private RebuildState $rebuild;

	/** @var LinkIndexStats The link index's counts. */
	private LinkIndexStats $index_stats;

	/** @var string The log file the logs hold ('' for none). */
	private string $log_file = '';

	/** @var bool Whether Enable Logs is on. */
	private bool $logging = true;

	/** @var DisplayPreviewKit|null The preview's parts, built from the stored settings when first asked. */
	private ?DisplayPreviewKit $kit = null;

	protected function setUp(): void {
		parent::setUp();
		DisplayPreviewKit::stub();
		$this->rebuild     = new RebuildState();
		$this->index_stats = new LinkIndexStats();
	}

	private function kit(): DisplayPreviewKit {
		return $this->kit ??= new DisplayPreviewKit( $this->stored );
	}

	private function settings(): SettingsService {
		$test    = $this;
		$repo    = new class( $this->stored, $test ) implements SettingsRepository {
			public function __construct( private array $stored, private SettingsAbilitiesTest $test ) {}
			public function get(): Settings {
				return Settings::from_array( $this->stored );
			}
			public function save( Settings $settings ): void {
				$this->test->wrote();
			}
		};
		$choices = new class( $this->post_types, $this->custom_fields ) implements DetectionChoices {
			public function __construct( private array $types, private array $fields ) {}
			public function post_types(): array {
				return $this->types;
			}
			public function custom_fields(): array {
				return $this->fields;
			}
			public function has_acf(): bool {
				return array() !== $this->fields;
			}
		};

		return new SettingsService( $repo, $choices );
	}

	public function wrote(): void {
		++$this->writes;
	}

	private function display(): DisplaySettingsService {
		$test    = $this;
		$flat    = new class( $this->stored ) implements SettingsRepository {
			public function __construct( private array $stored ) {}
			public function get(): Settings {
				return Settings::from_array( $this->stored );
			}
			public function save( Settings $settings ): void {}
		};
		$display = new class( $test ) implements DisplaySettingsRepository {
			public function __construct( private SettingsAbilitiesTest $test ) {}
			public function get(): DisplaySettings {
				return DisplaySettings::defaults();
			}
			public function save( DisplaySettings $settings ): void {
				$this->test->wrote();
			}
		};

		return new DisplaySettingsService( $display, $flat );
	}

	/** @return list<Ability> */
	private function abilities(): array {
		$settings = $this->settings();
		$display  = $this->display();

		$kit = $this->kit();

		$icons = $this->icon_choices();
		$index = $this->link_index();
		$logs  = $this->log_reader();

		return ( new SettingsAbilities( static fn() => $settings, static fn() => $display, static fn() => $kit->builder(), static fn() => $icons, static fn() => $index, static fn() => $logs, static fn() => 1000 ) )->abilities();
	}

	private function icon_choices(): IconChoices {
		Functions\when( 'wp_get_upload_dir' )->justReturn(
			array(
				'baseurl' => 'http://shop.local/wp-content/uploads',
				'basedir' => 'C:/site/wp-content/uploads',
			)
		);
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'http://shop.local' . $path );
		Functions\when( 'wp_get_attachment_url' )->justReturn( '' );
		Functions\when( 'get_attached_file' )->justReturn( '' );
		$store = new class( new IconSet( $this->icon_set ) ) implements IconRepository {
			public function __construct( private IconSet $set ) {}
			public function load(): ?IconSet {
				return $this->set;
			}
			public function save( IconSet $set ): void {}
		};
		$site  = new class() implements SiteIcons {
			public function found(): array {
				return array();
			}
		};

		return new IconChoices( new IconService( $store, $site ) );
	}

	private function link_index(): LinkIndexStatus {
		$test   = $this;
		$states = new class( $this->rebuild, $test ) implements RebuildStateRepository {
			public function __construct( private RebuildState $state, private SettingsAbilitiesTest $test ) {}
			public function get(): RebuildState {
				return $this->state;
			}
			public function save( RebuildState $state ): void {
				$this->test->wrote();
			}
		};
		$rows   = Mockery::mock( LinkLocationRepository::class );
		$rows->shouldReceive( 'stats' )->andReturn( $this->index_stats );

		return new LinkIndexStatus( $states, $rows );
	}

	private function log_reader(): LogReader {
		$files = new class( $this->log_file ) implements LogFiles {
			public function __construct( private string $file ) {}
			public function newest( LogType $type ): string {
				return '';
			}
			public function newest_file( LogType $type ): string {
				return $this->file;
			}
			public function expired( int $now ): array {
				return array();
			}
			public function prune( int $now ): int {
				return 0;
			}
		};

		return new LogReader( $files );
	}

	private function ability( string $name ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( $name === $ability->name ) {
				return $ability;
			}
		}
		$this->fail( "No ability $name" );
	}

	private function run_ability( string $name, ?array $input = array() ): mixed {

		return ( new Runner( AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	/** @return list<string> What is wrong with a value against an input schema; empty when accepted. */
	private static function problems( array $schema, mixed $value, string $at = '$' ): array {
		$types = (array) ( $schema['type'] ?? array() );
		$ok    = array() === $types;
		foreach ( $types as $type ) {
			$ok = $ok || match ( $type ) {
				'integer' => is_int( $value ),
				'string'  => is_string( $value ),
				'boolean' => is_bool( $value ),
				'object'  => is_array( $value ),
				default   => true,
			};
		}
		if ( ! $ok ) {
			return array( "$at: wrong type" );
		}
		$out = array();
		if ( isset( $schema['maxLength'] ) && is_string( $value ) && strlen( $value ) > $schema['maxLength'] ) {
			$out[] = "$at: too long";
		}
		if ( isset( $schema['minimum'] ) && is_int( $value ) && $value < $schema['minimum'] ) {
			$out[] = "$at: below minimum";
		}
		if ( isset( $schema['maximum'] ) && is_int( $value ) && $value > $schema['maximum'] ) {
			$out[] = "$at: above maximum";
		}
		if ( isset( $schema['maxProperties'] ) && is_array( $value ) && count( $value ) > $schema['maxProperties'] ) {
			$out[] = "$at: too many properties";
		}
		if ( isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
			$out[] = "$at: not in enum";
		}
		if ( is_array( $value ) && in_array( 'object', $types, true ) ) {
			foreach ( $value as $name => $item ) {
				if ( isset( $schema['properties'][ $name ] ) ) {
					$out = array_merge( $out, self::problems( $schema['properties'][ $name ], $item, "$at.$name" ) );
				} elseif ( false === ( $schema['additionalProperties'] ?? true ) ) {
					$out[] = "$at.$name: unknown key";
				}
			}
		}

		return $out;
	}

	private function accepts( string $name, array $input ): bool {
		return array() === self::problems( $this->ability( $name )->input_schema, $input );
	}

	public function test_the_abilities_and_what_they_cover(): void {
		$this->assertSame( array( 'affibloom/get-settings', 'affibloom/get-display-settings', 'affibloom/preview-display', 'affibloom/list-icons', 'affibloom/get-link-index-status', 'affibloom/get-logs' ), array_map( static fn( Ability $a ): string => $a->name, $this->abilities() ) );
		foreach ( $this->abilities() as $ability ) {
			$this->assertSame( Category::Settings, $ability->category );
			$this->assertTrue( $ability->annotations->readonly );
		}
		$this->assertSame( 'affibloom-settings', Category::Settings->value );
		$this->assertSame( array( 'ext:Api::settings' ), $this->ability( 'affibloom/get-settings' )->covers );
		$this->assertSame( array( 'ext:Api::display_settings' ), $this->ability( 'affibloom/get-display-settings' )->covers );
		$this->assertSame( array( 'rest:POST /display-preview' ), $this->ability( 'affibloom/preview-display' )->covers );
		$this->assertSame( array(), $this->ability( 'affibloom/list-icons' )->covers );
		$this->assertSame( array( 'rest:GET /link-index' ), $this->ability( 'affibloom/get-link-index-status' )->covers );
		$this->assertSame( array(), $this->ability( 'affibloom/get-logs' )->covers );
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );
	}

	public function test_get_settings_takes_a_screens_tab_and_nothing_else(): void {
		$name   = 'affibloom/get-settings';
		$schema = $this->ability( $name )->input_schema;

		$this->assertFalse( $schema['additionalProperties'] );
		// The Settings screens' tabs and the two hidden pages' that update-settings also saves (logs, import); never the wizard's.
		$this->assertSame( array_merge( $this->settings()->tabs(), array( 'logs', 'import' ) ), $schema['properties']['tab']['enum'] );
		$this->assertTrue( $this->accepts( $name, array() ) );
		$this->assertTrue( $this->accepts( $name, array( 'tab' => 'amazon' ) ) );
		$this->assertTrue( $this->accepts( $name, array( 'tab' => 'logs' ) ) );
		$this->assertTrue( $this->accepts( $name, array( 'tab' => 'import' ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'tab' => 'setup_amazon' ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'tab' => 'setup_display' ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'tab' => 'setup_analytics' ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'tab' => 5 ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'extra' => 1 ) ) );
	}

	public function test_get_display_settings_takes_no_input(): void {
		$name   = 'affibloom/get-display-settings';
		$schema = $this->ability( $name )->input_schema;

		$this->assertArrayNotHasKey( 'properties', $schema );
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertTrue( $this->accepts( $name, array() ) );
		$this->assertFalse( $this->accepts( $name, array( 'x' => 1 ) ) );
	}

	public function test_only_whoever_may_change_settings_may_read_them(): void {
		$can = array( Capabilities::SETTINGS );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);
		$allowed = array();
		foreach ( array( array( Capabilities::SETTINGS ), array( 'edit_posts' ), array( 'read' ) ) as $caps ) {
			$can = $caps;
			foreach ( $this->abilities() as $ability ) {
				$allowed[ implode( ',', $caps ) ][ $ability->name ] = ( $ability->permission )( array() );
			}
		}
		$this->assertTrue( $allowed[ Capabilities::SETTINGS ]['affibloom/get-settings'] );
		$this->assertTrue( $allowed[ Capabilities::SETTINGS ]['affibloom/get-display-settings'] );
		$this->assertFalse( $allowed['edit_posts']['affibloom/get-settings'] );
		$this->assertFalse( $allowed['read']['affibloom/get-display-settings'] );
	}

	public function test_each_field_answers_value_default_type_and_what_it_allows(): void {
		$this->stored = array(
			'tracking_id' => 'shop-20',
			'permission'  => 'editor',
		);
		$ability      = $this->ability( 'affibloom/get-settings' );
		$answer       = $this->run_ability( 'affibloom/get-settings', array( 'tab' => 'amazon' ) );

		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( array( 'amazon' ), array_keys( $answer['tabs'] ) );
		$this->assertSame(
			array(
				'value'   => 'shop-20',
				'default' => '',
				'type'    => 'string',
				'allowed' => null,
				'range'   => null,
			),
			$answer['tabs']['amazon']['tracking_id']
		);
		$this->assertSame( 'integer', $answer['tabs']['amazon']['days_before_out_of_stock_alerts']['type'] );
		$this->assertSame(
			array(
				'min' => 0,
				'max' => 30,
			),
			$answer['tabs']['amazon']['days_before_out_of_stock_alerts']['range']
		);
		$this->assertSame( 'list', $answer['tabs']['amazon']['tracking_id_whitelist']['type'] );
		$this->assertContains( 'us', $answer['tabs']['amazon']['default_country']['allowed'] );

		$general = $this->run_ability( 'affibloom/get-settings', array( 'tab' => 'general' ) );
		$this->assertSame( 'editor', $general['tabs']['general']['permission']['value'] );
		$this->assertSame( 'administrator', $general['tabs']['general']['permission']['default'] );
		$this->assertSame( array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' ), $general['tabs']['general']['permission']['allowed'] );
		$this->assertSame( 'boolean', $general['tabs']['general']['new_tab']['type'] );
		$this->assertTrue( $general['tabs']['general']['new_tab']['value'] );
	}

	public function test_only_the_screens_fields_are_answered(): void {
		// The option may hold more than the screens' fields (history, and anything a helper stored): none of it is answered.
		$this->stored = array(
			'cloak_prefix_history' => array( 'old-prefix' ),
			'something_else'       => 'x',
			'tracking_id'          => 'shop-20',
		);
		$expected     = $this->settings()->fields();
		$answer       = $this->run_ability( 'affibloom/get-settings', array() );
		$ability      = $this->ability( 'affibloom/get-settings' );

		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( array_merge( $this->settings()->tabs(), array( 'logs', 'import' ) ), array_keys( $answer['tabs'] ) );
		foreach ( $answer['tabs'] as $tab => $rows ) {
			$this->assertSame( array_keys( $expected[ $tab ] ), array_keys( $rows ), $tab );
		}
		$this->assertStringNotContainsString( 'cloak_prefix_history', (string) json_encode( $answer ) );
		$this->assertStringNotContainsString( 'old-prefix', (string) json_encode( $answer ) );
		$this->assertStringNotContainsString( 'something_else', (string) json_encode( $answer ) );
		foreach ( array( 'setup_display', 'setup_amazon', 'setup_analytics' ) as $wizard ) {
			$this->assertArrayNotHasKey( $wizard, $answer['tabs'] );
		}
	}

	public function test_the_logs_and_import_tabs_are_answered_like_the_others(): void {
		$this->stored = array(
			'enable_logs'           => true,
			'default_thumbnail'     => 'https://example.org/box.png',
			'tracking_id_blacklist' => array( 'old-20' ),
			'education_hidden'      => array( 'links' ),
		);
		$ability      = $this->ability( 'affibloom/get-settings' );
		$logs         = $this->run_ability( 'affibloom/get-settings', array( 'tab' => 'logs' ) );
		$import       = $this->run_ability( 'affibloom/get-settings', array( 'tab' => 'import' ) );

		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $logs ) );
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $import ) );
		$this->assertSame( array( 'logs' ), array_keys( $logs['tabs'] ) );
		$this->assertSame( array( 'enable_logs' ), array_keys( $logs['tabs']['logs'] ) );
		$this->assertTrue( $logs['tabs']['logs']['enable_logs']['value'] );
		$this->assertSame( 'boolean', $logs['tabs']['logs']['enable_logs']['type'] );
		$this->assertNull( $logs['choices'] );
		$this->assertSame( array( 'import' ), array_keys( $import['tabs'] ) );
		$this->assertSame( array( 'tracking_id_blacklist', 'default_thumbnail', 'education_hidden' ), array_keys( $import['tabs']['import'] ) );
		$this->assertSame( array( 'old-20' ), $import['tabs']['import']['tracking_id_blacklist']['value'] );
		$this->assertSame( 'https://example.org/box.png', $import['tabs']['import']['default_thumbnail']['value'] );
		$this->assertSame( 'list', $import['tabs']['import']['education_hidden']['type'] );
		$this->assertSame( array( 'links', 'domains', 'content' ), $import['tabs']['import']['education_hidden']['allowed'], 'The boxes a list may name' );
		$this->assertNull( $import['choices'] );
	}

	public function test_the_choices_come_with_the_general_tab_only(): void {
		$this->post_types    = array( 'review' => 'Reviews' );
		$this->custom_fields = array( 'asin' => 'ASIN' );
		$ability             = $this->ability( 'affibloom/get-settings' );

		$general = $this->run_ability( 'affibloom/get-settings', array( 'tab' => 'general' ) );
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $general ) );
		$this->assertSame(
			array(
				'post_types'    => array(
					array(
						'name'  => 'review',
						'label' => 'Reviews',
					),
				),
				'custom_fields' => array(
					array(
						'name'  => 'asin',
						'label' => 'ASIN',
					),
				),
				'has_acf'       => true,
				'truncated'     => false,
			),
			$general['choices']
		);
		$this->assertSame( array( 'review', 'asin' ), array( $general['choices']['post_types'][0]['name'], $general['choices']['custom_fields'][0]['name'] ) );

		$this->assertSame( array_keys( $this->run_ability( 'affibloom/get-settings', array() ) ), array( 'tabs', 'choices' ) );
		$this->assertNotNull( $this->run_ability( 'affibloom/get-settings', array() )['choices'] );
		$amazon = $this->run_ability( 'affibloom/get-settings', array( 'tab' => 'amazon' ) );
		$this->assertNull( $amazon['choices'] );
		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $amazon ) );
	}

	public function test_a_long_list_of_choices_is_cut_and_says_so(): void {
		foreach ( range( 1, 130 ) as $n ) {
			$this->custom_fields[ "field_$n" ] = "Field $n";
		}
		$answer = $this->run_ability( 'affibloom/get-settings', array( 'tab' => 'general' ) );

		$this->assertCount( 100, $answer['choices']['custom_fields'] );
		$this->assertSame( 'field_1', $answer['choices']['custom_fields'][0]['name'] );
		$this->assertTrue( $answer['choices']['truncated'] );
	}

	public function test_a_read_writes_nothing(): void {
		$this->run_ability( 'affibloom/get-settings', array() );
		$this->run_ability( 'affibloom/get-display-settings', array() );

		$this->assertSame( 0, $this->writes );
	}

	/**
	 * The settings screen holds credentials. None is a field of the Settings option today (Amazon's live in their own
	 * option), but a field named like one must answer only whether it is set, and nothing of the option or the
	 * credentials' storage may reach an answer.
	 */
	public function test_no_secret_is_answered(): void {
		$secret_keys  = array( 'secret', 'api_key', 'licence_key', 'license_key', 'token', 'password', 'credential_id', 'credentials', 'access_token' );
		$this->stored = array_fill_keys( $secret_keys, self::SENTINEL );
		// The Amazon credentials' option, whatever it is called, holds the sentinel too.
		Functions\when( 'get_option' )->justReturn( array_fill_keys( $secret_keys, self::SENTINEL ) );

		foreach ( array( 'affibloom/get-settings', 'affibloom/get-display-settings' ) as $name ) {
			$json = (string) json_encode( $this->run_ability( $name, array() ) );
			$this->assertStringNotContainsString( self::SENTINEL, $json, $name );
			$this->assertStringNotContainsString( 'credential', $json, $name );
		}

		// A field named like a secret answers whether it is set, and nothing else.
		$row = SettingsAbilities::field( 'api_secret', 'text', self::SENTINEL, '' );
		$this->assertSame( array( 'set', 'type', 'allowed', 'range' ), array_keys( $row ) );
		$this->assertTrue( $row['set'] );
		$this->assertStringNotContainsString( self::SENTINEL, (string) json_encode( $row ) );
		$this->assertFalse( SettingsAbilities::field( 'license_key', 'text', '', '' )['set'] );
		$this->assertStringNotContainsString( 'default', (string) json_encode( SettingsAbilities::field( 'token', 'text', 'a', 'b' ) ) );
		$this->assertArrayHasKey( 'value', SettingsAbilities::field( 'tracking_id', 'tracking_id', 'shop-20', '' ) );
	}

	public function test_display_settings_answer_every_type_and_the_display_tabs_settings(): void {
		$this->stored = array(
			'show_price'      => false,
			'disclosure_text' => 'We earn a commission.',
			'tracking_id'     => 'shop-20',
		);
		$ability      = $this->ability( 'affibloom/get-display-settings' );
		$answer       = $this->run_ability( 'affibloom/get-display-settings', array() );

		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( array( 'display', 'settings' ), array_keys( $answer ) );
		$this->assertSame( array( 'columns', 'single', 'grid', 'list' ), array_keys( $answer['display'] ) );
		$this->assertSame( $this->display()->current()->to_array(), $answer['display'] );
		// Price that was never saved follows Show Price: the type's elements leave it out, as the extension API's read does.
		$this->assertArrayNotHasKey( 'price', $answer['display']['grid']['elements'] );
		$this->assertSame( array_keys( $this->settings()->fields()['display'] ), array_keys( $answer['settings'] ) );
		$this->assertSame( 'We earn a commission.', $answer['settings']['disclosure_text'] );
		$this->assertFalse( $answer['settings']['show_price'] );
		$this->assertStringNotContainsString( 'shop-20', (string) json_encode( $answer ) );
	}

	public function test_preview_display_takes_the_display_tabs_own_values_and_nothing_else(): void {
		$name   = 'affibloom/preview-display';
		$schema = $this->ability( $name )->input_schema;

		$this->assertSame( 'object', $schema['type'] );
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array( 'single', 'grid', 'list' ), $schema['properties']['type']['enum'] );
		foreach ( array( 'display', 'settings' ) as $key ) {
			$this->assertFalse( $schema['properties'][ $key ]['additionalProperties'], $key );
			$this->assertGreaterThan( 0, $schema['properties'][ $key ]['maxProperties'], $key );
		}
		$this->assertSame( Theme::NAMES, $schema['properties']['display']['properties']['theme']['enum'] );
		$this->assertSame( array( 'disclosure_text', 'show_disclosure_grid' ), array_keys( $schema['properties']['settings']['properties'] ) );
		$this->assertSame( Elements::KEYS, array_keys( $schema['properties']['display']['properties']['elements']['properties'] ) );

		$valid = array(
			'type'     => 'grid',
			'display'  => array(
				'theme'   => 'Geek',
				'columns' => 2,
				'palette' => array(
					'main'                => '#ff0000',
					'primary_button_text' => 'Buy now',
				),
				'density' => array(
					'preset' => 'compact',
					'values' => array( 'gap' => 10 ),
				),
				'layout'  => array(
					'desktop' => array( 'align' => 'center' ),
					'phone'   => array( 'imageFit' => 'cover' ),
				),
			),
			'settings' => array(
				'disclosure_text'      => 'We earn a commission.',
				'show_disclosure_grid' => true,
			),
		);
		$this->assertTrue( $this->accepts( $name, array() ) );
		$this->assertTrue( $this->accepts( $name, $valid ) );

		$bad = array(
			'an unknown root key'      => array( 'extra' => 1 ),
			'an unknown type'          => array( 'type' => 'table' ),
			'an unknown display key'   => array( 'display' => array( 'bogus' => 1 ) ),
			'an unknown palette key'   => array( 'display' => array( 'palette' => array( 'bogus' => 'x' ) ) ),
			'an unknown element'       => array( 'display' => array( 'elements' => array( 'bogus' => true ) ) ),
			'an unknown layout key'    => array( 'display' => array( 'layout' => array( 'desktop' => array( 'bogus' => 'x' ) ) ) ),
			'an unknown density value' => array( 'display' => array( 'density' => array( 'values' => array( 'bogus' => 1 ) ) ) ),
			'an unknown theme'         => array( 'display' => array( 'theme' => 'Comic Sans' ) ),
			'an unknown preset'        => array( 'display' => array( 'density' => array( 'preset' => 'huge' ) ) ),
			'an unknown layout option' => array( 'display' => array( 'layout' => array( 'desktop' => array( 'align' => 'up' ) ) ) ),
			'a long colour'            => array( 'display' => array( 'palette' => array( 'main' => str_repeat( 'a', 200 ) ) ) ),
			'a long button label'      => array( 'display' => array( 'palette' => array( 'badge_text' => str_repeat( 'a', 501 ) ) ) ),
			'a long disclosure'        => array( 'settings' => array( 'disclosure_text' => str_repeat( 'a', 5001 ) ) ),
			'an unknown setting'       => array( 'settings' => array( 'show_price' => true ) ),
			'a text for a switch'      => array( 'settings' => array( 'show_disclosure_grid' => 'yes' ) ),
			'a column count too high'  => array( 'display' => array( 'columns' => 9 ) ),
			'a density value too high' => array( 'display' => array( 'density' => array( 'values' => array( 'gap' => 999 ) ) ) ),
			'too many display keys'    => array( 'display' => array_fill( 0, 40, 1 ) ),
		);
		foreach ( $bad as $why => $input ) {
			$this->assertFalse( $this->accepts( $name, $input ), $why );
		}
	}

	public function test_preview_display_is_for_whoever_may_change_settings(): void {
		$can = array( Capabilities::SETTINGS );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);
		$ability = $this->ability( 'affibloom/preview-display' );

		$this->assertTrue( ( $ability->permission )( array() ) );
		$can = array( 'edit_posts' );
		$this->assertFalse( ( $ability->permission )( array() ) );
		$this->assertSame( Category::Settings, $ability->category );
	}

	public function test_preview_display_draws_single_grid_and_list_in_the_shared_frame(): void {
		$ability = $this->ability( 'affibloom/preview-display' );
		foreach ( array( 'single', 'grid', 'list' ) as $type ) {
			$answer = $this->run_ability( 'affibloom/preview-display', array( 'type' => $type ) );

			$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ), $type );
			$this->assertSame( array( 'html', 'styles', 'script', 'root' ), array_keys( $answer ), $type );
			$this->assertNotSame( '', $answer['html'], $type );
			$this->assertCount( 2, $answer['styles'], $type );
			$this->assertStringContainsString( ':root', $answer['root'], $type );
		}
		$this->assertStringStartsWith( 'BOX Essentialism', $this->run_ability( 'affibloom/preview-display', array() )['html'] );
		$this->assertStringStartsWith(
			'GRID 2 [',
			$this->run_ability(
				'affibloom/preview-display',
				array(
					'type'    => 'grid',
					'display' => array( 'columns' => 2 ),
				)
			)['html']
		);
		$this->assertStringStartsWith( 'LIST 3:', $this->run_ability( 'affibloom/preview-display', array( 'type' => 'list' ) )['html'] );
	}

	public function test_preview_display_answers_what_the_route_answers_for_the_same_values(): void {
		$kit    = $this->kit();
		$values = array( 'columns' => 2 );
		$route  = $kit->builder()->build( DisplayType::grid(), $values, array(), true );

		$this->assertSame(
			$route,
			$this->run_ability(
				'affibloom/preview-display',
				array(
					'type'    => 'grid',
					'display' => $values,
				)
			)
		);
	}

	public function test_preview_display_keeps_a_switch_the_input_leaves_out(): void {
		$this->stored = array(
			'show_disclosure_grid' => true,
			'disclosure_text'      => 'Saved words',
		);
		$kit          = $this->kit();
		$kit->stored->save( $kit->stored->get()->with_config( DisplayType::grid(), $kit->stored->get()->config( DisplayType::grid() )->with_elements( Elements::defaults()->with( 'badge', false ) ) ) );

		// Only a new text is sent: the saved switch stays on (the route would read it as off).
		$text = $this->run_ability(
			'affibloom/preview-display',
			array(
				'type'     => 'grid',
				'settings' => array( 'disclosure_text' => 'New words' ),
			)
		);
		$this->assertStringContainsString( '[New words]', $text['html'] );
		$route = $kit->builder()->build( DisplayType::grid(), array(), array( 'disclosure_text' => 'New words' ), true );
		$this->assertStringContainsString( '[none]', $route['html'] );

		// Only the switch is sent: the saved text stays.
		$off = $this->run_ability(
			'affibloom/preview-display',
			array(
				'type'     => 'grid',
				'settings' => array( 'show_disclosure_grid' => false ),
			)
		);
		$this->assertStringContainsString( '[none]', $off['html'] );

		// One element is named: the badge the site hides stays hidden, the one named is hidden too, the rest are as saved.
		$none = $this->run_ability( 'affibloom/preview-display', array( 'type' => 'grid' ) );
		$some = $this->run_ability(
			'affibloom/preview-display',
			array(
				'type'    => 'grid',
				'display' => array( 'elements' => array( 'title' => false ) ),
			)
		);
		$this->assertStringContainsString( 'HIDE:badge', $none['html'] );
		$this->assertStringNotContainsString( 'title', $none['html'] );
		$this->assertStringContainsString( 'badge', $some['html'] );
		$this->assertMatchesRegularExpression( '/HIDE:[a-z,]*title/', $some['html'] );
		$shown = $this->run_ability(
			'affibloom/preview-display',
			array(
				'type'    => 'grid',
				'display' => array( 'elements' => array( 'badge' => true ) ),
			)
		);
		$this->assertStringNotContainsString( 'HIDE:badge', $shown['html'] );
	}

	public function test_preview_display_saves_nothing_and_leaves_the_saved_settings_as_they_were(): void {
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'add_option' )->never();
		Functions\expect( 'set_transient' )->never();
		Functions\expect( 'update_post_meta' )->never();
		Functions\expect( 'wp_cache_set' )->never();
		$kit      = $this->kit();
		$display  = $kit->stored->stored;
		$settings = $kit->settings->stored;
		$before   = array( $kit->display->current()->to_array(), $kit->settings->get()->to_array() );

		foreach ( array( 'single', 'grid', 'list' ) as $type ) {
			$this->run_ability(
				'affibloom/preview-display',
				array(
					'type'     => $type,
					'display'  => array(
						'theme'   => 'Geek',
						'columns' => 1,
						'palette' => array( 'main' => '#123456' ),
					),
					'settings' => array(
						'disclosure_text'      => 'Unsaved',
						'show_disclosure_grid' => true,
					),
				)
			);
		}

		$this->assertSame( $display, $kit->stored->stored );
		$this->assertSame( $settings, $kit->settings->stored );
		$this->assertSame( $before, array( $kit->display->current()->to_array(), $kit->settings->get()->to_array() ) );
		$this->assertSame( 3, $kit->display->current()->columns() );
		$this->assertSame( 'Cactus', $kit->display->current()->config( DisplayType::single() )->theme()->name() );
		$this->assertNotSame( 'Unsaved', $kit->settings->get()->string( 'disclosure_text' ) );
		$this->assertSame( 0, $this->writes );
	}

	public function test_the_samples_are_the_plugins_own_so_no_product_and_no_request_is_needed(): void {
		Functions\expect( 'wp_remote_get' )->never();
		Functions\expect( 'wp_remote_request' )->never();
		Functions\expect( 'get_posts' )->never();

		$answer = $this->run_ability( 'affibloom/preview-display', array( 'type' => 'list' ) );

		$this->assertStringContainsString( 'Essentialism', $answer['html'] );
		$this->assertStringContainsString( 'Atomic Habits', $answer['html'] );
	}

	protected function tearDown(): void {
		if ( '' !== $this->log_file && is_file( $this->log_file ) ) {
			unlink( $this->log_file );
		}
		parent::tearDown();
	}

	public function test_list_icons_answers_class_name_src_imported_and_missing(): void {
		$this->icon_set = array(
			Icon::imported( 'amazon-icon', '/wp-content/themes/x/amazon.svg', 0 ),
			new Icon( 'mine-icon', 'Mine', 'http://shop.local/wp-content/uploads/mine.svg', 0, false ),
		);
		$ability        = $this->ability( 'affibloom/list-icons' );

		$this->assertArrayNotHasKey( 'properties', $ability->input_schema );
		$this->assertFalse( $ability->input_schema['additionalProperties'] );
		$this->assertTrue( $this->accepts( 'affibloom/list-icons', array() ) );
		$this->assertFalse( $this->accepts( 'affibloom/list-icons', array( 'x' => 1 ) ) );

		$answer = $this->run_ability( 'affibloom/list-icons', array() );

		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( array( 'icons' ), array_keys( $answer ) );
		$this->assertSame(
			array(
				'class'    => 'amazon-icon',
				'name'     => 'Amazon',
				'src'      => 'http://shop.local/wp-content/themes/x/amazon.svg',
				'imported' => true,
				'missing'  => false,
			),
			$answer['icons'][0]
		);
		$this->assertFalse( $answer['icons'][1]['imported'] );
		foreach ( $answer['icons'] as $row ) {
			$this->assertMatchesRegularExpression( '#^https?://#', $row['src'] );
		}
		$this->assertSame( 0, $this->writes );
	}

	public function test_get_link_index_status_answers_the_figures_and_the_counts_without_a_write(): void {
		$this->rebuild     = new RebuildState( RebuildState::RUNNING, RebuildState::FULL, 100, 400, gmdate( 'Y-m-d H:i:s', 900 ) );
		$this->index_stats = new LinkIndexStats( 3, 40, 12, 5, array( 'amazon' => 30 ), '2026-12-01 10:00:00' );
		$ability           = $this->ability( 'affibloom/get-link-index-status' );

		$this->assertFalse( $ability->input_schema['additionalProperties'] );
		$this->assertTrue( $this->accepts( 'affibloom/get-link-index-status', array() ) );
		$this->assertFalse( $this->accepts( 'affibloom/get-link-index-status', array( 'x' => 1 ) ) );

		$answer = $this->run_ability( 'affibloom/get-link-index-status', array() );

		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( 'running', $answer['status'] );
		$this->assertSame( 300, $answer['eta'] );
		$this->assertSame( 40, $answer['links_indexed'] );
		$this->assertSame( 12, $answer['tied'] );
		$this->assertSame( array( 'amazon' => 30 ), $answer['by_type'] );
		$this->assertSame( 0, $this->writes );
	}

	public function test_get_logs_takes_a_log_type_a_bounded_page_and_nothing_else(): void {
		$name   = 'affibloom/get-logs';
		$schema = $this->ability( $name )->input_schema;

		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array_map( static fn( LogType $t ): string => $t->value, LogType::cases() ), $schema['properties']['type']['enum'] );
		$this->assertSame( array( 'type' ), $schema['required'] );
		$this->assertSame( 1, $schema['properties']['lines']['minimum'] );
		$this->assertSame( 200, $schema['properties']['lines']['maximum'] );
		$this->assertSame( 50, $schema['properties']['lines']['default'] );
		$this->assertSame( 0, $schema['properties']['offset']['minimum'] );
		$this->assertGreaterThan( 0, $schema['properties']['offset']['maximum'] );

		$this->assertTrue( $this->accepts( $name, array( 'type' => 'amazon' ) ) );
		$this->assertTrue(
			$this->accepts(
				$name,
				array(
					'type'   => 'agent',
					'lines'  => 200,
					'offset' => 10,
				)
			)
		);
		$bad = array(
			'an unknown type'      => array( 'type' => 'wp_config' ),
			'a path'               => array( 'type' => '../../wp-config.php' ),
			'a path key'           => array(
				'type' => 'amazon',
				'path' => '/etc/passwd',
			),
			'too many lines'       => array(
				'type'  => 'amazon',
				'lines' => 201,
			),
			'no lines'             => array(
				'type'  => 'amazon',
				'lines' => 0,
			),
			'a negative offset'    => array(
				'type'   => 'amazon',
				'offset' => -1,
			),
			'an offset too far'    => array(
				'type'   => 'amazon',
				'offset' => 10000000,
			),
			'a text for the lines' => array(
				'type'  => 'amazon',
				'lines' => 'all',
			),
		);
		foreach ( $bad as $why => $input ) {
			$this->assertFalse( $this->accepts( $name, $input ), $why );
		}
	}

	public function test_get_logs_answers_cleaned_lines_newest_first_and_whether_logging_is_on(): void {
		$this->log_file = sys_get_temp_dir() . '/affibloom-ability-' . uniqid() . '.log.php';
		file_put_contents( $this->log_file, "<?php exit; ?>\n[a] older\n[b] call ?secret=SENTINEL42 failed for jane@example.com\n" );
		$this->stored = array( 'enable_logs' => true );
		$ability      = $this->ability( 'affibloom/get-logs' );

		$answer = $this->run_ability( 'affibloom/get-logs', array( 'type' => 'amazon_api_error' ) );

		$this->assertSame( array(), OutputSchema::violations( $ability->output_schema, $answer ) );
		$this->assertSame( array( 'type', 'lines', 'total', 'has_more', 'logging_enabled' ), array_keys( $answer ) );
		$this->assertSame( 'amazon_api_error', $answer['type'] );
		$this->assertSame( 2, $answer['total'] );
		$this->assertSame( '[a] older', $answer['lines'][1] );
		$this->assertStringNotContainsString( 'SENTINEL42', (string) json_encode( $answer ) );
		$this->assertStringNotContainsString( 'jane@', (string) json_encode( $answer ) );
		$this->assertTrue( $answer['logging_enabled'] );

		$this->stored = array( 'enable_logs' => false );
		$this->assertFalse( $this->run_ability( 'affibloom/get-logs', array( 'type' => 'agent' ) )['logging_enabled'] );
	}

	public function test_the_new_abilities_are_for_whoever_may_change_settings(): void {
		$can = array( Capabilities::SETTINGS );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);
		foreach ( array( 'affibloom/list-icons', 'affibloom/get-link-index-status', 'affibloom/get-logs' ) as $name ) {
			$ability = $this->ability( $name );
			$can     = array( Capabilities::SETTINGS );
			$this->assertTrue( ( $ability->permission )( array() ), $name );
			$can = array( 'edit_posts' );
			$this->assertFalse( ( $ability->permission )( array() ), $name );
			$this->assertTrue( $ability->annotations->readonly, $name );
		}
	}
}
