<?php
namespace Affibloom\Tests\Unit\Interface\Abilities;

use Affibloom\Application\Agents\AgentSwitch;
use Affibloom\Domain\Amazon\BulkSyncRun;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\Refusal;
use Affibloom\Interface\Abilities\Ability;
use Affibloom\Interface\Abilities\Category;
use Affibloom\Interface\Abilities\Definitions\AmazonAbilities;
use Affibloom\Interface\Abilities\Runner;
use Affibloom\Interface\Abilities\Toolset;
use Affibloom\Interface\Admin\Capabilities;
use Affibloom\Tests\Unit\Fakes\AmazonStatusKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG25: get-amazon-status, an Amazon read that answers no credential and wakes nothing.
 */
final class AmazonAbilitiesTest extends TestCase {

	private const ID_SENTINEL        = 'CRED-ID-7f3a9c1e5b2d4f60a8e1';
	private const SECRET_SENTINEL    = 'SECRET-b81d02c4e9a64f3d97aa';
	private const SIGNATURE_SENTINEL = 'SIGNED-5e0d1a7c3b94482f8c6e';
	private const TOKEN_SENTINEL     = 'TOKEN-0c9e7a1d5b3f46829e0d';

	private AmazonStatusKit $kit;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		$this->kit = new AmazonStatusKit( new Credentials( self::ID_SENTINEL, self::SECRET_SENTINEL, 'shop-20', '3.1' ) );
	}

	private function ability(): Ability {
		$status = $this->kit->status();

		return ( new AmazonAbilities( static fn() => $status ) )->abilities()[0];
	}

	private function run_ability(): mixed {
		$agents = new class() implements AgentSwitch {
			public function on(): bool {
				return true;
			}
		};

		return ( new Runner( $agents, AgentLogTest::silent() ) )->execute( $this->ability() )( array() );
	}

	public function test_the_ability_and_what_it_covers(): void {
		$ability = $this->ability();

		$this->assertSame( 'affibloom/get-amazon-status', $ability->name );
		$this->assertSame( Category::Amazon, $ability->category );
		$this->assertSame( 'affibloom-amazon', Category::Amazon->value );
		$this->assertSame( Toolset::Admin, $ability->toolset );
		$this->assertTrue( $ability->annotations->readonly );
		$this->assertSame( array( 'rest:GET /amazon/bulk-sync', 'rest:GET /amazon-import', 'ext:Api::bulk_sync_pending', 'ext:Api::bulk_sync_dismissed' ), $ability->covers );
		$this->assertSame( array(), CatalogRules::problems( array( $ability ) ) );
	}

	public function test_it_takes_no_input(): void {
		$schema = $this->ability()->input_schema;

		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array(), $schema['default'] );
		$this->assertArrayNotHasKey( 'properties', $schema );
	}

	public function test_only_whoever_manages_products_may_read_it(): void {
		$can = array( Capabilities::PRODUCTS );
		Functions\when( 'current_user_can' )->alias(
			static function ( string $cap ) use ( &$can ): bool {
				return in_array( $cap, $can, true );
			}
		);
		$permission = $this->ability()->permission;

		$this->assertTrue( $permission( array() ) );
		$can = array( 'edit_posts' );
		$this->assertFalse( $permission( array() ) );
		$can = array();
		$this->assertFalse( $permission( array() ) );
	}

	public function test_the_answer_passes_its_output_schema(): void {
		$this->kit->pending = array( 1, 2, 3 );
		$this->kit->run     = BulkSyncRun::start( array( 1, 2, 3 ), AmazonStatusKit::NOW - 5 );

		$answer = $this->run_ability();

		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $answer ) );
		$this->assertSame( 3, $answer['bulk_sync']['pending_count'] );

		$this->kit->credentials->refusal = new Refusal( 'invalid_client', '2026-12-01 10:00:00' );
		$this->assertSame( array(), OutputSchema::violations( $this->ability()->output_schema, $this->run_ability() ) );
	}

	public function test_the_credentials_are_never_answered(): void {
		$this->kit->credentials->signature = self::SIGNATURE_SENTINEL;
		$this->kit->credentials->refusal   = new Refusal( 'Amazon said ' . self::ID_SENTINEL . ' and ' . self::SECRET_SENTINEL . ' were refused', '2026-12-01 10:00:00' );
		Functions\when( 'get_transient' )->justReturn( self::TOKEN_SENTINEL );
		Functions\when( 'get_option' )->justReturn(
			array(
				'credential_id'      => self::ID_SENTINEL,
				'secret'             => self::SECRET_SENTINEL,
				'verified_signature' => self::SIGNATURE_SENTINEL,
				'token'              => self::TOKEN_SENTINEL,
			)
		);

		$json = (string) wp_json_encode_for_test( $this->run_ability() );

		foreach ( array( self::ID_SENTINEL, self::SECRET_SENTINEL, self::SIGNATURE_SENTINEL, self::TOKEN_SENTINEL ) as $sentinel ) {
			for ( $at = 0; $at + 6 <= strlen( $sentinel ); ++$at ) {
				$this->assertStringNotContainsString( substr( $sentinel, $at, 6 ), $json, "A piece of a stored credential value appears: $sentinel" );
			}
		}
		$this->assertStringContainsString( '[redacted]', $json, 'the refusal says why, without the values' );
		$this->assertStringContainsString( '"has_credential_id":true', $json );
		$this->assertStringContainsString( '"has_secret":true', $json );
		$this->assertStringContainsString( '"partner_tag":"shop-20"', $json, 'the Partner tag is public in every affiliate link' );
	}

	public function test_the_pending_set_is_read_once_a_call(): void {
		$this->kit->pending = array( 1, 2, 3 );

		$answer = $this->run_ability();

		$this->assertSame( 3, $answer['bulk_sync']['pending_count'] );
		$this->assertSame( array( 1, 2, 3 ), $answer['bulk_sync']['pending_ids'] );
		$this->assertSame( 1, $this->kit->pending_reads );
	}

	public function test_a_refusal_has_every_secret_shape_taken_out_not_only_the_stored_values(): void {
		$this->kit->credentials->refusal = new Refusal( 'Denied for client_secret=abc123def token: xyz789 from 203.0.113.9 as $P$Bx7Qm2LkVn9RtYw4ZpCaEb3HfJd6Gs1 Bearer qwe.rty', '2026-12-01 10:00:00' );

		$json = (string) wp_json_encode_for_test( $this->run_ability() );

		foreach ( array( 'abc123def', 'xyz789', '203.0.113.9', 'x7Qm2Lk', 'qwe.rty' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $json, $gone );
		}
		$this->assertStringContainsString( 'Denied for', $json );
	}

	public function test_nothing_is_set_when_nothing_is_stored(): void {
		$this->kit = new AmazonStatusKit();

		$credentials = $this->run_ability()['credentials'];

		$this->assertFalse( $credentials['has_credential_id'] );
		$this->assertFalse( $credentials['has_secret'] );
		$this->assertSame( 'not-set-up', $credentials['state'] );
	}

	public function test_reading_does_not_wake_a_job_write_or_ask_amazon(): void {
		$this->kit->pending = array( 1, 2 );
		$this->kit->run     = BulkSyncRun::start( array( 1, 2 ), AmazonStatusKit::NOW - 5 );
		Functions\expect( 'wp_schedule_single_event' )->never();
		Functions\expect( 'wp_schedule_event' )->never();
		Functions\expect( 'spawn_cron' )->never();
		Functions\expect( 'as_enqueue_async_action' )->never();
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'add_option' )->never();
		Functions\expect( 'delete_option' )->never();
		Functions\expect( 'update_user_meta' )->never();
		Functions\expect( 'set_transient' )->never();
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'wp_remote_get' )->never();

		$this->assertTrue( $this->run_ability()['bulk_sync']['running'] );
		$this->assertSame( 0, $this->kit->touched );
		$this->assertSame( 0, $this->kit->amazon->asked );
	}

	public function test_the_pending_ids_stop_at_fifty(): void {
		$this->kit->pending = range( 1, 120 );

		$bulk = $this->run_ability()['bulk_sync'];

		$this->assertSame( 120, $bulk['pending_count'] );
		$this->assertCount( 50, $bulk['pending_ids'] );
	}
}

/**
 * The JSON an agent would be sent.
 *
 * @param mixed $value The answer.
 */
function wp_json_encode_for_test( mixed $value ): string|false {
	return json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- a test helper.
}
