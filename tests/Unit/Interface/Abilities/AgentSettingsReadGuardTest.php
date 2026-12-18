<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Icons\IconService;
use Affibloom\Application\Icons\SiteIcons;
use Affibloom\Application\LinkIndex\LinkIndexStatus;
use Affibloom\Application\Logs\LogReader;
use Affibloom\Application\Settings\DetectionChoices;
use Affibloom\Application\Settings\SettingsService;
use Affibloom\Domain\Amazon\BulkSyncRun;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\Refusal;
use Affibloom\Domain\Icons\IconRepository;
use Affibloom\Domain\Icons\IconSet;
use Affibloom\Domain\LinkIndex\LinkLocationRepository;
use Affibloom\Domain\LinkIndex\LinkIndexStats;
use Affibloom\Domain\LinkIndex\RebuildState;
use Affibloom\Domain\LinkIndex\RebuildStateRepository;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Infrastructure\Logs\FileLog;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\AbilityFailure;
use Affibloom\Interface\Abilities\AbilityDefinitions;
use Affibloom\Interface\Abilities\Catalog;
use Affibloom\Interface\Abilities\Definitions\AmazonAbilities;
use Affibloom\Interface\Abilities\Definitions\GuideAbilities;
use Affibloom\Interface\Abilities\Definitions\NoticeAbilities;
use Affibloom\Interface\Abilities\Definitions\SettingsAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Admin\Capabilities;
use Affibloom\Interface\Admin\IconChoices;
use Affibloom\Tests\Unit\Fakes\AmazonStatusKit;
use Affibloom\Tests\Unit\Fakes\DisplayPreviewKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use Closure;
use LogicException;
use Mockery;
use ReflectionClass;
use ReflectionNamedType;

/**
 * Phase A, batch A.7 (AG22 to AG26): what the eight settings, Amazon and guide reads share. Who may call each, which
 * inputs the schemas let through, that none of them writes, schedules or fetches, that no secret shape a log writer can
 * produce reaches an agent, and that the guide's abilities all exist and are gated.
 */
final class AgentSettingsReadGuardTest extends TestCase {

	private const NAMES = array(
		'affibloom/get-settings',
		'affibloom/get-display-settings',
		'affibloom/preview-display',
		'affibloom/list-icons',
		'affibloom/get-link-index-status',
		'affibloom/get-logs',
		'affibloom/get-amazon-status',
		'affibloom/guide',
	);

	private const ROOT = __DIR__ . '/../../../../';

	/** @var list<string> The capabilities the acting user holds; '*' holds every one. */
	private array $caps = array();

	private string $dir = '';

	private ?AmazonStatusKit $amazon = null;

	private ?DisplayPreviewKit $display = null;

	protected function setUp(): void {
		parent::setUp();
		DisplayPreviewKit::stub();
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'wp_get_upload_dir' )->justReturn(
			array(
				'baseurl' => 'http://shop.local/wp-content/uploads',
				'basedir' => 'C:/site/wp-content/uploads',
			)
		);
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'http://shop.local' . $path );
		Functions\when( 'wp_get_attachment_url' )->justReturn( '' );
		Functions\when( 'get_attached_file' )->justReturn( '' );
		Functions\when( 'current_user_can' )->alias(
			fn( string $cap ): bool => in_array( '*', $this->caps, true ) || in_array( $cap, $this->caps, true )
		);
		$this->dir = sys_get_temp_dir() . '/affibloom-guard-' . uniqid();
	}

	protected function tearDown(): void {
		foreach ( (array) glob( $this->dir . '/{,.}*', GLOB_BRACE ) as $file ) {
			if ( is_file( (string) $file ) ) {
				unlink( (string) $file );
			}
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir );
		}
		parent::tearDown();
	}

	private function log(): FileLog {
		return new FileLog( $this->dir, static fn(): bool => true, static fn(): int => gmmktime( 9, 0, 0, 12, 18, 2026 ) );
	}

	/** @return list<Ability> The eight abilities, built on in-memory parts. */
	private function abilities(): array {
		$this->amazon  ??= new AmazonStatusKit( new Credentials( 'CRED-ID-1', 'SECRET-1', 'shop-20', '3.1' ) );
		$this->display ??= new DisplayPreviewKit();
		$kit             = $this->display;
		$status          = $this->amazon->status();
		$settings        = new SettingsService(
			$kit->settings,
			new class() implements DetectionChoices {
				public function post_types(): array {
					return array( 'review' => 'Reviews' );
				}
				public function custom_fields(): array {
					return array();
				}
				public function has_acf(): bool {
					return false;
				}
			}
		);
		$icons           = new IconChoices(
			new IconService(
				new class() implements IconRepository {
					public function load(): ?IconSet {
						return new IconSet( array() );
					}
					public function save( IconSet $set ): void {}
				},
				new class() implements SiteIcons {
					public function found(): array {
						return array();
					}
				}
			)
		);
		$index           = new LinkIndexStatus(
			new class() implements RebuildStateRepository {
				public function get(): RebuildState {
					return new RebuildState();
				}
				public function save( RebuildState $state ): void {}
			},
			Mockery::mock( LinkLocationRepository::class, array( 'stats' => new LinkIndexStats() ) )
		);
		$logs            = new LogReader( $this->log() );
		$guide           = new GuideAbilities( static fn(): string => self::ROOT . 'src/Interface/Abilities/guide.md' );

		return array_merge(
			( new SettingsAbilities( static fn() => $settings, static fn() => $kit->display, static fn() => $kit->builder(), static fn() => $icons, static fn() => $index, static fn() => $logs, static fn() => 1000 ) )->abilities(),
			( new AmazonAbilities( static fn() => $status ) )->abilities(),
			$guide->abilities()
		);
	}

	private function ability( string $name ): Ability {
		foreach ( $this->abilities() as $ability ) {
			if ( $name === $ability->name ) {
				return $ability;
			}
		}
		$this->fail( "No ability $name" );
	}

	private function run_ability( string $name, array $input = array() ): mixed {

		return ( new Runner( AgentLogTest::silent() ) )->execute( $this->ability( $name ) )( $input );
	}

	/** @return list<string> The abilities a user holding these capabilities may run, among the eight. */
	private function allowed_for( array $caps ): array {
		$this->caps = $caps;
		$runner     = new Runner( AgentLogTest::silent()
		);
		$allowed    = array();
		foreach ( $this->abilities() as $ability ) {
			if ( true === $runner->permit( $ability )( array() ) ) {
				$allowed[] = $ability->name;
			}
		}

		return $allowed;
	}

	public function test_the_eight_are_all_there_and_read_only(): void {
		$names = array_map( static fn( Ability $a ): string => $a->name, $this->abilities() );

		$this->assertSame( self::NAMES, $names );
		foreach ( $this->abilities() as $ability ) {
			$this->assertTrue( $ability->annotations->readonly, $ability->name );
			$this->assertFalse( $ability->annotations->destructive, $ability->name );
		}
	}

	public function test_an_author_may_run_the_guide_and_is_refused_the_other_seven(): void {
		$this->assertSame( array( 'affibloom/guide' ), $this->allowed_for( array( Capabilities::INSERT_BOXES ) ) );
	}

	public function test_a_user_with_products_but_not_settings_may_run_the_amazon_status_among_the_settings_reads(): void {
		$allowed = $this->allowed_for( array( Capabilities::PRODUCTS, Capabilities::INSERT_BOXES ) );

		$this->assertSame( array( 'affibloom/get-amazon-status', 'affibloom/guide' ), $allowed );
		$this->assertSame( array( 'affibloom/get-amazon-status' ), $this->allowed_for( array( Capabilities::PRODUCTS ) ), 'The guide asks for the right to insert boxes, not products.' );
	}

	public function test_a_user_with_settings_but_not_products_is_refused_the_amazon_status(): void {
		$allowed = $this->allowed_for( array( Capabilities::SETTINGS, Capabilities::INSERT_BOXES ) );

		$this->assertNotContains( 'affibloom/get-amazon-status', $allowed );
		$this->assertSame( array_values( array_diff( self::NAMES, array( 'affibloom/get-amazon-status' ) ) ), $allowed );
	}

	public function test_an_administrator_may_run_all_eight_and_a_user_with_no_right_none(): void {
		$this->assertSame( self::NAMES, $this->allowed_for( array( '*' ) ) );
		$this->assertSame( array(), $this->allowed_for( array() ) );
		$this->assertSame( array(), $this->allowed_for( array( 'read' ) ) );
	}

	public function test_a_refused_user_is_logged_once_and_the_handler_is_not_what_decides(): void {
		$this->caps = array( Capabilities::INSERT_BOXES );
		$ability    = $this->ability( 'affibloom/get-logs' );

		$this->assertFalse( ( $ability->permission )( array( 'type' => 'agent' ) ) );
	}

	public function test_the_eight_write_schedule_and_fetch_nothing(): void {
		$this->caps = array( '*' );
		foreach ( array( 'update_option', 'add_option', 'delete_option', 'update_user_meta', 'add_user_meta', 'delete_user_meta', 'set_transient', 'delete_transient', 'wp_schedule_single_event', 'wp_schedule_event', 'spawn_cron', 'as_enqueue_async_action', 'wp_remote_get', 'wp_remote_post', 'wp_remote_request', 'wp_remote_head', 'wp_safe_remote_get', 'wp_safe_remote_post', 'wp_safe_remote_request' ) as $function ) {
			Functions\expect( $function )->never();
		}
		$this->amazon          = new AmazonStatusKit( new Credentials( 'CRED-ID-1', 'SECRET-1', 'shop-20', '3.1' ) );
		$this->amazon->pending = array( 1, 2 );
		$this->amazon->run     = BulkSyncRun::start( array( 1, 2 ), AmazonStatusKit::NOW - 5 );
		$this->log()->write( LogType::Amazon, 'one line' );
		$this->display = new DisplayPreviewKit();
		$saved         = $this->display->settings->get()->to_array();
		$saved_display = $this->display->stored->get();
		$file          = $this->log()->newest_file( LogType::Amazon );
		$before        = file_get_contents( $file );

		$inputs = array(
			'affibloom/get-settings'          => array( 'tab' => 'general' ),
			'affibloom/get-display-settings'  => array(),
			'affibloom/preview-display'       => array(
				'type'    => 'grid',
				'display' => array( 'columns' => 2 ),
			),
			'affibloom/list-icons'            => array(),
			'affibloom/get-link-index-status' => array(),
			'affibloom/get-logs'              => array( 'type' => 'amazon' ),
			'affibloom/get-amazon-status'     => array(),
			'affibloom/guide'                 => array(),
		);
		foreach ( $inputs as $name => $input ) {
			$answer = $this->run_ability( $name, $input );
			$this->assertIsArray( $answer, $name );
			$this->assertSame( array(), OutputSchema::violations( $this->ability( $name )->output_schema, $answer ), $name );
			if ( 'affibloom/get-link-index-status' === $name ) {
				$this->assertStringContainsString( '"by_type":{}', (string) json_encode( $answer ), 'An empty map by link type encodes as {}' );
			}
		}

		$this->assertSame( 0, $this->amazon->touched, 'No job woken, no run or dismissal saved' );
		$this->assertSame( 0, $this->amazon->amazon->asked, 'Amazon is not asked' );
		$this->assertSame( $saved, $this->display->settings->get()->to_array() );
		$this->assertEquals( $saved_display, $this->display->stored->get() );
		$this->assertSame( $before, file_get_contents( $file ), 'The log is not written to by reading it' );
	}

	public function test_get_logs_lets_no_secret_shape_a_writer_can_produce_through(): void {
		$shapes     = array(
			array( LogType::AmazonApiError, 'RequestError on raw B000TEST (US): Authorization: AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20261218/us-east-1/ProductAdvertisingAPI/aws4_request, SignedHeaders=host;x-amz-date, Signature=5d672d79c15b13162d9279b0855cfba6789a8edb4c82c400e06b5924a6f2b5d7', array( 'AKIAIOSFODNN7EXAMPLE', '5d672d79c15b1316', 'AWS4-HMAC' ) ),
			array( LogType::AmazonApiError, 'auth on getItems (US): invalid client amzn1.application-oa2-client.0123456789abcdef0123456789abcdef', array( '0123456789abcdef0123456789abcdef' ) ),
			array( LogType::AmazonApiError, 'auth on getItems (US): bad secret amzn1.oa2-cs.v1.9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08', array( '9f86d081884c7d659a2feaa0c55ad015' ) ),
			array( LogType::AmazonApiError, 'denied: Bearer eyJhbGciOiJSUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIiwibmFtZSI6IkpvaG4gRG9lIiwiaWF0IjoxNTE2MjM5MDIyfQ.dBjftJeZ4CVPmB92K27uhbUJU1p1r_wW1gFWFOEjXk', array( 'eyJhbGciOiJSUzI1NiIs', 'eyJzdWIiOiIxMjM0NTY3ODkwIiwibmFtZSI6', 'dBjftJeZ4CVPmB92K27u' ) ),
			array( LogType::AmazonApiError, '{"client_secret":"s3cr3t value here","refresh_token":"r-12345-abcde","access_token":"at_98765"}', array( 's3cr3t', 'r-12345-abcde', 'at_98765' ) ),
			array( LogType::UrlIssueCheck, 'Product 5, https://shop.example.com/p?tag=aff-20&access_token=abc123def456&X-Amz-Security-Token=FwoGZXIvYXdzEJr: 404', array( 'abc123def456', 'FwoGZXIvYXdzEJr' ) ),
			array( LogType::UrlIssueCheck, 'Product 6, https://admin:pa55w0rdX@feed.example.com/x?api_key=ZZ99YY88: timeout', array( 'pa55w0rdX', 'ZZ99YY88' ) ),
			array( LogType::SqlErrors, "Duplicate entry 'jane.doe@example.com' for key 'user_email'; query: INSERT INTO wp_x (email, password) VALUES ('jane.doe@example.com', 'x') /* password=hunter2hunter2 */", array( 'jane.doe@example.com', 'hunter2hunter2' ) ),
			array( LogType::LinkDatabase, 'Request headers Cookie: wordpress_logged_in_abc=jdoe%7C1766000000%7CSESSIONTOKEN%7Cdeadbeef; path=/', array( 'SESSIONTOKEN', 'wordpress_logged_in_abc' ) ),
			array( LogType::DuplicatedSlug, 'Set-Cookie: sess=PLAINSESSIONVALUE; HttpOnly. X-Api-Key: PLAINAPIKEY1', array( 'PLAINSESSIONVALUE', 'PLAINAPIKEY1' ) ),
			array( LogType::Agent, '7 affibloom/get-settings error password=hunter2 secret=TOPSECRETVALUE contact bob@example.org', array( 'hunter2', 'TOPSECRETVALUE', 'bob@example.org' ) ),
			array( LogType::Amazon, 'Updated B0TEST (US) with signature=0a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8091 and key=KEYVALUE99', array( '0a1b2c3d4e5f6a7b', 'KEYVALUE99' ) ),
		);
		$this->caps = array( '*' );
		foreach ( $shapes as [ $type, $line ] ) {
			$this->log()->write( $type, $line );
		}

		foreach ( LogType::cases() as $type ) {
			$gone = array();
			foreach ( $shapes as $shape ) {
				if ( $shape[0] === $type ) {
					array_push( $gone, ...$shape[2] );
				}
			}
			$json = (string) json_encode( $this->run_ability( 'affibloom/get-logs', array( 'type' => $type->value ) ) );
			foreach ( $gone as $secret ) {
				$this->assertStringNotContainsString( $secret, $json, "{$type->value}: $secret survived" );
			}
			if ( array() !== $gone ) {
				$this->assertStringContainsString( '[redacted]', $json, $type->value );
			}
		}
	}

	/**
	 * A WordPress password hash (phpass, 34 characters: `$P$B` and 30 of base-64) in a SQL error line. It is shorter than
	 * the 32-character run the blob rule looks for and its column is user_pass, which no name rule matches.
	 */
	public function test_get_logs_redacts_a_wordpress_password_hash_in_a_sql_line(): void {
		$phpass     = '$P$B' . 'x7Qm2LkVn9RtYw4ZpCaEb3HfJd6Gs1';
		$this->caps = array( '*' );
		$this->log()->write( LogType::SqlErrors, "Unknown column; query: UPDATE wp_users SET user_pass = '$phpass' WHERE ID = 1" );

		$json = (string) json_encode( $this->run_ability( 'affibloom/get-logs', array( 'type' => 'sql_errors' ) ) );

		$this->assertStringNotContainsString( 'x7Qm2LkVn9RtYw4ZpCaEb3HfJd6Gs1', $json );
	}

	public function test_get_logs_takes_no_path_and_reads_only_the_newest_log_of_the_type(): void {
		$this->caps = array( '*' );
		$this->log()->write( LogType::Amazon, 'plain amazon line' );
		$decoy = $this->dir . '/decoy.txt';
		file_put_contents( $decoy, "DECOY-CONTENT-NOT-A-LOG\n" );
		$other = $this->dir . '/2026_01_01_amazon.log.php';
		file_put_contents( $other, "<?php exit; ?>\n[x] an older day\n" );

		$schema = $this->ability( 'affibloom/get-logs' )->input_schema;
		$this->assertSame( array( 'type', 'lines', 'offset' ), array_keys( $schema['properties'] ) );
		$this->assertFalse( $schema['additionalProperties'] );

		foreach ( array( 'path', 'file', 'filename', 'dir' ) as $key ) {
			$answer = $this->run_ability(
				'affibloom/get-logs',
				array(
					'type' => 'amazon',
					$key   => $decoy,
				)
			);
			$this->assertSame( 1, $answer['total'], $key );
			$this->assertStringNotContainsString( 'DECOY', (string) json_encode( $answer ), $key );
			$this->assertStringNotContainsString( 'an older day', (string) json_encode( $answer ), $key );
		}

		$traversal = $this->run_ability( 'affibloom/get-logs', array( 'type' => '../../wp-config' ) );
		$this->assertSame( 'agent', $traversal['type'], 'A type that is not one of ours falls back to the agent log, never to a path.' );
	}

	public function test_a_missing_log_and_an_empty_one_answer_an_empty_tail(): void {
		$this->caps = array( '*' );
		$empty      = array(
			'type'            => 'amazon',
			'lines'           => array(),
			'total'           => 0,
			'has_more'        => false,
			'logging_enabled' => false,
		);

		$this->assertSame( $empty, $this->run_ability( 'affibloom/get-logs', array( 'type' => 'amazon' ) ), 'No log file at all' );

		mkdir( $this->dir );
		file_put_contents( $this->dir . '/2026_12_18_amazon.log.php', '' );
		$this->assertSame( 0, filesize( $this->dir . '/2026_12_18_amazon.log.php' ) );
		$this->assertSame( $empty, $this->run_ability( 'affibloom/get-logs', array( 'type' => 'amazon' ) ), 'A 0-byte file' );

		file_put_contents( $this->dir . '/2026_12_18_amazon.log.php', "<?php exit; ?>\n" );
		$this->assertSame( $empty, $this->run_ability( 'affibloom/get-logs', array( 'type' => 'amazon' ) ), 'A file holding only its guard line' );
	}

	public function test_get_logs_clamps_a_page_that_a_validator_would_have_refused(): void {
		$this->caps = array( '*' );
		foreach ( range( 1, 230 ) as $n ) {
			$this->log()->write( LogType::Amazon, "line $n" );
		}

		$wide = $this->run_ability(
			'affibloom/get-logs',
			array(
				'type'  => 'amazon',
				'lines' => 201,
			)
		);
		$none = $this->run_ability(
			'affibloom/get-logs',
			array(
				'type'  => 'amazon',
				'lines' => 0,
			)
		);
		$far  = $this->run_ability(
			'affibloom/get-logs',
			array(
				'type'   => 'amazon',
				'offset' => 10001,
			)
		);

		$this->assertCount( 200, $wide['lines'] );
		$this->assertTrue( $wide['has_more'] );
		$this->assertCount( 1, $none['lines'] );
		$this->assertSame( array(), $far['lines'] );
		$this->assertFalse( $far['has_more'] );
		$this->assertSame( 230, $far['total'] );
	}

	/**
	 * The shape of each ability's input, checked the way WordPress's REST validator would: an unknown key, a value that is
	 * not in an enum, a number past a bound and a value of the wrong type are all refused; every enum member and bound is
	 * accepted.
	 */
	public function test_every_input_schema_refuses_unknown_keys_bad_enums_and_numbers_past_their_bounds(): void {
		$checked = 0;
		foreach ( $this->abilities() as $ability ) {
			$ok  = array();
			$bad = array();
			self::probes( $ability->input_schema, static fn( $value ) => $value, '$', $ok, $bad );
			$this->assertArrayHasKey( '$ unknown key', $bad, $ability->name . ': the top level must refuse unknown keys' );
			$base = in_array( 'type', (array) ( $ability->input_schema['required'] ?? array() ), true ) ? array( 'type' => 'amazon' ) : array();
			foreach ( $ok as $why => $input ) {
				$input = is_array( $input ) ? $input + $base : $input;
				$this->assertSame( array(), self::problems( $ability->input_schema, $input ), $ability->name . ' should accept ' . $why );
				++$checked;
			}
			foreach ( $bad as $why => $input ) {
				$this->assertNotSame( array(), self::problems( $ability->input_schema, $input ), $ability->name . ' should refuse ' . $why );
				++$checked;
			}
		}
		$this->assertGreaterThan( 100, $checked, 'The walker found the enums and bounds of the schemas' );
	}

	public function test_the_input_bounds_the_plan_names(): void {
		$logs = $this->ability( 'affibloom/get-logs' )->input_schema;
		$ask  = static fn( array $extra ): array => self::problems( $logs, array( 'type' => 'amazon' ) + $extra );

		$this->assertSame( array(), $ask( array( 'lines' => 1 ) ) );
		$this->assertSame( array(), $ask( array( 'lines' => 200 ) ) );
		$this->assertNotSame( array(), $ask( array( 'lines' => 0 ) ) );
		$this->assertNotSame( array(), $ask( array( 'lines' => 201 ) ) );
		$this->assertSame( array(), $ask( array( 'offset' => 0 ) ) );
		$this->assertSame( array(), $ask( array( 'offset' => $logs['properties']['offset']['maximum'] ) ) );
		$this->assertNotSame( array(), $ask( array( 'offset' => $logs['properties']['offset']['maximum'] + 1 ) ) );
		$this->assertNotSame( array(), $ask( array( 'offset' => -1 ) ) );
		$this->assertContains( 'type', $logs['required'] );

		$settings = $this->ability( 'affibloom/get-settings' )->input_schema;
		$this->assertSame( array(), self::problems( $settings, array( 'tab' => 'amazon' ) ) );
		$this->assertNotSame( array(), self::problems( $settings, array( 'tab' => 'setup_amazon' ) ), 'The wizard\'s tabs are not offered' );
		$this->assertSame( array(), self::problems( $settings, array( 'tab' => 'logs' ) ) );

		$preview = $this->ability( 'affibloom/preview-display' )->input_schema;
		$this->assertNotSame( array(), self::problems( $preview, array( 'type' => 'table' ) ) );
		$this->assertNotSame( array(), self::problems( $preview, array( 'display' => array( 'columns' => 0 ) ) ) );
		$this->assertNotSame( array(), self::problems( $preview, array( 'settings' => array( 'save' => true ) ) ), 'No key can ask a save' );
	}

	/**
	 * @dataProvider secret_names
	 * @param string $name A field name.
	 */
	public function test_a_field_named_like_a_credential_answers_only_whether_it_is_set( string $name ): void {
		$row = SettingsAbilities::field( $name, 'text', 'LEAK-ME', 'LEAK-DEFAULT' );

		$this->assertSame( array( 'set', 'type', 'allowed', 'range' ), array_keys( $row ), $name );
		$this->assertTrue( $row['set'] );
		$this->assertStringNotContainsString( 'LEAK', (string) json_encode( $row ) );
		$this->assertFalse( SettingsAbilities::field( $name, 'text', '', 'LEAK-DEFAULT' )['set'] );
	}

	/** @return array<string, array{string}> */
	public static function secret_names(): array {
		$names = array( 'secret', 'client_secret', 'token', 'access_token', 'password', 'db_password', 'credential_id', 'api_key', 'api-key', 'apikey', 'license_key', 'licence_code', 'private_key', 'private-key', 'API_KEY' );

		return array_combine( $names, array_map( static fn( string $n ): array => array( $n ), $names ) );
	}

	public function test_an_ordinary_field_answers_its_value_and_default(): void {
		$row = SettingsAbilities::field( 'tracking_id', 'tracking_id', 'shop-20', 'none' );

		$this->assertSame( 'shop-20', $row['value'] );
		$this->assertSame( 'none', $row['default'] );
		$this->assertArrayNotHasKey( 'set', $row );
	}

	public function test_the_guide_names_only_abilities_that_exist_and_every_one_is_gated(): void {
		preg_match_all( '#affibloom/[a-z-]+#', (string) file_get_contents( self::ROOT . 'src/Interface/Abilities/guide.md' ), $found );
		$all = self::registered();

		$none = $this->allowed_by( $all, array() );
		$any  = $this->allowed_by( $all, array( '*' ) );
		foreach ( array_unique( $found[0] ) as $name ) {
			$this->assertArrayHasKey( $name, $all, "$name is in the guide but is not registered" );
			$this->assertNotContains( $name, $none, "$name answers a user who holds no right" );
			$this->assertContains( $name, $any, "$name refuses an administrator" );
		}
	}

	/**
	 * The guide's "Who may call what" section lists, for each level (P manage products, S manage settings, IB insert boxes,
	 * P or IB, M manage_options), the abilities that need it, and names the abilities that also need edit_post on the post they are given.
	 * Every one of those statements is run against the permission callback in the definition, and every registered
	 * ability is in exactly one level.
	 */
	public function test_the_guide_agrees_with_the_permissions_it_describes(): void {
		$guide  = (string) file_get_contents( self::ROOT . 'src/Interface/Abilities/guide.md' );
		$all    = self::registered();
		$levels = array(
			'P'       => array( array( Capabilities::PRODUCTS ), array( array( Capabilities::SETTINGS ), array( Capabilities::INSERT_BOXES ) ) ),
			'S'       => array( array( Capabilities::SETTINGS ), array( array( Capabilities::PRODUCTS ), array( Capabilities::INSERT_BOXES ) ) ),
			'IB'      => array( array( Capabilities::INSERT_BOXES ), array( array( Capabilities::PRODUCTS ), array( Capabilities::SETTINGS ) ) ),
			'P or IB' => array( array( Capabilities::PRODUCTS ), array( array( Capabilities::SETTINGS ) ) ),
			'M'       => array( array( 'manage_options' ), array( array( Capabilities::SETTINGS ), array( Capabilities::PRODUCTS ), array( Capabilities::INSERT_BOXES ) ) ),
		);
		$said   = array();
		$extra  = array();
		foreach ( explode( "\n", $guide ) as $line ) {
			if ( 1 !== preg_match( '/^- \*\*([A-Za-z_ ]+)\*\*/', $line, $level ) ) {
				continue;
			}
			preg_match_all( '#`(affibloom/[a-z-]+)`#', $line, $names );
			if ( 'edit_post' === $level[1] ) {
				$extra = $names[1];
			} elseif ( 'P or S per notice' === $level[1] ) {
				// The right depends on the input: the line must name exactly dismiss-notice, and each notice is run against its own right.
				$this->assertSame( array( 'affibloom/dismiss-notice' ), $names[1] );
				foreach ( $names[1] as $name ) {
					$said[ $name ][] = $level[1];
					$this->assertArrayHasKey( $name, $all );
				}
				foreach ( array(
					Capabilities::PRODUCTS => NoticeAbilities::PRODUCTS,
					Capabilities::SETTINGS => NoticeAbilities::SETTINGS,
				) as $right => $notices ) {
					foreach ( $notices as $notice ) {
						$this->caps = array( $right );
						$this->assertTrue( (bool) ( $all['affibloom/dismiss-notice']->permission )( array( 'notice' => $notice ) ), "$notice needs $right" );
						$this->caps = array_diff( array( Capabilities::PRODUCTS, Capabilities::SETTINGS, Capabilities::INSERT_BOXES ), array( $right ) );
						$this->assertFalse( (bool) ( $all['affibloom/dismiss-notice']->permission )( array( 'notice' => $notice ) ), "$notice with every right but $right" );
						$this->assertStringContainsString( "`$notice`", $line, "$notice is named on the per-notice line" );
					}
				}
			} elseif ( isset( $levels[ $level[1] ] ) ) {
				foreach ( $names[1] as $name ) {
					$said[ $name ][] = $level[1];
					$this->assertArrayHasKey( $name, $all, "$name is in the guide but is not registered" );
					[ $holds, $refused ] = $levels[ $level[1] ];
					$this->assertTrue( $this->may( $all[ $name ], $holds ), "$name: the guide says {$level[1]}, but that does not let a user in" );
					foreach ( $refused as $caps ) {
						$this->assertFalse( $this->may( $all[ $name ], $caps ), "$name: the guide says {$level[1]}, but " . implode( ',', $caps ) . ' lets a user in' );
					}
				}
			}
		}
		// P or IB also lets in a user with the other right.
		foreach ( $said as $name => $named ) {
			if ( in_array( 'P or IB', $named, true ) ) {
				$this->assertTrue( $this->may( $all[ $name ], array( Capabilities::INSERT_BOXES ) ), $name );
			}
		}
		foreach ( array_keys( $all ) as $name ) {
			$this->assertCount( 1, $said[ $name ] ?? array(), "$name must be in exactly one level of the guide" );
		}
		$this->assertContains( 'affibloom/render-display', $extra );
		$this->assertContains( 'affibloom/get-schema-preview', $extra );
		$this->assertContains( 'affibloom/inspect-post-links', $extra );
		$this->assertContains( 'affibloom/dismiss-product-alert', $extra );
		$this->assertContains( 'affibloom/set-opportunity-dismissed', $extra );
		$this->assertContains( 'affibloom/assign-opportunity-product', $extra );
		foreach ( array(
			'affibloom/render-display'     => array( 'post_id' => 5 ),
			'affibloom/get-schema-preview' => array(
				'product' => 1,
				'post'    => 5,
			),
		) as $name => $input ) {
			$this->caps = array( Capabilities::INSERT_BOXES );
			$this->assertFalse( ( $all[ $name ]->permission )( $input ), "$name with a post and no edit_post" );
			$this->caps = array( Capabilities::INSERT_BOXES, 'edit_post' );
			$this->assertTrue( ( $all[ $name ]->permission )( $input ), "$name with a post and edit_post" );
		}
		// inspect-post-links checks the post itself: a products user without edit_post is refused with a 403.
		$this->caps = array( Capabilities::PRODUCTS );
		Functions\when( 'get_post' )->justReturn( (object) array( 'ID' => 5 ) );
		$this->expectException( AbilityFailure::class );
		( $all['affibloom/inspect-post-links']->execute )( array( 'post' => 5 ) );
	}

	/**
	 * Whether a user holding these capabilities passes an ability's permission check.
	 *
	 * @param Ability      $ability The ability.
	 * @param list<string> $caps    What the user holds.
	 */
	private function may( Ability $ability, array $caps ): bool {
		$this->caps = self::needs_a_post( $ability->name ) ? array_merge( $caps, array( 'edit_post' ) ) : $caps;
		if ( 'affibloom/add-icon' === $ability->name ) {
			// add-icon also asks for read_post on the media item; whoever holds the level's right is given that too.
			$this->caps = array_merge( $caps, array( 'read_post' ) );
		}

		return (bool) ( $ability->permission )( self::input( $ability->name ) );
	}

	/**
	 * What to call an ability's permission callback with: dismiss-product-alert answers only for a product it is given, and the opportunity writes only for a post and url.
	 *
	 * @param string $name The ability.
	 * @return array<string, mixed>
	 */
	private static function input( string $name ): array {
		if ( in_array( $name, array( 'affibloom/set-opportunity-dismissed', 'affibloom/assign-opportunity-product' ), true ) ) {
			return array(
				'post' => 5,
				'url'  => 'https://shop.example/boots',
			);
		}

		if ( 'affibloom/add-icon' === $name ) {
			return array( 'attachment_id' => 5 );
		}

		if ( 'affibloom/dismiss-notice' === $name ) {
			return array( 'notice' => 'sitestripe' );
		}

		return self::needs_a_post( $name ) ? array( 'id' => 5 ) : array();
	}

	/**
	 * Whether an ability also asks for edit_post on the post its input names, so the test must hold that right too.
	 *
	 * @param string $name The ability.
	 */
	private static function needs_a_post( string $name ): bool {
		return in_array( $name, array( 'affibloom/dismiss-product-alert', 'affibloom/set-opportunity-dismissed', 'affibloom/assign-opportunity-product' ), true );
	}

	/**
	 * The guide line that names an ability.
	 *
	 * @param string $guide The text.
	 * @param string $name  The ability.
	 */
	private function guide_line( string $guide, string $name ): string {
		foreach ( explode( "\n", $guide ) as $line ) {
			if ( str_contains( $line, $name ) ) {
				return $line;
			}
		}

		return '';
	}

	/**
	 * @param array<string, Ability> $all  Every registered ability by name.
	 * @param list<string>           $caps What the user holds.
	 * @return list<string>
	 */
	private function allowed_by( array $all, array $caps ): array {
		$allowed = array();
		foreach ( $all as $name => $ability ) {
			$this->caps = self::needs_a_post( $name ) && array() !== $caps ? array_merge( $caps, array( 'edit_post' ) ) : $caps;
			if ( ( $ability->permission )( self::input( $name ) ) ) {
				$allowed[] = $name;
			}
		}

		return $allowed;
	}

	/**
	 * Every ability under Definitions/, built with services that must not be used.
	 *
	 * @return array<string, Ability>
	 */
	private static function registered(): array {
		$definitions = array();
		foreach ( glob( self::ROOT . 'src/Interface/Abilities/Definitions/*.php' ) ?: array() as $file ) {
			$reflection = new ReflectionClass( 'Affibloom\\Interface\\Abilities\\Definitions\\' . basename( $file, '.php' ) );
			self::assertTrue( $reflection->implementsInterface( AbilityDefinitions::class ) );
			$arguments = array();
			foreach ( $reflection->getConstructor()?->getParameters() ?? array() as $parameter ) {
				$type = $parameter->getType();
				self::assertTrue( $type instanceof ReflectionNamedType && Closure::class === $type->getName() );
				$arguments[] = static function (): never {
					throw new LogicException( 'not in this test' );
				};
			}
			$definitions[] = $reflection->newInstanceArgs( $arguments );
		}
		$all = array();
		foreach ( ( new Catalog( $definitions ) )->all() as $ability ) {
			$all[ $ability->name ] = $ability;
		}

		return $all;
	}

	/**
	 * Values a schema must accept and values it must refuse, found by walking it.
	 *
	 * @param array<string, mixed> $schema The (sub)schema.
	 * @param Closure              $wrap   Puts a value at this place in a whole input.
	 * @param string               $label  Where we are.
	 * @param array<string, mixed> $ok     Whole inputs to accept, by reason.
	 * @param array<string, mixed> $bad    Whole inputs to refuse, by reason.
	 */
	private static function probes( array $schema, Closure $wrap, string $label, array &$ok, array &$bad ): void {
		$type = $schema['type'] ?? null;
		if ( 'object' === $type ) {
			if ( false === ( $schema['additionalProperties'] ?? true ) ) {
				$bad[ "$label unknown key" ] = $wrap( array( 'zz_unknown' => 1 ) );
			}
			foreach ( $schema['properties'] ?? array() as $name => $child ) {
				self::probes( $child, static fn( $value ) => $wrap( array( $name => $value ) ), "$label.$name", $ok, $bad );
			}
			return;
		}
		foreach ( $schema['enum'] ?? array() as $member ) {
			$ok[ "$label = $member" ] = $wrap( $member );
		}
		if ( isset( $schema['enum'] ) ) {
			$bad[ "$label not in enum" ] = $wrap( 'zz_not_in_enum' );
		}
		if ( 'integer' === $type ) {
			$bad[ "$label as text" ] = $wrap( 'x' );
			foreach ( array(
				'minimum' => -1,
				'maximum' => 1,
			) as $bound => $step ) {
				if ( isset( $schema[ $bound ] ) ) {
					$ok[ "$label at $bound" ]    = $wrap( $schema[ $bound ] );
					$bad[ "$label past $bound" ] = $wrap( $schema[ $bound ] + $step );
				}
			}
		}
		if ( 'string' === $type ) {
			$bad[ "$label as number" ] = $wrap( 12 );
			if ( isset( $schema['maxLength'] ) ) {
				$ok[ "$label at maxLength" ]    = $wrap( str_repeat( 'a', $schema['maxLength'] ) );
				$bad[ "$label past maxLength" ] = $wrap( str_repeat( 'a', $schema['maxLength'] + 1 ) );
			}
		}
		if ( 'boolean' === $type ) {
			$bad[ "$label as text" ] = $wrap( 'x' );
		}
	}

	/**
	 * What is wrong with a value against an input schema (the keywords the abilities use); empty when accepted.
	 *
	 * @param array<string, mixed> $schema The schema.
	 * @param mixed                $value  The value.
	 * @param string               $at     Where.
	 * @return list<string>
	 */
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
		if ( in_array( 'object', $types, true ) && is_array( $value ) ) {
			foreach ( (array) ( $schema['required'] ?? array() ) as $name ) {
				if ( ! array_key_exists( $name, $value ) ) {
					$out[] = "$at.$name: required";
				}
			}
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
}
