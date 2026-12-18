<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Amazon\AmazonStatus;
use Affibloom\Domain\Amazon\BulkSyncRun;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\RefreshRun;
use Affibloom\Domain\Amazon\Refusal;
use Affibloom\Tests\Unit\Fakes\AmazonStatusKit;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG25: what get-amazon-status answers, with the credentials left out.
 */
final class AmazonStatusTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
	}

	public function test_a_site_with_nothing_set_up_answers_idle(): void {
		$answer = ( new AmazonStatusKit() )->status()->read( 7 );

		$this->assertSame(
			array(
				'state'             => 'not-set-up',
				'refusal'           => null,
				'partner_tag'       => '',
				'version'           => '',
				'has_credential_id' => false,
				'has_secret'        => false,
			),
			$answer['credentials']
		);
		$this->assertSame( 'us', $answer['default_country'] );
		$this->assertSame(
			array(
				'code' => 'us',
				'name' => 'United States',
			),
			array_slice( $answer['countries'], 0, 1 )[0] ?? null
		);
		$this->assertSame( 8640 - 100, $answer['quota_left_today'] );
		$this->assertSame( 864, $answer['quota_reserve'] );
		$this->assertFalse( $answer['bulk_sync']['running'] );
		$this->assertSame( 0, $answer['bulk_sync']['pending_count'] );
		$this->assertSame( array(), $answer['bulk_sync']['pending_ids'] );
		$this->assertFalse( $answer['bulk_sync']['dismissed_by_me'] );
		$this->assertFalse( $answer['price_refresh']['running'] );
	}

	public function test_credentials_say_only_what_is_set(): void {
		$kit                       = new AmazonStatusKit( new Credentials( 'cred-id', 'cred-secret', 'shop-20', '3.1' ) );
		$kit->credentials->refusal = new Refusal( 'invalid_client for cred-id', '2026-12-01 10:00:00' );

		$credentials = $kit->status()->read( 7 )['credentials'];

		$this->assertSame( 'refused', $credentials['state'] );
		$this->assertSame( 'shop-20', $credentials['partner_tag'] );
		$this->assertSame( '3.1', $credentials['version'] );
		$this->assertTrue( $credentials['has_credential_id'] );
		$this->assertTrue( $credentials['has_secret'] );
		$this->assertSame(
			array(
				'reason' => 'invalid_client for [redacted]',
				'at'     => '2026-12-01 10:00:00',
			),
			$credentials['refusal']
		);
	}

	public function test_the_shared_cleaning_gives_what_the_card_shows(): void {
		$kit                       = new AmazonStatusKit( new Credentials( 'cred-id', 'cred-secret', 'shop-20', '3.1' ) );
		$refusal                   = new Refusal( 'invalid_client for cred-id and cred-secret ' . str_repeat( 'x', 300 ), '2026-12-01 10:00:00' );
		$kit->credentials->refusal = $refusal;

		$this->assertSame( $kit->status()->read( 7 )['credentials']['refusal'], AmazonStatus::clean_refusal( $refusal, array( 'cred-id', 'cred-secret' ) ) );
		$this->assertStringStartsWith( 'invalid_client for [redacted] and [redacted] ', AmazonStatus::clean_refusal( $refusal, array( 'cred-id', 'cred-secret' ) )['reason'] );
	}

	public function test_a_long_refusal_is_cut(): void {
		$kit                       = new AmazonStatusKit( new Credentials( 'cred-id', 'cred-secret', 'shop-20', '3.1' ) );
		$kit->credentials->refusal = new Refusal( str_repeat( 'x', 500 ), 'now' );

		$this->assertSame( 200, strlen( $kit->status()->read( 7 )['credentials']['refusal']['reason'] ) );
	}

	public function test_the_run_the_pending_set_and_this_persons_dismissal(): void {
		$kit            = new AmazonStatusKit();
		$kit->pending   = range( 1, 70 );
		$kit->run       = BulkSyncRun::from_array(
			array(
				'pending'    => array( 5 ),
				'total'      => 10,
				'counts'     => array( 'failed' => 1 ),
				'failures'   => array(
					array(
						'id'     => 2,
						'reason' => 'not_found',
					),
				),
				'started_at' => AmazonStatusKit::NOW - 10,
			)
		);
		$kit->dismissed = array( 7 => md5( implode( ',', $kit->pending ) ) );

		$mine   = $kit->status()->read( 7 )['bulk_sync'];
		$theirs = $kit->status()->read( 8 )['bulk_sync'];

		$this->assertTrue( $mine['running'] );
		$this->assertSame( 70, $mine['pending_count'] );
		$this->assertSame( range( 1, 50 ), $mine['pending_ids'] );
		$this->assertSame(
			array(
				array(
					'id'      => 2,
					'message' => 'Amazon product not found.',
				),
			),
			$mine['failures']
		);
		$this->assertTrue( $mine['dismissed_by_me'] );
		$this->assertFalse( $theirs['dismissed_by_me'] );
		$this->assertArrayNotHasKey( 'pending', $mine );
	}

	public function test_the_import_and_the_price_refresh(): void {
		$kit          = new AmazonStatusKit( new Credentials(), array( 'update_pricing_daily' => true ) );
		$kit->refresh = new RefreshRun(
			array(
				array(
					'asin'    => 'B000000001',
					'country' => 'us',
					'link'    => 'l',
				),
			),
			AmazonStatusKit::NOW - 30
		);

		$answer = $kit->status()->read( 7 );

		$this->assertSame( 3, $answer['import']['queue_count'] );
		$this->assertSame( 40, $answer['import']['batch_percent'] );
		$this->assertTrue( $answer['import']['running'] );
		$this->assertSame(
			array(
				'enabled'    => true,
				'running'    => true,
				'remaining'  => 1,
				'started_at' => AmazonStatusKit::NOW - 30,
			),
			$answer['price_refresh']
		);
	}

	public function test_reading_wakes_writes_and_asks_nothing(): void {
		$kit          = new AmazonStatusKit( new Credentials( 'a', 'b', 'c-20', '3.1' ) );
		$kit->pending = array( 1, 2 );
		$kit->run     = BulkSyncRun::start( array( 1, 2 ), AmazonStatusKit::NOW - 5 );
		$kit->refresh = new RefreshRun(
			array(
				array(
					'asin'    => 'B000000001',
					'country' => 'us',
					'link'    => 'l',
				),
			),
			AmazonStatusKit::NOW - 5
		);
		$ledger       = $kit->ledger->log;

		$kit->status()->read( 7 );

		$this->assertSame( 0, $kit->touched, 'no job woken, nothing saved' );
		$this->assertSame( 0, $kit->amazon->asked );
		$this->assertSame( $ledger, $kit->ledger->log, 'the quota record is untouched' );
	}

	public function test_the_failure_messages_are_the_banners(): void {
		$this->assertSame( 'Invalid product ID.', AmazonStatus::reason_message( 'invalid' ) );
		$this->assertSame( 'Amazon sync failed.', AmazonStatus::reason_message( 'whatever' ) );
	}
}
