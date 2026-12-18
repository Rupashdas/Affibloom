<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Application\Display\DisplaySettingsService;
use Affibloom\Application\Settings\DetectionChoices;
use Affibloom\Application\Settings\SettingsService;
use Affibloom\Domain\Display\DisplaySettings;
use Affibloom\Domain\Display\DisplaySettingsRepository;
use Affibloom\Domain\Settings\Settings;
use Affibloom\Domain\Settings\SettingsRepository;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\SettingsAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Interface\Admin\Capabilities;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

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

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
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

		return ( new SettingsAbilities( static fn() => $settings, static fn() => $display ) )->abilities();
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
		$agents = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};

		return ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	/** @return list<string> What is wrong with a value against an input schema; empty when accepted. */
	private static function problems( array $schema, mixed $value, string $at = '$' ): array {
		$types = (array) ( $schema['type'] ?? array() );
		$ok    = array() === $types;
		foreach ( $types as $type ) {
			$ok = $ok || match ( $type ) {
				'integer' => is_int( $value ),
				'string'  => is_string( $value ),
				'object'  => is_array( $value ),
				default   => true,
			};
		}
		if ( ! $ok ) {
			return array( "$at: wrong type" );
		}
		$out = array();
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
		$this->assertSame( array( 'affibloom/get-settings', 'affibloom/get-display-settings' ), array_map( static fn( Ability $a ): string => $a->name, $this->abilities() ) );
		foreach ( $this->abilities() as $ability ) {
			$this->assertSame( Category::Settings, $ability->category );
			$this->assertSame( Toolset::Admin, $ability->toolset );
			$this->assertTrue( $ability->annotations->readonly );
		}
		$this->assertSame( 'affibloom-settings', Category::Settings->value );
		$this->assertSame( array( 'ext:Api::settings' ), $this->ability( 'affibloom/get-settings' )->covers );
		$this->assertSame( array( 'ext:Api::display_settings' ), $this->ability( 'affibloom/get-display-settings' )->covers );
		$this->assertSame( array(), CatalogRules::problems( $this->abilities() ) );
	}

	public function test_get_settings_takes_a_screens_tab_and_nothing_else(): void {
		$name   = 'affibloom/get-settings';
		$schema = $this->ability( $name )->input_schema;

		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( $this->settings()->tabs(), $schema['properties']['tab']['enum'] );
		$this->assertTrue( $this->accepts( $name, array() ) );
		$this->assertTrue( $this->accepts( $name, array( 'tab' => 'amazon' ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'tab' => 'logs' ) ) );
		$this->assertFalse( $this->accepts( $name, array( 'tab' => 'import' ) ) );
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
		$this->assertSame( $this->settings()->tabs(), array_keys( $answer['tabs'] ) );
		foreach ( $answer['tabs'] as $tab => $rows ) {
			$this->assertSame( array_keys( $expected[ $tab ] ), array_keys( $rows ), $tab );
		}
		$this->assertStringNotContainsString( 'cloak_prefix_history', (string) json_encode( $answer ) );
		$this->assertStringNotContainsString( 'old-prefix', (string) json_encode( $answer ) );
		$this->assertStringNotContainsString( 'something_else', (string) json_encode( $answer ) );
		$this->assertArrayNotHasKey( 'logs', $answer['tabs'] );
		$this->assertArrayNotHasKey( 'import', $answer['tabs'] );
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
}
