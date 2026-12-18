<?php
namespace Affibloom\Tests\Unit\Application;

use Affibloom\Application\Amazon\AmazonDataService;
use Affibloom\Application\Amazon\AmazonSearchService;
use Affibloom\Application\Amazon\SearchRefused;
use Affibloom\Application\Products\LinkNormaliser;
use Affibloom\Application\Products\LinkResolver;
use Affibloom\Application\Products\ProductAdd;
use Affibloom\Application\Products\ProductInput;
use Affibloom\Application\Products\ProductService;
use Affibloom\Domain\Amazon\CatalogItem;
use Affibloom\Domain\Amazon\Credentials;
use Affibloom\Application\Logs\Logger;
use Affibloom\Domain\InvalidField;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Tests\Unit\Domain\Amazon\CatalogItemTest;
use Affibloom\Tests\Unit\Fakes\FakeAmazonCatalog;
use Affibloom\Tests\Unit\Fakes\FakePageFetcher;
use Affibloom\Tests\Unit\Fakes\InMemoryAmazonProducts;
use Affibloom\Tests\Unit\Fakes\InMemoryCredentials;
use Affibloom\Tests\Unit\Fakes\InMemoryProductRepository;
use Affibloom\Tests\Unit\Fakes\InMemorySearchResults;
use Affibloom\Tests\Unit\Fakes\InMemorySettingsRepository;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;
use RuntimeException;

/**
 * Phase A, Task AG31: Add A New Link for one link and for the Amazon tab's selections, over in-memory storage.
 */
final class ProductAddTest extends TestCase {

	private InMemoryProductRepository $products;

	private InMemorySearchResults $results;

	protected function setUp(): void {
		parent::setUp();
		$this->products = new InMemoryProductRepository();
		$this->results  = new InMemorySearchResults();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $title ), '-' ) ) );
	}

	private function add( ?Logger $log = null ): ProductAdd {
		$settings = new InMemorySettingsRepository( array( 'default_country' => 'us' ) );
		$resolver = new LinkResolver( new FakePageFetcher() );
		$links    = new LinkNormaliser( $resolver, $settings );
		$amazon   = new FakeAmazonCatalog();
		$data     = new AmazonDataService( new InMemoryCredentials( new Credentials( 'id', 'secret', 'tag-20', '3.1' ) ), $amazon, new InMemoryAmazonProducts(), $this->products );
		$service  = new ProductService( $this->products, $resolver, $settings, new ProductInput( $links ), $links, $data );

		return new ProductAdd( $service, new AmazonSearchService( $data, $amazon, $settings, $this->results ), $log );
	}

	private function shown( string ...$asins ): void {
		$items = array();
		foreach ( $asins as $asin ) {
			$item         = CatalogItemTest::recorded( 'getItems-ok.json' );
			$item['asin'] = $asin;
			$items[]      = CatalogItem::from_creators( $item );
		}
		$this->results->remember( 7, $items );
	}

	public function test_a_new_link_is_added_and_is_not_a_duplicate(): void {
		$this->assertSame(
			array(
				'id'        => 100,
				'duplicate' => false,
			),
			$this->add()->from_url( 'https://www.example.com/boots' )
		);
	}

	public function test_a_link_the_site_has_is_found_not_added_twice(): void {
		$add = $this->add();
		$add->from_url( 'https://www.example.com/boots' );

		$this->assertSame(
			array(
				'id'        => 100,
				'duplicate' => true,
			),
			$add->from_url( 'https://www.example.com/boots' )
		);
		$this->assertCount( 1, $this->products->saved );
	}

	public function test_a_bare_asin_becomes_the_default_stores_product(): void {
		$added = $this->add()->from_url( 'b0bareasin' );

		$this->assertSame( 100, $added['id'] );
		$this->assertSame( 'https://www.amazon.com/dp/B0BAREASIN', $this->products->saved[0]->url->value() );
	}

	public function test_a_bad_link_is_refused_with_the_field(): void {
		try {
			$this->add()->from_url( '   ' );
			$this->fail( 'Expected InvalidField.' );
		} catch ( InvalidField $refused ) {
			$this->assertSame( 'url', $refused->field );
			$this->assertSame( 'empty', $refused->reason );
		}
	}

	public function test_selections_are_added_in_order(): void {
		$this->shown( 'B0SELECT01', 'B0SELECT02' );

		$this->assertSame(
			array(
				'ids'    => array( 100, 101 ),
				'failed' => array(),
			),
			$this->add()->from_selections( 7, array( 'B0SELECT01', 'B0SELECT02' ) )
		);
	}

	public function test_a_refused_selection_is_reported_and_the_others_are_still_added(): void {
		$this->shown( 'B0SELECT01', 'B0SELECT02', 'B0SELECT03' );
		$this->products->failure = new InvalidField( 'url', 'invalid_url' );
		$this->products->fail_at = 2;

		$this->assertSame(
			array(
				'ids'    => array( 100, 101 ),
				'failed' => array(
					array(
						'asin'   => 'B0SELECT02',
						'reason' => 'invalid_url',
					),
				),
			),
			$this->add()->from_selections( 7, array( 'B0SELECT01', 'B0SELECT02', 'B0SELECT03' ) )
		);
	}

	public function test_a_product_that_cannot_be_stored_is_reported_not_thrown(): void {
		$this->shown( 'B0SELECT01', 'B0SELECT02' );
		$this->products->failure = new RuntimeException( 'db gone' );
		$this->products->fail_at = 1;

		$added = $this->add()->from_selections( 7, array( 'B0SELECT01', 'B0SELECT02' ) );

		$this->assertSame( array( 100 ), $added['ids'] );
		$this->assertSame(
			array(
				array(
					'asin'   => 'B0SELECT01',
					'reason' => 'not_stored',
				),
			),
			$added['failed']
		);
	}

	public function test_the_message_of_a_product_that_cannot_be_stored_is_logged(): void {
		$this->shown( 'B0SELECT01', 'B0SELECT02' );
		$this->products->failure = new RuntimeException( 'db gone' );
		$this->products->fail_at = 1;
		$lines                   = array();
		$log                     = new class( $lines ) implements Logger {
			/** @param list<array{0: string, 1: string, 2: bool}> $lines */
			public function __construct( private array &$lines ) {}
			public function write( LogType $type, string $message, bool $force = false ): void {
				$this->lines[] = array( $type->value, $message, $force );
			}
		};

		$this->add( $log )->from_selections( 7, array( 'B0SELECT01', 'B0SELECT02' ) );

		$this->assertCount( 1, $lines );
		$this->assertSame( 'sql_errors', $lines[0][0] );
		$this->assertStringContainsString( 'B0SELECT01', $lines[0][1] );
		$this->assertStringContainsString( 'db gone', $lines[0][1] );
		$this->assertTrue( $lines[0][2], 'A storage failure is written even with logging off.' );
	}

	public function test_stopping_at_the_first_failure_adds_no_more(): void {
		$this->shown( 'B0SELECT01', 'B0SELECT02', 'B0SELECT03' );
		$this->products->failure = new InvalidField( 'url', 'invalid_url' );
		$this->products->fail_at = 2;

		$added = $this->add()->from_selections( 7, array( 'B0SELECT01', 'B0SELECT02', 'B0SELECT03' ), true );

		$this->assertSame( array( 100 ), $added['ids'] );
		$this->assertCount( 1, $added['failed'] );
		$this->assertCount( 1, $this->products->saved );
	}

	public function test_stopping_at_the_first_failure_still_throws_a_storage_error(): void {
		$this->shown( 'B0SELECT01' );
		$this->products->failure = new RuntimeException( 'db gone' );
		$this->products->fail_at = 1;

		$this->expectException( RuntimeException::class );

		$this->add()->from_selections( 7, array( 'B0SELECT01' ), true );
	}

	public function test_a_selection_that_was_not_shown_to_this_person_adds_nothing(): void {
		$this->shown( 'B0SELECT01' );

		try {
			$this->add()->from_selections( 8, array( 'B0SELECT01' ) );
			$this->fail( 'Expected SearchRefused.' );
		} catch ( SearchRefused $refused ) {
			$this->assertSame( SearchRefused::INVALID, $refused->reason );
		}
		$this->assertSame( array(), $this->products->saved );
	}

	public function test_one_unknown_asin_in_the_list_adds_none_of_them(): void {
		$this->shown( 'B0SELECT01' );

		try {
			$this->add()->from_selections( 7, array( 'B0SELECT01', 'B0UNKNOWN1' ) );
			$this->fail( 'Expected SearchRefused.' );
		} catch ( SearchRefused $refused ) {
			$this->assertSame( array(), $this->products->saved );
		}
	}
}
