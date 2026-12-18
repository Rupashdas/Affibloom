<?php
namespace Affibloom\Tests\Unit\Interface\Rest;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\AmazonSearchService;
use Affibloom\Application\Amazon\BulkSyncService;
use Affibloom\Application\Amazon\CredentialsService;
use Affibloom\Application\Amazon\SearchResults;
use Affibloom\Domain\Amazon\Availability;
use Affibloom\Domain\Amazon\CatalogItem;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Domain\Amazon\SearchPage;
use Affibloom\Interface\Rest\AmazonController;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use Mockery;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

require_once dirname( __DIR__ ) . '/../Stubs/WP_REST.php';

/**
 * Phase A, Task AG43: what GET /amazon/search answers, pinned before the shaping of a result moved into AmazonResults.
 */
final class AmazonControllerSearchTest extends TestCase {

	private FakeAmazonCatalog $catalog;

	private InMemoryCredentials $credentials;

	/** @var list<list<CatalogItem>> What the search kept for the person. */
	private array $kept = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( strip_tags( $text ) ) );
		$this->catalog     = new FakeAmazonCatalog();
		$this->credentials = new InMemoryCredentials( new Credentials( 'test-id', 'test-secret', 'tag-20', '3.1' ) );
		$this->kept        = array();
	}

	private function controller( string $country = 'us' ): AmazonController {
		$settings = new InMemorySettingsRepository( array( 'default_country' => $country ) );
		$data     = new AmazonDataService( $this->credentials, $this->catalog, new InMemoryAmazonProducts(), new InMemoryProductRepository() );
		$results  = Mockery::mock( SearchResults::class );
		$results->shouldReceive( 'remember' )->andReturnUsing(
			function ( int $user, array $items ): void {
				$this->kept[] = $items;
			}
		);

		return new AmazonController( new CredentialsService( $this->credentials, $this->catalog, $settings ), $data, ( new \ReflectionClass( BulkSyncService::class ) )->newInstanceWithoutConstructor(), new AmazonSearchService( $data, $this->catalog, $settings, $results ) );
	}

	private static function item( string $asin, string $title, string $image, string $url ): CatalogItem {
		return new CatalogItem( $asin, $title, $image, '$9.99', 'USD', '', 0, '', Availability::none(), array(), $url );
	}

	private function search( string $keywords, int $page = 1, string $country = 'us' ): WP_REST_Response|WP_Error {
		return $this->controller( $country )->search( new WP_REST_Request( array( 'q' => $keywords, 'page' => $page ) ) );
	}

	public function test_results_are_shaped_as_the_tab_draws_them(): void {
		$this->catalog->search = new SearchPage(
			array(
				self::item( 'b0abcdefg1', 'A kettle', 'https://m.media-amazon.com/images/I/1.jpg', 'https://www.amazon.com/dp/B0ABCDEFG1?tag=x' ),
				self::item( 'B0ABCDEFG2', '', 'http://insecure.example/2.jpg', 'http://insecure.example/dp/2' ),
			),
			35,
			2
		);

		$response = $this->search( 'kettle', 2 );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->status );
		$this->assertSame(
			array(
				'data' => array(
					'items'    => array(
						array(
							'asin'  => 'B0ABCDEFG1',
							'title' => 'A kettle',
							'image' => 'https://m.media-amazon.com/images/I/1.jpg',
							'price' => '$9.99',
							'url'   => 'https://www.amazon.com/dp/B0ABCDEFG1?tag=x',
						),
						array(
							'asin'  => 'B0ABCDEFG2',
							'title' => 'B0ABCDEFG2',
							'image' => '',
							'price' => '$9.99',
							'url'   => 'https://www.amazon.com/dp/B0ABCDEFG2',
						),
					),
					'page'     => 2,
					'has_more' => true,
				),
			),
			$response->data
		);
		$this->assertSame( array( array( 'kettle', 2, 'us' ) ), $this->catalog->searched );
		$this->assertCount( 1, $this->kept, 'what the person was shown is kept for the add' );
	}

	public function test_an_item_without_a_page_falls_back_to_the_searched_store(): void {
		$this->catalog->search = new SearchPage( array( self::item( 'B0ABCDEFG3', 'Kettel', '', '' ) ), 1, 1 );

		$response = $this->search( 'kettel', 1, 'gb' );

		$this->assertSame( 'https://www.amazon.co.uk/dp/B0ABCDEFG3', $response->data['data']['items'][0]['url'] );
		$this->assertFalse( $response->data['data']['has_more'] );
	}

	public function test_empty_keywords_ask_amazon_nothing(): void {
		$response = $this->search( '   ' );

		$this->assertSame( array( 'data' => array( 'items' => array(), 'page' => 1, 'has_more' => false ) ), $response->data );
		$this->assertSame( array(), $this->catalog->searched );
		$this->assertSame( array(), $this->kept );
	}

	public function test_without_credentials_the_answer_is_409(): void {
		$this->credentials->stored = new Credentials();

		$this->assertRefusal( $this->search( 'kettle' ), 'affibloom_search_not_configured', 409, 'Needs the Amazon API' );
		$this->assertSame( array(), $this->catalog->searched );
	}

	public function test_an_unavailable_amazon_is_503(): void {
		$this->catalog->failing = true;

		$this->assertRefusal( $this->search( 'kettle' ), 'affibloom_search_unavailable', 503, 'Amazon product search is temporarily unavailable.' );
	}

	public function test_a_throttled_search_is_503_too(): void {
		$this->catalog->throttled = 30;

		$this->assertRefusal( $this->search( 'kettle' ), 'affibloom_search_unavailable', 503, 'Amazon product search is temporarily unavailable.' );
	}

	public function test_an_error_answer_is_502(): void {
		$this->catalog->api_error = true;

		$this->assertRefusal( $this->search( 'kettle' ), 'affibloom_search_failed', 502, 'Amazon search failed. Try again.' );
	}

	private function assertRefusal( WP_REST_Response|WP_Error $answer, string $code, int $status, string $message ): void {
		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame( $message, $answer->get_error_message() );
		$this->assertSame( array( 'status' => $status ), $answer->get_error_data() );
	}
}
