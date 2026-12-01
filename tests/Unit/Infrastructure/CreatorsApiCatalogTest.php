<?php
namespace Affibloom\Tests\Unit\Infrastructure;

use Affibloom\Application\Amazon\CatalogError;
use Affibloom\Domain\Amazon\Asin;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Infrastructure\Http\CreatorsApiCatalog;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * The Creators API client (C1 R7-R9, R11, R13) against the recorded answers in tests/fixtures/amazon: what it sends,
 * how it caches the token, and how each answer becomes an item or a CatalogError.
 */
final class CreatorsApiCatalogTest extends TestCase {
	/** @var list<array{0: string, 1: array<string, mixed>}> Requests made, in order. */
	private array $sent = array();

	/** @var list<array{0: int, 1: string}|object> Answers to give, in order: [status, fixture or body] or a transport error. */
	private array $answers = array();

	/** @var array<string, mixed> */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_transient' )->alias( fn( string $key ) => $this->transients[ $key ][0] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $key, $value, int $ttl ): bool {
				$this->transients[ $key ] = array( $value, $ttl );
				return true;
			}
		);
		Functions\when( 'wp_remote_post' )->alias(
			function ( string $url, array $args ) {
				$this->sent[] = array( $url, $args );
				return array_shift( $this->answers );
			}
		);
		Functions\when( 'is_wp_error' )->alias( static fn( $value ): bool => is_object( $value ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( array $response ): int => $response[0] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( array $response ): string => $response[1] );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( array $response, string $name ): string => (string) ( $response[2][ $name ] ?? '' ) );
	}

	private static function fixture( string $file ): string {
		return strtr( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/amazon/' . $file ), array( '{{ASIN}}' => 'B0STUBITEM', '{{MARKETPLACE}}' => 'www.amazon.co.uk' ) );
	}

	private static function credentials( string $version = '3.1' ): Credentials {
		return new Credentials( 'client', 'secret', 'vbvault-21', $version );
	}

	private function item( string $version = '3.1' ) {
		return ( new CreatorsApiCatalog() )->item( self::credentials( $version ), Asin::from( 'B0STUBITEM' ), 'gb' );
	}

	public function test_an_item_is_asked_for_with_one_asin_the_stores_marketplace_and_the_partner_tag(): void {
		$this->answers = array( array( 200, self::fixture( 'token.json' ) ), array( 200, self::fixture( 'getItems-ok.json' ) ) );

		$item = $this->item();

		self::assertSame( 'Mikasa V200W Official Game Volleyball', $item->title );
		self::assertSame( 'https://api.amazon.com/auth/o2/token', $this->sent[0][0] );
		self::assertSame( 'https://creatorsapi.amazon/catalog/v1/getItems', $this->sent[1][0] );
		$request = $this->sent[1][1];
		self::assertSame( 10, $request['timeout'] );
		self::assertSame( 'Bearer stub-access-token', $request['headers']['Authorization'] );
		self::assertSame( 'www.amazon.co.uk', $request['headers']['x-marketplace'] );
		$body = json_decode( $request['body'], true );
		self::assertSame( array( 'B0STUBITEM' ), $body['itemIds'] );
		self::assertSame( array( 'ASIN', 'www.amazon.co.uk', 'vbvault-21' ), array( $body['itemIdType'], $body['marketplace'], $body['partnerTag'] ) );
		self::assertContains( 'offersV2.listings.availability', $body['resources'] );
		// C1Q2: every relevant resource, not only Lasso's seven; not the book, media, trade-in or Japan-only ones.
		self::assertCount( 25, $body['resources'] );
		foreach ( array( 'itemInfo.byLineInfo', 'itemInfo.productInfo', 'images.variants.large', 'offersV2.listings.dealDetails', 'offersV2.listings.isBuyBoxWinner', 'browseNodeInfo.websiteSalesRank', 'parentASIN' ) as $path ) {
			self::assertContains( $path, $body['resources'] );
		}
		self::assertNotContains( 'itemInfo.tradeInInfo', $body['resources'] );
	}

	public function test_the_token_is_cached_for_its_lifetime_less_a_minute_and_reused(): void {
		$this->answers = array( array( 200, self::fixture( 'token.json' ) ), array( 200, self::fixture( 'getItems-ok.json' ) ), array( 200, self::fixture( 'getItems-oos.json' ) ) );

		$this->item();
		$second = $this->item();

		self::assertCount( 3, $this->sent, 'one token request for two items' );
		self::assertFalse( $second->availability->in_stock );
		$cached = array_values( $this->transients )[0];
		self::assertSame( array( 'stub-access-token', 3540 ), $cached );
		self::assertStringStartsWith( 'affibloom_amazon_token_', array_keys( $this->transients )[0] );
		self::assertStringNotContainsString( 'secret', array_keys( $this->transients )[0] );
	}

	public function test_a_cognito_version_sends_a_form_and_names_the_version_in_the_header(): void {
		$this->answers = array( array( 200, self::fixture( 'token.json' ) ), array( 200, self::fixture( 'getItems-ok.json' ) ) );

		$this->item( '2.2' );

		self::assertStringContainsString( 'eu-south-2.amazoncognito.com', $this->sent[0][0] );
		self::assertSame( 'creatorsapi/default', $this->sent[0][1]['body']['scope'] );
		self::assertSame( 'Bearer stub-access-token, Version 2.2', $this->sent[1][1]['headers']['Authorization'] );
	}

	public function test_an_item_amazon_will_not_give_is_not_accessible_with_amazons_message(): void {
		$this->answers = array( array( 200, self::fixture( 'token.json' ) ), array( 200, self::fixture( 'getItems-empty.json' ) ) );
		$this->assertFailsWith( CatalogError::NOT_ACCESSIBLE, 'The ItemId B0STUBITEM is not accessible through the Creators API.' );
	}

	public function test_no_items_and_no_error_of_amazons_is_not_found(): void {
		$this->answers = array( array( 200, self::fixture( 'token.json' ) ), array( 200, '{"itemsResult":{"items":[]}}' ) );
		$this->assertFailsWith( CatalogError::NOT_FOUND, 'Product not found.' );
	}

	public function test_raw_asks_every_official_resource_and_returns_amazons_answer_as_received(): void {
		$this->answers = array( array( 200, self::fixture( 'token.json' ) ), array( 200, self::fixture( 'getItems-ok.json' ) ) );

		$answer = ( new CreatorsApiCatalog() )->raw( self::credentials(), Asin::from( 'B0STUBITEM' ), 'gb', null );

		self::assertSame( array( 'status' => 200, 'body' => self::fixture( 'getItems-ok.json' ) ), $answer );
		$resources = json_decode( $this->sent[1][1]['body'], true )['resources'];
		// Amazon's getItems "Resources Parameter" table (Creators API reference, 2026-11-15): 30 paths, no variations.
		self::assertCount( 30, $resources );
		foreach ( array( 'itemInfo.byLineInfo', 'itemInfo.manufactureInfo', 'images.variants.large', 'offersV2.listings.dealDetails', 'browseNodeInfo.websiteSalesRank', 'parentASIN' ) as $path ) {
			self::assertContains( $path, $resources );
		}
	}

	public function test_raw_sends_exactly_the_resources_named_and_returns_an_error_answer_too(): void {
		$this->answers = array( array( 200, self::fixture( 'token.json' ) ), array( 400, '{"message":"bad resource"}' ) );

		$answer = ( new CreatorsApiCatalog() )->raw( self::credentials(), Asin::from( 'B0STUBITEM' ), 'gb', array( 'customerReviews.count' ) );

		self::assertSame( array( 'status' => 400, 'body' => '{"message":"bad resource"}' ), $answer );
		self::assertSame( array( 'customerReviews.count' ), json_decode( $this->sent[1][1]['body'], true )['resources'] );
	}

	public function test_a_refused_token_names_amazons_status_and_error(): void {
		$this->answers = array( array( 401, self::fixture( 'token-401.json' ) ) );
		try {
			( new CreatorsApiCatalog() )->verify( new Credentials( 'id', 'secret', 'tag-20', '3.1' ) );
			self::fail( 'a refused token was accepted' );
		} catch ( CatalogError $error ) {
			self::assertSame( array( CatalogError::AUTH_FAILED, 'HTTP 401, invalid_client' ), array( $error->kind, $error->reason ) );
		}
	}

	public function test_a_refused_token_is_auth_failed(): void {
		$this->answers = array( array( 401, self::fixture( 'token-401.json' ) ) );
		$this->assertFailsWith( CatalogError::AUTH_FAILED, 'Could not obtain Creators API access token.' );
	}

	public function test_an_error_answer_keeps_amazons_message(): void {
		// A 429 is Throttled since C1Q6a; any other error answer keeps Amazon's message.
		$this->answers = array( array( 200, self::fixture( 'token.json' ) ), array( 400, '{"__type":"ValidationException","message":"The partner tag is invalid."}' ) );
		$this->assertFailsWith( CatalogError::API_ERROR, 'The partner tag is invalid.' );
	}

	public function test_an_error_answer_without_a_message_gets_lassos(): void {
		$this->answers = array( array( 200, self::fixture( 'token.json' ) ), array( 500, 'not json' ) );
		$this->assertFailsWith( CatalogError::API_ERROR, 'Creators API getItems request failed.' );
	}

	public function test_no_answer_is_an_http_error(): void {
		$this->answers = array(
			array( 200, self::fixture( 'token.json' ) ),
			new class() {
				public function get_error_message(): string {
					return 'cURL error 28: Operation timed out';
				}
			},
		);
		$this->assertFailsWith( CatalogError::HTTP_ERROR, 'cURL error 28: Operation timed out' );
	}

	private function assertFailsWith( string $kind, string $message ): void {
		try {
			$this->item();
			self::fail( 'no error' );
		} catch ( CatalogError $error ) {
			self::assertSame( array( $kind, $message ), array( $error->kind, $error->getMessage() ) );
		}
	}

	public function test_a_429_is_throttled_with_amazons_wait(): void {
		// getItems: retryAfterSeconds in the body, else Retry-After, else a minute.
		$this->answers = array( array( 200, self::fixture( 'token.json' ) ), array( 429, '{"__type":"ThrottleException","message":"busy","retryAfterSeconds":7}' ) );
		$this->assertThrottled( 7 );
		$this->answers = array( array( 429, self::fixture( 'error-429.json' ), array( 'retry-after' => '11' ) ) );
		$this->assertThrottled( 11 );
		$this->answers = array( array( 429, self::fixture( 'error-429.json' ) ) );
		$this->assertThrottled( 60 );

		// The token endpoint: Retry-After, else five minutes (Amazon's documented wait), not Lasso's AuthFailed.
		$this->transients = array();
		$this->answers    = array( array( 429, '{"error":"too_many_requests"}' ) );
		try {
			( new CreatorsApiCatalog() )->item( new Credentials( 'other', 'secret', 'tag-20', '3.1' ), Asin::from( 'B0STUBITEM' ), 'gb' );
			self::fail( 'a throttled token passed' );
		} catch ( CatalogError $error ) {
			self::assertSame( array( CatalogError::THROTTLED, 300 ), array( $error->kind, $error->retry_after ) );
		}
	}

	private function assertThrottled( int $seconds ): void {
		try {
			$this->item();
			self::fail( 'a 429 passed' );
		} catch ( CatalogError $error ) {
			self::assertSame( array( CatalogError::THROTTLED, $seconds ), array( $error->kind, $error->retry_after ) );
		}
	}

	public function test_items_asks_up_to_ten_asins_in_one_request_and_marks_the_ones_amazon_will_not_give(): void {
		$ok   = json_decode( self::fixture( 'getItems-ok.json' ), true );
		$item = $ok['itemsResult']['items'][0];
		$body = array(
			'itemsResult' => array( 'items' => array( array( 'asin' => 'B0AAAAAAAA' ) + $item, array( 'asin' => 'B0BBBBBBBB' ) + $item ) ),
			'errors'      => array( array( 'code' => 'ItemNotAccessible', 'message' => 'The ItemId B0CCCCCCCC is not accessible through the Creators API.' ) ),
		);
		$this->answers = array( array( 200, self::fixture( 'token.json' ) ), array( 200, (string) json_encode( $body ) ) );
		$asins = array_map( array( Asin::class, 'from' ), array( 'B0AAAAAAAA', 'B0BBBBBBBB', 'B0CCCCCCCC', 'B0DDDDDDDD' ) );

		$found = ( new CreatorsApiCatalog() )->items( self::credentials(), $asins, 'gb' );

		// B0CCCCCCCC is named by Amazon's ItemNotAccessible error; B0DDDDDDDD, left out with no error, is not found.
		self::assertSame( array( 'B0AAAAAAAA', 'B0BBBBBBBB', 'B0CCCCCCCC' ), array_keys( $found ) );
		self::assertSame( 'Mikasa V200W Official Game Volleyball', $found['B0BBBBBBBB']->title );
		self::assertInstanceOf( CatalogError::class, $found['B0CCCCCCCC'] );
		self::assertSame( CatalogError::NOT_ACCESSIBLE, $found['B0CCCCCCCC']->kind );
		self::assertSame( array( 'B0AAAAAAAA', 'B0BBBBBBBB', 'B0CCCCCCCC', 'B0DDDDDDDD' ), json_decode( $this->sent[1][1]['body'], true )['itemIds'] );
		self::assertCount( 2, $this->sent, 'one token, one getItems' );
	}

	public function test_a_search_asks_searchitems_for_ten_items_of_the_page_with_lassos_resources(): void {
		$this->answers = array( array( 200, self::fixture( 'token.json' ) ), array( 200, strtr( self::fixture( 'searchItems.json' ), array( '{{TITLE}}' => 'Stub Ball' ) ) ) );

		$page = ( new CreatorsApiCatalog() )->search( self::credentials(), 'volleyball', 3, 'gb' );

		self::assertSame( 'https://creatorsapi.amazon/catalog/v1/searchItems', $this->sent[1][0] );
		self::assertSame( 'www.amazon.co.uk', $this->sent[1][1]['headers']['x-marketplace'] );
		$body = json_decode( $this->sent[1][1]['body'], true );
		self::assertSame(
			array( 'volleyball', 'All', 10, 3, 'www.amazon.co.uk', 'vbvault-21' ),
			array( $body['keywords'], $body['searchIndex'], $body['itemCount'], $body['itemPage'], $body['marketplace'], $body['partnerTag'] )
		);
		// Lasso's SEARCH_RESOURCES (R68).
		self::assertSame( array( 'images.primary.large', 'images.primary.medium', 'images.primary.small', 'itemInfo.title', 'offersV2.listings.price', 'offersV2.listings.availability' ), $body['resources'] );
		self::assertSame( array( 30, 3 ), array( $page->total, $page->page ) );
		self::assertCount( 1, $page->items );
		self::assertSame( array( 'B0STUBITEM', 'Stub Ball', '$24.99', 'https://m.media-amazon.com/images/I/81stubSearch.jpg' ), array( $page->items[0]->asin, $page->items[0]->title, $page->items[0]->price, $page->items[0]->image ) );
	}

	public function test_a_search_with_no_results_is_an_empty_page_and_an_error_answer_is_an_api_error(): void {
		$this->answers = array( array( 200, self::fixture( 'token.json' ) ), array( 200, '{"searchResult":{"totalResultCount":0}}' ), array( 400, '{"message":"bad keywords"}' ) );
		$catalog       = new CreatorsApiCatalog();

		self::assertSame( array(), $catalog->search( self::credentials(), 'nothing', 1, 'gb' )->items );
		try {
			$catalog->search( self::credentials(), 'x', 1, 'gb' );
			self::fail( 'no error' );
		} catch ( CatalogError $error ) {
			self::assertSame( array( CatalogError::API_ERROR, 'bad keywords' ), array( $error->kind, $error->getMessage() ) );
		}
	}
}
