<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\AmazonSearchService;
use Affibloom\Application\Amazon\BulkSyncService;
use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Amazon\SearchResults;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Interface\Rest\AmazonController;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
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
 * Phase A, Task AG45: what POST /amazon/validate answers and stores (every success and every refusal, with its code,
 * status, words and the card's state), pinned before the cleaning of its input moved into AmazonResults::credentials_input.
 * Amazon is FakeAmazonCatalog; the credentials are made-up values.
 */
final class AmazonControllerValidateTest extends TestCase {

	private FakeAmazonCatalog $catalog;

	private InMemoryCredentials $credentials;

	private InMemorySettingsRepository $settings;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ): string => (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) );
		$this->catalog     = new FakeAmazonCatalog();
		$this->credentials = new InMemoryCredentials();
		$this->settings    = new InMemorySettingsRepository( array( 'default_country' => 'us' ) );
	}

	private function controller(): AmazonController {
		$data = new AmazonDataService( $this->credentials, $this->catalog, new InMemoryAmazonProducts(), new InMemoryProductRepository() );
		// Validate touches neither the bulk sync nor the search.
		$sync = ( new ReflectionClass( BulkSyncService::class ) )->newInstanceWithoutConstructor();

		return new AmazonController( new CredentialsService( $this->credentials, $this->catalog, $this->settings ), $data, $sync, new AmazonSearchService( $data, $this->catalog, $this->settings, Mockery::mock( SearchResults::class ) ) );
	}

	/** @param array<string, string> $params What the request carries. */
	private function validate( array $params ): WP_REST_Response|WP_Error {
		return $this->controller()->validate( new WP_REST_Request( $params + array( 'credential_id' => '', 'secret' => '', 'partner_tag' => '', 'version' => '', 'country' => '' ) ) );
	}

	private function assertError( WP_REST_Response|WP_Error $answer, string $code, int $status, string $message, string $state ): void {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( $message, $answer->get_error_message() );
		$this->assertSame(
			array(
				'status' => $status,
				'state'  => $state,
			),
			$answer->get_error_data()
		);
	}

	private const TYPED = array(
		'credential_id' => 'TESTCREDID',
		'secret'        => 'test-secret-7c1e',
		'partner_tag'   => 'tag-20',
		'version'       => '3.1',
		'country'       => 'gb',
	);

	public function test_valid_credentials_answer_the_message_and_the_state_and_are_saved_with_the_country(): void {
		$answer = $this->validate( self::TYPED );

		$this->assertInstanceOf( WP_REST_Response::class, $answer );
		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame(
			array(
				'data' => array(
					'message' => 'Amazon Creators API credentials verified successfully.',
					'state'   => 'validated',
				),
			),
			$answer->get_data()
		);
		$this->assertEquals( new Credentials( 'TESTCREDID', 'test-secret-7c1e', 'tag-20', '3.1' ), $this->credentials->stored );
		$this->assertSame( $this->credentials->stored->signature( 'gb' ), $this->credentials->signature, 'validated for the new country' );
		$this->assertNull( $this->credentials->refusal );
		$this->assertSame( 'gb', $this->settings->get()->string( 'default_country' ) );
		$this->assertCount( 1, $this->catalog->verified );
	}

	public function test_a_blank_credential_id_and_secret_keep_the_stored_ones(): void {
		$this->credentials = new InMemoryCredentials( new Credentials( 'STOREDCREDID', 'stored-secret-1a2b', 'old-20', '3.1' ) );

		$answer = $this->validate( array( 'partner_tag' => 'new-20', 'version' => '3.1', 'country' => 'us' ) );

		$this->assertSame( 'validated', $answer->get_data()['data']['state'] );
		$this->assertEquals( new Credentials( 'STOREDCREDID', 'stored-secret-1a2b', 'new-20', '3.1' ), $this->credentials->stored );
	}

	public function test_the_typed_values_are_cleaned_as_the_card_sends_them(): void {
		$this->validate(
			array(
				'credential_id' => '  TESTCREDID  ',
				'secret'        => '  <b>test-secret-7c1e</b> ',
				'partner_tag'   => ' <i>tag-20</i> ',
				'version'       => ' 3.1 ',
				'country'       => 'GB!',
			)
		);

		$this->assertEquals( new Credentials( 'TESTCREDID', '<b>test-secret-7c1e</b>', 'tag-20', '3.1' ), $this->credentials->stored, 'The Secret keeps every character but its outer spaces; the tag and version lose tags' );
		$this->assertSame( 'gb', $this->settings->get()->string( 'default_country' ), 'The country is cleaned as a key' );
	}

	public function test_an_unknown_country_keeps_the_saved_one(): void {
		$this->validate( array( 'country' => 'zz' ) + self::TYPED );

		$this->assertSame( 'us', $this->settings->get()->string( 'default_country' ) );
		$this->assertSame( $this->credentials->stored->signature( 'us' ), $this->credentials->signature );
	}

	public function test_missing_fields_are_422_with_their_names_in_lassos_order_and_nothing_is_asked_or_saved(): void {
		$answer = $this->validate( array( 'credential_id' => 'TESTCREDID' ) );

		$this->assertError( $answer, 'affibloom_amazon_missing', 422, 'Missing required fields: Secret, Version, Partner tag', 'not-set-up' );
		$this->assertSame( array(), $this->catalog->verified );
		$this->assertEquals( new Credentials(), $this->credentials->stored );
		$this->assertNull( $this->credentials->refusal );
	}

	public function test_credentials_amazon_refuses_are_401_and_are_kept_marked_refused(): void {
		$this->catalog->answer = 'reject';
		$this->credentials     = new InMemoryCredentials( new Credentials( 'STOREDCREDID', 'stored-secret-1a2b', 'old-20', '3.1' ), 'a-signature' );

		$answer = $this->validate( self::TYPED );

		$this->assertError( $answer, 'affibloom_amazon_rejected', 401, 'Invalid Amazon Creators API credentials.', 'refused' );
		$this->assertEquals( new Credentials( 'TESTCREDID', 'test-secret-7c1e', 'tag-20', '3.1' ), $this->credentials->stored, 'The typed values replace the stored ones' );
		$this->assertSame( '', $this->credentials->signature );
		$this->assertSame( 'HTTP 401, invalid_client', $this->credentials->refusal?->reason );
		$this->assertSame( 'us', $this->settings->get()->string( 'default_country' ), 'The country is not saved' );
	}

	public function test_an_unavailable_amazon_is_503_and_changes_nothing(): void {
		$this->catalog->answer = 'unavailable';
		$stored                = new Credentials( 'STOREDCREDID', 'stored-secret-1a2b', 'old-20', '3.1' );
		$this->credentials     = new InMemoryCredentials( $stored, 'a-signature' );

		$answer = $this->validate( self::TYPED );

		$this->assertError( $answer, 'affibloom_amazon_unavailable', 503, 'Service temporarily unavailable.', 'saved' );
		$this->assertEquals( $stored, $this->credentials->stored );
		$this->assertSame( 'a-signature', $this->credentials->signature );
		$this->assertNull( $this->credentials->refusal );
		$this->assertSame( 'us', $this->settings->get()->string( 'default_country' ) );
	}
}
